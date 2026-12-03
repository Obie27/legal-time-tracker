<?php
namespace App\Core;

// Reads a .env file into an array. Does not touch $_ENV or putenv, so secrets
// are only reachable through this class.
class Env {
    private static array $values = [];

    public static function load(string $path): void {
        if (!is_file($path)) {
            return;
        }
        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
                continue;
            }
            [$key, $value] = explode('=', $line, 2);
            self::$values[trim($key)] = trim($value);
        }
    }

    public static function get(string $key, ?string $default = null): ?string {
        return self::$values[$key] ?? $default;
    }

    public static function set(string $key, string $value): void {
        self::$values[$key] = $value;
    }
}
