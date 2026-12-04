<?php
// Rebuilds the public demo from nothing: drops every table, migrates, seeds invented data, names the firm.
// Only runs when DEMO_INSTANCE=1 (nightly cron). Usage: php scripts/demo-reset.php
require __DIR__ . '/../vendor/autoload.php';

use App\Core\Db;
use App\Core\Env;

Env::load(__DIR__ . '/../.env');
if (Env::get('DEMO_INSTANCE') !== '1') {
    fwrite(STDERR, "Refusing: this is not a demo instance (DEMO_INSTANCE=1 is not set).\n");
    exit(1);
}
$pdo = Db::pdo();
$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
foreach ($pdo->query('SHOW FULL TABLES WHERE Table_type = "BASE TABLE"')->fetchAll(PDO::FETCH_COLUMN) as $table) {
    $pdo->exec("DROP TABLE `$table`");
}
$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
$storage = Env::get('STORAGE_PATH') ?: __DIR__ . '/../storage';
foreach (glob("$storage/????????-????-????-????-????????????", GLOB_ONLYDIR) ?: [] as $firmDir) { // one folder per firm id; backups are left alone
    passthru('rm -rf ' . escapeshellarg($firmDir));
}
foreach (['migrate.php up', 'seed.php', 'demo-history.php'] as $script) {
    passthru('php ' . escapeshellarg(__DIR__ . '/' . explode(' ', $script)[0]) . ' ' . (explode(' ', $script)[1] ?? ''), $code);
    if ($code !== 0) exit($code);
}
$slug = Env::get('DEMO_FIRM_SLUG') ?: 'demo';
$pdo->prepare("UPDATE firm SET slug = ?, name = 'Demo Attorneys' WHERE slug = 'demo'")->execute([$slug]);
echo "Demo rebuilt; firm slug: $slug\n";
