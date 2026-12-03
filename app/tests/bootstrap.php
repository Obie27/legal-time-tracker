<?php
// Test bootstrap. Database tests always run against legal_time_tracker_test, never the working database.
require __DIR__ . '/../vendor/autoload.php';

use App\Core\Db;
use App\Core\Env;
use App\Core\Migrator;

Env::load(__DIR__ . '/../.env');
Env::set('DB_NAME', 'legal_time_tracker_test');
Env::set('LOG_FILE', sys_get_temp_dir() . '/ltt_test.log');
// Test uploads go to a throwaway folder, never the real storage.
Env::set('STORAGE_PATH', sys_get_temp_dir() . '/ltt_test_storage');
Env::set('APP_MASTER_KEY', 'test-master-key-test-master-key-1234');
date_default_timezone_set('Africa/Johannesburg');

$GLOBALS['DB_AVAILABLE'] = false;
try {
    (new Migrator(__DIR__ . '/../database/migrations', Db::pdo()))->up();
    $GLOBALS['DB_AVAILABLE'] = true;
} catch (Throwable $e) {
    fwrite(STDERR, "Database tests will be skipped: could not prepare legal_time_tracker_test.\n");
}
