<?php
namespace App\Tests;

use App\Core\Clock;
use App\Core\Tenant;
use App\Modules\Billing\Billing;
use App\Modules\Reports\Reports;
use App\Modules\Tracker\Directory;

class ReportsTest extends DbTestCase {
    private array $admin;
    private string $matter;
    private string $client;

    protected function setUp(): void {
        parent::setUp();
        Clock::$now = new \DateTimeImmutable('2026-02-05 08:00:00', new \DateTimeZone('UTC'));
        $this->admin = $this->makeUser('billing_admin', 'Bea Admin');
        $this->matter = $this->makeMatter('R-1');
        $this->client = $this->clientOf($this->matter);
    }

    private function report(string $name, array $q = ['from' => '2026-01', 'to' => '2026-02']): array {
        return Reports::run($name, $q);
    }

    public function testWipValuesUnbilledTimeAndEmptiesWhenBilled(): void {
        $this->manual($this->admin, $this->matter); // 30 min at R1 750 = R875.00
        Directory::addDisbursement($this->admin['id'], ['matter_id' => $this->matter, 'date' => '2026-01-20', 'description' => 'Filing', 'amount_cents' => 5000]);
        $r = $this->report('wip');
        $this->assertCount(1, array_filter($r['rows'], fn ($x) => $x['minutes'] === 30), 'the time row');
        $this->assertSame(87500, $r['rows'][0]['value_cents']);
        $this->assertSame('2026-01-15', $r['rows'][0]['oldest']);
        $this->assertSame(21, $r['rows'][0]['age_days']);
        $this->assertCount(1, $r['rows'], 'an unapproved disbursement is left out');
        $disb = Directory::setup()['disbursements'][0]['id'];
        Directory::approveDisbursement($this->admin['id'], $disb);
        $r = $this->report('wip');
        $this->assertSame(0, $r['rows'][0]['minutes'], 'the disbursement is listed apart from time');
        $this->assertSame(92500, $r['totals']['value_cents']);

        Billing::approve($this->admin, ['month' => '2026-01', 'client_id' => $this->client]);
        $this->assertSame([], $this->report('wip')['rows']);
    }

    public function testBilledPerMonthShowsPaidOutstandingAndVoided(): void {
        $this->manual($this->admin, $this->matter);
        $invoice = Billing::approve($this->admin, ['month' => '2026-01', 'client_id' => $this->client]);
        $jan = fn () => $this->report('billed')['rows'][0];
        $this->assertSame(['2026-01', 1, 87500, 100625, 0, 100625], [$jan()['month'], $jan()['invoices'], $jan()['subtotal_cents'], $jan()['total_cents'], $jan()['paid_cents'], $jan()['outstanding_cents']]);
        $this->assertSame(0, $this->report('billed')['rows'][1]['invoices'], 'a month with nothing still appears');

        Billing::markPaid($this->admin, $invoice['id'], true);
        $this->assertSame([100625, 0], [$jan()['paid_cents'], $jan()['outstanding_cents']]);
        Billing::markPaid($this->admin, $invoice['id'], false);
        $this->assertSame(100625, $jan()['outstanding_cents']);

        Billing::void($this->admin, $invoice['id'], ['reason' => 'Wrong client']);
        $this->assertSame([0, 1, 100625], [$jan()['invoices'], $jan()['voided'], $jan()['voided_cents']]);
        $this->assertApiStatus(409, fn () => Billing::markPaid($this->admin, $invoice['id'], true));
    }

    public function testUtilisationSplitsBillableAndNotAndBilled(): void {
        $this->manual($this->admin, $this->matter); // 30 billable
        $this->manual($this->admin, $this->matter, ['activity' => 'non_billable', 'minutes' => 30, 'started_at' => '2026-01-16T08:00:00+02:00']);
        $row = fn () => $this->report('utilisation')['rows'][0];
        $this->assertSame([60, 30, 30, 0, 30, 50.0], [$row()['logged'], $row()['billable'], $row()['non_billable'], $row()['billed'], $row()['unbilled'], $row()['billable_pct']]);
        Billing::approve($this->admin, ['month' => '2026-01', 'client_id' => $this->client]);
        $this->assertSame([30, 0], [$row()['billed'], $row()['unbilled']]);
        $this->assertSame(0, $this->report('utilisation', ['from' => '2026-02', 'to' => '2026-02'])['rows'][0]['logged'], 'outside the range');
    }

    public function testClientValueShowsInvoicedAndWrittenOff(): void {
        $this->manual($this->admin, $this->matter); // R875.00
        $this->manual($this->admin, $this->matter, ['started_at' => '2026-01-16T08:00:00+02:00']); // R875.00
        $key = 'log:' . Billing::preview('2026-01')[0]['lines'][1]['log_ids'][0];
        Billing::approve($this->admin, ['month' => '2026-01', 'client_id' => $this->client, 'overrides' => [$key => ['exclude' => true, 'reason' => 'Goodwill']]]);
        $row = $this->report('profitability')['rows'][0];
        $this->assertSame([60, 87500, 87500, 50.0, 87500], [$row['billable'], $row['invoiced_cents'], $row['written_off_cents'], $row['realisation_pct'], $row['rate_cents']]);
    }

    public function testAgeingBucketsUnpaidInvoicesFromTheInvoiceDate(): void {
        $this->manual($this->admin, $this->matter);
        $invoice = Billing::approve($this->admin, ['month' => '2026-01', 'client_id' => $this->client]); // dated 5 Feb 2026
        $r = $this->report('ageing');
        $this->assertSame([0, 100625, 0], [$r['rows'][0]['days'], $r['rows'][0]['b30'], $r['rows'][0]['b90plus']]);
        Clock::$now = new \DateTimeImmutable('2026-05-20 08:00:00', new \DateTimeZone('UTC')); // 104 days later
        $r = $this->report('ageing');
        $this->assertSame([104, 0, 100625], [$r['rows'][0]['days'], $r['rows'][0]['b30'], $r['rows'][0]['b90plus']]);
        $this->assertSame(100625, $r['totals']['total_cents']);
        Billing::markPaid($this->admin, $invoice['id'], true);
        $this->assertSame([], $this->report('ageing')['rows']);
    }

    public function testAnotherFirmSeesNothing(): void {
        $this->manual($this->admin, $this->matter);
        $invoice = Billing::approve($this->admin, ['month' => '2026-01', 'client_id' => $this->client]);
        $this->manual($this->admin, $this->matter, ['started_at' => '2026-01-20T08:00:00+02:00']);
        Tenant::set($this->makeFirm('Other firm'));
        foreach (Reports::NAMES as $name) {
            $r = $this->report($name);
            $this->assertSame(0, array_sum(array_map(fn ($x) => array_sum(array_filter($x, 'is_int')), $r['rows'])), "$name is empty for another firm");
        }
        $this->assertApiStatus(404, fn () => Billing::markPaid($this->admin, $invoice['id'], true));
    }

    public function testCsvAndRangeChecks(): void {
        $this->makeMatterNamed('=HYPERLINK("x")');
        $this->manual($this->admin, $this->matter);
        $csv = Reports::csv($this->report('wip'));
        $this->assertStringContainsString('"Client","Matter","Entries","Time","Value ex VAT"', $csv);
        $this->assertStringContainsString('"0.50","875.00"', $csv, 'hours and rand as decimals');
        $this->assertStringContainsString('"Total"', $csv);
        $this->assertStringContainsString("\"'=HYPERLINK", Reports::csv($this->report('profitability')) . Reports::csv($this->report('wip')), 'formulas are defused');
        $this->assertApiStatus(400, fn () => Reports::run('billed', ['from' => '2026-03', 'to' => '2026-01']));
        $this->assertApiStatus(400, fn () => Reports::run('billed', ['from' => '2020-01', 'to' => '2026-01']));
        $this->assertApiStatus(400, fn () => Reports::run('billed', ['from' => 'x']));
        $this->assertApiStatus(404, fn () => Reports::run('nope', []));
    }

    private function makeMatterNamed(string $clientName): void {
        \App\Core\Db::pdo()->prepare('UPDATE client SET name = ? WHERE firm_id = ? AND id = ?')->execute([$clientName, Tenant::id(), $this->client]);
    }
}
