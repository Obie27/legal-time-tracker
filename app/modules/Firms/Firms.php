<?php
namespace App\Modules\Firms;

use App\Core\ApiException;
use App\Core\Audit;
use App\Core\Auth;
use App\Core\Clock;
use App\Core\Db;
use App\Core\Env;
use App\Core\Host;
use App\Core\Tenant;
use App\Core\Uuid;
use App\Modules\Fees\Fees;

// Firms: creation (operator), the firm's own settings and branding (partner), and its users and seats.
class Firms {
    const ROLES = ['fee_earner', 'billing_admin', 'partner'];
    const MAX_LOGO_BYTES = 512 * 1024;

    // ---------- lookup (the firm table itself is the one place that is not filtered by firm_id) ----------
    public static function find(string $id): ?array {
        $stmt = Db::pdo()->prepare('SELECT * FROM firm WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->fetch() ?: null;
    }

    public static function findBySlug(string $slug): ?array {
        $stmt = Db::pdo()->prepare('SELECT * FROM firm WHERE slug = ?');
        $stmt->execute([$slug]);
        return $stmt->fetch() ?: null;
    }

    public static function randomPassword(): string {
        $alphabet = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789'; // no 0/O/1/l/I
        $out = '';
        for ($i = 0; $i < 14; $i++) {
            $out .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        return $out;
    }

    // ---------- creation (called by the platform operator) ----------
    // Creates the firm, its starting fee schedule and its first partner. Returns the firm id and the partner's one-time password.
    public static function create(string $operatorId, array $b): array {
        $slug = strtolower(trim((string) ($b['slug'] ?? '')));
        if (!preg_match('/^[a-z0-9][a-z0-9-]{0,38}[a-z0-9]$/', $slug) || in_array($slug, Host::RESERVED, true)) {
            throw ApiException::bad('The web address name must be 2 to 40 letters, numbers or hyphens, and not a reserved word');
        }
        $name = trim((string) ($b['name'] ?? ''));
        if (mb_strlen($name) < 2 || mb_strlen($name) > 190) {
            throw ApiException::bad('Firm name is required');
        }
        $seats = $b['seat_limit'] ?? 5;
        if (!is_int($seats) || $seats < 1 || $seats > 1000) {
            throw ApiException::bad('Seats must be a whole number from 1 to 1000');
        }
        $partnerName = trim((string) ($b['partner_name'] ?? ''));
        $partnerUser = strtolower(trim((string) ($b['partner_username'] ?? '')));
        if (mb_strlen($partnerName) < 2 || !preg_match('/^[a-z0-9._-]{3,60}$/', $partnerUser)) {
            throw ApiException::bad("The first partner needs a name and a username (3 to 60 letters, numbers, dots, hyphens)");
        }
        if (self::findBySlug($slug)) {
            throw ApiException::conflict('That web address name is already taken');
        }
        $id = Uuid::v4();
        $password = self::randomPassword();
        Db::transaction(function () use ($id, $slug, $name, $seats, $partnerName, $partnerUser, $password, $b) {
            Db::pdo()->prepare('INSERT INTO firm (id, slug, name, seat_limit, created_at) VALUES (?,?,?,?,?)')->execute([$id, $slug, $name, $seats, Clock::utcStamp()]);
            Fees::seedDefaults($id);
            Db::pdo()->prepare('INSERT INTO `user` (firm_id, id, name, role, username, email, password_hash, must_change_password) VALUES (?,?,?,?,?,?,?,1)')
                ->execute([$id, Uuid::v4(), $partnerName, 'partner', $partnerUser, ($b['partner_email'] ?? null) ?: null, password_hash($password, PASSWORD_DEFAULT)]);
        });
        Audit::logOperator($id, $operatorId, 'firm', $id, 'create', ['slug' => $slug, 'name' => $name, 'seat_limit' => $seats]);
        return ['id' => $id, 'slug' => $slug, 'partner_username' => $partnerUser, 'temporary_password' => $password];
    }

    // ---------- the firm's own view and settings ----------
    public static function brand(?array $firm): array {
        if (!$firm) {
            return ['name' => 'Legal Time Tracker', 'brand_color' => null, 'has_logo' => false, 'currency_symbol' => 'R', 'sso' => 'none'];
        }
        return [
            'demo' => $firm['slug'] === 'demo', 'name' => $firm['display_name'] ?: $firm['name'], 'brand_color' => $firm['brand_color'], 'has_logo' => (bool) $firm['logo_file'],
            'currency_symbol' => $firm['currency_symbol'], 'timezone' => $firm['timezone'], 'sso' => $firm['sso_provider'], 'sso_enforced' => (bool) $firm['sso_enforced'],
        ];
    }

    public static function settings(): array {
        $firm = self::find(Tenant::id());
        return self::brand($firm) + [
            'slug' => $firm['slug'], 'display_name' => $firm['display_name'], 'letterhead' => $firm['letterhead'], 'seat_limit' => (int) $firm['seat_limit'],
            'seats_used' => self::seatsUsed(), 'sso_client_id' => $firm['sso_client_id'], 'sso_tenant' => $firm['sso_tenant'], 'sso_verified' => (bool) $firm['sso_verified_at'],
        ];
    }

    public static function saveSettings(string $userId, array $b): array {
        $name = trim((string) ($b['display_name'] ?? ''));
        $color = trim((string) ($b['brand_color'] ?? ''));
        $letterhead = trim((string) ($b['letterhead'] ?? ''));
        $zone = (string) ($b['timezone'] ?? '');
        $symbol = trim((string) ($b['currency_symbol'] ?? ''));
        if (mb_strlen($name) < 2 || mb_strlen($name) > 190) {
            throw ApiException::bad('Firm name is required');
        }
        if ($color !== '' && !preg_match('/^#[0-9a-fA-F]{6}$/', $color)) {
            throw ApiException::bad('Brand colour must look like #1a2b3c');
        }
        if (mb_strlen($letterhead) > 500) {
            throw ApiException::bad('The letterhead is too long (500 characters)');
        }
        if (!in_array($zone, \DateTimeZone::listIdentifiers(), true)) {
            throw ApiException::bad('Unknown time zone');
        }
        if (!preg_match('/^[^\s<>&"\']{1,8}$/u', $symbol)) {
            throw ApiException::bad('Currency symbol must be 1 to 8 characters');
        }
        $before = self::settings();
        Db::pdo()->prepare('UPDATE firm SET display_name = ?, brand_color = ?, letterhead = ?, timezone = ?, currency_symbol = ? WHERE id = ?')
            ->execute([$name, $color === '' ? null : strtolower($color), $letterhead === '' ? null : $letterhead, $zone, $symbol, Tenant::id()]);
        Tenant::set(Tenant::id()); // forget the cached time zone
        Audit::log($userId, 'firm', Tenant::id(), 'update_settings', array_intersect_key($before, array_flip(['name', 'brand_color', 'letterhead', 'timezone', 'currency_symbol'])), [
            'name' => $name, 'brand_color' => $color, 'letterhead' => $letterhead, 'timezone' => $zone, 'currency_symbol' => $symbol]);
        return self::settings();
    }

    // ---------- logo (PNG or JPEG only: an SVG can carry script) ----------
    private static function brandingDir(): string {
        $dir = (Env::get('STORAGE_PATH') ?: __DIR__ . '/../../storage') . '/' . Tenant::id() . '/branding';
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        return $dir;
    }

    public static function saveLogo(string $userId, string $bytes): void {
        if ($bytes === '' || strlen($bytes) > self::MAX_LOGO_BYTES) {
            throw ApiException::bad('The logo must be a PNG or JPEG under 512 KB');
        }
        $type = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        $ext = ['image/png' => 'png', 'image/jpeg' => 'jpg'][$type] ?? null;
        if (!$ext || !@getimagesizefromstring($bytes)) {
            throw ApiException::bad('The logo must be a PNG or JPEG under 512 KB');
        }
        $old = self::find(Tenant::id())['logo_file'];
        $file = bin2hex(random_bytes(8)) . '.' . $ext; // generated name
        file_put_contents(self::brandingDir() . '/' . $file, $bytes);
        Db::pdo()->prepare('UPDATE firm SET logo_file = ? WHERE id = ?')->execute([$file, Tenant::id()]);
        if ($old && is_file(self::brandingDir() . '/' . $old)) {
            unlink(self::brandingDir() . '/' . $old);
        }
        Audit::log($userId, 'firm', Tenant::id(), 'update_logo');
    }

    // [bytes, mime] of the current firm's logo, or null.
    public static function logo(): ?array {
        $file = self::find(Tenant::id())['logo_file'] ?? null;
        $path = $file ? self::brandingDir() . '/' . basename($file) : null;
        if (!$path || !is_file($path)) {
            return null;
        }
        return [file_get_contents($path), str_ends_with($path, '.png') ? 'image/png' : 'image/jpeg'];
    }

    // ---------- users and seats ----------
    public static function seatsUsed(): int {
        $stmt = Db::pdo()->prepare('SELECT COUNT(*) FROM `user` WHERE firm_id = ? AND disabled_at IS NULL');
        $stmt->execute([Tenant::id()]);
        return (int) $stmt->fetchColumn();
    }

    public static function users(): array {
        $stmt = Db::pdo()->prepare('SELECT id, name, username, email, role, disabled_at, must_change_password, (sso_subject IS NOT NULL) AS sso_linked FROM `user` WHERE firm_id = ? ORDER BY name');
        $stmt->execute([Tenant::id()]);
        return array_map(fn ($u) => [
            'id' => $u['id'], 'name' => $u['name'], 'username' => $u['username'], 'email' => $u['email'], 'role' => $u['role'],
            'disabled' => $u['disabled_at'] !== null, 'must_change_password' => (bool) $u['must_change_password'], 'sso_linked' => (bool) $u['sso_linked'],
        ], $stmt->fetchAll());
    }

    private static function assertSeat(): void {
        $limit = (int) self::find(Tenant::id())['seat_limit'];
        if (self::seatsUsed() >= $limit) {
            throw ApiException::conflict("Your plan includes $limit seats and all are in use. Disable a user or ask to add seats.");
        }
    }

    // Invites a user: a one-time password the person must change at first sign-in (or no password at all if they sign in with SSO).
    public static function addUser(string $actorId, array $b): array {
        $name = trim((string) ($b['name'] ?? ''));
        $username = strtolower(trim((string) ($b['username'] ?? '')));
        $email = strtolower(trim((string) ($b['email'] ?? '')));
        $role = (string) ($b['role'] ?? '');
        if (mb_strlen($name) < 2 || !preg_match('/^[a-z0-9._-]{3,60}$/', $username)) {
            throw ApiException::bad('A name and a username (3 to 60 letters, numbers, dots, hyphens) are required');
        }
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw ApiException::bad('That email address is not valid');
        }
        if (!in_array($role, self::ROLES, true)) {
            throw ApiException::bad('Choose a role');
        }
        self::assertSeat();
        $dup = Db::pdo()->prepare('SELECT 1 FROM `user` WHERE firm_id = ? AND (username = ? OR (? <> \'\' AND email = ?))');
        $dup->execute([Tenant::id(), $username, $email, $email]);
        if ($dup->fetchColumn()) {
            throw ApiException::conflict('That username or email is already used in your firm');
        }
        $id = Uuid::v4();
        $password = self::randomPassword();
        Db::pdo()->prepare('INSERT INTO `user` (firm_id, id, name, role, username, email, password_hash, must_change_password) VALUES (?,?,?,?,?,?,?,1)')
            ->execute([Tenant::id(), $id, $name, $role, $username, $email === '' ? null : $email, password_hash($password, PASSWORD_DEFAULT)]);
        Audit::log($actorId, 'user', $id, 'create', null, ['name' => $name, 'username' => $username, 'role' => $role]);
        return ['id' => $id, 'username' => $username, 'temporary_password' => $password];
    }

    private static function target(string $id): array {
        $stmt = Db::pdo()->prepare('SELECT * FROM `user` WHERE firm_id = ? AND id = ?');
        $stmt->execute([Tenant::id(), $id]);
        return $stmt->fetch() ?: throw ApiException::notFound('User not found');
    }

    private static function partnersLeft(string $exceptId): int {
        $stmt = Db::pdo()->prepare("SELECT COUNT(*) FROM `user` WHERE firm_id = ? AND role = 'partner' AND disabled_at IS NULL AND id <> ?");
        $stmt->execute([Tenant::id(), $exceptId]);
        return (int) $stmt->fetchColumn();
    }

    public static function setDisabled(string $actorId, string $id, bool $disabled): void {
        $u = self::target($id);
        if ($disabled && $u['role'] === 'partner' && self::partnersLeft($id) === 0) {
            throw ApiException::conflict('The firm must keep at least one active partner');
        }
        if (!$disabled && $u['disabled_at']) {
            self::assertSeat();
        }
        Db::pdo()->prepare('UPDATE `user` SET disabled_at = ? WHERE firm_id = ? AND id = ?')->execute([$disabled ? Clock::utcStamp() : null, Tenant::id(), $id]);
        if ($disabled) {
            Db::pdo()->prepare('DELETE FROM session WHERE firm_id = ? AND user_id = ?')->execute([Tenant::id(), $id]);
        }
        Audit::log($actorId, 'user', $id, $disabled ? 'disable' : 'enable');
    }

    public static function setRole(string $actorId, string $id, string $role): void {
        $u = self::target($id);
        if (!in_array($role, self::ROLES, true)) {
            throw ApiException::bad('Choose a role');
        }
        if ($u['role'] === 'partner' && $role !== 'partner' && self::partnersLeft($id) === 0) {
            throw ApiException::conflict('The firm must keep at least one active partner');
        }
        Db::pdo()->prepare('UPDATE `user` SET role = ? WHERE firm_id = ? AND id = ?')->execute([$role, Tenant::id(), $id]);
        Audit::log($actorId, 'user', $id, 'change_role', ['role' => $u['role']], ['role' => $role]);
    }

    // A new one-time password for a user who is locked out. Ends their sessions and clears a lockout.
    public static function resetPassword(string $actorId, string $id): string {
        self::target($id);
        $password = self::randomPassword();
        Db::pdo()->prepare('UPDATE `user` SET password_hash = ?, must_change_password = 1, failed_logins = 0, locked_until = NULL WHERE firm_id = ? AND id = ?')
            ->execute([password_hash($password, PASSWORD_DEFAULT), Tenant::id(), $id]);
        Db::pdo()->prepare('DELETE FROM session WHERE firm_id = ? AND user_id = ?')->execute([Tenant::id(), $id]);
        Audit::log($actorId, 'user', $id, 'reset_password');
        return $password;
    }

    // ---------- storage quota ----------
    public static function storageUsedBytes(): int {
        $stmt = Db::pdo()->prepare('SELECT COALESCE(SUM(size_bytes), 0) FROM document WHERE firm_id = ?');
        $stmt->execute([Tenant::id()]);
        return (int) $stmt->fetchColumn();
    }

    public static function assertStorageRoom(int $newBytes): void {
        $limit = (int) self::find(Tenant::id())['storage_limit_mb'] * 1024 * 1024;
        if (self::storageUsedBytes() + $newBytes > $limit) {
            throw new ApiException(413, 'Your firm has used its document storage. Ask to increase the limit.');
        }
    }
}
