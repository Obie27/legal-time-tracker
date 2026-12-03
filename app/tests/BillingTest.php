<?php
namespace App\Tests;

use App\Core\Clock;
use App\Core\Db;
use App\Core\Money;
use App\Modules\Billing\Billing;
use App\Modules\Fees\Fees;
use App\Modules\Tracker\Directory;
use App\Modules\Tracker\Logs;
use App\Modules\Tracker\Timer;

class BillingTest extends DbTestCase {
    public function testPreviewApproveLockAndVoidReleases(): void {
        $admin = $this->makeUser('billing_admin');
        $matter = $this->makeMatter();
        $client = $this->clientOf($matter);
        $consult = $this->manual($admin, $matter); // 30 min = R875.00
        $this->manual($admin, $matter, ['activity' => 'short_drafting', 'minutes' => 10, 'words' => 450, 'started_at' => '2026-01-15T10:00:00+02:00']); // 1 page = R185.00

        $draft = Billing::preview('2026-01')[0];
        $this->assertSame(106000, $draft['subtotal_cents']);
        $this->assertSame(15900, $draft['vat_cents']);

        $invoice = Billing::approve($admin, ['month' => '2026-01', 'client_id' => $client]);
        $this->assertSame(121900, $invoice['total_cents']);
        $this->assertSame('INV-00001', $invoice['number']);

        $this->assertApiStatus(409, fn () => Logs::edit($admin, $consult['id'], ['note' => 'y', 'reason' => 'try']));
        $this->assertSame([], Billing::preview('2026-01'), 'billed time is not billed twice');
        $this->assertStringContainsString('Consultation', Billing::csv($invoice['id'])['body']);

        Billing::void($admin, $invoice['id'], ['reason' => 'Wrong client']);
        Logs::edit($admin, $consult['id'], ['note' => 'y', 'reason' => 'now editable']);
        $this->assertCount(2, Billing::preview('2026-01')[0]['lines']);
    }

    public function testMissingWordCountBlocksApprovalUntilOverriddenWithAReason(): void {
        $admin = $this->makeUser('billing_admin');
        $matter = $this->makeMatter();
        $client = $this->clientOf($matter);
        $this->manual($admin, $matter, ['activity' => 'short_drafting', 'minutes' => 5]);
        $approve = fn (array $overrides) => Billing::approve($admin, ['month' => '2026-01', 'client_id' => $client, 'overrides' => $overrides]);

        $this->assertApiStatus(400, fn () => $approve([]));
        $key = Billing::preview('2026-01')[0]['lines'][0]['key'];
        $this->assertApiStatus(400, fn () => $approve([$key => ['amount_cents' => 18500]]));
        $invoice = $approve([$key => ['amount_cents' => 18500, 'reason' => 'Counted 1 page by hand']]);
        $this->assertSame(18500, $invoice['subtotal_cents']);
        $line = Billing::invoice($invoice['id'])['lines'][0];
        $this->assertSame(0, $line['original_cents']);
        $this->assertSame('Counted 1 page by hand', $line['override_reason']);
    }

    public function testWriteOffKeepsTheLineAtZeroWithItsReason(): void {
        $admin = $this->makeUser('billing_admin');
        $matter = $this->makeMatter();
        $this->manual($admin, $matter);
        $key = Billing::preview('2026-01')[0]['lines'][0]['key'];
        $invoice = Billing::approve($admin, ['month' => '2026-01', 'client_id' => $this->clientOf($matter), 'overrides' => [$key => ['exclude' => true, 'reason' => 'Goodwill']]]);
        $this->assertSame(0, $invoice['total_cents']);
        $this->assertStringContainsString('(written off)', Billing::invoice($invoice['id'])['lines'][0]['description']);
    }

    public function testBundleCoveredContractAndFixedFeeContractLines(): void {
        $admin = $this->makeUser('billing_admin');
        $matter = $this->makeMatter();
        $client = $this->clientOf($matter);
        $bundle = Directory::addBundle($admin['id'], ['client_id' => $client, 'contracts' => 2]);
        $this->assertSame(360000, $bundle['price_cents']);
        Directory::addContract($admin['id'], ['matter_id' => $matter, 'title' => 'NDA', 'bundle_id' => $bundle['id']]);
        Directory::addContract($admin['id'], ['matter_id' => $matter, 'title' => 'Consulting agreement']);

        $lines = Billing::preview(gmdate('Y-m'))[0]['lines'];
        $kinds = array_column($lines, 'kind');
        sort($kinds);
        $this->assertSame(['bundle', 'covered', 'flat'], $kinds);
        $this->assertSame(360000 + 200000, array_sum(array_column($lines, 'amount_cents')));
    }

    public function testAContractCannotUseAnExpiredOrEmptyOrForeignBundle(): void {
        $admin = $this->makeUser('billing_admin');
        $matter = $this->makeMatter('M-A');
        $other = $this->makeMatter('M-B');
        $bundle = Directory::addBundle($admin['id'], ['client_id' => $this->clientOf($matter), 'contracts' => 2]);
        $this->assertApiStatus(400, fn () => Directory::addContract($admin['id'], ['matter_id' => $other, 'title' => 'X', 'bundle_id' => $bundle['id']]));
        Directory::addContract($admin['id'], ['matter_id' => $matter, 'title' => 'One', 'bundle_id' => $bundle['id']]);
        Directory::addContract($admin['id'], ['matter_id' => $matter, 'title' => 'Two', 'bundle_id' => $bundle['id']]);
        $this->assertApiStatus(400, fn () => Directory::addContract($admin['id'], ['matter_id' => $matter, 'title' => 'Three', 'bundle_id' => $bundle['id']]));
        Db::pdo()->prepare("UPDATE bundle SET expires_at = '2000-01-01 00:00:00' WHERE id = ?")->execute([$bundle['id']]);
        $this->assertApiStatus(400, fn () => Directory::addContract($admin['id'], ['matter_id' => $matter, 'title' => 'Four', 'bundle_id' => $bundle['id']]));
    }

    public function testHourlyNoticeFlipsLaterContractTimeToHourly(): void {
        $admin = $this->makeUser('billing_admin');
        $matter = $this->makeMatter();
        $contract = Directory::addContract($admin['id'], ['matter_id' => $matter, 'title' => 'Agreement']);
        $this->manual($admin, $matter, ['activity' => 'standard_contract', 'contract_id' => $contract['id'], 'minutes' => 20, 'started_at' => '2026-01-15T08:00:00+02:00']);
        $timeKinds = fn () => array_column(array_filter(Billing::preview('2026-01')[0]['lines'], fn ($l) => $l['key'] !== 'contract:' . $contract['id']), 'kind');
        $this->assertSame(['covered'], $timeKinds());

        Directory::addRevision($admin['id'], $contract['id']);
        Directory::addRevision($admin['id'], $contract['id']);
        $this->assertTrue(Directory::addRevision($admin['id'], $contract['id'])['over_limit']);
        Clock::$now = new \DateTimeImmutable('2026-01-16 08:00:00', new \DateTimeZone('UTC'));
        Directory::recordHourlyNotice($admin['id'], $contract['id'], ['reason' => 'Third revision round']);
        $this->assertApiStatus(409, fn () => Directory::recordHourlyNotice($admin['id'], $contract['id'], ['reason' => 'again']));

        Clock::$now = new \DateTimeImmutable('2026-01-16 12:00:00', new \DateTimeZone('UTC'));
        $this->manual($admin, $matter, ['activity' => 'standard_contract', 'contract_id' => $contract['id'], 'minutes' => 20, 'started_at' => '2026-01-16T11:00:00+02:00']);
        $this->assertSame(['covered', 'hourly'], $timeKinds(), 'time before the notice stays covered; time after it is hourly');
    }

    public function testDisbursementsNeedClientApprovalBeforeTheyAreBilled(): void {
        $admin = $this->makeUser('billing_admin');
        $matter = $this->makeMatter();
        $d = Directory::addDisbursement($admin['id'], ['matter_id' => $matter, 'date' => '2026-01-20', 'description' => 'Deeds search', 'amount_cents' => 15000]);
        $draft = Billing::preview('2026-01')[0];
        $this->assertSame([], $draft['lines']);
        $this->assertStringContainsString('awaiting client approval', $draft['warnings'][0]);
        Directory::approveDisbursement($admin['id'], $d['id']);
        $this->assertSame(15000, Billing::preview('2026-01')[0]['subtotal_cents']);
    }

    public function testRunningTimersAndZeroSecondLogsDoNotReachApproval(): void {
        $admin = $this->makeUser('billing_admin');
        $matter = $this->makeMatter();
        Timer::start($admin, ['matter_id' => $matter, 'activity' => 'consultation']);
        $month = gmdate('Y-m');
        $draft = Billing::preview($month)[0];
        $this->assertStringContainsString('still running', $draft['warnings'][0]);
        $this->assertApiStatus(409, fn () => Billing::approve($admin, ['month' => $month, 'client_id' => $this->clientOf($matter)]));
        Timer::stop($admin, ['at' => '2000-01-01T00:00:00Z']); // zero seconds
        $this->assertSame([], Billing::preview($month));
    }

    public function testCsvNeutralisesSpreadsheetFormulas(): void {
        $admin = $this->makeUser('billing_admin');
        $matter = $this->makeMatter();
        Db::pdo()->prepare('UPDATE client SET name = ? WHERE id = ?')->execute(['=cmd|x', $this->clientOf($matter)]);
        $this->manual($admin, $matter);
        $invoice = Billing::approve($admin, ['month' => '2026-01', 'client_id' => $this->clientOf($matter)]);
        $csv = Billing::csv($invoice['id'])['body'];
        $this->assertStringNotContainsString('"=cmd|x"', $csv);
        $this->assertStringContainsString('"\'=cmd|x"', $csv);
    }

    public function testMoneyIsStoredAsDecimalAndRoundTripsExactly(): void {
        $this->assertSame('29.17', Money::dec(2917));
        $this->assertSame(2917, Money::cents('29.17'));
        $this->assertSame(175000, Money::cents(Fees::load()['default_hourly_cents'] / 100));
    }
}
