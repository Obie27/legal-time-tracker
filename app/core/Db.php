<?php
namespace App\Core;

use PDO;

class Db {
    private static ?PDO $pdo = null;

    // Forget the connection, so the next pdo() call reconnects (used to look at a restored copy).
    public static function reset(): void {
        self::$pdo = null;
    }

    // Runs $fn atomically. Inside a transaction that is already open (tests wrap each test in one) it just runs $fn
    // and leaves commit or rollback to the owner.
    public static function transaction(callable $fn): mixed {
        $pdo = self::pdo();
        if ($pdo->inTransaction()) {
            return $fn();
        }
        $pdo->beginTransaction();
        try {
            $result = $fn();
            $pdo->commit();
            return $result;
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    public static function pdo(): PDO {
        if (self::$pdo !== null) {
            return self::$pdo;
        }
        $dsn = 'mysql:host=' . Env::get('DB_HOST', '127.0.0.1') . ';port=' . Env::get('DB_PORT', '3306')
            . ';dbname=' . Env::get('DB_NAME') . ';charset=utf8mb4';
        self::$pdo = new PDO($dsn, Env::get('DB_USER'), Env::get('DB_PASS'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        // Store UTC, display Africa/Johannesburg (spec 04).
        self::$pdo->exec("SET time_zone = '+00:00'");
        return self::$pdo;
    }
}
