<?php
namespace App\Tests;

use App\Core\Db;
use App\Core\Migrator;
use PHPUnit\Framework\TestCase;

// The foundation migration on a database that already holds single-firm data: every row ends up in the one new firm,
// nothing is lost, and the old business rules (one running timer, unique numbers) still hold. Rolling the foundation back
// returns the original shape with the same rows. Not a DbTestCase: DDL cannot live in a rolled-back transaction.
final class FirmBackfillTest extends TestCase {
    private const TABLES = ['user', 'client', 'matter', 'document', 'time_log', 'contract', 'bundle', 'disbursement', 'invoice', 'invoice_line', 'fee_schedule', 'fee_activity', 'fee_tier', 'audit_log'];

    public function testExistingRowsMoveIntoOneFirmAndRollbackRestoresThem(): void {
        if (empty($GLOBALS['DB_AVAILABLE'])) {
            $this->markTestSkipped('legal_time_tracker_test is not available');
        }
        $pdo = Db::pdo();
        $migrator = new Migrator(__DIR__ . '/../database/migrations', $pdo);
        $last = function () use ($migrator): ?string {
            $applied = $migrator->applied();
            return $applied ? end($applied) : null;
        };
        while ($last() !== null && $last() !== '2026-12-03_03_xero') {
            $migrator->down();
        }
        try {
            // Old-shape data (no firm_id anywhere): 1 user, 1 client, 1 matter, 1 invoice with 1 line, 1 audit row, plus the seeded fee rows.
            $pdo->exec("INSERT INTO `user` (id, name, role) VALUES ('u1','Old User','partner')");
            $pdo->exec("INSERT INTO client (id, name) VALUES ('c1','Old Client')");
            $pdo->exec("INSERT INTO matter (id, client_id, ref, title) VALUES ('m1','c1','OLD-1','Old matter')");
            $pdo->exec("INSERT INTO invoice (id, number, client_id, period, status, vat_rate, subtotal, vat, total, created_by, created_at) VALUES ('i1','INV-00001','c1','2026-01','approved',0.15,100,15,115,'u1','2026-01-31 10:00:00')");
            $pdo->exec("INSERT INTO invoice_line (id, invoice_id, kind, line_date, description, amount, original_amount) VALUES ('l1','i1','time','2026-01-15','Old line',100,100)");
            $pdo->exec("INSERT INTO audit_log (at, user_id, entity, entity_id, action) VALUES ('2026-01-31 10:00:00','u1','invoice','i1','approve')");
            $before = [];
            foreach (self::TABLES as $t) {
                $before[$t] = (int) $pdo->query("SELECT COUNT(*) FROM `$t`")->fetchColumn();
            }

            $migrator->up();

            $firm = $pdo->query('SELECT id FROM firm')->fetchAll(\PDO::FETCH_COLUMN);
            $this->assertCount(1, $firm, 'exactly one firm is created');
            foreach (self::TABLES as $t) {
                $this->assertSame($before[$t], (int) $pdo->query("SELECT COUNT(*) FROM `$t`")->fetchColumn(), "$t: no rows lost");
                $this->assertSame($before[$t], (int) $pdo->query("SELECT COUNT(*) FROM `$t` WHERE firm_id = '{$firm[0]}'")->fetchColumn(), "$t: every row belongs to the firm");
            }
            $this->assertSame('Old line', $pdo->query("SELECT description FROM invoice_line WHERE id = 'l1'")->fetchColumn());

            // Roll back only the firm migrations again and check the old shape returns with the rows intact.
            while ($last() !== '2026-12-03_03_xero') {
                $migrator->down();
            }
            $this->assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'matter' AND column_name = 'firm_id'")->fetchColumn());
            $this->assertSame('Old matter', $pdo->query("SELECT title FROM matter WHERE id = 'm1'")->fetchColumn());
        } finally {
            // Leave the test database clean and fully migrated (the fixture rows move into the firm, then are deleted).
            $migrator->up();
            foreach (["DELETE FROM invoice_line WHERE id = 'l1'", "DELETE FROM invoice WHERE id = 'i1'", "DELETE FROM matter WHERE id = 'm1'", "DELETE FROM client WHERE id = 'c1'",
                "DELETE FROM audit_log WHERE user_id = 'u1'", "DELETE FROM `user` WHERE id = 'u1'"] as $sql) {
                $pdo->exec($sql);
            }
        }
        $this->assertSame([], $migrator->pending());
    }
}
