<?php
namespace App\Tests;

use App\Core\Db;
use App\Core\Migrator;
use PHPUnit\Framework\TestCase;

// Every migration has a rollback that really undoes it, and can be applied again. Runs on the test database only,
// and leaves it fully migrated. Not a DbTestCase: DDL cannot sit inside a rolled-back transaction.
class MigrationsTest extends TestCase {
    public function testEveryMigrationRollsBackAndReapplies(): void {
        if (empty($GLOBALS['DB_AVAILABLE'])) {
            $this->markTestSkipped('legal_time_tracker_test is not available');
        }
        $pdo = Db::pdo();
        $migrator = new Migrator(__DIR__ . '/../database/migrations', $pdo);
        $tables = fn () => $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name <> 'migrations'")->fetchColumn();

        $this->assertGreaterThan(0, (int) $tables());
        try {
            while ($migrator->down() !== null) {
            }
            $this->assertSame(0, (int) $tables(), 'rolling every migration back leaves no tables');
        } finally {
            $migrator->up();
        }
        $this->assertGreaterThan(0, (int) $tables());
        $this->assertSame([], $migrator->pending());
    }
}
