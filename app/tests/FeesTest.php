<?php
namespace App\Tests;

use App\Modules\Billing\Billing;
use App\Modules\Fees\Fees;
use App\Modules\Tracker\Logs;

class FeesTest extends DbTestCase {
    // A valid save body built from what is stored now, so each test changes only what it is about.
    private function form(array $settings = [], ?callable $activities = null, ?callable $tiers = null): array {
        $f = Fees::load();
        $body = [
            'reason' => 'Annual fee review',
            'settings' => $settings + array_intersect_key($f, array_flip(['default_hourly_cents', 'per_page_cents', 'flat_fee_cents', 'words_per_page',
                'short_limit_minutes', 'max_revision_rounds', 'vat_rate', 'rounding'])),
            'activities' => array_map(fn ($key, $a) => ['key' => $key] + $a, array_keys($f['activities']), $f['activities']),
            'tiers' => $f['tiers'],
        ];
        if ($activities) {
            $body['activities'] = $activities($body['activities']);
        }
        if ($tiers) {
            $body['tiers'] = $tiers($body['tiers']);
        }
        return $body;
    }

    public function testTheShippedScheduleIsSeeded(): void {
        $f = Fees::load();
        $this->assertSame(18500, $f['per_page_cents']);
        $this->assertSame(175000, $f['default_hourly_cents']);
        $this->assertSame(0.15, $f['vat_rate']);
        $this->assertSame('hourly', $f['activities']['consultation']['basis']);
        $this->assertSame([2, 4, 6, 10], array_column($f['tiers'], 'contracts'));
    }

    public function testChangesNeedAReasonAreValidatedAndNothingIsHalfSaved(): void {
        $partner = $this->makeUser('partner');
        $this->assertApiStatus(400, fn () => Fees::save($partner['id'], ['reason' => ''] + $this->form()));
        $this->assertApiStatus(400, fn () => Fees::save($partner['id'], $this->form(['vat_rate' => 2])));
        $this->assertApiStatus(400, fn () => Fees::save($partner['id'], $this->form(['rounding' => 'sideways'])));
        $this->assertApiStatus(400, fn () => Fees::save($partner['id'], $this->form([], null, fn ($t) => [['contracts' => 1] + $t[0]])));
        $this->assertApiStatus(400, fn () => Fees::save($partner['id'], $this->form([], fn ($a) => array_map(fn ($x) => ['active' => $x['basis'] === 'non_billable'] + $x, $a))));
        $this->assertApiStatus(400, fn () => Fees::save($partner['id'], $this->form(['per_page_cents' => 20000, 'words_per_page' => 10])));
        $this->assertSame(18500, Fees::load()['per_page_cents']);
    }

    public function testSavingIsAuditedWithBeforeAndAfter(): void {
        $partner = $this->makeUser('partner');
        Fees::save($partner['id'], $this->form(['per_page_cents' => 20000]));
        $row = Fees::history()[0];
        $this->assertSame('Annual fee review', $row['reason']);
        $this->assertSame(18500, json_decode($row['before_json'], true)['per_page_cents']);
        $this->assertSame(20000, json_decode($row['after_json'], true)['per_page_cents']);
    }

    public function testANewPerPageRatePricesTheNextRunWhileAnApprovedInvoiceKeepsItsAmountsAndVat(): void {
        $partner = $this->makeUser('partner');
        $admin = $this->makeUser('billing_admin');
        $matter = $this->makeMatter();
        $clientId = $this->clientOf($matter);
        $short = fn (string $day) => $this->manual($admin, $matter, ['activity' => 'short_drafting', 'minutes' => 5, 'words' => 450, 'started_at' => "2026-01-{$day}T08:00:00+02:00"]);

        $short('15');
        $first = Billing::approve($admin, ['month' => '2026-01', 'client_id' => $clientId]);
        $this->assertSame(18500, $first['subtotal_cents']);

        Fees::save($partner['id'], $this->form(['per_page_cents' => 25000, 'vat_rate' => 0.1]));
        $short('16');
        $second = Billing::approve($admin, ['month' => '2026-01', 'client_id' => $clientId]);
        $this->assertSame(25000, $second['subtotal_cents']);
        $this->assertSame(2500, $second['vat_cents']);

        $old = Billing::invoice($first['id']);
        $this->assertSame(18500, $old['subtotal_cents']);
        $this->assertSame(0.15, $old['vat_rate']);
    }

    public function testNewActivitiesCanBeAddedAndRetiredWithoutLosingOldTime(): void {
        $partner = $this->makeUser('partner');
        $admin = $this->makeUser('billing_admin');
        $matter = $this->makeMatter();

        $added = Fees::save($partner['id'], $this->form([], fn ($a) => [...$a, ['label' => 'Court appearance', 'basis' => 'hourly', 'active' => true]]));
        $this->assertSame('hourly', $added['activities']['court_appearance']['basis']);
        $this->manual($admin, $matter, ['activity' => 'court_appearance']);

        Fees::save($partner['id'], $this->form([], fn ($a) => array_map(fn ($x) => ($x['key'] ?? '') === 'court_appearance' ? ['active' => false] + $x : $x, $a)));
        $this->assertApiStatus(400, fn () => $this->manual($admin, $matter, ['activity' => 'court_appearance', 'started_at' => '2026-01-16T08:00:00+02:00']));
        $draft = Billing::preview('2026-01')[0];
        $this->assertSame(87500, $draft['subtotal_cents'], 'the earlier court time still bills');
    }

    public function testAFeeEarnersHourlyRateIsSetByAPartnerAndUsedByBilling(): void {
        $partner = $this->makeUser('partner');
        $earner = $this->makeUser('fee_earner');
        $matter = $this->makeMatter();
        $this->assertApiStatus(400, fn () => Fees::saveRate($partner['id'], $earner['id'], ['rate_cents' => 250000, 'reason' => '']));
        Fees::saveRate($partner['id'], $earner['id'], ['rate_cents' => 250000, 'reason' => 'Promoted']);
        $this->manual($earner, $matter, ['minutes' => 60]);
        $this->assertSame(250000, Billing::preview('2026-01')[0]['subtotal_cents']);
    }

    public function testTheRoundingSettingChangesWhatIsBilled(): void {
        $partner = $this->makeUser('partner');
        $earner = $this->makeUser('fee_earner');
        $matter = $this->makeMatter();
        $log = $this->manual($earner, $matter, ['minutes' => 10]);
        Logs::edit($earner, $log['id'], ['ended_at' => '2026-01-15T08:10:20+02:00', 'reason' => 'Add 20 seconds']);
        $this->assertSame(11, Billing::preview('2026-01')[0]['lines'][0]['minutes']);
        Fees::save($partner['id'], $this->form(['rounding' => 'down']));
        $this->assertSame(10, Billing::preview('2026-01')[0]['lines'][0]['minutes']);
    }
}
