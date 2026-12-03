<?php
namespace App\Modules\Tracker;

use App\Core\ApiException;
use App\Core\Audit;
use App\Core\Clock;
use App\Core\Db;
use App\Core\Secrets;
use App\Core\Tenant;
use App\Core\Precedent\Google;
use App\Core\Precedent\Microsoft;
use App\Core\Precedent\Provider;

// The firm's precedent banks (templates and clauses) in Microsoft 365 or Google Drive. Read-only and confined to one
// root folder per provider. Files are streamed to the viewer and never stored here; a time log keeps only a reference.
class Precedents {
    public const MAX_PDF_BYTES = 20 * 1024 * 1024;
    private const LABELS = ['microsoft' => 'OneDrive / SharePoint', 'google' => 'Google Drive'];

    // Tests set this to supply fake providers.
    public static ?array $providers = null;

    public static function provider(string $name): Provider {
        self::$providers ??= ['microsoft' => new Microsoft(), 'google' => new Google()];
        return self::$providers[$name] ?? throw ApiException::bad('Unknown precedent source');
    }

    private static function rootRow(string $provider): ?array {
        $stmt = Db::pdo()->prepare('SELECT * FROM precedent_source WHERE firm_id = ? AND provider = ?');
        $stmt->execute([Tenant::id(), $provider]);
        return $stmt->fetch() ?: null;
    }

    // Returns the provider and its root, or tells the user what is missing.
    private static function connected(string $name): array {
        $provider = self::provider($name);
        if (!$provider->configured()) {
            throw ApiException::bad(self::LABELS[$name] . ' is not connected for this firm yet. A partner can add the credentials under Settings > Precedents.');
        }
        $root = self::rootRow($name) ?: throw ApiException::bad('No precedent folder has been chosen for ' . self::LABELS[$name] . ' yet. A partner can set it under Settings > Precedents.');
        return [$provider, $root];
    }

    private static function guard(Provider $provider, array $root, string $itemId): void {
        if ($itemId === '' || !$provider->isUnder($root, $itemId)) {
            throw ApiException::forbidden('That item is outside the precedent folder');
        }
    }

    public static function status(): array {
        $out = [];
        foreach (self::LABELS as $name => $label) {
            $provider = self::provider($name);
            $root = self::rootRow($name);
            $out[] = [
                'provider' => $name, 'label' => $label, 'configured' => $provider->configured(),
                'root_name' => $root['root_name'] ?? null, 'connected' => $provider->configured() && $root !== null,
                'share_with' => $provider instanceof Google ? $provider->serviceEmail() : null,
            ];
        }
        return $out;
    }

    // A partner pastes the firm's own drive credentials. They are validated, encrypted per firm, and never shown again.
    // Changing them clears the chosen root folder, because the old folder belongs to the old account.
    public static function saveCredentials(string $userId, string $name, array $f): void {
        if ($name === 'microsoft') {
            $tenant = trim((string) ($f['tenant_id'] ?? ''));
            $client = trim((string) ($f['client_id'] ?? ''));
            $secret = trim((string) ($f['client_secret'] ?? ''));
            if (!preg_match('/^[A-Za-z0-9.-]{3,100}$/', $tenant) || !preg_match('/^[A-Za-z0-9-]{8,60}$/', $client) || strlen($secret) < 8 || strlen($secret) > 300) {
                throw ApiException::bad('Enter the Microsoft tenant id, client id and client secret from the Azure app registration');
            }
            $values = ['ms_tenant_id' => $tenant, 'ms_client_id' => $client, 'ms_client_secret' => $secret];
        } elseif ($name === 'google') {
            $key = json_decode((string) ($f['service_account_json'] ?? ''), true);
            $valid = is_array($key) && ($key['type'] ?? '') === 'service_account' && !empty($key['client_email']) && !empty($key['private_key'])
                && openssl_pkey_get_private($key['private_key']) !== false;
            if (!$valid) {
                throw ApiException::bad('Paste the whole service account JSON key file from Google Cloud');
            }
            $values = ['google_sa_key' => json_encode(['type' => 'service_account', 'client_email' => $key['client_email'], 'private_key' => $key['private_key']])];
        } else {
            throw ApiException::bad('Unknown precedent source');
        }
        Db::transaction(function () use ($values, $name, $userId) {
            foreach ($values as $secretName => $value) {
                Secrets::put($secretName, $value, $userId);
            }
            Db::pdo()->prepare('DELETE FROM precedent_source WHERE firm_id = ? AND provider = ?')->execute([Tenant::id(), $name]);
        });
        Audit::log($userId, 'precedent_source', $name, 'save_credentials', null, ['provider' => $name]); // the values themselves are never logged
    }

    public static function removeCredentials(string $userId, string $name): void {
        $names = ['microsoft' => ['ms_tenant_id', 'ms_client_id', 'ms_client_secret'], 'google' => ['google_sa_key']][$name] ?? throw ApiException::bad('Unknown precedent source');
        Db::transaction(function () use ($names, $name) {
            foreach ($names as $secretName) {
                Secrets::delete($secretName);
            }
            Db::pdo()->prepare('DELETE FROM precedent_source WHERE firm_id = ? AND provider = ?')->execute([Tenant::id(), $name]);
        });
        Audit::log($userId, 'precedent_source', $name, 'remove_credentials');
    }

    public static function setRoot(string $userId, string $name, string $link, string $reason): array {
        $provider = self::provider($name);
        if (!$provider->configured()) {
            throw ApiException::bad(self::LABELS[$name] . ' is not connected for this firm yet. Add the credentials first.');
        }
        $reason = Logs::needText($reason, 'Reason');
        $r = $provider->resolveRoot(trim($link));
        $before = self::rootRow($name);
        Db::pdo()->prepare('REPLACE INTO precedent_source (firm_id, provider, drive_id, root_id, root_name, root_path, set_by, set_at) VALUES (?,?,?,?,?,?,?,?)')
            ->execute([Tenant::id(), $name, $r['drive_id'], $r['id'], $r['name'], $r['path'], $userId, Clock::utcStamp()]);
        Audit::log($userId, 'precedent_source', $name, 'set_root', $before ? ['root_name' => $before['root_name']] : null, ['root_name' => $r['name']], $reason);
        return ['provider' => $name, 'root_name' => $r['name']];
    }

    // Lists a folder (the root when $folderId is empty).
    public static function browse(string $name, string $folderId): array {
        [$provider, $root] = self::connected($name);
        $folderId = $folderId === '' ? $root['root_id'] : $folderId;
        self::guard($provider, $root, $folderId);
        return ['folder_id' => $folderId, 'is_root' => $folderId === $root['root_id'], 'root_name' => $root['root_name'], 'items' => $provider->children($root, $folderId)];
    }

    public static function file(string $userId, string $name, string $itemId): string {
        [$provider, $root] = self::connected($name);
        self::guard($provider, $root, $itemId);
        $item = $provider->item($root, $itemId);
        $bytes = $provider->pdf($root, $itemId);
        if (strlen($bytes) > self::MAX_PDF_BYTES) {
            throw new ApiException(413, 'This file is too large to preview (20 MB limit)');
        }
        if (substr($bytes, 0, 5) !== '%PDF-') {
            throw ApiException::bad('This file could not be turned into a PDF for preview');
        }
        Audit::log($userId, 'precedent', $itemId, 'open', null, ['provider' => $name, 'title' => $item['name']]);
        return $bytes;
    }

    // For a time log: confirms the item is inside the root and returns the reference to store (title comes from the provider, not the browser).
    public static function reference(string $name, string $itemId): array {
        [$provider, $root] = self::connected($name);
        self::guard($provider, $root, $itemId);
        $item = $provider->item($root, $itemId);
        if ($item['folder']) {
            throw ApiException::bad('Choose a file, not a folder');
        }
        return ['precedent_provider' => $name, 'precedent_item_id' => $itemId, 'precedent_title' => mb_substr($item['name'], 0, 190)];
    }
}
