<?php
namespace App\Modules\Platform;

use App\Core\ApiException;
use App\Core\Audit;
use App\Core\Clock;
use App\Core\Crypt;
use App\Core\Db;
use App\Core\Env;
use App\Core\Secrets;
use App\Core\Tenant;
use App\Core\Totp;
use App\Core\Uuid;
use App\Modules\Firms\Firms;

// The platform operator: a login of its own (password + one-time code), separate from every firm's users. It manages firms
// (create, suspend, seats, limits) and sees usage numbers. It cannot read a firm's matters, time or documents. The only way
// in is a support grant: the firm's partner allows read-only access to the firm's audit log for a few hours, and each read is logged.
class Platform {
    const COOKIE = 'ltt_operator';
    const IDLE_SECONDS = 2 * 3600;
    const MAX_SECONDS = 12 * 3600;
    const MAX_FAILS = 5;
    const LOCK_SECONDS = 900;
    const MIN_PASSWORD = 14;

    private static function master(): string {
        return Secrets::masterKeyOk() ? (string) Env::get('APP_MASTER_KEY') : throw new \RuntimeException('APP_MASTER_KEY is missing or shorter than 32 characters');
    }

    // Used by scripts/operator-create.php only: there is no web way to make an operator. Returns the one-time-code secret to put in an authenticator app.
    public static function createOperator(string $username, string $password): string {
        if (!preg_match('/^[a-z0-9._-]{3,60}$/', $username) || mb_strlen($password) < self::MIN_PASSWORD) {
            throw new \InvalidArgumentException('Username 3-60 characters (a-z 0-9 . _ -) and a password of at least ' . self::MIN_PASSWORD . ' characters');
        }
        $secret = Totp::newSecret();
        Db::pdo()->prepare('INSERT INTO operator (id, username, password_hash, totp_secret_enc, created_at) VALUES (?,?,?,?,?)')
            ->execute([Uuid::v4(), $username, password_hash($password, PASSWORD_DEFAULT), Crypt::encrypt($secret, self::master()), Clock::utcStamp()]);
        return $secret;
    }

    public static function login(string $username, string $password, string $code): array {
        $bad = ApiException::unauthorised('Wrong username, password or code');
        $pdo = Db::pdo();
        $stmt = $pdo->prepare('SELECT * FROM operator WHERE username = ?');
        $stmt->execute([$username]);
        $o = $stmt->fetch();
        $okPassword = password_verify($password, $o['password_hash'] ?? password_hash('x', PASSWORD_DEFAULT)) && $o;
        if ($o && $o['locked_until'] && $o['locked_until'] > Clock::utcStamp()) {
            throw ApiException::unauthorised('Too many attempts. Try again in 15 minutes.');
        }
        $okCode = $o && Totp::verify(Crypt::decrypt($o['totp_secret_enc'], self::master()), preg_replace('/\D/', '', $code));
        if (!$okPassword || !$okCode) {
            if ($o) {
                $fails = (int) $o['failed_logins'] + 1;
                $lock = $fails >= self::MAX_FAILS ? Clock::instant()->modify('+' . self::LOCK_SECONDS . ' seconds')->format('Y-m-d H:i:s') : null;
                $pdo->prepare('UPDATE operator SET failed_logins = ?, locked_until = ? WHERE id = ?')->execute([$lock ? 0 : $fails, $lock, $o['id']]);
            }
            error_log('PLATFORM: failed operator sign-in for "' . substr($username, 0, 60) . '"');
            throw $bad;
        }
        $pdo->prepare('UPDATE operator SET failed_logins = 0, locked_until = NULL WHERE id = ?')->execute([$o['id']]);
        $token = bin2hex(random_bytes(32));
        $csrf = bin2hex(random_bytes(32));
        $pdo->prepare('INSERT INTO operator_session (token_hash, operator_id, csrf, created_at, last_seen) VALUES (?,?,?,?,?)')
            ->execute([hash('sha256', $token), $o['id'], $csrf, Clock::utcStamp(), Clock::utcStamp()]);
        error_log('PLATFORM: operator signed in: ' . $o['username']);
        return ['token' => $token, 'csrf' => $csrf, 'operator' => ['id' => $o['id'], 'username' => $o['username']]];
    }

    public static function check(string $token): ?array {
        if ($token === '') {
            return null;
        }
        $pdo = Db::pdo();
        $stmt = $pdo->prepare('SELECT s.token_hash, s.csrf, s.created_at, s.last_seen, o.id, o.username FROM operator_session s JOIN operator o ON o.id = s.operator_id WHERE s.token_hash = ?');
        $stmt->execute([hash('sha256', $token)]);
        $s = $stmt->fetch();
        if (!$s) {
            return null;
        }
        $now = Clock::instant()->getTimestamp();
        if ($now - strtotime($s['last_seen'] . ' UTC') > self::IDLE_SECONDS || $now - strtotime($s['created_at'] . ' UTC') > self::MAX_SECONDS) {
            $pdo->prepare('DELETE FROM operator_session WHERE token_hash = ?')->execute([$s['token_hash']]);
            return null;
        }
        $pdo->prepare('UPDATE operator_session SET last_seen = ? WHERE token_hash = ?')->execute([Clock::utcStamp(), $s['token_hash']]);
        return ['id' => $s['id'], 'username' => $s['username'], 'csrf' => $s['csrf']];
    }

    public static function logout(string $token): void {
        Db::pdo()->prepare('DELETE FROM operator_session WHERE token_hash = ?')->execute([hash('sha256', $token)]);
    }

    // ---------- firms ----------
    // One row per firm with counts only: no names of clients, matters or documents.
    public static function firms(): array {
        $out = [];
        foreach (Db::pdo()->query('SELECT * FROM firm ORDER BY name')->fetchAll() as $f) {
            Tenant::set($f['id']);
            $out[] = [
                'id' => $f['id'], 'slug' => $f['slug'], 'name' => $f['name'], 'status' => $f['status'], 'seat_limit' => (int) $f['seat_limit'], 'seats_used' => Firms::seatsUsed(),
                'storage_limit_mb' => (int) $f['storage_limit_mb'], 'storage_used_mb' => round(Firms::storageUsedBytes() / 1048576, 1), 'created_at' => $f['created_at'],
                'sso' => $f['sso_provider'], 'sso_enforced' => (bool) $f['sso_enforced'],
            ];
        }
        Tenant::clear();
        return $out;
    }

    public static function updateFirm(string $operatorId, string $firmId, array $b): void {
        $firm = Firms::find($firmId) ?: throw ApiException::notFound('Firm not found');
        $fields = [];
        if (isset($b['seat_limit'])) {
            if (!is_int($b['seat_limit']) || $b['seat_limit'] < 1 || $b['seat_limit'] > 1000) {
                throw ApiException::bad('Seats must be a whole number from 1 to 1000');
            }
            $fields['seat_limit'] = $b['seat_limit'];
        }
        if (isset($b['storage_limit_mb'])) {
            if (!is_int($b['storage_limit_mb']) || $b['storage_limit_mb'] < 100 || $b['storage_limit_mb'] > 1000000) {
                throw ApiException::bad('Storage must be between 100 and 1000000 MB');
            }
            $fields['storage_limit_mb'] = $b['storage_limit_mb'];
        }
        if (isset($b['status'])) {
            if (!in_array($b['status'], ['active', 'suspended'], true)) {
                throw ApiException::bad('Status must be active or suspended');
            }
            $fields['status'] = $b['status'];
        }
        if (!$fields) {
            throw ApiException::bad('Nothing to change');
        }
        $set = implode(', ', array_map(fn ($k) => "$k = ?", array_keys($fields)));
        Db::pdo()->prepare("UPDATE firm SET $set WHERE id = ?")->execute([...array_values($fields), $firmId]);
        if (($fields['status'] ?? '') === 'suspended') {
            Db::pdo()->prepare('DELETE FROM session WHERE firm_id = ?')->execute([$firmId]); // signed out at once
        }
        Audit::logOperator($firmId, $operatorId, 'firm', $firmId, 'operator_update', $fields);
        error_log("PLATFORM: operator $operatorId changed firm {$firm['slug']}: " . json_encode($fields));
    }

    // A new one-time password for a firm's partner who is locked out (the operator never sees or sets a real password).
    public static function resetPartnerPassword(string $operatorId, string $firmId, string $username): string {
        Firms::find($firmId) ?: throw ApiException::notFound('Firm not found');
        Tenant::set($firmId);
        try {
            $stmt = Db::pdo()->prepare("SELECT id FROM `user` WHERE firm_id = ? AND username = ? AND role = 'partner'");
            $stmt->execute([$firmId, $username]);
            $id = $stmt->fetchColumn() ?: throw ApiException::notFound('No partner with that username in this firm');
            $password = Firms::resetPassword("operator:$operatorId", $id);
        } finally {
            Tenant::clear();
        }
        return $password;
    }

    // ---------- support access (granted by the firm's partner) ----------
    public static function grantSupport(string $userId, int $hours, string $reason): array {
        if ($hours < 1 || $hours > 72) {
            throw ApiException::bad('Choose between 1 and 72 hours');
        }
        if (mb_strlen(trim($reason)) < 3) {
            throw ApiException::bad('Say what the support is for');
        }
        $id = Uuid::v4();
        $expires = Clock::instant()->modify("+$hours hours")->format('Y-m-d H:i:s');
        Db::pdo()->prepare('INSERT INTO support_grant (id, firm_id, granted_by, reason, expires_at, created_at) VALUES (?,?,?,?,?,?)')
            ->execute([$id, Tenant::id(), $userId, trim($reason), $expires, Clock::utcStamp()]);
        Audit::log($userId, 'support', $id, 'grant', null, ['expires_at' => $expires], trim($reason));
        return ['id' => $id, 'expires_at' => $expires];
    }

    public static function revokeSupport(string $userId): void {
        Db::pdo()->prepare('UPDATE support_grant SET revoked_at = ? WHERE firm_id = ? AND revoked_at IS NULL AND expires_at > ?')->execute([Clock::utcStamp(), Tenant::id(), Clock::utcStamp()]);
        Audit::log($userId, 'support', Tenant::id(), 'revoke');
    }

    public static function supportGrants(): array {
        $stmt = Db::pdo()->prepare('SELECT id, reason, expires_at, revoked_at, created_at FROM support_grant WHERE firm_id = ? ORDER BY created_at DESC LIMIT 10');
        $stmt->execute([Tenant::id()]);
        return $stmt->fetchAll();
    }

    private static function hasGrant(string $firmId): bool {
        $stmt = Db::pdo()->prepare('SELECT 1 FROM support_grant WHERE firm_id = ? AND revoked_at IS NULL AND expires_at > ? LIMIT 1');
        $stmt->execute([$firmId, Clock::utcStamp()]);
        return (bool) $stmt->fetchColumn();
    }

    // The firm's recent audit entries (who did what, when), for diagnosing a problem. Only while a grant is active, and each read is logged in the firm's own log.
    public static function supportAudit(string $operatorId, string $firmId): array {
        if (!self::hasGrant($firmId)) {
            throw ApiException::forbidden('This firm has not granted support access (or it has expired)');
        }
        $stmt = Db::pdo()->prepare('SELECT at, user_id, entity, action, reason FROM audit_log WHERE firm_id = ? ORDER BY id DESC LIMIT 100');
        $stmt->execute([$firmId]);
        Audit::logOperator($firmId, $operatorId, 'support', $firmId, 'support_view_audit');
        return $stmt->fetchAll();
    }
}
