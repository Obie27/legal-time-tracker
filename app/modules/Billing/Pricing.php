<?php
namespace App\Modules\Billing;

// Pure pricing rules from the firm's Schedule of Fees. No database, no I/O. All money is integer cents (ZAR, ex-VAT).
// Every rate arrives in the $fees array (from Fees::load(), which reads the Fees settings page), so changing a fee
// never needs a code change.
class Pricing {
    // How time under each activity is priced.
    public const BASES = [
        'hourly' => 'Hourly rate',
        'short_drafting' => 'Per page if under the short-drafting limit, else hourly',
        'flat' => 'Fixed-fee contract (covered by the flat fee or a bundle credit)',
        'non_billable' => 'Not billed',
    ];

    // The tier for a contract count: the largest tier whose minimum is met. Null when none is.
    public static function bundleTierFor(int $contracts, array $tiers): ?array {
        $eligible = array_values(array_filter($tiers, fn ($t) => $contracts >= $t['contracts']));
        usort($eligible, fn ($a, $b) => $a['contracts'] <=> $b['contracts']);
        return $eligible ? end($eligible) : null;
    }

    // Rounding is applied per log. Any log of at least one second bills at least one minute.
    public static function billableMinutes(int $seconds, string $rounding = 'up'): int {
        if ($seconds <= 0) {
            return 0;
        }
        $exact = $seconds / 60;
        $rounded = match ($rounding) { 'down' => (int) floor($exact), 'nearest' => (int) round($exact), default => (int) ceil($exact) };
        return max(1, $rounded);
    }

    // Exact rate/60 per minute, rounded to the cent once per line (the schedule's R29.17/min is itself rounded).
    public static function hourlyCents(int $minutes, int $rateCents): int {
        return (int) round(($minutes * $rateCents) / 60);
    }

    // Words to billable pages: nearest half page, minimum half.
    public static function pagesFromWords(int $words, int $wordsPerPage): float {
        return max(0.5, round(($words / $wordsPerPage) * 2) / 2);
    }

    public static function totals(int $subtotalCents, float $vatRate): array {
        $vat = (int) round($subtotalCents * $vatRate);
        return ['subtotal_cents' => $subtotalCents, 'vat_cents' => $vat, 'total_cents' => $subtotalCents + $vat];
    }

    /**
     * Prices unbilled, stopped time logs.
     * Each log: id, date, activity, duration_seconds, words, document_id, rate_cents, matter_ref, started_at (UTC "Y-m-d H:i:s"),
     *           contract: null or ['hourly_notice_at' => ?string, 'bundle_id' => ?string].
     * Returns lines: key, kind (hourly|per_page|covered), log_ids, date, description, minutes, qty, unit_cents, amount_cents, flag?
     * A line with `flag` cannot be approved until it is overridden.
     */
    public static function priceLogs(array $logs, array $fees): array {
        $lines = [];
        $shortGroups = []; // document id (or log key when there is no document) => logs
        $minutesOf = fn (array $log) => self::billableMinutes($log['duration_seconds'], $fees['rounding']);
        $hourlyLine = function (array $log, string $description) use ($minutesOf) {
            $minutes = $minutesOf($log);
            return [
                'key' => 'log:' . $log['id'], 'kind' => 'hourly', 'log_ids' => [$log['id']], 'date' => $log['date'], 'description' => $description,
                'minutes' => $minutes, 'qty' => null, 'unit_cents' => $log['rate_cents'], 'amount_cents' => self::hourlyCents($minutes, $log['rate_cents']),
            ];
        };

        foreach ($logs as $log) {
            $act = $fees['activities'][$log['activity']] ?? null;
            if (!$act || $act['basis'] === 'non_billable') {
                continue;
            }
            $description = $act['label'] . ' — ' . $log['matter_ref'];

            if ($act['basis'] === 'flat') {
                $contract = $log['contract'] ?? null;
                $noticed = $contract && !empty($contract['hourly_notice_at']) && $log['started_at'] >= $contract['hourly_notice_at'];
                if ($noticed) {
                    $lines[] = $hourlyLine($log, $description . ' (beyond fixed-fee scope)');
                } else {
                    $why = $contract && !empty($contract['bundle_id']) ? 'covered by bundle credit' : 'included in fixed fee';
                    $lines[] = [
                        'key' => 'log:' . $log['id'], 'kind' => 'covered', 'log_ids' => [$log['id']], 'date' => $log['date'],
                        'description' => "$description ($why)", 'minutes' => $minutesOf($log), 'qty' => null, 'unit_cents' => null, 'amount_cents' => 0,
                    ];
                }
            } elseif ($act['basis'] === 'short_drafting') {
                $shortGroups[$log['document_id'] ?: 'log:' . $log['id']][] = $log;
            } else {
                $lines[] = $hourlyLine($log, $description);
            }
        }

        // Short drafting: under the limit in total on a document -> per page, otherwise hourly per log.
        foreach ($shortGroups as $groupKey => $group) {
            $totalSeconds = array_sum(array_column($group, 'duration_seconds'));
            if ($totalSeconds >= $fees['short_limit_minutes'] * 60) {
                foreach ($group as $log) {
                    $lines[] = $hourlyLine($log, $fees['activities'][$log['activity']]['label'] . ' — ' . $log['matter_ref']);
                }
                continue;
            }
            $first = $group[0];
            $words = array_sum(array_map(fn ($l) => (int) $l['words'], $group));
            $line = [
                'key' => 'doc:' . $groupKey, 'kind' => 'per_page', 'log_ids' => array_column($group, 'id'), 'date' => $first['date'],
                'description' => $fees['activities'][$first['activity']]['label'] . ' — ' . $first['matter_ref'],
                'minutes' => array_sum(array_map($minutesOf, $group)), 'qty' => null, 'unit_cents' => $fees['per_page_cents'], 'amount_cents' => 0,
            ];
            if ($words > 0) {
                $line['qty'] = self::pagesFromWords($words, $fees['words_per_page']);
                $line['amount_cents'] = (int) round($line['qty'] * $fees['per_page_cents']);
            } else {
                $line['flag'] = 'Word count missing: enter it on the log, or override this line';
            }
            $lines[] = $line;
        }

        usort($lines, fn ($a, $b) => [$a['date'], $a['key']] <=> [$b['date'], $b['key']]);
        return $lines;
    }
}
