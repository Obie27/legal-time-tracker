<?php
namespace App\Core;

// One-time codes (RFC 6238: 6 digits, 30 seconds, SHA-1) for the platform operator's second factor.
class Totp {
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public static function newSecret(): string {
        $bytes = random_bytes(20);
        $out = '';
        foreach (str_split($bytes) as $b) {
            $out .= self::ALPHABET[ord($b) & 31];
        }
        return $out; // 20 characters of base32 = 100 bits
    }

    private static function decode(string $secret): string {
        $bits = '';
        foreach (str_split(strtoupper($secret)) as $c) {
            $bits .= str_pad(decbin((int) strpos(self::ALPHABET, $c)), 5, '0', STR_PAD_LEFT);
        }
        $bytes = '';
        foreach (str_split($bits, 8) as $chunk) {
            if (strlen($chunk) === 8) {
                $bytes .= chr(bindec($chunk));
            }
        }
        return $bytes;
    }

    public static function code(string $secret, int $timestamp): string {
        $hash = hash_hmac('sha1', pack('J', intdiv($timestamp, 30)), self::decode($secret), true);
        $offset = ord($hash[19]) & 15;
        $n = ((ord($hash[$offset]) & 0x7f) << 24) | (ord($hash[$offset + 1]) << 16) | (ord($hash[$offset + 2]) << 8) | ord($hash[$offset + 3]);
        return str_pad((string) ($n % 1000000), 6, '0', STR_PAD_LEFT);
    }

    // Accepts the current code and one step either side (clock drift).
    public static function verify(string $secret, string $code, ?int $now = null): bool {
        $now ??= Clock::instant()->getTimestamp();
        foreach ([-30, 0, 30] as $drift) {
            if (hash_equals(self::code($secret, $now + $drift), $code)) {
                return true;
            }
        }
        return false;
    }
}
