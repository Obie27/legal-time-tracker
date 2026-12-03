<?php
namespace App\Core;

// Works out which firm a request is for from the host name: acme.example.co.za -> "acme". The slug only chooses the
// sign-in page and checks the session; it never grants access by itself (the session decides the firm, see Auth::check).
class Host {
    const RESERVED = ['operator', 'www', 'api', 'admin', 'app', 'mail', 'static', 'support', 'status'];

    private static function host(): string {
        $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
        return preg_replace('/:\d+$/', '', $host);
    }

    // The firm slug, or null (bare domain, IP address, operator host).
    public static function slug(): ?string {
        $domain = strtolower((string) Env::get('APP_DOMAIN', ''));
        $host = self::host();
        if ($domain !== '' && str_ends_with($host, '.' . $domain)) {
            $label = substr($host, 0, -strlen($domain) - 1);
            return preg_match('/^[a-z0-9][a-z0-9-]{0,38}[a-z0-9]$/', $label) && !in_array($label, self::RESERVED, true) ? $label : null;
        }
        // Local development only: one default firm for 127.0.0.1 and localhost.
        if (Env::get('APP_ENV') === 'local') {
            return Env::get('DEFAULT_FIRM_SLUG') ?: null;
        }
        return null;
    }

    // The visitor's address. Behind a trusted proxy (TRUST_PROXY=1) it is the last address the proxy added; otherwise the socket's.
    public static function ip(): string {
        if (Env::get('TRUST_PROXY') === '1' && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $parts = array_map('trim', explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']));
            return (string) end($parts);
        }
        return (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    }

    public static function isHttps(): bool {
        return !empty($_SERVER['HTTPS']) || (Env::get('TRUST_PROXY') === '1' && ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    }

    // Where to send a browser back to a firm's own address after a callback that arrived on a shared one.
    public static function firmUrl(string $slug, string $path): string {
        $domain = (string) Env::get('APP_DOMAIN', '');
        return $domain === '' ? $path : (self::isHttps() ? 'https' : 'http') . "://$slug.$domain$path";
    }

    // The operator console lives on operator.<domain>; in local development it is reachable on any host.
    public static function isOperator(): bool {
        $domain = strtolower((string) Env::get('APP_DOMAIN', ''));
        if ($domain !== '' && self::host() === 'operator.' . $domain) {
            return true;
        }
        return Env::get('APP_ENV') === 'local';
    }
}
