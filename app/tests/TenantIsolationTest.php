<?php
namespace App\Tests;

use App\Core\Db;
use App\Core\Secrets;
use App\Core\Tenant;
use App\Core\Uuid;
use App\Modules\Billing\Billing;
use App\Modules\Fees\Fees;
use App\Modules\Tracker\Directory;
use App\Modules\Tracker\Logs;
use App\Modules\Tracker\Timer;
use App\Modules\Xero\Xero;

// Two firms in one database. Firm A owns data; firm B signs in and must never see it, read it by id, change it, link to it,
// or collide with it. Every module is covered, and the database's own composite keys are tried directly.
final class TenantIsolationTest extends DbTestCase {
    private string $firmA;
    private string $firmB;
    private array $a = [];

    protected function setUp(): void {
        parent::setUp();
        // Firm A (the firm DbTestCase made) gets a full set of data.
        $this->firmA = $this->firmId;
        $user = $this->makeUser('billing_admin', 'Alice A');
        $matter = $this->makeMatter('A-1');
        $client = $this->clientOf($matter);
        $pdf = "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF";
        $doc = Directory::upload($user['id'], $matter, 'A secret NDA', $pdf);
        $contract = Directory::addContract($user['id'], ['matter_id' => $matter, 'title' => 'A contract']);
        $disb = Directory::addDisbursement($user['id'], ['matter_id' => $matter, 'date' => '2026-01-10', 'description' => 'A fee', 'amount_cents' => 5000]);
        $log = $this->manual($user, $matter);
        $invoice = Billing::approve($user, ['month' => '2026-01', 'client_id' => $client]);
        $this->a = ['user' => $user, 'matter' => $matter, 'client' => $client, 'doc' => $doc['id'], 'contract' => $contract['id'], 'disb' => $disb['id'], 'log' => $log['id'], 'invoice' => $invoice];
        Secrets::put('ms_client_secret', 'firm-a-secret');
        // Firm B: another firm, another partner. From here on every call is made as B.
        $this->firmB = $this->makeFirm('Firm B');
        Tenant::set($this->firmB);
    }

    private function asA(callable $fn): mixed {
        Tenant::set($this->firmA);
        try {
            return $fn();
        } finally {
            Tenant::set($this->firmB);
        }
    }

    public function testListsNeverShowAnotherFirmsRows(): void {
        $b = $this->makeUser('partner', 'Bob B');
        $setup = Directory::setup();
        foreach (['clients', 'matters', 'documents', 'contracts', 'bundles', 'disbursements'] as $key) {
            $this->assertSame([], $setup[$key], "setup.$key is empty for firm B");
        }
        $this->assertSame([], Logs::list($b, '2026-01', false));
        $this->assertSame([], Billing::invoices());
        $this->assertSame([], Billing::preview('2026-01'));
        $this->assertSame([], Logs::audit('time_log', $this->a['log']), 'firm A\'s audit trail is not readable by id');
        $this->assertSame([], Fees::history());
    }

    public function testRecordsOfAnotherFirmAreNotFoundByIdAndCannotBeChanged(): void {
        $b = $this->makeUser('partner', 'Bob B');
        $this->assertApiStatus(404, fn () => Logs::edit($b, $this->a['log'], ['note' => 'x', 'reason' => 'trying']));
        $this->assertApiStatus(404, fn () => Logs::void($b, $this->a['log'], ['reason' => 'trying']));
        $this->assertApiStatus(404, fn () => Billing::invoice($this->a['invoice']['id']));
        $this->assertApiStatus(404, fn () => Billing::void($b, $this->a['invoice']['id'], ['reason' => 'trying']));
        $this->assertApiStatus(404, fn () => Billing::csv($this->a['invoice']['id']));
        $this->assertApiStatus(404, fn () => Directory::fileBytes($this->a['doc']));
        $this->assertApiStatus(404, fn () => Directory::addRevision($b['id'], $this->a['contract']));
        $this->assertApiStatus(404, fn () => Directory::recordHourlyNotice($b['id'], $this->a['contract'], ['reason' => 'trying']));
        $this->assertApiStatus(404, fn () => Directory::approveDisbursement($b['id'], $this->a['disb']));
        $this->assertApiStatus(404, fn () => Fees::saveRate($b['id'], $this->a['user']['id'], ['rate_cents' => 1, 'reason' => 'trying']));
        // ...and firm A's data is exactly as it was.
        $this->assertSame('approved', $this->asA(fn () => Billing::invoice($this->a['invoice']['id']))['status']);
    }

    public function testNewRecordsCannotLinkToAnotherFirmsRows(): void {
        $b = $this->makeUser('partner', 'Bob B');
        $this->assertApiStatus(400, fn () => Directory::addMatter($b['id'], ['client_id' => $this->a['client'], 'ref' => 'X-1', 'title' => 'Steal']));
        $this->assertApiStatus(400, fn () => Directory::upload($b['id'], $this->a['matter'], 'Doc', "%PDF-1.4\n%%EOF"));
        $this->assertApiStatus(400, fn () => Directory::addContract($b['id'], ['matter_id' => $this->a['matter'], 'title' => 'Steal']));
        $this->assertApiStatus(400, fn () => Directory::addDisbursement($b['id'], ['matter_id' => $this->a['matter'], 'date' => '2026-01-10', 'description' => 'x', 'amount_cents' => 100]));
        $this->assertApiStatus(400, fn () => Directory::addBundle($b['id'], ['client_id' => $this->a['client'], 'contracts' => 2]));
        $this->assertApiStatus(400, fn () => Timer::start($b, ['matter_id' => $this->a['matter'], 'activity' => 'consultation']));
        $this->assertApiStatus(400, fn () => $this->manual($b, $this->a['matter']));
        $this->assertApiStatus(404, fn () => Billing::approve($b, ['month' => '2026-01', 'client_id' => $this->a['client']]));
    }

    public function testTheDatabaseItselfRefusesACrossFirmLink(): void {
        $pdo = Db::pdo();
        // A matter in firm B pointing at firm A's client: the composite foreign key (firm_id, client_id) rejects it, even with no code in the way.
        $this->expectException(\PDOException::class);
        $pdo->prepare('INSERT INTO matter (firm_id, id, client_id, ref, title) VALUES (?,?,?,?,?)')->execute([$this->firmB, Uuid::v4(), $this->a['client'], 'B-1', 'x']);
    }

    public function testTheDatabaseRefusesATimeLogAcrossFirms(): void {
        $b = $this->makeUser('partner', 'Bob B');
        $this->expectException(\PDOException::class);
        Db::pdo()->prepare("INSERT INTO time_log (firm_id, id, user_id, matter_id, activity, started_at, ended_at, duration_seconds, source) VALUES (?,?,?,?,'consultation','2026-01-15 08:00:00','2026-01-15 09:00:00',3600,'manual')")
            ->execute([$this->firmB, Uuid::v4(), $b['id'], $this->a['matter']]);
    }

    public function testNumbersReferencesAndUsernamesAreUniquePerFirm(): void {
        $b = $this->makeUser('billing_admin', 'Bob B');
        $matter = $this->makeMatter('A-1'); // the same reference firm A used
        $this->manual($b, $matter);
        $invoice = Billing::approve($b, ['month' => '2026-01', 'client_id' => $this->clientOf($matter)]);
        $this->assertSame($this->a['invoice']['number'], $invoice['number'], 'both firms have an INV-00001');
        Db::pdo()->prepare('UPDATE `user` SET username = ? WHERE id = ?')->execute(['same.name', $b['id']]);
        $this->asA(fn () => Db::pdo()->prepare('UPDATE `user` SET username = ? WHERE id = ?')->execute(['same.name', $this->a['user']['id']]));
        $this->addToAssertionCount(1); // no unique-key error: usernames only need to be unique within a firm
    }

    public function testFeeSchedulesAreSeparate(): void {
        $b = $this->makeUser('partner', 'Bob B');
        $before = Fees::load();
        $this->asA(function () {
            $fees = Fees::load();
            $s = ['default_hourly_cents' => 999900, 'per_page_cents' => 18500, 'flat_fee_cents' => 200000, 'words_per_page' => 450, 'short_limit_minutes' => 15, 'max_revision_rounds' => 2, 'vat_rate' => 0.15, 'rounding' => 'up'];
            Fees::save($this->a['user']['id'], ['settings' => $s, 'reason' => 'Firm A changes its rate',
                'activities' => array_map(fn ($k, $v) => ['key' => $k, 'label' => $v['label'], 'basis' => $v['basis'], 'active' => $v['active']], array_keys($fees['activities']), $fees['activities']),
                'tiers' => array_map(fn ($t) => $t, Fees::load()['tiers'])]);
        });
        $this->assertSame($before['default_hourly_cents'], Fees::load()['default_hourly_cents'], 'firm B keeps its own hourly rate');
        $this->assertSame(999900, $this->asA(fn () => Fees::load())['default_hourly_cents']);
    }

    public function testSecretsAndXeroStateAreSeparate(): void {
        $this->assertNull(Secrets::get('ms_client_secret'), 'firm B cannot read firm A\'s secret');
        $this->assertFalse(Secrets::has('ms_client_secret'));
        Secrets::put('ms_client_secret', 'firm-b-secret');
        $this->assertSame('firm-a-secret', $this->asA(fn () => Secrets::get('ms_client_secret')));
        // A's stored ciphertext does not open with B's key.
        $cipher = $this->asA(fn () => Secrets::encrypt('hello'));
        $this->expectException(\RuntimeException::class);
        Secrets::decrypt($cipher);
    }

    public function testXeroStatusIsPerFirm(): void {
        $this->asA(function () {
            Db::pdo()->prepare("INSERT INTO xero_connection (firm_id, id, tenant_id, tenant_name, status) VALUES (?, 1, 'tenant-a', 'Firm A Pty', 'connected')")->execute([$this->firmA]);
        });
        $this->assertSame('disconnected', Xero::status()['status']);
        $this->assertSame('tenant-a', $this->asA(fn () => Xero::status())['tenant_id']);
    }
}
