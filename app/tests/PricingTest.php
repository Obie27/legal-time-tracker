<?php
namespace App\Tests;

use App\Modules\Billing\Pricing;
use PHPUnit\Framework\TestCase;

// Examples from the firm's Schedule of Fees. Pure: no database.
class PricingTest extends TestCase {
    private function fees(array $over = []): array {
        return $over + [
            'default_hourly_cents' => 175000, 'per_page_cents' => 18500, 'words_per_page' => 450, 'short_limit_minutes' => 15, 'flat_fee_cents' => 200000,
            'max_revision_rounds' => 2, 'vat_rate' => 0.15, 'rounding' => 'up',
            'activities' => [
                'consultation' => ['label' => 'Consultation', 'basis' => 'hourly', 'active' => true],
                'short_drafting' => ['label' => 'Short drafting', 'basis' => 'short_drafting', 'active' => true],
                'standard_contract' => ['label' => 'Standard contract', 'basis' => 'flat', 'active' => true],
                'non_billable' => ['label' => 'Admin', 'basis' => 'non_billable', 'active' => true],
            ],
            'tiers' => [
                ['contracts' => 2, 'name' => 'E', 'discount' => '10%', 'rate_cents' => 180000, 'months' => 3],
                ['contracts' => 6, 'name' => 'S', 'discount' => '20%', 'rate_cents' => 160000, 'months' => 9],
                ['contracts' => 10, 'name' => 'Ent', 'discount' => '25%', 'rate_cents' => 150000, 'months' => 12],
            ],
        ];
    }

    private function log(array $o = []): array {
        return $o + ['id' => 'x', 'date' => '2026-11-03', 'started_at' => '2026-11-03 08:00:00', 'duration_seconds' => 600, 'words' => null,
            'document_id' => 'd1', 'rate_cents' => 175000, 'matter_ref' => 'M-1', 'contract' => null, 'activity' => 'short_drafting'];
    }

    public function testRoundingRules(): void {
        $this->assertSame(1, Pricing::billableMinutes(1));
        $this->assertSame(1, Pricing::billableMinutes(60));
        $this->assertSame(2, Pricing::billableMinutes(61));
        $this->assertSame(2, Pricing::billableMinutes(100, 'up'));
        $this->assertSame(2, Pricing::billableMinutes(100, 'nearest'));
        $this->assertSame(1, Pricing::billableMinutes(80, 'nearest'));
        $this->assertSame(1, Pricing::billableMinutes(119, 'down'));
        $this->assertSame(1, Pricing::billableMinutes(10, 'down'), 'any log bills at least a minute');
        $this->assertSame(0, Pricing::billableMinutes(0));
    }

    public function testHourlyIsExactRatePerMinuteRoundedToTheCent(): void {
        $this->assertSame(175000, Pricing::hourlyCents(60, 175000));
        $this->assertSame(43750, Pricing::hourlyCents(15, 175000));
        $this->assertSame(2917, Pricing::hourlyCents(1, 175000));
    }

    public function testPagesAreNearestHalfWithAMinimum(): void {
        $this->assertSame(1.0, Pricing::pagesFromWords(450, 450));
        $this->assertSame(1.5, Pricing::pagesFromWords(700, 450));
        $this->assertSame(0.5, Pricing::pagesFromWords(20, 450));
    }

    public function testBundleTiersAndVat(): void {
        $tiers = $this->fees()['tiers'];
        $this->assertNull(Pricing::bundleTierFor(1, $tiers));
        $this->assertSame(180000, Pricing::bundleTierFor(2, $tiers)['rate_cents']);
        $this->assertSame(160000, Pricing::bundleTierFor(6, $tiers)['rate_cents']);
        $this->assertSame(150000, Pricing::bundleTierFor(12, $tiers)['rate_cents']);
        $this->assertSame(['subtotal_cents' => 100000, 'vat_cents' => 15000, 'total_cents' => 115000], Pricing::totals(100000, 0.15));
    }

    public function testShortDraftingUnderTheLimitBillsPerPageAndIsFlaggedWithoutWords(): void {
        $line = Pricing::priceLogs([$this->log(['id' => 'a', 'words' => 900]), $this->log(['id' => 'b', 'duration_seconds' => 120])], $this->fees())[0];
        $this->assertSame('per_page', $line['kind']);
        $this->assertSame(2.0, $line['qty']);
        $this->assertSame(37000, $line['amount_cents']);
        $this->assertArrayHasKey('flag', Pricing::priceLogs([$this->log(['id' => 'c'])], $this->fees())[0]);
    }

    public function testShortDraftingReachingTheLimitGoesHourlyPerLog(): void {
        $lines = Pricing::priceLogs([$this->log(['id' => 'a', 'duration_seconds' => 600]), $this->log(['id' => 'b', 'duration_seconds' => 300])], $this->fees());
        $this->assertSame(['hourly', 'hourly'], array_column($lines, 'kind'));
    }

    public function testTheLimitComesFromTheFeesNotFromTheCode(): void {
        $lines = Pricing::priceLogs([$this->log(['id' => 'a', 'duration_seconds' => 600, 'words' => 450])], $this->fees(['short_limit_minutes' => 5]));
        $this->assertSame('hourly', $lines[0]['kind']);
    }

    public function testFixedFeeContractTimeIsCoveredUntilTheHourlyNotice(): void {
        $contract = ['hourly_notice_at' => '2026-11-10 00:00:00', 'bundle_id' => null];
        $early = Pricing::priceLogs([$this->log(['activity' => 'standard_contract', 'contract' => $contract])], $this->fees())[0];
        $late = Pricing::priceLogs([$this->log(['activity' => 'standard_contract', 'contract' => $contract, 'started_at' => '2026-11-11 08:00:00'])], $this->fees())[0];
        $this->assertSame('covered', $early['kind']);
        $this->assertSame(0, $early['amount_cents']);
        $this->assertSame('hourly', $late['kind']);
    }

    public function testNonBillableTimeIsNeverPriced(): void {
        $this->assertSame([], Pricing::priceLogs([$this->log(['activity' => 'non_billable'])], $this->fees()));
    }
}
