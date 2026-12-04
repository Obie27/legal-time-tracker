<?php
namespace App\Core;

// The checks a real server must pass before it serves anyone. index.php runs them when APP_ENV=production and answers 503
// (logging the reasons) until the list is empty; `php scripts/preflight.php` prints the same list.
class Preflight {
    // The same list, remembered for 60 seconds so the checks do not run on every request.
    public static function cachedProblems(): array {
        $file = sys_get_temp_dir() . '/ltt_preflight_' . md5(__DIR__) . '.json';
        if (is_file($file) && time() - filemtime($file) < 60) {
            return json_decode((string) file_get_contents($file), true) ?: [];
        }
        $problems = self::problems();
        file_put_contents($file, json_encode($problems));
        return $problems;
    }

    public static function problems(): array {
        $p = [];
        // A public portfolio demo (DEMO_INSTANCE=1) holds only invented data and has no operator; every other check still applies.
        $demo = Env::get('DEMO_INSTANCE') === '1';
        $url = (string) Env::get('APP_URL', '');
        if (!str_starts_with($url, 'https://')) $p[] = 'APP_URL must start with https://';
        if (!Env::get('APP_DOMAIN')) $p[] = 'APP_DOMAIN is not set (firms are reached at <name>.APP_DOMAIN)';
        if (!Secrets::masterKeyOk()) $p[] = 'APP_MASTER_KEY is missing or shorter than 32 characters';
        if (!Env::get('DB_PASS')) $p[] = 'DB_PASS is empty';
        if (Env::get('DEFAULT_FIRM_SLUG')) $p[] = 'DEFAULT_FIRM_SLUG must not be set on a real server';
        try {
            $pdo = Db::pdo();
            if (!$demo && $pdo->query("SELECT COUNT(*) FROM `user` WHERE username LIKE 'demo\\_%'")->fetchColumn() > 0) { // firm-scope-ok: server-wide check
                $p[] = 'Demo accounts (demo_*) exist: use a database without demo data';
            }
            if (!$demo && (int) $pdo->query('SELECT COUNT(*) FROM operator')->fetchColumn() === 0) {
                $p[] = 'No platform operator exists: run scripts/operator-create.php';
            }
            if ((new Migrator(__DIR__ . '/../database/migrations', $pdo))->pending()) {
                $p[] = 'Database migrations are pending: run scripts/migrate.php up';
            }
        } catch (\Throwable $e) {
            $p[] = 'The database cannot be reached';
        }
        if (Convert::soffice() && !Env::get('CONVERT_DOCKER_IMAGE') && Env::get('CONVERT_UNSANDBOXED_OK') !== '1') {
            $p[] = 'Word conversion is not sandboxed: set CONVERT_DOCKER_IMAGE (or CONVERT_UNSANDBOXED_OK=1 to accept the risk)';
        }
        $backups = glob((Env::get('STORAGE_PATH') ?: __DIR__ . '/../storage') . '/backups/*.sql') ?: [];
        $backups = array_filter($backups, fn($f) => filesize($f) > 0); // an empty file is a failed dump, not a backup
        $newest = $backups ? max(array_map('filemtime', $backups)) : 0;
        if (time() - $newest > 26 * 3600) $p[] = 'No database backup from the last 26 hours';
        return $p;
    }
}
