<?php
// Health checks for a cron job or monitoring agent (every 5 minutes): php scripts/monitor.php
// Prints one line per check (OK / WARN / FAIL) and exits 1 on any FAIL. If ALERT_WEBHOOK_URL is set, FAIL and WARN lines are posted
// there as JSON {"text": "..."} (a chat webhook). The message holds no client or firm names, only counts and check names.
require __DIR__ . '/../vendor/autoload.php';

use App\Core\Audit;
use App\Core\Db;
use App\Core\Env;
use App\Core\Http;
use App\Core\Migrator;
use App\Core\Tenant;

Env::load(__DIR__ . '/../.env');
$lines = [];
$failed = false;
$report = function (string $level, string $text) use (&$lines, &$failed) {
    $lines[] = "$level  $text";
    $failed = $failed || $level === 'FAIL';
};
$root = Env::get('STORAGE_PATH') ?: __DIR__ . '/../storage';

try {
    $pdo = Db::pdo();
    $report('OK', 'database reachable');
    $pending = (new Migrator(__DIR__ . '/../database/migrations', $pdo))->pending();
    $report($pending ? 'FAIL' : 'OK', $pending ? count($pending) . ' migration(s) pending' : 'migrations up to date');

    // Every firm's audit chain.
    $broken = 0;
    $firms = $pdo->query('SELECT id FROM firm')->fetchAll(PDO::FETCH_COLUMN);
    foreach ($firms as $id) {
        Tenant::set($id);
        $broken += Audit::verify()['ok'] ? 0 : 1;
    }
    Tenant::clear();
    $report($broken ? 'FAIL' : 'OK', $broken ? "$broken firm(s) have a broken audit chain" : 'audit chains intact for ' . count($firms) . ' firm(s)');

    // A burst of failed sign-ins (all firms, counts only).
    $fails = (int) $pdo->query("SELECT COUNT(*) FROM audit_log WHERE action = 'login_failed' AND at > UTC_TIMESTAMP() - INTERVAL 1 HOUR")->fetchColumn(); // firm-scope-ok: platform-wide count
    $report($fails > 50 ? 'WARN' : 'OK', "$fails failed sign-ins in the last hour");
} catch (Throwable $e) {
    $report('FAIL', 'database check failed: ' . get_class($e));
}

$backups = glob("$root/backups/*.sql") ?: [];
$age = $backups ? (time() - max(array_map('filemtime', $backups))) / 3600 : INF;
$report($age > 26 ? 'FAIL' : 'OK', $backups ? sprintf('newest backup is %.1f hours old', $age) : 'no backup found');

$free = @disk_free_space($root);
$total = @disk_total_space($root);
if ($free !== false && $total) {
    $pct = 100 * $free / $total;
    $report($pct < 10 ? 'FAIL' : ($pct < 20 ? 'WARN' : 'OK'), sprintf('%.0f%% disk free for documents and backups', $pct));
}

$log = Env::get('LOG_FILE') ?: __DIR__ . '/../logs/app.log';
if (is_file($log)) {
    $recent = 0;
    foreach (array_slice(file($log) ?: [], -2000) as $line) {
        if (preg_match('/^\[(\S+)\]/', $line, $m) && strtotime($m[1]) > time() - 3600) {
            $recent++;
        }
    }
    $report($recent > 20 ? 'WARN' : 'OK', "$recent application errors in the last hour");
}

if (Env::get('APP_ENV') === 'production') {
    $problems = App\Core\Preflight::problems();
    $report($problems ? 'FAIL' : 'OK', $problems ? 'pre-flight: ' . count($problems) . ' problem(s) (run scripts/preflight.php)' : 'pre-flight passes');
}

echo implode("\n", $lines), "\n";
$bad = array_values(array_filter($lines, fn ($l) => !str_starts_with($l, 'OK')));
if ($bad && ($url = Env::get('ALERT_WEBHOOK_URL'))) {
    try {
        Http::request('POST', $url, ['Content-Type: application/json'], json_encode(['text' => "Legal Time Tracker monitor:\n" . implode("\n", $bad)]));
    } catch (Throwable $e) {
        fwrite(STDERR, "Could not send the alert\n");
    }
}
exit($failed ? 1 : 0);
