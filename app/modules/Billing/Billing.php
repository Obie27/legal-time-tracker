<?php
namespace App\Modules\Billing;

use App\Core\ApiException;
use App\Core\Audit;
use App\Core\Clock;
use App\Core\Db;
use App\Core\Money;
use App\Core\Tenant;
use App\Core\Time;
use App\Core\Uuid;
use App\Modules\Fees\Fees;
use App\Modules\Tracker\Logs;

// The monthly billing run: draft invoices per client (read only), approve one into a locked invoice, void an invoice.
class Billing {
    private static function needText(mixed $v, string $label): string {
        return Logs::needText($v, $label);
    }

    /** Draft invoices for a month: pure read, nothing is saved. One entry per client with something to bill. */
    public static function preview(?string $month): array {
        $pdo = Db::pdo();
        $fees = Fees::load();
        $range = Time::monthRange($month);
        $byClient = [];
        $entry = function (string $clientId, string $clientName) use (&$byClient) {
            $byClient[$clientId] ??= ['client_id' => $clientId, 'client_name' => $clientName, 'lines' => [], 'warnings' => []];
        };

        $stmt = $pdo->prepare('
            SELECT l.id, l.activity, l.started_at, l.duration_seconds, l.words, l.document_id, u.hourly_rate, m.ref AS matter_ref,
                   c.id AS client_id, c.name AS client_name, k.hourly_notice_at, k.bundle_id
            FROM time_log l
            JOIN `user` u ON u.firm_id = l.firm_id AND u.id = l.user_id JOIN matter m ON m.firm_id = l.firm_id AND m.id = l.matter_id JOIN client c ON c.firm_id = l.firm_id AND c.id = m.client_id
            LEFT JOIN contract k ON k.firm_id = l.firm_id AND k.id = l.contract_id
            WHERE l.firm_id = ? AND l.ended_at IS NOT NULL AND l.voided_at IS NULL AND l.invoice_id IS NULL
              AND l.started_at >= ? AND l.started_at < ? AND l.duration_seconds > 0
            ORDER BY l.started_at');
        $stmt->execute([Tenant::id(), $range['from'], $range['to']]);
        $logsByClient = [];
        foreach ($stmt->fetchAll() as $l) {
            $l['date'] = Time::sastDate($l['started_at']);
            $l['rate_cents'] = Money::cents($l['hourly_rate']);
            $l['contract'] = ($l['hourly_notice_at'] || $l['bundle_id'] || ($fees['activities'][$l['activity']]['basis'] ?? '') === 'flat')
                ? ['hourly_notice_at' => $l['hourly_notice_at'], 'bundle_id' => $l['bundle_id']] : null;
            $logsByClient[$l['client_id']][] = $l;
            $entry($l['client_id'], $l['client_name']);
        }
        foreach ($logsByClient as $clientId => $clientLogs) {
            array_push($byClient[$clientId]['lines'], ...Pricing::priceLogs($clientLogs, $fees));
        }

        $stmt = $pdo->prepare('SELECT k.id, k.fee, k.bundle_id, k.created_at, m.ref AS matter_ref, c.id AS client_id, c.name AS client_name
            FROM contract k JOIN matter m ON m.firm_id = k.firm_id AND m.id = k.matter_id JOIN client c ON c.firm_id = k.firm_id AND c.id = m.client_id
            WHERE k.firm_id = ? AND k.invoice_id IS NULL AND k.created_at < ?');
        $stmt->execute([Tenant::id(), $range['to']]);
        foreach ($stmt->fetchAll() as $k) {
            $covered = (bool) $k['bundle_id'];
            $entry($k['client_id'], $k['client_name']);
            $byClient[$k['client_id']]['lines'][] = [
                'key' => 'contract:' . $k['id'], 'kind' => $covered ? 'covered' : 'flat', 'log_ids' => [], 'date' => Time::sastDate($k['created_at']),
                'description' => 'Standard contract (fixed fee) — ' . $k['matter_ref'] . ($covered ? ' (covered by bundle credit)' : ''),
                'minutes' => null, 'qty' => 1, 'unit_cents' => $covered ? null : Money::cents($k['fee']), 'amount_cents' => $covered ? 0 : Money::cents($k['fee']),
            ];
        }

        $stmt = $pdo->prepare('SELECT b.id, b.contracts_total, b.price, b.purchased_at, b.expires_at, c.id AS client_id, c.name AS client_name
            FROM bundle b JOIN client c ON c.firm_id = b.firm_id AND c.id = b.client_id WHERE b.firm_id = ? AND b.invoice_id IS NULL AND b.purchased_at < ?');
        $stmt->execute([Tenant::id(), $range['to']]);
        foreach ($stmt->fetchAll() as $b) {
            $entry($b['client_id'], $b['client_name']);
            $byClient[$b['client_id']]['lines'][] = [
                'key' => 'bundle:' . $b['id'], 'kind' => 'bundle', 'log_ids' => [], 'date' => Time::sastDate($b['purchased_at']),
                'description' => "Contract bundle: {$b['contracts_total']} standard contracts, valid to " . Time::sastDate($b['expires_at']),
                'minutes' => null, 'qty' => 1, 'unit_cents' => Money::cents($b['price']), 'amount_cents' => Money::cents($b['price']),
            ];
        }

        $stmt = $pdo->prepare('SELECT d.id, d.disb_date, d.description, d.amount, d.client_approved_at, m.ref AS matter_ref, c.id AS client_id, c.name AS client_name
            FROM disbursement d JOIN matter m ON m.firm_id = d.firm_id AND m.id = d.matter_id JOIN client c ON c.firm_id = d.firm_id AND c.id = m.client_id
            WHERE d.firm_id = ? AND d.invoice_id IS NULL AND d.disb_date < ?');
        $stmt->execute([Tenant::id(), $range['next_month_first_day']]);
        foreach ($stmt->fetchAll() as $d) {
            $entry($d['client_id'], $d['client_name']);
            if (!$d['client_approved_at']) {
                $byClient[$d['client_id']]['warnings'][] = "Disbursement \"{$d['description']}\" is awaiting client approval and was left out";
                continue;
            }
            $byClient[$d['client_id']]['lines'][] = [
                'key' => 'disb:' . $d['id'], 'kind' => 'disbursement', 'log_ids' => [], 'date' => $d['disb_date'],
                'description' => "Disbursement: {$d['description']} — {$d['matter_ref']}", 'minutes' => null, 'qty' => 1,
                'unit_cents' => Money::cents($d['amount']), 'amount_cents' => Money::cents($d['amount']),
            ];
        }

        $stmt = $pdo->prepare('SELECT c.id AS client_id, c.name AS client_name, COUNT(*) AS n FROM time_log l
            JOIN matter m ON m.firm_id = l.firm_id AND m.id = l.matter_id JOIN client c ON c.firm_id = l.firm_id AND c.id = m.client_id
            WHERE l.firm_id = ? AND l.ended_at IS NULL AND l.voided_at IS NULL AND l.started_at < ? GROUP BY c.id, c.name');
        $stmt->execute([Tenant::id(), $range['to']]);
        foreach ($stmt->fetchAll() as $r) {
            $entry($r['client_id'], $r['client_name']);
            $byClient[$r['client_id']]['warnings'][] = "{$r['n']} timer(s) still running: stop them before billing";
        }

        $result = [];
        foreach ($byClient as $e) {
            usort($e['lines'], fn ($a, $b) => [$a['date'], $a['key']] <=> [$b['date'], $b['key']]);
            $e['vat_rate'] = $fees['vat_rate'];
            $e += Pricing::totals(array_sum(array_column($e['lines'], 'amount_cents')), $fees['vat_rate']);
            if ($e['lines'] || $e['warnings']) {
                $result[] = $e;
            }
        }
        usort($result, fn ($a, $b) => strcmp($a['client_name'], $b['client_name']));
        return $result;
    }

    /** Approves one client's draft into a locked invoice. The server recomputes everything; the screen can only
     *  exclude a line or set its amount, always with a reason. */
    public static function approve(array $user, array $b): array {
        $draft = null;
        foreach (self::preview($b['month'] ?? null) as $e) {
            if ($e['client_id'] === ($b['client_id'] ?? null)) {
                $draft = $e;
            }
        }
        if (!$draft) {
            throw ApiException::notFound('Nothing to bill for that client');
        }
        foreach ($draft['warnings'] as $w) {
            if (str_contains($w, 'timer(s) still running')) {
                throw ApiException::conflict('Stop running timers before approving');
            }
        }
        $overrides = $b['overrides'] ?? [];
        $lines = [];
        foreach ($draft['lines'] as $line) {
            $o = $overrides[$line['key']] ?? null;
            if (!$o) {
                if (!empty($line['flag'])) {
                    throw ApiException::bad("Line needs attention: {$line['description']}. {$line['flag']}");
                }
                $lines[] = $line + ['original_cents' => $line['amount_cents'], 'override_reason' => null];
                continue;
            }
            $reason = self::needText($o['reason'] ?? null, "Reason for changing \"{$line['description']}\"");
            $exclude = !empty($o['exclude']);
            if (!$exclude && (!is_int($o['amount_cents'] ?? null) || $o['amount_cents'] < 0)) {
                throw ApiException::bad('Override amount must be zero or more');
            }
            $lines[] = array_merge($line, [
                'description' => $exclude ? $line['description'] . ' (written off)' : $line['description'],
                'amount_cents' => $exclude ? 0 : $o['amount_cents'], 'original_cents' => $line['amount_cents'], 'override_reason' => $reason,
            ]);
        }
        $sums = Pricing::totals(array_sum(array_column($lines, 'amount_cents')), $draft['vat_rate']);

        $pdo = Db::pdo();
        $invoice = Db::transaction(function () use ($pdo, $user, $draft, $lines, $sums, $b) {
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM invoice WHERE firm_id = ?');
            $stmt->execute([Tenant::id()]);
            $count = (int) $stmt->fetchColumn();
            $invoice = [
                'id' => Uuid::v4(), 'number' => 'INV-' . str_pad((string) ($count + 1), 5, '0', STR_PAD_LEFT), 'client_id' => $draft['client_id'],
                'period' => $b['month'], 'status' => 'approved', 'vat_rate' => $draft['vat_rate'], 'created_by' => $user['id'], 'created_at' => Clock::utcStamp(),
            ] + $sums;
            $pdo->prepare('INSERT INTO invoice (firm_id, id, number, client_id, period, status, vat_rate, subtotal, vat, total, created_by, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([Tenant::id(), $invoice['id'], $invoice['number'], $invoice['client_id'], $invoice['period'], 'approved', $invoice['vat_rate'],
                    Money::dec($sums['subtotal_cents']), Money::dec($sums['vat_cents']), Money::dec($sums['total_cents']), $user['id'], $invoice['created_at']]);
            $insertLine = $pdo->prepare('INSERT INTO invoice_line (firm_id, id, invoice_id, kind, line_date, description, minutes, qty, unit_price, amount, original_amount, override_reason)
                                         VALUES (?,?,?,?,?,?,?,?,?,?,?,?)');
            foreach ($lines as $l) {
                $insertLine->execute([Tenant::id(), Uuid::v4(), $invoice['id'], $l['kind'], $l['date'], $l['description'], $l['minutes'], $l['qty'],
                    $l['unit_cents'] === null ? null : Money::dec($l['unit_cents']), Money::dec($l['amount_cents']), Money::dec($l['original_cents']), $l['override_reason']]);
                foreach ($l['log_ids'] as $logId) {
                    $pdo->prepare('UPDATE time_log SET invoice_id = ? WHERE firm_id = ? AND id = ?')->execute([$invoice['id'], Tenant::id(), $logId]);
                }
                [$prefix, $id] = array_pad(explode(':', $l['key'], 2), 2, '');
                $table = ['contract' => 'contract', 'bundle' => 'bundle', 'disb' => 'disbursement'][$prefix] ?? null;
                if ($table) {
                    $pdo->prepare("UPDATE $table SET invoice_id = ? WHERE firm_id = ? AND id = ?")->execute([$invoice['id'], Tenant::id(), $id]);
                }
            }
            $changed = [];
            foreach ($lines as $l) {
                if ($l['override_reason']) {
                    $changed[] = ['line' => $l['description'], 'from' => $l['original_cents'], 'to' => $l['amount_cents'], 'reason' => $l['override_reason']];
                }
            }
            Audit::log($user['id'], 'invoice', $invoice['id'], 'approve', null, $invoice + ['lines' => count($lines), 'overrides' => $changed]);
            return $invoice;
        });
        return $invoice;
    }

    private static function invoiceShape(array $i): array {
        return [
            'id' => $i['id'], 'number' => $i['number'], 'client_id' => $i['client_id'], 'client_name' => $i['client_name'] ?? null, 'period' => $i['period'],
            'status' => $i['status'], 'vat_rate' => (float) $i['vat_rate'], 'subtotal_cents' => Money::cents($i['subtotal']), 'vat_cents' => Money::cents($i['vat']),
            'total_cents' => Money::cents($i['total']), 'created_by' => $i['created_by'], 'created_at' => Time::iso($i['created_at']),
            'voided_at' => Time::iso($i['voided_at']), 'voided_reason' => $i['voided_reason'], 'paid_at' => Time::iso($i['paid_at']),
            'xero_status' => $i['xero_status'] ?? null, 'xero_error' => $i['xero_error'] ?? null,
        ];
    }

    public static function invoices(): array {
        $stmt = Db::pdo()->prepare(
            "SELECT i.*, c.name AS client_name, x.status AS xero_status, x.last_error AS xero_error FROM invoice i JOIN client c ON c.firm_id = i.firm_id AND c.id = i.client_id
             LEFT JOIN xero_sync x ON x.firm_id = i.firm_id AND x.entity = 'invoice' AND x.local_id = i.id
                  AND x.tenant_id = (SELECT tenant_id FROM xero_connection WHERE firm_id = i.firm_id AND id = 1)
             WHERE i.firm_id = ? ORDER BY i.number DESC");
        $stmt->execute([Tenant::id()]);
        return array_map([self::class, 'invoiceShape'], $stmt->fetchAll());
    }

    public static function invoice(string $id): array {
        $stmt = Db::pdo()->prepare('SELECT i.*, c.name AS client_name FROM invoice i JOIN client c ON c.firm_id = i.firm_id AND c.id = i.client_id WHERE i.firm_id = ? AND i.id = ?');
        $stmt->execute([Tenant::id(), $id]);
        $row = $stmt->fetch() ?: throw ApiException::notFound('Invoice not found');
        $invoice = self::invoiceShape($row);
        $stmt = Db::pdo()->prepare('SELECT * FROM invoice_line WHERE firm_id = ? AND invoice_id = ? ORDER BY line_date, description');
        $stmt->execute([Tenant::id(), $id]);
        $invoice['lines'] = array_map(fn ($l) => [
            'id' => $l['id'], 'kind' => $l['kind'], 'date' => $l['line_date'], 'description' => $l['description'],
            'minutes' => $l['minutes'] === null ? null : (int) $l['minutes'], 'qty' => $l['qty'] === null ? null : (float) $l['qty'],
            'unit_cents' => $l['unit_price'] === null ? null : Money::cents($l['unit_price']), 'amount_cents' => Money::cents($l['amount']),
            'original_cents' => Money::cents($l['original_amount']), 'override_reason' => $l['override_reason'],
        ], $stmt->fetchAll());
        return $invoice;
    }

    // Voiding releases the invoice's time, contracts, bundles and disbursements: they become billable again.
    public static function void(array $user, string $id, array $b): array {
        $invoice = self::invoice($id);
        if ($invoice['status'] === 'void') {
            throw ApiException::conflict('Already void');
        }
        $reason = self::needText($b['reason'] ?? null, 'Reason');
        $pdo = Db::pdo();
        Db::transaction(function () use ($pdo, $id, $reason) {
            $pdo->prepare("UPDATE invoice SET status = 'void', voided_at = ?, voided_reason = ? WHERE firm_id = ? AND id = ?")->execute([Clock::utcStamp(), $reason, Tenant::id(), $id]);
            foreach (['time_log', 'contract', 'bundle', 'disbursement'] as $table) {
                $pdo->prepare("UPDATE $table SET invoice_id = NULL WHERE firm_id = ? AND invoice_id = ?")->execute([Tenant::id(), $id]);
            }
        });
        unset($invoice['lines']);
        Audit::log($user['id'], 'invoice', $id, 'void', $invoice, null, $reason);
        // Voiding here never touches Xero: if it was sent there, it must be voided there by hand.
        $warning = \App\Modules\Xero\Xero::isInXero($id) ? "{$invoice['number']} is already in Xero: void it there by hand. Its number cannot be reused." : null;
        return ['ok' => true, 'xero_warning' => $warning];
    }

    // Records (or clears) that a client paid an invoice. By hand: nothing here talks to a bank or to Xero. Feeds the ageing report.
    public static function markPaid(array $user, string $id, bool $paid): array {
        $invoice = self::invoice($id);
        if ($invoice['status'] !== 'approved') {
            throw ApiException::conflict('Only an approved invoice can be marked paid');
        }
        $paidAt = $paid ? Clock::utcStamp() : null;
        Db::pdo()->prepare('UPDATE invoice SET paid_at = ? WHERE firm_id = ? AND id = ?')->execute([$paidAt, Tenant::id(), $id]);
        Audit::log($user['id'], 'invoice', $id, $paid ? 'mark_paid' : 'mark_unpaid', ['paid_at' => $invoice['paid_at']], ['paid_at' => Time::iso($paidAt)]);
        return ['ok' => true, 'paid_at' => Time::iso($paidAt)];
    }

    // The invoice as CSV. Cells starting with = + - @ are prefixed so a spreadsheet never runs them as a formula.
    public static function csv(string $id): array {
        $invoice = self::invoice($id);
        $cell = function (mixed $v): string {
            $s = (string) ($v ?? '');
            return '"' . str_replace('"', '""', preg_match('/^[=+\-@]/', $s) ? "'" . $s : $s) . '"';
        };
        $rows = [['Invoice', 'Client', 'Date', 'Description', 'Minutes', 'Qty', 'Unit (ZAR)', 'Amount ex VAT (ZAR)']];
        foreach ($invoice['lines'] as $l) {
            $rows[] = [$invoice['number'], $invoice['client_name'], $l['date'], $l['description'], $l['minutes'], $l['qty'],
                $l['unit_cents'] === null ? '' : Money::dec($l['unit_cents']), Money::dec($l['amount_cents'])];
        }
        return ['body' => implode("\r\n", array_map(fn ($r) => implode(',', array_map($cell, $r)), $rows)), 'filename' => $invoice['number'] . '.csv'];
    }
}
