<?php
namespace App\Core;

// Append-only record of who changed what, with before and after values and the reason given. Each row stores the hash of
// the row before it (per firm), so an edit or deletion anywhere in the chain is detected by Audit::verify().
class Audit {
    public static function log(string $userId, string $entity, string $entityId, string $action, mixed $before = null, mixed $after = null, ?string $reason = null): void {
        self::write(Tenant::id(), $userId, $entity, $entityId, $action, $before, $after, $reason);
    }

    // A platform operator's action inside a firm (for example reading its audit log under a support grant). Lands in that firm's log.
    public static function logOperator(string $firmId, string $operatorId, string $entity, string $entityId, string $action, mixed $after = null, ?string $reason = null): void {
        self::write($firmId, "operator:$operatorId", $entity, $entityId, $action, null, $after, $reason);
    }

    private static function hash(?string $prev, array $r): string {
        return hash('sha256', ($prev ?? '') . '|' . json_encode([$r['firm_id'], $r['at'], $r['user_id'], $r['entity'], $r['entity_id'], $r['action'], $r['before_json'], $r['after_json'], $r['reason']]));
    }

    private static function write(string $firmId, string $userId, string $entity, string $entityId, string $action, mixed $before, mixed $after, ?string $reason): void {
        $pdo = Db::pdo();
        $row = [
            'firm_id' => $firmId, 'at' => Clock::utcStamp(), 'user_id' => $userId, 'entity' => $entity, 'entity_id' => $entityId, 'action' => $action,
            'before_json' => $before === null ? null : json_encode($before), 'after_json' => $after === null ? null : json_encode($after), 'reason' => $reason,
        ];
        // A lock per firm keeps two writers from chaining to the same previous row.
        $lock = 'audit_' . $firmId;
        $pdo->prepare('SELECT GET_LOCK(?, 10)')->execute([$lock]);
        try {
            $stmt = $pdo->prepare('SELECT row_hash FROM audit_log WHERE firm_id = ? ORDER BY id DESC LIMIT 1');
            $stmt->execute([$firmId]);
            $prev = $stmt->fetchColumn() ?: null;
            $pdo->prepare('INSERT INTO audit_log (firm_id, at, user_id, entity, entity_id, action, before_json, after_json, reason, prev_hash, row_hash) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([...array_values($row), $prev, self::hash($prev, $row)]);
        } finally {
            $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);
        }
    }

    // Walks the current firm's chain. Rows from before the chain existed have no hash and are counted, not checked.
    // Returns ['ok' => bool, 'checked' => n, 'unchained' => n, 'broken_at' => id|null].
    public static function verify(): array {
        $stmt = Db::pdo()->prepare('SELECT id, firm_id, at, user_id, entity, entity_id, action, before_json, after_json, reason, prev_hash, row_hash FROM audit_log WHERE firm_id = ? ORDER BY id');
        $stmt->execute([Tenant::id()]);
        $prev = null;
        $checked = 0;
        $unchained = 0;
        foreach ($stmt as $r) {
            if ($r['row_hash'] === null) {
                $unchained++;
                continue;
            }
            if (($r['prev_hash'] ?? null) !== $prev || $r['row_hash'] !== self::hash($prev, $r)) {
                return ['ok' => false, 'checked' => $checked, 'unchained' => $unchained, 'broken_at' => (int) $r['id']];
            }
            $prev = $r['row_hash'];
            $checked++;
        }
        return ['ok' => true, 'checked' => $checked, 'unchained' => $unchained, 'broken_at' => null];
    }
}
