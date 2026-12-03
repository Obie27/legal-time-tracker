<?php
namespace App\Modules\Firms;

use App\Core\ApiException;
use App\Core\Audit;
use App\Core\Clock;
use App\Core\Db;
use App\Core\Env;
use App\Core\Http;
use App\Core\Secrets;
use App\Core\Tenant;
use App\Core\UserMessageException;

// Single sign-on with the firm's own Microsoft Entra or Google Workspace account (OpenID Connect, authorization code flow).
// The firm registers its own app and pastes the client id and secret (the secret is stored encrypted, per firm). Nobody is
// created by signing in: the partner adds the user first (so seats are counted), and the sign-in is matched by email.
//
// The ID token is read straight from the provider's token endpoint over TLS, where OpenID Connect Core 3.1.3.7 allows the
// signature check to be skipped; issuer, audience, expiry, nonce and (Google) email_verified are all checked.
class Sso {
    private static function endpoints(array $firm): array {
        if ($firm['sso_provider'] === 'microsoft') {
            $base = rtrim(Env::get('MS_LOGIN_BASE') ?: 'https://login.microsoftonline.com', '/') . '/' . rawurlencode((string) $firm['sso_tenant']);
            return ['auth' => $base . '/oauth2/v2.0/authorize', 'token' => $base . '/oauth2/v2.0/token', 'issuers' => ["https://login.microsoftonline.com/{$firm['sso_tenant']}/v2.0"]];
        }
        return [
            'auth' => 'https://accounts.google.com/o/oauth2/v2/auth', 'token' => Env::get('GOOGLE_TOKEN_URL') ?: 'https://oauth2.googleapis.com/token',
            'issuers' => ['https://accounts.google.com', 'accounts.google.com'],
        ];
    }

    private static function redirectUri(): string {
        $scheme = (!empty($_SERVER['HTTPS']) || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') ? 'https' : 'http';
        return $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . '/api/sso/callback';
    }

    // The partner saves the firm's app details. Turning SSO on never switches off passwords: that is enforce().
    public static function save(string $userId, string $provider, string $clientId, string $tenant, string $secret): void {
        if (!in_array($provider, ['microsoft', 'google', 'none'], true)) {
            throw ApiException::bad('Choose Microsoft, Google or none');
        }
        if ($provider === 'none') {
            Db::pdo()->prepare("UPDATE firm SET sso_provider = 'none', sso_client_id = NULL, sso_tenant = NULL, sso_enforced = 0, sso_verified_at = NULL WHERE id = ?")->execute([Tenant::id()]);
            Secrets::delete('sso_client_secret');
            Audit::log($userId, 'firm', Tenant::id(), 'sso_off');
            return;
        }
        $clientId = trim($clientId);
        $tenant = trim($tenant);
        if (!preg_match('/^[A-Za-z0-9._~-]{8,200}$/', $clientId) || strlen(trim($secret)) < 8) {
            throw ApiException::bad('Enter the client id and client secret from your Microsoft or Google app registration');
        }
        if ($provider === 'microsoft' && !preg_match('/^[0-9a-fA-F-]{36}$/', $tenant)) {
            throw ApiException::bad('Enter your Microsoft directory (tenant) id: a 36-character id, not "common"');
        }
        if ($provider === 'google' && $tenant !== '' && !preg_match('/^[a-z0-9.-]{3,100}$/i', $tenant)) {
            throw ApiException::bad('Enter your Google Workspace domain (for example acme.co.za), or leave it blank');
        }
        Db::pdo()->prepare('UPDATE firm SET sso_provider = ?, sso_client_id = ?, sso_tenant = ?, sso_enforced = 0, sso_verified_at = NULL WHERE id = ?')
            ->execute([$provider, $clientId, $tenant === '' ? null : strtolower($tenant), Tenant::id()]);
        Secrets::put('sso_client_secret', trim($secret), $userId);
        Audit::log($userId, 'firm', Tenant::id(), 'sso_configured', null, ['provider' => $provider]); // never the secret
    }

    // Requiring SSO is only allowed after a partner has signed in through it once, so a wrong setting cannot lock the firm out.
    public static function enforce(string $userId, bool $on): void {
        $firm = Firms::find(Tenant::id());
        if ($on && !$firm['sso_verified_at']) {
            throw ApiException::conflict('Sign in with single sign-on yourself first to prove it works, then require it');
        }
        Db::pdo()->prepare('UPDATE firm SET sso_enforced = ? WHERE id = ?')->execute([$on ? 1 : 0, Tenant::id()]);
        Audit::log($userId, 'firm', Tenant::id(), $on ? 'sso_required' : 'sso_optional');
    }

    // The address to send the browser to. Tenant is the firm of the host.
    public static function start(): string {
        $firm = Firms::find(Tenant::id());
        if (!$firm || $firm['status'] !== 'active' || $firm['sso_provider'] === 'none' || !Secrets::has('sso_client_secret')) {
            throw new UserMessageException('Single sign-on is not set up for this firm.');
        }
        $pdo = Db::pdo();
        $pdo->prepare('DELETE FROM sso_state WHERE expires_at < ?')->execute([Clock::utcStamp()]); // firm-scope-ok: housekeeping of expired states
        $state = bin2hex(random_bytes(24));
        $nonce = bin2hex(random_bytes(16));
        $pdo->prepare('INSERT INTO sso_state (firm_id, state, nonce, expires_at) VALUES (?,?,?,?)')
            ->execute([Tenant::id(), $state, $nonce, Clock::instant()->modify('+600 seconds')->format('Y-m-d H:i:s')]);
        return self::endpoints($firm)['auth'] . '?' . http_build_query([
            'client_id' => $firm['sso_client_id'], 'response_type' => 'code', 'redirect_uri' => self::redirectUri(), 'scope' => 'openid email profile',
            'state' => $state, 'nonce' => $nonce, 'prompt' => 'select_account',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    // The detail goes to the log; the person sees one safe message.
    private static function fail(string $why): never {
        error_log('SSO failed for firm ' . Tenant::id() . ': ' . $why);
        throw new UserMessageException('Single sign-on did not work. Try again or sign in with your password.');
    }

    // Returns the user row to sign in. Every failure is a UserMessageException with one safe message (the detail is logged).
    public static function finish(string $code, string $state): array {
        $pdo = Db::pdo();
        $stmt = $pdo->prepare('SELECT nonce, expires_at FROM sso_state WHERE firm_id = ? AND state = ?');
        $stmt->execute([Tenant::id(), $state]);
        $row = $stmt->fetch();
        $pdo->prepare('DELETE FROM sso_state WHERE firm_id = ? AND state = ?')->execute([Tenant::id(), $state]); // one use only
        if ($code === '' || !$row || $row['expires_at'] < Clock::utcStamp()) {
            self::fail('state missing, used or expired');
        }
        $firm = Firms::find(Tenant::id());
        $ep = self::endpoints($firm);
        $res = Http::request('POST', $ep['token'], ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'], http_build_query([
            'grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => self::redirectUri(),
            'client_id' => $firm['sso_client_id'], 'client_secret' => Secrets::get('sso_client_secret'),
        ]));
        $tokens = json_decode($res['body'], true);
        $parts = explode('.', (string) ($tokens['id_token'] ?? ''));
        if ($res['status'] !== 200 || count($parts) !== 3) {
            self::fail("token endpoint answered HTTP {$res['status']}");
        }
        $claims = json_decode((string) base64_decode(strtr($parts[1], '-_', '+/')), true);
        if (!is_array($claims)) {
            self::fail('id_token payload unreadable');
        }
        if (!in_array($claims['iss'] ?? '', $ep['issuers'], true)) self::fail('wrong issuer');
        $aud = (array) ($claims['aud'] ?? []);
        if (!in_array($firm['sso_client_id'], $aud, true)) self::fail('wrong audience');
        if (($claims['exp'] ?? 0) < Clock::instant()->getTimestamp()) self::fail('id_token expired');
        if (!hash_equals($row['nonce'], (string) ($claims['nonce'] ?? ''))) self::fail('nonce mismatch');
        $sub = (string) ($claims['sub'] ?? '');
        $email = strtolower((string) ($claims['email'] ?? $claims['preferred_username'] ?? ''));
        if ($sub === '' || $email === '') self::fail('no subject or email in the token');
        if ($firm['sso_provider'] === 'google') {
            if (empty($claims['email_verified'])) self::fail('Google email not verified');
            if ($firm['sso_tenant'] && strtolower((string) ($claims['hd'] ?? '')) !== $firm['sso_tenant']) self::fail('Google account is not in the firm domain');
        }

        // Match by the remembered subject first, then by email (linking the subject the first time).
        $stmt = $pdo->prepare('SELECT * FROM `user` WHERE firm_id = ? AND (sso_subject = ? OR (sso_subject IS NULL AND email = ?)) ORDER BY (sso_subject = ?) DESC LIMIT 1');
        $stmt->execute([Tenant::id(), $sub, $email, $sub]);
        $u = $stmt->fetch();
        if (!$u || $u['disabled_at']) {
            self::fail('no active user for ' . $email);
        }
        if ($u['sso_subject'] === null) {
            $pdo->prepare('UPDATE `user` SET sso_subject = ? WHERE firm_id = ? AND id = ?')->execute([$sub, Tenant::id(), $u['id']]);
        }
        if ($u['role'] === 'partner' && !$firm['sso_verified_at']) {
            $pdo->prepare('UPDATE firm SET sso_verified_at = ? WHERE id = ?')->execute([Clock::utcStamp(), Tenant::id()]);
        }
        $u['must_change_password'] = 0;
        return $u;
    }
}
