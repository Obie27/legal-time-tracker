<?php
namespace App\Modules\Firms;

use App\Core\ApiException;
use App\Core\Audit;
use App\Core\Db;
use App\Core\Env;
use App\Core\Tenant;

// A firm's data leaving the platform: a full export (the firm's right to its own data) and a verified hard delete.
class FirmData {
    // Child tables first, so deleting in this order never breaks a foreign key. `firm` itself goes last.
    const DELETE_ORDER = ['xero_sync', 'xero_ref', 'xero_setting', 'xero_oauth_state', 'xero_consent', 'xero_connection', 'precedent_source', 'support_grant', 'sso_state',
        'session', 'firm_secret', 'audit_log', 'time_log', 'disbursement', 'invoice_line', 'contract', 'document', 'bundle', 'invoice', 'matter', 'client',
        'fee_tier', 'fee_activity', 'fee_schedule', 'user'];
    // Never exported: sessions and anything secret (the firm re-enters its own credentials on a new system).
    const NOT_EXPORTED = ['session', 'firm_secret', 'sso_state', 'xero_oauth_state'];
    // Columns left out of an export: password hashes, encrypted tokens, the SSO subject link.
    const HIDDEN_COLUMNS = ['password_hash', 'access_enc', 'refresh_enc', 'sso_subject'];

    private static function storageRoot(): string {
        return (Env::get('STORAGE_PATH') ?: __DIR__ . '/../../storage') . '/' . Tenant::id();
    }

    // Builds a zip of every table (as JSON) and every stored file for the current firm. Returns the file path; the caller sends and deletes it.
    public static function export(string $userId): string {
        $zip = new \ZipArchive();
        $dir = (Env::get('STORAGE_PATH') ?: __DIR__ . '/../../storage') . '/exports';
        if (!is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        $path = $dir . '/' . Tenant::id() . '-' . bin2hex(random_bytes(4)) . '.zip';
        if ($zip->open($path, \ZipArchive::CREATE) !== true) {
            throw new \RuntimeException('Could not create the export file');
        }
        $counts = [];
        foreach (array_diff(array_reverse(self::DELETE_ORDER), self::NOT_EXPORTED) as $table) {
            $stmt = Db::pdo()->prepare("SELECT * FROM `$table` WHERE firm_id = ?");
            $stmt->execute([Tenant::id()]);
            $rows = array_map(fn ($r) => array_diff_key($r, array_flip(self::HIDDEN_COLUMNS)), $stmt->fetchAll());
            $counts[$table] = count($rows);
            $zip->addFromString("$table.json", json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        }
        $root = self::storageRoot();
        if (is_dir($root)) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
                $zip->addFile($file->getPathname(), 'files/' . substr($file->getPathname(), strlen($root) + 1));
            }
        }
        $zip->addFromString('README.txt', "Export of all firm data. JSON files hold one table each; files/ holds uploaded documents.\nPasswords, tokens and stored credentials are not included.\n");
        $zip->close();
        chmod($path, 0600);
        Audit::log($userId, 'firm', Tenant::id(), 'export', null, $counts);
        return $path;
    }

    // Permanently deletes a firm. The caller (operator) must type the firm's slug. Afterwards every table is counted again for the firm
    // and the folder checked, and the report says whether anything is left.
    public static function deleteFirm(string $operatorId, string $firmId, string $confirmSlug): array {
        $firm = Firms::find($firmId) ?: throw ApiException::notFound('Firm not found');
        if ($confirmSlug !== $firm['slug']) {
            throw ApiException::bad('Type the firm\'s web address name exactly to confirm');
        }
        Tenant::set($firmId);
        try {
            $deleted = [];
            Db::transaction(function () use ($firmId, &$deleted) {
                foreach (self::DELETE_ORDER as $table) {
                    $stmt = Db::pdo()->prepare("DELETE FROM `$table` WHERE firm_id = ?");
                    $stmt->execute([$firmId]);
                    $deleted[$table] = $stmt->rowCount();
                }
                Db::pdo()->prepare('DELETE FROM firm WHERE id = ?')->execute([$firmId]);
            });
            $root = self::storageRoot();
            if (is_dir($root)) {
                foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
                    $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
                }
                rmdir($root);
            }
            // Verify: nothing carrying this firm id remains anywhere.
            $left = 0;
            foreach (array_merge(self::DELETE_ORDER, ['firm']) as $table) {
                $col = $table === 'firm' ? 'id' : 'firm_id';
                $stmt = Db::pdo()->prepare("SELECT COUNT(*) FROM `$table` WHERE $col = ?");
                $stmt->execute([$firmId]);
                $left += (int) $stmt->fetchColumn();
            }
            $left += is_dir($root) ? 1 : 0;
            error_log("PLATFORM: operator $operatorId deleted firm {$firm['slug']} ($firmId); rows left: $left; deleted: " . json_encode($deleted));
            return ['deleted' => $deleted, 'rows_left' => $left, 'verified' => $left === 0];
        } finally {
            Tenant::clear();
        }
    }
}
