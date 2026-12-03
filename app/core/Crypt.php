<?php
namespace App\Core;

// AES-256-GCM for secrets stored in the database (Xero tokens). The key is XERO_TOKEN_KEY from .env, never in the DB.
class Crypt {
    private static function key(string $secret): string {
        return hash('sha256', $secret, true);
    }

    public static function encrypt(string $text, string $secret): string {
        $iv = random_bytes(12);
        $body = openssl_encrypt($text, 'aes-256-gcm', self::key($secret), OPENSSL_RAW_DATA, $iv, $tag);
        return 'v1:' . base64_encode($iv . $tag . $body);
    }

    public static function decrypt(string $stored, string $secret): string {
        $raw = base64_decode(substr($stored, 3), true) ?: '';
        $text = strlen($raw) < 28 ? false : openssl_decrypt(substr($raw, 28), 'aes-256-gcm', self::key($secret), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
        if ($text === false) {
            throw new \RuntimeException('Could not decrypt: wrong key or damaged value');
        }
        return $text;
    }
}
