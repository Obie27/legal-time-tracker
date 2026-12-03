<?php
namespace App\Core;

// The firm this request belongs to. Set once per request from the signed-in session (never from the URL, body or a header)
// and read by every query that touches firm-owned tables. Reading it before it is set is a bug, so it throws.
class Tenant {
    private static ?string $id = null;
    private static ?string $timezone = null;

    public static function set(string $firmId): void {
        self::$id = $firmId;
        self::$timezone = null;
    }

    public static function clear(): void {
        self::$id = null;
        self::$timezone = null;
    }

    public static function id(): string {
        return self::$id ?? throw new \LogicException('No firm is set for this request');
    }

    public static function isSet(): bool {
        return self::$id !== null;
    }

    // The firm's own time zone decides which day or month a moment belongs to. Falls back to Johannesburg.
    public static function timezone(): string {
        if (self::$timezone === null) {
            $zone = null;
            if (self::$id !== null) {
                $stmt = Db::pdo()->prepare('SELECT timezone FROM firm WHERE id = ?');
                $stmt->execute([self::$id]);
                $zone = $stmt->fetchColumn() ?: null;
            }
            self::$timezone = $zone ?: 'Africa/Johannesburg';
        }
        return self::$timezone;
    }
}
