<?php
namespace App\Core;

// Per-firm secrets (drive credentials, SSO client secrets, Xero tokens). Each firm has its own random data key, stored
// encrypted under APP_MASTER_KEY (which lives in .env, never in the database). So a copy of the database alone reveals
// nothing, and one firm's key never opens another firm's values. Values are never returned to the browser after saving.
class Secrets {
    private static array $keys = [];

    public static function masterKeyOk(): bool {
        return strlen((string) Env::get('APP_MASTER_KEY')) >= 32;
    }

    private static function master(): string {
        if (!self::masterKeyOk()) {
            throw new \RuntimeException('APP_MASTER_KEY is missing or shorter than 32 characters');
        }
        return (string) Env::get('APP_MASTER_KEY');
    }

    // The current firm's data key (hex). Created on first use.
    private static function key(): string {
        $firm = Tenant::id();
        if (isset(self::$keys[$firm])) {
            return self::$keys[$firm];
        }
        $pdo = Db::pdo();
        $stmt = $pdo->prepare('SELECT data_key_enc FROM firm WHERE id = ?');
        $stmt->execute([$firm]);
        $stored = $stmt->fetchColumn();
        if (!$stored) {
            $key = bin2hex(random_bytes(32));
            $pdo->prepare('UPDATE firm SET data_key_enc = ? WHERE id = ? AND data_key_enc IS NULL')->execute([Crypt::encrypt($key, self::master()), $firm]);
            $stmt->execute([$firm]);
            $stored = $stmt->fetchColumn();
        }
        return self::$keys[$firm] = Crypt::decrypt($stored, self::master());
    }

    // Tests and key changes: forget cached keys.
    public static function forget(): void {
        self::$keys = [];
    }

    public static function encrypt(string $text): string {
        return Crypt::encrypt($text, self::key());
    }

    public static function decrypt(string $stored): string {
        return Crypt::decrypt($stored, self::key());
    }

    public static function put(string $name, string $value, ?string $userId = null): void {
        Db::pdo()->prepare('INSERT INTO firm_secret (firm_id, name, value_enc, updated_by, updated_at) VALUES (?,?,?,?,?)
                            ON DUPLICATE KEY UPDATE value_enc = VALUES(value_enc), updated_by = VALUES(updated_by), updated_at = VALUES(updated_at)')
            ->execute([Tenant::id(), $name, self::encrypt($value), $userId, Clock::utcStamp()]);
    }

    public static function get(string $name): ?string {
        $stmt = Db::pdo()->prepare('SELECT value_enc FROM firm_secret WHERE firm_id = ? AND name = ?');
        $stmt->execute([Tenant::id(), $name]);
        $stored = $stmt->fetchColumn();
        return $stored === false ? null : self::decrypt($stored);
    }

    public static function has(string $name): bool {
        $stmt = Db::pdo()->prepare('SELECT 1 FROM firm_secret WHERE firm_id = ? AND name = ?');
        $stmt->execute([Tenant::id(), $name]);
        return (bool) $stmt->fetchColumn();
    }

    public static function delete(string $name): void {
        Db::pdo()->prepare('DELETE FROM firm_secret WHERE firm_id = ? AND name = ?')->execute([Tenant::id(), $name]);
    }
}
