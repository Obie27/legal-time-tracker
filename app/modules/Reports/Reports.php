<?php
namespace App\Modules\Reports;

use App\Core\ApiException;
use App\Core\Clock;
use App\Core\Db;
use App\Core\Money;
use App\Core\Tenant;
use App\Core\Time;
use App\Modules\Billing\Billing;
use App\Modules\Fees\Fees;

// Read-only reports for the firm. Each returns the same shape so one screen and one CSV writer serve all five:
// title, note, params, columns [key, label, type], rows, totals. Types: text, int, minutes, cents, pct, date.
// Money is integer cents ex VAT unless a column says otherwise. Dates and months are the firm's own calendar.
class Reports {
    public const NAMES = ['wip', 'billed', 'utilisation', 'profitability', 'ageing'];

    public static function run(string $name, array $query): array {
        return match ($name) {
            'wip' => self::wip(),
            'billed' => self::billed(...self::months($query)),
            'utilisation' => self::utilisation(...self::months($query)),
            'profitability' => self::profitability(...self::months($query)),
            'ageing' => self::ageing(),
            default => throw ApiException::notFound('No such report'),
        };
    }

    // from / to as YYYY-MM, both inclusive. Default: the last 12 months. At most 36 months.
    private static function months(array $q): array {
        $thisMonth = Clock::today()->format('Y-m');
        $to = (string) ($q['to'] ?? $thisMonth);
        $from = (string) ($q['from'] ?? Clock::today()->modify('first day of this month')->modify('-11 months')->format('Y-m'));
        Time::monthRange($from);
        Time::monthRange($to);
        if ($from > $to) {
            throw ApiException::bad('The start month is after the end month');
        }
        $span = (((int) substr($to, 0, 4)) * 12 + (int) substr($to, 5, 2)) - (((int) substr($from, 0, 4)) * 12 + (int) substr($from, 5, 2));
        if ($span > 35) {
            throw ApiException::bad('Choose a range of 36 months or less');
        }
        return [$from, $to];
    }

    private static function monthList(string $from, string $to): array {
        $list = [];
        for ($m = new \DateTimeImmutable("$from-01"); $m->format('Y-m') <= $to; $m = $m->modify('+1 month')) {
            $list[] = $m->format('Y-m');
        }
        return $list;
    }

    private static function sum(array $rows, array $keys): array {
        $totals = [];
        foreach ($keys as $k) {
            $totals[$k] = array_sum(array_column($rows, $k));
        }
        return $totals;
    }

    // ---------- 1. Unbilled work in progress ----------
    // Everything not yet on an invoice, priced exactly as the billing run would price it today.
    private static function wip(): array {
        $pdo = Db::pdo();
        $stmt = $pdo->prepare('SELECT l.id, l.started_at, m.id AS matter_id, m.ref, m.title, c.id AS client_id, c.name AS client_name
            FROM time_log l JOIN matter m ON m.firm_id = l.firm_id AND m.id = l.matter_id JOIN client c ON c.firm_id = m.firm_id AND c.id = m.client_id
            WHERE l.firm_id = ? AND l.ended_at IS NOT NULL AND l.voided_at IS NULL AND l.invoice_id IS NULL AND l.duration_seconds > 0');
        $stmt->execute([Tenant::id()]);
        $logs = [];
        $first = null;
        foreach ($stmt->fetchAll() as $l) {
            $l['date'] = Time::sastDate($l['started_at']);
            $logs[$l['id']] = $l;
            $first = $first === null || $l['date'] < $first ? $l['date'] : $first;
        }

        $today = Clock::today();
        $thisMonth = $today->format('Y-m');
        $rows = [];
        $add = function (string $key, array $base, ?string $date, int $minutes, int $cents, bool $flagged) use (&$rows) {
            $rows[$key] ??= $base + ['entries' => 0, 'minutes' => 0, 'value_cents' => 0, 'oldest' => null, 'flagged' => 0];
            $rows[$key]['entries']++;
            $rows[$key]['minutes'] += $minutes;
            $rows[$key]['value_cents'] += $cents;
            $rows[$key]['flagged'] += $flagged ? 1 : 0;
            $rows[$key]['oldest'] = $rows[$key]['oldest'] === null || ($date !== null && $date < $rows[$key]['oldest']) ? $date : $rows[$key]['oldest'];
        };

        // Time is priced month by month (a month's draft covers that month's time). Fixed fees, bundles and disbursements
        // appear in every draft, so they are taken from the current month's draft only.
        foreach (self::monthList($first === null ? $thisMonth : substr($first, 0, 7), $thisMonth) as $month) {
            foreach (Billing::preview($month) as $draft) {
                foreach ($draft['lines'] as $line) {
                    $flagged = !empty($line['flag']);
                    if ($line['log_ids']) {
                        $l = $logs[$line['log_ids'][0]] ?? null;
                        if ($l) {
                            $add($l['client_id'] . '|' . $l['matter_id'], ['client' => $l['client_name'], 'matter' => $l['ref'] . ' ' . $l['title']], $line['date'], (int) $line['minutes'], $line['amount_cents'], $flagged);
                        }
                    } elseif ($month === $thisMonth) {
                        $add($draft['client_id'] . '|other', ['client' => $draft['client_name'], 'matter' => 'Fixed fees, bundles and disbursements'], $line['date'], 0, $line['amount_cents'], false);
                    }
                }
            }
        }

        $rows = array_values($rows);
        usort($rows, fn ($a, $b) => [$a['client'], $a['matter']] <=> [$b['client'], $b['matter']]);
        foreach ($rows as &$r) {
            $r['age_days'] = $r['oldest'] === null ? null : (int) (new \DateTimeImmutable($r['oldest']))->diff($today)->format('%r%a');
        }
        unset($r);
        return [
            'title' => 'Unbilled work in progress', 'params' => ['as_at' => $today->format('Y-m-d')],
            'note' => 'Everything not yet on an invoice, valued as the billing run would value it today (ex VAT). "Needs attention" counts lines the billing run would stop on (for example a missing word count). Disbursements still awaiting client approval are left out, as they are when billing.',
            'columns' => [
                ['key' => 'client', 'label' => 'Client', 'type' => 'text'], ['key' => 'matter', 'label' => 'Matter', 'type' => 'text'],
                ['key' => 'entries', 'label' => 'Entries', 'type' => 'int'], ['key' => 'minutes', 'label' => 'Time', 'type' => 'minutes'],
                ['key' => 'value_cents', 'label' => 'Value ex VAT', 'type' => 'cents'], ['key' => 'oldest', 'label' => 'Oldest entry', 'type' => 'date'],
                ['key' => 'age_days', 'label' => 'Days old', 'type' => 'int'], ['key' => 'flagged', 'label' => 'Needs attention', 'type' => 'int'],
            ],
            'rows' => $rows, 'totals' => self::sum($rows, ['entries', 'minutes', 'value_cents', 'flagged']),
        ];
    }

    // ---------- 2. Billed per month ----------
    private static function billed(string $from, string $to): array {
        $stmt = Db::pdo()->prepare('SELECT period, status, COUNT(*) AS n, SUM(subtotal) AS subtotal, SUM(vat) AS vat, SUM(total) AS total,
                   SUM(IF(paid_at IS NULL, 0, total)) AS paid
            FROM invoice WHERE firm_id = ? AND period BETWEEN ? AND ? GROUP BY period, status');
        $stmt->execute([Tenant::id(), $from, $to]);
        $rows = [];
        foreach (self::monthList($from, $to) as $m) {
            $rows[$m] = ['month' => $m, 'invoices' => 0, 'subtotal_cents' => 0, 'vat_cents' => 0, 'total_cents' => 0, 'paid_cents' => 0, 'outstanding_cents' => 0, 'voided' => 0, 'voided_cents' => 0];
        }
        foreach ($stmt->fetchAll() as $r) {
            $row = &$rows[$r['period']];
            if ($r['status'] === 'void') {
                $row['voided'] += (int) $r['n'];
                $row['voided_cents'] += Money::cents($r['total']);
            } else {
                $row['invoices'] += (int) $r['n'];
                $row['subtotal_cents'] += Money::cents($r['subtotal']);
                $row['vat_cents'] += Money::cents($r['vat']);
                $row['total_cents'] += Money::cents($r['total']);
                $row['paid_cents'] += Money::cents($r['paid']);
                $row['outstanding_cents'] = $row['total_cents'] - $row['paid_cents'];
            }
            unset($row);
        }
        $rows = array_values($rows);
        return [
            'title' => 'Billed per month', 'params' => ['from' => $from, 'to' => $to],
            'note' => 'By billing period of approved invoices. Voided invoices are shown separately and are not counted as billed. "Paid" is what has been marked paid in the Billing tab: payments are not read from Xero or a bank.',
            'columns' => [
                ['key' => 'month', 'label' => 'Month', 'type' => 'text'], ['key' => 'invoices', 'label' => 'Invoices', 'type' => 'int'],
                ['key' => 'subtotal_cents', 'label' => 'Billed ex VAT', 'type' => 'cents'], ['key' => 'vat_cents', 'label' => 'VAT', 'type' => 'cents'],
                ['key' => 'total_cents', 'label' => 'Total incl. VAT', 'type' => 'cents'], ['key' => 'paid_cents', 'label' => 'Paid', 'type' => 'cents'],
                ['key' => 'outstanding_cents', 'label' => 'Outstanding', 'type' => 'cents'],
                ['key' => 'voided', 'label' => 'Voided', 'type' => 'int'], ['key' => 'voided_cents', 'label' => 'Voided value', 'type' => 'cents'],
            ],
            'rows' => $rows, 'totals' => self::sum($rows, ['invoices', 'subtotal_cents', 'vat_cents', 'total_cents', 'paid_cents', 'outstanding_cents', 'voided', 'voided_cents']),
        ];
    }

    // Minutes logged in the range, per key (user or client), split into billable and not. Billable = any activity not set to "not billed".
    private static function minutesBy(string $from, string $to, string $groupSql): array {
        $range = [Time::monthRange($from)['from'], Time::monthRange($to)['to']];
        $nonBillable = [];
        foreach (Fees::load()['activities'] as $key => $a) {
            if ($a['basis'] === 'non_billable') {
                $nonBillable[] = $key;
            }
        }
        $stmt = Db::pdo()->prepare("SELECT $groupSql AS k, l.activity, SUM(l.duration_seconds) AS secs, SUM(IF(l.invoice_id IS NULL, 0, l.duration_seconds)) AS billed_secs
            FROM time_log l JOIN matter m ON m.firm_id = l.firm_id AND m.id = l.matter_id
            WHERE l.firm_id = ? AND l.ended_at IS NOT NULL AND l.voided_at IS NULL AND l.duration_seconds > 0 AND l.started_at >= ? AND l.started_at < ?
            GROUP BY k, l.activity");
        $stmt->execute([Tenant::id(), ...$range]);
        $out = [];
        foreach ($stmt->fetchAll() as $r) {
            $out[$r['k']] ??= ['logged' => 0, 'billable' => 0, 'billed' => 0];
            $out[$r['k']]['logged'] += (int) round($r['secs'] / 60);
            if (!in_array($r['activity'], $nonBillable, true)) {
                $out[$r['k']]['billable'] += (int) round($r['secs'] / 60);
                $out[$r['k']]['billed'] += (int) round($r['billed_secs'] / 60);
            }
        }
        return $out;
    }

    // ---------- 3. Fee-earner utilisation ----------
    private static function utilisation(string $from, string $to): array {
        $mins = self::minutesBy($from, $to, 'l.user_id');
        $stmt = Db::pdo()->prepare('SELECT id, name, role, disabled_at FROM `user` WHERE firm_id = ? ORDER BY name');
        $stmt->execute([Tenant::id()]);
        $rows = [];
        foreach ($stmt->fetchAll() as $u) {
            $m = $mins[$u['id']] ?? ['logged' => 0, 'billable' => 0, 'billed' => 0];
            if ($u['disabled_at'] && !$m['logged']) {
                continue;
            }
            $rows[] = [
                'name' => $u['name'], 'role' => str_replace('_', ' ', $u['role']), 'logged' => $m['logged'], 'billable' => $m['billable'],
                'non_billable' => $m['logged'] - $m['billable'], 'billed' => $m['billed'], 'unbilled' => $m['billable'] - $m['billed'],
                'billable_pct' => $m['logged'] ? round(100 * $m['billable'] / $m['logged'], 1) : null,
            ];
        }
        $totals = self::sum($rows, ['logged', 'billable', 'non_billable', 'billed', 'unbilled']);
        $totals['billable_pct'] = $totals['logged'] ? round(100 * $totals['billable'] / $totals['logged'], 1) : null;
        return [
            'title' => 'Fee-earner utilisation', 'params' => ['from' => $from, 'to' => $to],
            'note' => 'Time logged in the range (voided time left out). Billable means any activity not set to "not billed" in the Schedule of Fees, including work covered by a fixed fee. Billed is time already on an invoice. Hours are the real time recorded, not the rounded billing minutes. The percentage is billable time as a share of time logged: it is not measured against working hours, which the app does not know.',
            'columns' => [
                ['key' => 'name', 'label' => 'Person', 'type' => 'text'], ['key' => 'role', 'label' => 'Role', 'type' => 'text'],
                ['key' => 'logged', 'label' => 'Logged', 'type' => 'minutes'], ['key' => 'billable', 'label' => 'Billable', 'type' => 'minutes'],
                ['key' => 'non_billable', 'label' => 'Not billable', 'type' => 'minutes'], ['key' => 'billed', 'label' => 'Billed', 'type' => 'minutes'],
                ['key' => 'unbilled', 'label' => 'Not yet billed', 'type' => 'minutes'], ['key' => 'billable_pct', 'label' => 'Billable share', 'type' => 'pct'],
            ],
            'rows' => $rows, 'totals' => $totals,
        ];
    }

    // ---------- 4. Client value ----------
    // Invoices belong to a client, not to a matter, so this report is per client.
    private static function profitability(string $from, string $to): array {
        $mins = self::minutesBy($from, $to, 'm.client_id');
        $pdo = Db::pdo();
        $stmt = $pdo->prepare("SELECT i.client_id, COUNT(DISTINCT i.id) AS n, SUM(l.amount) AS invoiced, SUM(l.original_amount - l.amount) AS written_off
            FROM invoice i JOIN invoice_line l ON l.firm_id = i.firm_id AND l.invoice_id = i.id
            WHERE i.firm_id = ? AND i.status = 'approved' AND i.period BETWEEN ? AND ? GROUP BY i.client_id");
        $stmt->execute([Tenant::id(), $from, $to]);
        $money = array_column($stmt->fetchAll(), null, 'client_id');
        $stmt = $pdo->prepare('SELECT id, name FROM client WHERE firm_id = ? ORDER BY name');
        $stmt->execute([Tenant::id()]);
        $rows = [];
        foreach ($stmt->fetchAll() as $c) {
            $m = $mins[$c['id']] ?? ['logged' => 0, 'billable' => 0, 'billed' => 0];
            $x = $money[$c['id']] ?? null;
            if (!$x && !$m['logged']) {
                continue;
            }
            $invoiced = $x ? Money::cents($x['invoiced']) : 0;
            $written = $x ? Money::cents($x['written_off']) : 0;
            $rows[] = [
                'client' => $c['name'], 'logged' => $m['logged'], 'billable' => $m['billable'], 'invoices' => $x ? (int) $x['n'] : 0,
                'invoiced_cents' => $invoiced, 'written_off_cents' => $written,
                'realisation_pct' => $invoiced + $written > 0 ? round(100 * $invoiced / ($invoiced + $written), 1) : null,
                'rate_cents' => $m['billable'] > 0 && $invoiced > 0 ? (int) round($invoiced / ($m['billable'] / 60)) : null,
            ];
        }
        $totals = self::sum($rows, ['logged', 'billable', 'invoices', 'invoiced_cents', 'written_off_cents']);
        $totals['realisation_pct'] = $totals['invoiced_cents'] + $totals['written_off_cents'] > 0
            ? round(100 * $totals['invoiced_cents'] / ($totals['invoiced_cents'] + $totals['written_off_cents']), 1) : null;
        $totals['rate_cents'] = $totals['billable'] > 0 && $totals['invoiced_cents'] > 0 ? (int) round($totals['invoiced_cents'] / ($totals['billable'] / 60)) : null;
        return [
            'title' => 'Client value', 'params' => ['from' => $from, 'to' => $to],
            'note' => 'Per client: time logged in the range against what was invoiced for those billing periods (approved invoices, ex VAT). Written off is the net amount taken off lines when approving (a written-off line counts in full). Realisation is invoiced as a share of invoiced plus written off. Rate per hour is invoiced divided by billable hours: it includes fixed fees, bundles and disbursements, so it is a rough guide. Costs are not recorded, so this is value, not profit.',
            'columns' => [
                ['key' => 'client', 'label' => 'Client', 'type' => 'text'], ['key' => 'logged', 'label' => 'Logged', 'type' => 'minutes'],
                ['key' => 'billable', 'label' => 'Billable', 'type' => 'minutes'], ['key' => 'invoices', 'label' => 'Invoices', 'type' => 'int'],
                ['key' => 'invoiced_cents', 'label' => 'Invoiced ex VAT', 'type' => 'cents'], ['key' => 'written_off_cents', 'label' => 'Written off', 'type' => 'cents'],
                ['key' => 'realisation_pct', 'label' => 'Realisation', 'type' => 'pct'], ['key' => 'rate_cents', 'label' => 'Per billable hour', 'type' => 'cents'],
            ],
            'rows' => $rows, 'totals' => $totals,
        ];
    }

    // ---------- 5. Debtor ageing ----------
    private static function ageing(): array {
        $stmt = Db::pdo()->prepare("SELECT i.number, i.created_at, i.total, c.name AS client FROM invoice i JOIN client c ON c.firm_id = i.firm_id AND c.id = i.client_id
            WHERE i.firm_id = ? AND i.status = 'approved' AND i.paid_at IS NULL ORDER BY c.name, i.created_at, i.number");
        $stmt->execute([Tenant::id()]);
        $today = Clock::today();
        $rows = [];
        foreach ($stmt->fetchAll() as $i) {
            $date = Time::sastDate($i['created_at']);
            $days = max(0, (int) (new \DateTimeImmutable($date))->diff($today)->format('%r%a'));
            $bucket = $days <= 30 ? 'b30' : ($days <= 60 ? 'b60' : ($days <= 90 ? 'b90' : 'b90plus'));
            $cents = Money::cents($i['total']);
            $rows[] = ['client' => $i['client'], 'number' => $i['number'], 'date' => $date, 'days' => $days,
                'b30' => 0, 'b60' => 0, 'b90' => 0, 'b90plus' => 0, 'total_cents' => $cents, $bucket => $cents];
        }
        return [
            'title' => 'Debtor ageing', 'params' => ['as_at' => $today->format('Y-m-d')],
            'note' => 'Approved invoices not yet marked paid, incl. VAT, aged from the invoice date (the app records no due date). An invoice stays here until someone marks it paid in the Billing tab: payments are not read from Xero or a bank.',
            'columns' => [
                ['key' => 'client', 'label' => 'Client', 'type' => 'text'], ['key' => 'number', 'label' => 'Invoice', 'type' => 'text'],
                ['key' => 'date', 'label' => 'Invoice date', 'type' => 'date'], ['key' => 'days', 'label' => 'Days', 'type' => 'int'],
                ['key' => 'b30', 'label' => '0–30 days', 'type' => 'cents'], ['key' => 'b60', 'label' => '31–60', 'type' => 'cents'],
                ['key' => 'b90', 'label' => '61–90', 'type' => 'cents'], ['key' => 'b90plus', 'label' => 'Over 90', 'type' => 'cents'],
                ['key' => 'total_cents', 'label' => 'Owing', 'type' => 'cents'],
            ],
            'rows' => $rows, 'totals' => self::sum($rows, ['b30', 'b60', 'b90', 'b90plus', 'total_cents']),
        ];
    }

    // The report as CSV. Money as decimals, time as decimal hours. Text starting with = + - @ is prefixed so a spreadsheet never runs it.
    public static function csv(array $report): string {
        $cell = function (mixed $v): string {
            $s = (string) ($v ?? '');
            return '"' . str_replace('"', '""', preg_match('/^[=+\-@]/', $s) ? "'" . $s : $s) . '"';
        };
        $format = fn (array $col, mixed $v) => match (true) {
            $v === null => '', $col['type'] === 'cents' => Money::dec((int) $v), $col['type'] === 'minutes' => number_format($v / 60, 2, '.', ''), default => $v,
        };
        $lines = [array_map($cell, array_column($report['columns'], 'label'))];
        foreach ($report['rows'] as $row) {
            $lines[] = array_map(fn ($col) => $cell($format($col, $row[$col['key']] ?? null)), $report['columns']);
        }
        if ($report['rows'] && $report['totals']) {
            $lines[] = array_map(fn ($i, $col) => $cell($i === 0 ? 'Total' : (isset($report['totals'][$col['key']]) ? $format($col, $report['totals'][$col['key']]) : '')), array_keys($report['columns']), $report['columns']);
        }
        return implode("\r\n", array_map(fn ($l) => implode(',', $l), $lines));
    }
}
