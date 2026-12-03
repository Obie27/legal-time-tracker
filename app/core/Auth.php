<?php
namespace App\Core;

use App\Modules\Firms\Firms;

// Username + password sign-in with server-side sessions, inside one firm (the firm comes from the host name, see Host.php,
// and is then fixed by the session). The cookie holds a random token; only its SHA-256 is stored.
// Passwords are bcrypt hashes. 5 wrong passwords lock the account for 15 minutes.
class Auth {
    const IDLE_SECONDS = 8 * 3600;
    const MAX_SECONDS = 7 * 86400;
    const MAX_FAILS = 5;
    const LOCK_SECONDS = 900;
    const MIN_PASSWORD = 12;
    const COOKIE = 'ltt_session';

    // Tenant must already be set to the firm of the host. Returns ['token', 'csrf', 'user'] or throws a 401 with one message for every failure.
    public static function login(string $username, string $password): array {
        $bad = ApiException::unauthorised('Wrong username or password');
        $pdo = Db::pdo();
        $firm = Firms::find(Tenant::id());
        if (!$firm || $firm['status'] !== 'active') {
            throw ApiException::unauthorised('This account is not available. Contact your administrator.');
        }
        if ($firm['sso_enforced']) {
            throw ApiException::unauthorised('Your firm requires single sign-on. Use the sign-in button above.');
        }
        $stmt = $pdo->prepare('SELECT id, name, role, password_hash, failed_logins, locked_until, disabled_at, must_change_password FROM `user` WHERE firm_id = ? AND username = ?');
        $stmt->execute([Tenant::id(), $username]);
        $u = $stmt->fetch();

        // Always run one bcrypt check so an unknown username takes as long as a wrong password.
        $hash = $u['password_hash'] ?? password_hash('x', PASSWORD_DEFAULT);
        $ok = password_verify($password, $hash) && $u && $u['password_hash'] && !$u['disabled_at'];

        $now = Clock::instant();
        if ($u && $u['locked_until'] && $u['locked_until'] > Clock::utcStamp()) {
            Audit::log($u['id'], 'session', $u['id'], 'login_locked');
            throw ApiException::unauthorised('Too many attempts. Try again in 15 minutes.');
        }
        if (!$ok) {
            if ($u) {
                $fails = (int) $u['failed_logins'] + 1;
                $lock = $fails >= self::MAX_FAILS ? $now->modify('+' . self::LOCK_SECONDS . ' seconds')->format('Y-m-d H:i:s') : null;
                $pdo->prepare('UPDATE `user` SET failed_logins = ?, locked_until = ? WHERE firm_id = ? AND id = ?')->execute([$lock ? 0 : $fails, $lock, Tenant::id(), $u['id']]);
                Audit::log($u['id'], 'session', $u['id'], 'login_failed');
            }
            throw $bad;
        }

        $pdo->prepare('UPDATE `user` SET failed_logins = 0, locked_until = NULL WHERE firm_id = ? AND id = ?')->execute([Tenant::id(), $u['id']]);
        return self::startSession($u);
    }

    // Creates the session for a user already proven (password or single sign-on).
    public static function startSession(array $u): array {
        $token = bin2hex(random_bytes(32));
        $csrf = bin2hex(random_bytes(32));
        Db::pdo()->prepare('INSERT INTO session (firm_id, token_hash, user_id, csrf, created_at, last_seen) VALUES (?,?,?,?,?,?)')
            ->execute([Tenant::id(), hash('sha256', $token), $u['id'], $csrf, Clock::utcStamp(), Clock::utcStamp()]);
        Audit::log($u['id'], 'session', $u['id'], 'login');
        return ['token' => $token, 'csrf' => $csrf, 'user' => ['id' => $u['id'], 'name' => $u['name'], 'role' => $u['role'], 'must_change_password' => (bool) $u['must_change_password']]];
    }

    // The signed-in user for a cookie token, or null. Expired sessions are deleted. Refreshes last_seen.
    // On success it sets Tenant from the session: the firm of a request is never taken from anything the browser chooses.
    public static function check(string $token): ?array {
        if ($token === '') {
            return null;
        }
        $pdo = Db::pdo();
        $stmt = $pdo->prepare('SELECT s.token_hash, s.firm_id, s.csrf, s.created_at, s.last_seen, u.id, u.name, u.role, u.must_change_password, u.disabled_at, f.status AS firm_status
            FROM session s JOIN `user` u ON u.firm_id = s.firm_id AND u.id = s.user_id JOIN firm f ON f.id = s.firm_id WHERE s.token_hash = ?');
        $stmt->execute([hash('sha256', $token)]);
        $s = $stmt->fetch();
        if (!$s) {
            return null;
        }
        $now = Clock::instant()->getTimestamp();
        $idle = $now - strtotime($s['last_seen'] . ' UTC');
        $age = $now - strtotime($s['created_at'] . ' UTC');
        if ($idle > self::IDLE_SECONDS || $age > self::MAX_SECONDS || $s['disabled_at'] || $s['firm_status'] !== 'active') {
            $pdo->prepare('DELETE FROM session WHERE firm_id = ? AND token_hash = ?')->execute([$s['firm_id'], $s['token_hash']]);
            return null;
        }
        Tenant::set($s['firm_id']);
        $pdo->prepare('UPDATE session SET last_seen = ? WHERE firm_id = ? AND token_hash = ?')->execute([Clock::utcStamp(), $s['firm_id'], $s['token_hash']]);
        return ['id' => $s['id'], 'firm_id' => $s['firm_id'], 'name' => $s['name'], 'role' => $s['role'], 'csrf' => $s['csrf'], 'must_change_password' => (bool) $s['must_change_password']];
    }

    public static function logout(string $token, string $userId): void {
        Db::pdo()->prepare('DELETE FROM session WHERE firm_id = ? AND token_hash = ?')->execute([Tenant::id(), hash('sha256', $token)]);
        Audit::log($userId, 'session', $userId, 'logout');
    }

    // The user proves they know the current password, then picks a new one. All their other sessions end.
    public static function changePassword(string $userId, string $current, string $new, string $keepToken): void {
        $pdo = Db::pdo();
        $stmt = $pdo->prepare('SELECT password_hash FROM `user` WHERE firm_id = ? AND id = ?');
        $stmt->execute([Tenant::id(), $userId]);
        $hash = $stmt->fetchColumn();
        if (!$hash || !password_verify($current, $hash)) {
            throw ApiException::bad('The current password is not right');
        }
        self::checkNewPassword($new);
        if ($new === $current) {
            throw ApiException::bad('Choose a password different from the current one');
        }
        $pdo->prepare('UPDATE `user` SET password_hash = ?, must_change_password = 0 WHERE firm_id = ? AND id = ?')->execute([password_hash($new, PASSWORD_DEFAULT), Tenant::id(), $userId]);
        $pdo->prepare('DELETE FROM session WHERE firm_id = ? AND user_id = ? AND token_hash <> ?')->execute([Tenant::id(), $userId, hash('sha256', $keepToken)]);
        Audit::log($userId, 'user', $userId, 'password_changed');
    }

    public static function checkNewPassword(string $new): void {
        if (mb_strlen($new) < self::MIN_PASSWORD || mb_strlen($new) > 200) {
            throw ApiException::bad('The password must be at least ' . self::MIN_PASSWORD . ' characters');
        }
    }
}
