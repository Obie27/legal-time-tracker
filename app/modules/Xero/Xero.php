<?php
namespace App\Modules\Xero;

use App\Core\ApiException;
use App\Core\Audit;
use App\Core\Clock;
use App\Core\Crypt;
use App\Core\Db;
use App\Core\Env;
use App\Core\Http;
use App\Core\Money;
use App\Core\Secrets;
use App\Core\Tenant;
use App\Core\UserMessageException;

// One-way sync of approved invoices to ONE Xero organisation. Ported from the Node prototype, which followed the
// Business Dashboard design: single-use refresh tokens, encrypted token storage, check-before-create, idempotency
// keys, a totals check, and never editing an invoice that is already in Xero.
class Xero {
    const CONSENT_VERSION = 1;
    const SCOPE = 'offline_access accounting.contacts accounting.settings accounting.invoices'; // least privilege
    const AUTH_URL = 'https://login.xero.com/identity/connect/authorize';
    const TOKEN_URL = 'https://identity.xero.com/connect/token';
    const CONNECTIONS_URL = 'https://api.xero.com/connections';
    const API = 'https://api.xero.com/api.xro/2.0';
    const BATCH = 25;
    const MAX_ATTEMPTS = 4;

    public static ?\Closure $sleep = null; // tests set a no-wait sleep

    private static function cfg(string $key): string { return (string) Env::get($key, ''); }

    public static function configured(): bool {
        return self::cfg('XERO_CLIENT_ID') !== '' && self::cfg('XERO_CLIENT_SECRET') !== '' && self::cfg('XERO_REDIRECT_URI') !== '' && Secrets::masterKeyOk();
    }

    private static function connection(): ?array {
        $stmt = Db::pdo()->prepare('SELECT * FROM xero_connection WHERE firm_id = ? AND id = 1');
        $stmt->execute([Tenant::id()]);
        return $stmt->fetch() ?: null;
    }

    private static function hasConsent(): bool {
        $stmt = Db::pdo()->prepare('SELECT 1 FROM xero_consent WHERE firm_id = ? AND version = ?');
        $stmt->execute([Tenant::id(), self::CONSENT_VERSION]);
        return (bool) $stmt->fetchColumn();
    }

    private static function setting(string $tenantId, string $name): string {
        $stmt = Db::pdo()->prepare('SELECT value FROM xero_setting WHERE firm_id = ? AND tenant_id = ? AND name = ?');
        $stmt->execute([Tenant::id(), $tenantId, $name]);
        return (string) ($stmt->fetchColumn() ?: '');
    }

    private static function requireReady(): array {
        $c = self::connection();
        if (!self::configured()) throw new UserMessageException('Xero is not configured on this server (see .env.example).');
        if (!$c || $c['status'] === 'disconnected') throw new UserMessageException('Xero is not connected.');
        if ($c['status'] === 'needs_reconnect') throw new UserMessageException('Xero needs reconnecting.');
        if (!$c['tenant_id']) throw new UserMessageException('Choose the Xero organisation first.');
        return $c;
    }

    private static function stamp(int $secondsFromNow): string {
        return Clock::instant()->modify("$secondsFromNow seconds")->format('Y-m-d H:i:s');
    }

    // ---------- consent and OAuth ----------
    public static function consent(string $userId, bool $accepted): void {
        if (!$accepted) throw ApiException::bad('Tick the acknowledgement to continue');
        Db::pdo()->prepare('INSERT INTO xero_consent (firm_id, user_id, version, at) VALUES (?,?,?,?)')->execute([Tenant::id(), $userId, self::CONSENT_VERSION, Clock::utcStamp()]);
        Audit::log($userId, 'xero', 'consent', 'consent', null, ['version' => self::CONSENT_VERSION]);
    }

    public static function startConnect(string $userId): string {
        if (!self::configured()) throw new UserMessageException('Xero is not configured on this server (see .env.example).');
        if (!self::hasConsent()) throw new UserMessageException('Record the POPIA acknowledgement before connecting.');
        $pdo = Db::pdo();
        $pdo->prepare('DELETE FROM xero_oauth_state WHERE expires_at < ?')->execute([Clock::utcStamp()]); // firm-scope-ok: housekeeping of expired states for every firm
        $state = bin2hex(random_bytes(24));
        $pdo->prepare('INSERT INTO xero_oauth_state (firm_id, state, user_id, expires_at) VALUES (?,?,?,?)')->execute([Tenant::id(), $state, $userId, self::stamp(600)]);
        return self::AUTH_URL . '?' . http_build_query([
            'response_type' => 'code', 'client_id' => self::cfg('XERO_CLIENT_ID'), 'redirect_uri' => self::cfg('XERO_REDIRECT_URI'),
            'scope' => self::SCOPE, 'state' => $state,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    // The Xero callback arrives on one fixed address, not on the firm's own subdomain, so it carries no session. The one-use
    // state (192 random bits, issued to a signed-in partner, 10 minutes) says which firm and user began the connection.
    // This is the only lookup that does not start from a known firm; it returns nothing for an unknown state.
    public static function stateOwner(string $state): ?array {
        $stmt = Db::pdo()->prepare('SELECT firm_id, user_id FROM xero_oauth_state WHERE state = ?'); // firm-scope-ok: finds the firm from the state
        $stmt->execute([$state]);
        return $stmt->fetch() ?: null;
    }

    // Call after Tenant is set from stateOwner(). The state must be unused, unexpired and issued to this firm and user.
    public static function finishConnect(string $userId, string $code, string $state): void {
        $pdo = Db::pdo();
        $stmt = $pdo->prepare('SELECT user_id, expires_at FROM xero_oauth_state WHERE firm_id = ? AND state = ?');
        $stmt->execute([Tenant::id(), $state]);
        $row = $stmt->fetch();
        $pdo->prepare('DELETE FROM xero_oauth_state WHERE firm_id = ? AND state = ?')->execute([Tenant::id(), $state]); // one use only
        if ($code === '' || !$row || $row['user_id'] !== $userId || $row['expires_at'] < Clock::utcStamp()) {
            throw new UserMessageException('The Xero sign-in expired or was not started here. Try again.');
        }
        self::storeTokens(self::tokenRequest(['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => self::cfg('XERO_REDIRECT_URI')]));
        $orgs = self::tenants();
        if (count($orgs) === 1) self::chooseTenant($orgs[0]['tenantId']);
    }

    private static function tokenRequest(array $params): array {
        $basic = base64_encode(self::cfg('XERO_CLIENT_ID') . ':' . self::cfg('XERO_CLIENT_SECRET'));
        $res = Http::request('POST', self::TOKEN_URL, ["Authorization: Basic $basic", 'Content-Type: application/x-www-form-urlencoded'], http_build_query($params));
        $data = json_decode($res['body'], true);
        $data = is_array($data) ? $data : [];
        if ($res['status'] >= 200 && $res['status'] < 300 && !empty($data['access_token']) && !empty($data['refresh_token'])) {
            return $data;
        }
        error_log("Xero token request failed: HTTP {$res['status']} " . ($data['error'] ?? '')); // never the body: it may hold tokens
        if (($data['error'] ?? '') === 'invalid_grant') {
            Db::pdo()->prepare("UPDATE xero_connection SET status = 'needs_reconnect', last_error = 'Xero refused the refresh token' WHERE firm_id = ? AND id = 1")->execute([Tenant::id()]);
            throw new UserMessageException('Xero needs reconnecting.');
        }
        throw new UserMessageException('Xero did not accept the connection request.');
    }

    private static function storeTokens(array $t): void {
        Db::pdo()->prepare("INSERT INTO xero_connection (firm_id, id, status, access_enc, refresh_enc, access_expires_at, refresh_expires_at, last_error)
                VALUES (?, 1, 'connected', ?, ?, ?, ?, NULL)
                ON DUPLICATE KEY UPDATE status = 'connected', access_enc = VALUES(access_enc), refresh_enc = VALUES(refresh_enc),
                  access_expires_at = VALUES(access_expires_at), refresh_expires_at = VALUES(refresh_expires_at), last_error = NULL")
            ->execute([Tenant::id(), Secrets::encrypt($t['access_token']), Secrets::encrypt($t['refresh_token']), self::stamp((int) ($t['expires_in'] ?? 1800)), self::stamp(60 * 86400)]);
    }

    private static function accessToken(): string {
        $c = self::connection();
        if (!$c || !$c['access_enc']) throw new UserMessageException('Xero is not connected.');
        if ($c['status'] === 'needs_reconnect') throw new UserMessageException('Xero needs reconnecting.');
        if (strtotime($c['access_expires_at'] . ' UTC') > Clock::instant()->getTimestamp() + 60) {
            return Secrets::decrypt($c['access_enc']);
        }
        return self::refreshAccessToken();
    }

    // Refresh tokens are single use: a database lock keeps two requests from refreshing at once, and the second
    // one re-reads the stored token the first one saved.
    private static function refreshAccessToken(): string {
        $pdo = Db::pdo();
        $lock = 'xero_refresh_' . Tenant::id(); // one lock per firm: a slow refresh for one firm never blocks another
        $pdo->prepare('SELECT GET_LOCK(?, 15)')->execute([$lock]);
        try {
            $c = self::connection();
            if (strtotime($c['access_expires_at'] . ' UTC') > Clock::instant()->getTimestamp() + 60) {
                return Secrets::decrypt($c['access_enc']);
            }
            $tokens = self::tokenRequest(['grant_type' => 'refresh_token', 'refresh_token' => Secrets::decrypt($c['refresh_enc'])]);
            self::storeTokens($tokens); // the old refresh token is spent: the new one is saved before anything else
            return $tokens['access_token'];
        } finally {
            $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);
        }
    }

    // Calls Xero. Retries 429 and 5xx (up to 4 tries); one refresh and retry on 401.
    private static function call(string $method, string $url, ?array $body = null, bool $tenant = true, array $extra = []): array {
        $refreshedOn401 = false;
        for ($attempt = 1;; $attempt++) {
            $headers = ['Authorization: Bearer ' . self::accessToken(), 'Accept: application/json', ...$extra];
            if ($tenant) $headers[] = 'xero-tenant-id: ' . self::connection()['tenant_id'];
            if ($body !== null) $headers[] = 'Content-Type: application/json';
            $res = Http::request($method, $url, $headers, $body === null ? null : json_encode($body));
            $data = json_decode($res['body'], true);
            $data = is_array($data) ? $data : [];

            if ($res['status'] >= 200 && $res['status'] < 300) return $data;
            if ($res['status'] === 401 && !$refreshedOn401) {
                $refreshedOn401 = true;
                Db::pdo()->prepare("UPDATE xero_connection SET access_expires_at = '1970-01-01 00:00:00' WHERE firm_id = ? AND id = 1")->execute([Tenant::id()]);
                continue;
            }
            if ($res['status'] === 401 || $res['status'] === 403) {
                Db::pdo()->prepare("UPDATE xero_connection SET status = 'needs_reconnect', last_error = ? WHERE firm_id = ? AND id = 1")->execute(["Xero answered {$res['status']}", Tenant::id()]);
                throw new UserMessageException('Xero needs reconnecting.');
            }
            if (($res['status'] === 429 || $res['status'] >= 500) && $attempt < self::MAX_ATTEMPTS) {
                $sleep = self::$sleep ?? fn (int $s) => sleep($s);
                $sleep($attempt);
                continue;
            }
            $messages = [];
            foreach ($data['Elements'] ?? [] as $el) {
                foreach ($el['ValidationErrors'] ?? [] as $v) $messages[] = $v['Message'];
            }
            $validation = implode('; ', $messages);
            error_log("Xero $method " . str_replace(self::API, '', $url) . " failed: HTTP {$res['status']} " . ($validation ?: ($data['Message'] ?? '')));
            throw new UserMessageException($validation ?: ($data['Message'] ?? "Xero answered HTTP {$res['status']}"));
        }
    }

    public static function tenants(): array {
        $list = self::call('GET', self::CONNECTIONS_URL, null, false);
        return array_map(fn ($t) => ['tenantId' => $t['tenantId'], 'tenantName' => $t['tenantName']], $list);
    }

    public static function chooseTenant(string $tenantId): void {
        foreach (self::tenants() as $t) {
            if ($t['tenantId'] === $tenantId) {
                Db::pdo()->prepare('UPDATE xero_connection SET tenant_id = ?, tenant_name = ? WHERE firm_id = ? AND id = 1')->execute([$t['tenantId'], $t['tenantName'], Tenant::id()]);
                return;
            }
        }
        throw new UserMessageException('That Xero organisation is not available to this connection.');
    }

    // Local only: nothing in Xero is deleted. Sync records stay, so reconnecting to the same company resumes cleanly.
    public static function disconnect(): void {
        Db::pdo()->prepare("UPDATE xero_connection SET status = 'disconnected', access_enc = NULL, refresh_enc = NULL, access_expires_at = NULL, refresh_expires_at = NULL, tenant_id = NULL, tenant_name = NULL WHERE firm_id = ? AND id = 1")->execute([Tenant::id()]);
    }

    // ---------- reference data and mappings ----------
    public static function refreshReference(): void {
        $c = self::requireReady();
        $accounts = self::call('GET', self::API . '/Accounts')['Accounts'] ?? [];
        $rates = self::call('GET', self::API . '/TaxRates')['TaxRates'] ?? [];
        Db::transaction(function () use ($c, $accounts, $rates) {
            $pdo = Db::pdo();
            $pdo->prepare('DELETE FROM xero_ref WHERE firm_id = ? AND tenant_id = ?')->execute([Tenant::id(), $c['tenant_id']]);
            $insert = $pdo->prepare('INSERT INTO xero_ref (firm_id, tenant_id, kind, code, name, rate) VALUES (?,?,?,?,?,?)');
            foreach ($accounts as $a) {
                if (($a['Status'] ?? '') === 'ACTIVE' && ($a['Class'] ?? '') === 'REVENUE' && !empty($a['Code'])) {
                    $insert->execute([Tenant::id(), $c['tenant_id'], 'account', $a['Code'], $a['Name'], null]);
                }
            }
            foreach ($rates as $r) {
                if (($r['Status'] ?? '') === 'ACTIVE' && !empty($r['CanApplyToRevenue'])) {
                    $insert->execute([Tenant::id(), $c['tenant_id'], 'tax_rate', $r['TaxType'], $r['Name'], $r['EffectiveRate'] ?? null]);
                }
            }
        });
    }

    public static function saveMappings(string $userId, string $salesAccount, string $taxType): void {
        $c = self::requireReady();
        $known = function (string $kind, string $code) use ($c): bool {
            $stmt = Db::pdo()->prepare('SELECT 1 FROM xero_ref WHERE firm_id = ? AND tenant_id = ? AND kind = ? AND code = ?');
            $stmt->execute([Tenant::id(), $c['tenant_id'], $kind, $code]);
            return (bool) $stmt->fetchColumn();
        };
        if (!$known('account', $salesAccount)) throw new UserMessageException('Choose a sales account from the list (refresh from Xero first).');
        if (!$known('tax_rate', $taxType)) throw new UserMessageException('Choose a tax rate from the list (refresh from Xero first).');
        $put = Db::pdo()->prepare('INSERT INTO xero_setting (firm_id, tenant_id, name, value) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE value = VALUES(value)');
        $put->execute([Tenant::id(), $c['tenant_id'], 'sales_account', $salesAccount]);
        $put->execute([Tenant::id(), $c['tenant_id'], 'tax_type', $taxType]);
        Audit::log($userId, 'xero', 'mappings', 'save_mappings', null, ['sales_account' => $salesAccount, 'tax_type' => $taxType]);
    }

    // ---------- sending ----------
    // VAT on one line in cents, rounded half up, in whole-number arithmetic (the rate has 4 decimals).
    private static function lineTax(int $cents, int $basisPoints): int {
        $sign = $cents < 0 ? -1 : 1;
        return $sign * intdiv(2 * abs($cents) * $basisPoints + 10000, 20000);
    }

    private static function sastDate(string $iso): string {
        return \App\Core\Time::sastDate($iso); // the firm's own calendar day
    }

    /**
     * Xero invoice body. Quantity is always 1 and UnitAmount the line amount, so each line equals ours to the cent.
     * Xero rounds tax per line while we round on the invoice, so the difference is put on the largest taxed line
     * through TaxAmount: the Xero total then equals ours.
     */
    public static function buildPayload(array $invoice, array $lines, string $contactId, string $salesAccount, string $taxType): array {
        $bp = (int) round($invoice['vat_rate'] * 10000);
        $taxes = array_map(fn ($l) => self::lineTax($l['amount_cents'], $bp), $lines);
        $diff = $invoice['vat_cents'] - array_sum($taxes);
        if ($diff !== 0) {
            $target = -1;
            foreach ($lines as $i => $l) {
                if ($l['amount_cents'] > 0 && ($target < 0 || $l['amount_cents'] >= $lines[$target]['amount_cents'])) $target = $i;
            }
            if ($target >= 0) $taxes[$target] += $diff;
        }
        $date = self::sastDate($invoice['created_at']);
        $items = [];
        foreach ($lines as $i => $l) {
            $items[] = [
                'Description' => $l['description'], 'Quantity' => 1, 'UnitAmount' => $l['amount_cents'] / 100,
                'AccountCode' => $salesAccount, 'TaxType' => $taxType, 'TaxAmount' => $taxes[$i] / 100,
            ];
        }
        return [
            'Type' => 'ACCREC', 'Contact' => ['ContactID' => $contactId], 'InvoiceNumber' => $invoice['number'], 'Reference' => $invoice['period'],
            'Date' => $date, 'DueDate' => (new \DateTimeImmutable($date))->modify('+7 days')->format('Y-m-d'),
            'CurrencyCode' => 'ZAR', 'Status' => 'AUTHORISED', 'LineAmountTypes' => 'Exclusive', 'LineItems' => $items,
        ];
    }

    private static function saveSync(string $entity, string $localId, string $tenantId, string $status, ?string $xeroId = null, ?int $totalCents = null, ?string $error = null): void {
        Db::pdo()->prepare("INSERT INTO xero_sync (firm_id, entity, local_id, tenant_id, xero_id, xero_total, status, last_error, sent_at) VALUES (?,?,?,?,?,?,?,?,?)
                ON DUPLICATE KEY UPDATE xero_id = VALUES(xero_id), xero_total = VALUES(xero_total), status = VALUES(status), last_error = VALUES(last_error), sent_at = VALUES(sent_at)")
            ->execute([Tenant::id(), $entity, $localId, $tenantId, $xeroId, $totalCents === null ? null : Money::dec($totalCents), $status, $error === null ? null : mb_substr($error, 0, 500), Clock::utcStamp()]);
    }

    // The client's Xero contact: reuse a stored link, else look up by our id as ContactNumber, else create.
    private static function ensureContact(array $client, string $tenantId): string {
        $stmt = Db::pdo()->prepare("SELECT xero_id FROM xero_sync WHERE firm_id = ? AND entity = 'contact' AND local_id = ? AND tenant_id = ? AND status = 'sent'");
        $stmt->execute([Tenant::id(), $client['id'], $tenantId]);
        if ($linked = $stmt->fetchColumn()) return $linked;

        $where = rawurlencode('ContactNumber=="' . $client['id'] . '"');
        $found = self::call('GET', self::API . "/Contacts?where=$where")['Contacts'] ?? [];
        if (count($found) > 1) throw new UserMessageException("Several Xero contacts match {$client['name']}: resolve in Xero first.");
        $contactId = $found[0]['ContactID'] ?? null;
        if (!$contactId) {
            $contact = ['Name' => $client['name'], 'ContactNumber' => $client['id']];
            if ($client['email']) $contact['EmailAddress'] = $client['email'];
            if ($client['vat_number']) $contact['TaxNumber'] = $client['vat_number'];
            $made = self::call('POST', self::API . '/Contacts', ['Contacts' => [$contact]], true, ['Idempotency-Key: ' . hash('sha256', "contact:$tenantId:{$client['id']}")]);
            $contactId = $made['Contacts'][0]['ContactID'];
        }
        self::saveSync('contact', $client['id'], $tenantId, 'sent', $contactId);
        return $contactId;
    }

    private static function sendOne(array $invoice, string $tenantId, string $salesAccount, string $taxType): array {
        $full = \App\Modules\Billing\Billing::invoice($invoice['id']);
        $stmt = Db::pdo()->prepare('SELECT id, name, email, vat_number FROM client WHERE firm_id = ? AND id = ?');
        $stmt->execute([Tenant::id(), $full['client_id']]);
        $contactId = self::ensureContact($stmt->fetch(), $tenantId);

        // A lost reply must not create a duplicate: ask Xero first.
        $existing = (self::call('GET', self::API . '/Invoices?InvoiceNumbers=' . rawurlencode($full['number']))['Invoices'] ?? [])[0] ?? null;
        if ($existing && $existing['Status'] === 'VOIDED') {
            $message = 'That invoice number is voided in Xero and cannot be reused';
            self::saveSync('invoice', $full['id'], $tenantId, 'flagged', null, null, $message);
            return ['status' => 'flagged', 'message' => $message];
        }
        $sent = $existing;
        if (!$existing) {
            $payload = self::buildPayload($full, $full['lines'], $contactId, $salesAccount, $taxType);
            $key = hash('sha256', "invoice:$tenantId:{$full['id']}:{$full['total_cents']}");
            $sent = self::call('POST', self::API . '/Invoices', ['Invoices' => [$payload]], true, ["Idempotency-Key: $key"])['Invoices'][0];
        }
        $xeroCents = Money::cents($sent['Total']);
        if (abs($xeroCents - $full['total_cents']) > 1) {
            $message = 'Totals differ: ours ' . Money::dec($full['total_cents']) . ', Xero ' . $sent['Total'] . '. Check the tax mapping, then fix in Xero by hand';
            self::saveSync('invoice', $full['id'], $tenantId, 'flagged', $sent['InvoiceID'], $xeroCents, $message);
            return ['status' => 'flagged', 'message' => $message];
        }
        self::saveSync('invoice', $full['id'], $tenantId, 'sent', $sent['InvoiceID'], $xeroCents);
        return ['status' => 'sent', 'message' => $existing ? 'Already in Xero: linked' : 'Sent'];
    }

    // Sends up to 25 approved invoices that are not yet in Xero. Returns one result per invoice.
    public static function sendInvoices(string $userId): array {
        $c = self::requireReady();
        $salesAccount = self::setting($c['tenant_id'], 'sales_account');
        $taxType = self::setting($c['tenant_id'], 'tax_type');
        if ($salesAccount === '' || $taxType === '') throw new UserMessageException('Map the sales account and tax rate first.');
        $stmt = Db::pdo()->prepare("SELECT i.id, i.number FROM invoice i
            LEFT JOIN xero_sync x ON x.firm_id = i.firm_id AND x.entity = 'invoice' AND x.local_id = i.id AND x.tenant_id = ?
            WHERE i.firm_id = ? AND i.status = 'approved' AND (x.status IS NULL OR x.status = 'error') ORDER BY i.number LIMIT " . self::BATCH);
        $stmt->execute([$c['tenant_id'], Tenant::id()]);
        $results = [];
        foreach ($stmt->fetchAll() as $invoice) {
            try {
                $results[] = ['number' => $invoice['number']] + self::sendOne($invoice, $c['tenant_id'], $salesAccount, $taxType);
            } catch (UserMessageException $e) {
                self::saveSync('invoice', $invoice['id'], $c['tenant_id'], 'error', null, null, $e->getMessage());
                $results[] = ['number' => $invoice['number'], 'status' => 'error', 'message' => $e->getMessage()];
                if (self::connection()['status'] === 'needs_reconnect') break; // the rest cannot succeed
            }
        }
        Audit::log($userId, 'xero', $c['tenant_id'], 'send_invoices', null, ['results' => array_map(fn ($r) => "{$r['number']}: {$r['status']}", $results)]);
        return $results;
    }

    // Is this invoice already in Xero? Used to warn when it is voided here.
    public static function isInXero(string $invoiceId): bool {
        $stmt = Db::pdo()->prepare("SELECT 1 FROM xero_sync WHERE firm_id = ? AND entity = 'invoice' AND local_id = ? AND xero_id IS NOT NULL");
        $stmt->execute([Tenant::id(), $invoiceId]);
        return (bool) $stmt->fetchColumn();
    }

    public static function status(): array {
        $c = self::connection();
        $tenantId = $c['tenant_id'] ?? null;
        $ref = function (string $kind) use ($tenantId): array {
            if (!$tenantId) return [];
            $stmt = Db::pdo()->prepare('SELECT code, name, rate FROM xero_ref WHERE firm_id = ? AND tenant_id = ? AND kind = ? ORDER BY code');
            $stmt->execute([Tenant::id(), $tenantId, $kind]);
            return array_map(fn ($r) => ['code' => $r['code'], 'name' => $r['name'], 'rate' => $r['rate'] === null ? null : (float) $r['rate']], $stmt->fetchAll());
        };
        return [
            'configured' => self::configured(), 'consent_version' => self::CONSENT_VERSION, 'consented' => self::hasConsent(),
            'status' => $c['status'] ?? 'disconnected', 'tenant_id' => $tenantId, 'tenant_name' => $c['tenant_name'] ?? null,
            'last_error' => $c['last_error'] ?? null, 'accounts' => $ref('account'), 'tax_rates' => $ref('tax_rate'),
            'mappings' => $tenantId ? ['sales_account' => self::setting($tenantId, 'sales_account'), 'tax_type' => self::setting($tenantId, 'tax_type')] : new \stdClass(),
            'redirect_uri' => self::cfg('XERO_REDIRECT_URI') ?: null,
        ];
    }
}
