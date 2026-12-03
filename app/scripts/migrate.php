<?php
// Usage: php scripts/migrate.php status|up|down
// down rolls back only the newest applied migration.
// Before running `up` or `down` against any database that holds real data,
// confirm a current backup exists and say which one (global data-custody rule).
require __DIR__ . '/../vendor/autoload.php';

use App\Core\Db;
use App\Core\Env;
use App\Core\Migrator;

Env::load(__DIR__ . '/../.env');
$cmd = $argv[1] ?? 'status';
$m = new Migrator(__DIR__ . '/../database/migrations', Db::pdo());

if ($cmd === 'status') {
    echo "Applied: " . count($m->applied()) . "\nPending:\n";
    foreach ($m->pending() as $name) {
        echo "  $name\n";
    }
} elseif ($cmd === 'up') {
    foreach ($m->up() as $name) {
        echo "applied $name\n";
    }
} elseif ($cmd === 'down') {
    // Data custody: refuse to roll back without a dump from the last hour (e2e reseed sets SKIP_BACKUP_CHECK=1).
    $dumps = glob(__DIR__ . '/../storage/backups/*.sql') ?: [];
    $newest = $dumps ? max(array_map('filemtime', $dumps)) : 0;
    if (getenv('SKIP_BACKUP_CHECK') !== '1' && time() - $newest > 3600) {
        fwrite(STDERR, "No backup from the last hour. Run scripts/backup.sh first.\n");
        exit(1);
    }
    $name = $m->down();
    echo $name ? "rolled back $name\n" : "nothing to roll back\n";
} else {
    fwrite(STDERR, "Unknown command: $cmd\n");
    exit(1);
}
