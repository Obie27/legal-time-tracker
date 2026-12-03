<?php
namespace App\Modules\Tracker;

use App\Core\ApiException;
use App\Core\Audit;
use App\Core\Clock;
use App\Core\Db;
use App\Core\Tenant;
use App\Core\Time;
use App\Core\Uuid;

// The timer. The start time is stored on the server, so a closed browser or a sleeping laptop loses nothing.
// One running timer per user is enforced by a unique key in the database, not just by this code.
class Timer {
    public static function running(string $userId): ?array {
        $stmt = Db::pdo()->prepare('SELECT * FROM time_log WHERE firm_id = ? AND user_id = ? AND ended_at IS NULL AND voided_at IS NULL');
        $stmt->execute([Tenant::id(), $userId]);
        return $stmt->fetch() ?: null;
    }

    public static function current(array $user): array {
        $log = self::running($user['id']);
        return ['log' => $log ? Logs::shape($log) : null, 'now' => Time::iso(Clock::utcStamp())];
    }

    public static function start(array $user, array $b): array {
        $running = self::running($user['id']);
        if ($running) {
            throw ApiException::conflict('A timer is already running', ['running' => Logs::shape($running)]);
        }
        $links = Logs::checkLinks($b);
        $prec = Logs::precedentRef($b);
        $now = Clock::utcStamp();
        $id = Uuid::v4();
        Db::pdo()->prepare('INSERT INTO time_log (firm_id, id, user_id, matter_id, document_id, contract_id, activity, started_at, last_seen_at, source,
                            precedent_provider, precedent_item_id, precedent_title)
                            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([Tenant::id(), $id, $user['id'], $b['matter_id'], $links['document_id'], $links['contract_id'], $b['activity'], $now, $now, 'timer',
                $prec['precedent_provider'], $prec['precedent_item_id'], $prec['precedent_title']]);
        $log = Logs::shape(Logs::find($id));
        Audit::log($user['id'], 'time_log', $id, 'start', null, $log);
        return ['log' => $log, 'now' => Time::iso($now)];
    }

    // The page tells the server it is alive, so a closed browser can be recovered at the last-seen time.
    public static function heartbeat(array $user): array {
        $log = self::running($user['id']);
        if ($log) {
            Db::pdo()->prepare('UPDATE time_log SET last_seen_at = ? WHERE firm_id = ? AND id = ?')->execute([Clock::utcStamp(), Tenant::id(), $log['id']]);
        }
        return ['running' => (bool) $log, 'now' => Time::iso(Clock::utcStamp())];
    }

    // $b['at'] (optional) stops the timer at an earlier moment: used for idle time and for recovery after a closed browser.
    public static function stop(array $user, array $b): array {
        $log = self::running($user['id']) ?: throw ApiException::notFound('No timer is running');
        $startTs = strtotime($log['started_at'] . ' UTC');
        $endTs = Clock::instant()->getTimestamp();
        if (!empty($b['at'])) {
            $endTs = min(max(strtotime(Time::toUtc($b['at'], 'at') . ' UTC'), $startTs), $endTs);
        }
        $duration = $endTs - $startTs;
        $words = Logs::cleanWords($b['words'] ?? null);
        $ended = gmdate('Y-m-d H:i:s', $endTs);
        Db::pdo()->prepare('UPDATE time_log SET ended_at = ?, duration_seconds = ?, words = ?, note = ? WHERE firm_id = ? AND id = ?')
            ->execute([$ended, $duration, $words, !empty($b['note']) ? mb_substr((string) $b['note'], 0, 500) : null, Tenant::id(), $log['id']]);
        Audit::log($user['id'], 'time_log', $log['id'], 'stop', null, ['ended_at' => Time::iso($ended), 'duration_seconds' => $duration, 'words' => $words], $b['stop_reason'] ?? null);
        return Logs::shape(Logs::find($log['id']));
    }
}
