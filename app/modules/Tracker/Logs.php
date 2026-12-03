<?php
namespace App\Modules\Tracker;

use App\Core\ApiException;
use App\Core\Audit;
use App\Core\Clock;
use App\Core\Db;
use App\Core\Tenant;
use App\Core\Time;
use App\Core\Uuid;
use App\Modules\Fees\Fees;

// Time logs: listing, manual entry, editing and voiding. Every change is audited with its reason.
// A log on an approved invoice is locked until the invoice is voided.
class Logs {
    public const MAX_SECONDS = 16 * 3600; // sanity cap on a single log
    public const OFFICE_ROLES = ['partner', 'billing_admin'];

    public static function find(string $id): array {
        $stmt = Db::pdo()->prepare('SELECT * FROM time_log WHERE firm_id = ? AND id = ?');
        $stmt->execute([Tenant::id(), $id]);
        return $stmt->fetch() ?: throw ApiException::notFound('Time log not found');
    }

    // A database row in the shape the front end reads (ISO timestamps).
    public static function shape(array $r): array {
        return [
            'id' => $r['id'], 'user_id' => $r['user_id'], 'matter_id' => $r['matter_id'], 'document_id' => $r['document_id'], 'contract_id' => $r['contract_id'],
            'activity' => $r['activity'], 'started_at' => Time::iso($r['started_at']), 'ended_at' => Time::iso($r['ended_at']),
            'last_seen_at' => Time::iso($r['last_seen_at']), 'duration_seconds' => $r['duration_seconds'] === null ? null : (int) $r['duration_seconds'],
            'words' => $r['words'] === null ? null : (int) $r['words'], 'source' => $r['source'], 'note' => $r['note'],
            'voided_at' => Time::iso($r['voided_at']), 'voided_reason' => $r['voided_reason'], 'invoice_id' => $r['invoice_id'],
            'precedent_provider' => $r['precedent_provider'] ?? null, 'precedent_title' => $r['precedent_title'] ?? null,
        ];
    }

    // The precedent a log was worked from, if any. Checked against the connected folder; the title comes from the provider.
    public static function precedentRef(array $b): array {
        if (empty($b['precedent_item_id'])) {
            return ['precedent_provider' => null, 'precedent_item_id' => null, 'precedent_title' => null];
        }
        return Precedents::reference((string) ($b['precedent_provider'] ?? ''), (string) $b['precedent_item_id']);
    }

    public static function cleanWords(mixed $words): ?int {
        if ($words === null || $words === '') {
            return null;
        }
        if (!is_int($words) || $words < 0 || $words > 1000000) {
            throw ApiException::bad('Word count must be a whole number');
        }
        return $words;
    }

    public static function needText(mixed $v, string $label, int $min = 3): string {
        if (!is_string($v) || mb_strlen(trim($v)) < $min) {
            throw ApiException::bad("$label is required (at least $min characters)");
        }
        return trim($v);
    }

    // Checks the matter, document and contract links of a log and returns the cleaned document and contract ids.
    // $keepActivity lets an old log keep an activity that has since been retired.
    public static function checkLinks(array $f, ?string $keepActivity = null): array {
        $pdo = Db::pdo();
        $activity = $f['activity'] ?? null;
        $act = Fees::load()['activities'][$activity] ?? null;
        if (!$act || (!$act['active'] && $activity !== $keepActivity)) {
            throw ApiException::bad('Unknown or inactive activity');
        }
        $q = fn (string $sql, string $id) => ($s = $pdo->prepare($sql)) && $s->execute([Tenant::id(), $id]) ? $s->fetch() : false;
        if (!$q('SELECT id FROM matter WHERE firm_id = ? AND id = ?', (string) ($f['matter_id'] ?? ''))) {
            throw ApiException::bad('Matter not found');
        }
        if (!empty($f['document_id'])) {
            $doc = $q('SELECT matter_id FROM document WHERE firm_id = ? AND id = ?', $f['document_id']);
            if (!$doc || $doc['matter_id'] !== $f['matter_id']) {
                throw ApiException::bad('Document does not belong to that matter');
            }
        }
        if ($act['basis'] === 'flat') {
            $contract = !empty($f['contract_id']) ? $q('SELECT matter_id FROM contract WHERE firm_id = ? AND id = ?', $f['contract_id']) : false;
            if (!$contract || $contract['matter_id'] !== $f['matter_id']) {
                throw ApiException::bad('Choose the standard contract this time belongs to');
            }
        }
        return ['document_id' => ($f['document_id'] ?? null) ?: null, 'contract_id' => $act['basis'] === 'flat' ? $f['contract_id'] : null];
    }

    public static function list(array $user, ?string $month, bool $mineOnly): array {
        $range = Time::monthRange($month);
        $mine = $mineOnly || $user['role'] === 'fee_earner';
        $stmt = Db::pdo()->prepare("
            SELECT l.*, m.ref AS matter_ref, m.title AS matter_title, c.name AS client_name, d.title AS document_title,
                   u.name AS user_name, i.number AS invoice_number,
                   (SELECT COUNT(*) FROM audit_log a WHERE a.firm_id = l.firm_id AND a.entity = 'time_log' AND a.entity_id = l.id AND a.action IN ('edit','void')) AS edits
            FROM time_log l
            JOIN matter m ON m.firm_id = l.firm_id AND m.id = l.matter_id JOIN client c ON c.firm_id = l.firm_id AND c.id = m.client_id JOIN `user` u ON u.firm_id = l.firm_id AND u.id = l.user_id
            LEFT JOIN document d ON d.firm_id = l.firm_id AND d.id = l.document_id LEFT JOIN invoice i ON i.firm_id = l.firm_id AND i.id = l.invoice_id
            WHERE l.firm_id = ? AND l.started_at >= ? AND l.started_at < ? AND (? = 0 OR l.user_id = ?)
            ORDER BY l.started_at DESC");
        $stmt->execute([Tenant::id(), $range['from'], $range['to'], $mine ? 1 : 0, $user['id']]);
        return array_map(fn ($r) => self::shape($r) + [
            'matter_ref' => $r['matter_ref'], 'matter_title' => $r['matter_title'], 'client_name' => $r['client_name'],
            'document_title' => $r['document_title'], 'user_name' => $r['user_name'], 'invoice_number' => $r['invoice_number'], 'edits' => (int) $r['edits'],
        ], $stmt->fetchAll());
    }

    // Manual entry (a call that was not timed). Needs a reason.
    public static function addManual(array $user, array $b): array {
        $links = self::checkLinks($b);
        $prec = self::precedentRef($b);
        $started = Time::toUtc($b['started_at'] ?? null, 'Start');
        $minutes = $b['minutes'] ?? null;
        if (!is_int($minutes) || $minutes < 1 || $minutes * 60 > self::MAX_SECONDS) {
            throw ApiException::bad('Minutes must be a whole number between 1 and 960');
        }
        $end = (new \DateTimeImmutable($started, new \DateTimeZone('UTC')))->modify("+$minutes minutes");
        if ($end->getTimestamp() > Clock::instant()->getTimestamp() + 60) {
            throw ApiException::bad('Manual time cannot end in the future');
        }
        $reason = self::needText($b['reason'] ?? null, 'Reason for manual entry');
        $log = [
            'id' => Uuid::v4(), 'user_id' => $user['id'], 'matter_id' => $b['matter_id'], 'document_id' => $links['document_id'], 'contract_id' => $links['contract_id'],
            'activity' => $b['activity'], 'started_at' => $started, 'ended_at' => $end->format('Y-m-d H:i:s'), 'last_seen_at' => null,
            'duration_seconds' => $minutes * 60, 'words' => self::cleanWords($b['words'] ?? null), 'source' => 'manual',
            'note' => !empty($b['note']) ? mb_substr((string) $b['note'], 0, 500) : null, 'voided_at' => null, 'voided_reason' => null, 'invoice_id' => null,
        ] + $prec;
        Db::pdo()->prepare('INSERT INTO time_log (firm_id, id, user_id, matter_id, document_id, contract_id, activity, started_at, ended_at, duration_seconds, words, source, note,
                            precedent_provider, precedent_item_id, precedent_title)
                            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([Tenant::id(), $log['id'], $log['user_id'], $log['matter_id'], $log['document_id'], $log['contract_id'], $log['activity'], $log['started_at'],
                $log['ended_at'], $log['duration_seconds'], $log['words'], 'manual', $log['note'],
                $prec['precedent_provider'], $prec['precedent_item_id'], $prec['precedent_title']]);
        Audit::log($user['id'], 'time_log', $log['id'], 'manual_create', null, self::shape($log), $reason);
        return self::shape($log);
    }

    public static function edit(array $user, string $id, array $b): array {
        $log = self::find($id);
        if ($log['user_id'] !== $user['id'] && !in_array($user['role'], self::OFFICE_ROLES, true)) {
            throw ApiException::forbidden();
        }
        if ($log['invoice_id']) {
            throw ApiException::conflict('This time is on an approved invoice. Void the invoice to change it.');
        }
        if ($log['voided_at']) {
            throw ApiException::conflict('This time log is voided');
        }
        if (!$log['ended_at']) {
            throw ApiException::conflict('Stop the timer before editing');
        }
        $reason = self::needText($b['reason'] ?? null, 'Reason for the change');

        $next = $log;
        foreach (['matter_id', 'document_id', 'contract_id', 'activity', 'note'] as $field) {
            if (array_key_exists($field, $b)) {
                $next[$field] = ($b[$field] ?? null) ?: null;
            }
        }
        if (array_key_exists('words', $b)) {
            $next['words'] = self::cleanWords($b['words']);
        }
        if (!empty($b['started_at'])) {
            $next['started_at'] = Time::toUtc($b['started_at'], 'Start');
        }
        if (!empty($b['ended_at'])) {
            $next['ended_at'] = Time::toUtc($b['ended_at'], 'End');
        }
        if ($next['matter_id'] !== $log['matter_id'] && !array_key_exists('document_id', $b)) {
            $next['document_id'] = null;
        }
        $next = array_merge($next, self::checkLinks($next, $log['activity']));

        $seconds = strtotime($next['ended_at'] . ' UTC') - strtotime($next['started_at'] . ' UTC');
        if ($seconds < 0) {
            throw ApiException::bad('End must be after start');
        }
        if ($seconds > self::MAX_SECONDS) {
            throw ApiException::bad('A single log cannot exceed 16 hours');
        }
        if (strtotime($next['ended_at'] . ' UTC') > Clock::instant()->getTimestamp() + 60) {
            throw ApiException::bad('End cannot be in the future');
        }
        $next['duration_seconds'] = $seconds;

        Db::pdo()->prepare('UPDATE time_log SET matter_id = ?, document_id = ?, contract_id = ?, activity = ?, started_at = ?, ended_at = ?,
                            duration_seconds = ?, words = ?, note = ? WHERE firm_id = ? AND id = ?')
            ->execute([$next['matter_id'], $next['document_id'], $next['contract_id'], $next['activity'], $next['started_at'], $next['ended_at'],
                $next['duration_seconds'], $next['words'], $next['note'], Tenant::id(), $id]);
        Audit::log($user['id'], 'time_log', $id, 'edit', self::shape($log), self::shape($next), $reason);
        return self::shape(self::find($id));
    }

    public static function void(array $user, string $id, array $b): void {
        $log = self::find($id);
        if ($log['user_id'] !== $user['id'] && !in_array($user['role'], self::OFFICE_ROLES, true)) {
            throw ApiException::forbidden();
        }
        if ($log['invoice_id']) {
            throw ApiException::conflict('This time is on an approved invoice. Void the invoice first.');
        }
        if ($log['voided_at']) {
            throw ApiException::conflict('Already voided');
        }
        $reason = self::needText($b['reason'] ?? null, 'Reason');
        Db::pdo()->prepare('UPDATE time_log SET voided_at = ?, voided_reason = ? WHERE firm_id = ? AND id = ?')->execute([Clock::utcStamp(), $reason, Tenant::id(), $id]);
        Audit::log($user['id'], 'time_log', $id, 'void', self::shape($log), null, $reason);
    }

    // The audit trail for one record, oldest first.
    public static function audit(string $entity, string $id): array {
        $stmt = Db::pdo()->prepare('SELECT a.at, COALESCE(u.name, "Platform support") AS user_name, a.action, a.before_json, a.after_json, a.reason
            FROM audit_log a LEFT JOIN `user` u ON u.firm_id = a.firm_id AND u.id = a.user_id WHERE a.firm_id = ? AND a.entity = ? AND a.entity_id = ? ORDER BY a.id');
        $stmt->execute([Tenant::id(), $entity, $id]);
        return array_map(fn ($r) => ['at' => Time::iso($r['at'])] + $r, $stmt->fetchAll());
    }
}
