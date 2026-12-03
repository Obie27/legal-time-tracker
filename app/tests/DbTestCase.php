<?php
namespace App\Tests;

use App\Core\ApiException;
use App\Core\Clock;
use App\Core\Db;
use App\Core\Secrets;
use App\Core\Tenant;
use App\Core\Uuid;
use App\Modules\Fees\Fees;
use App\Modules\Tracker\Logs;
use PHPUnit\Framework\TestCase;

// Each test runs inside a transaction that is rolled back, so tests leave no data behind.
abstract class DbTestCase extends TestCase {
    protected string $firmId = '';

    // Every test gets its own firm with the default fee schedule, and acts as that firm.
    protected function makeFirm(string $name = 'Test firm'): string {
        $id = Uuid::v4();
        Db::pdo()->prepare('INSERT INTO firm (id, slug, name, seat_limit, created_at) VALUES (?,?,?,?,?)')->execute([$id, 't' . substr(str_replace('-', '', $id), 0, 12), $name, 50, '2026-01-01 00:00:00']);
        Fees::seedDefaults($id);
        return $id;
    }

    protected function setUp(): void {
        if (empty($GLOBALS['DB_AVAILABLE'])) {
            $this->markTestSkipped('legal_time_tracker_test is not available');
        }
        Db::pdo()->beginTransaction();
        Clock::$now = null;
        Secrets::forget();
        $this->firmId = $this->makeFirm();
        Tenant::set($this->firmId);
    }

    protected function tearDown(): void {
        // A statement that commits (DDL such as CREATE TABLE) would leave this test's data behind.
        $leaked = !Db::pdo()->inTransaction();
        if (Db::pdo()->inTransaction()) {
            Db::pdo()->rollBack();
        }
        Clock::$now = null;
        Tenant::clear();
        if ($leaked) {
            $this->fail('This test committed its data (a DDL statement ends the transaction). Do not run CREATE/DROP/ALTER inside a database test.');
        }
    }

    protected function makeUser(string $role = 'fee_earner', string $name = 'Test User'): array {
        $id = Uuid::v4();
        Db::pdo()->prepare('INSERT INTO `user` (firm_id, id, name, role) VALUES (?,?,?,?)')->execute([Tenant::id(), $id, $name, $role]);
        return ['id' => $id, 'name' => $name, 'role' => $role];
    }

    // A client with one matter. Returns the matter id.
    protected function makeMatter(string $ref = 'M-1'): string {
        $client = Uuid::v4();
        $matter = Uuid::v4();
        Db::pdo()->prepare('INSERT INTO client (firm_id, id, name) VALUES (?,?,?)')->execute([Tenant::id(), $client, 'Acme ' . $ref]);
        Db::pdo()->prepare('INSERT INTO matter (firm_id, id, client_id, ref, title) VALUES (?,?,?,?,?)')->execute([Tenant::id(), $matter, $client, $ref, 'Test matter']);
        return $matter;
    }

    protected function clientOf(string $matterId): string {
        $stmt = Db::pdo()->prepare('SELECT client_id FROM matter WHERE id = ?');
        $stmt->execute([$matterId]);
        return $stmt->fetchColumn();
    }

    // A 30 minute consultation on 15 January 2026 unless told otherwise.
    protected function manual(array $user, string $matterId, array $extra = []): array {
        return Logs::addManual($user, $extra + [
            'matter_id' => $matterId, 'activity' => 'consultation', 'started_at' => '2026-01-15T08:00:00+02:00', 'minutes' => 30, 'reason' => 'Call not timed',
        ]);
    }

    protected function assertApiStatus(int $status, callable $fn): ApiException {
        try {
            $fn();
        } catch (ApiException $e) {
            $this->assertSame($status, $e->status, 'API status for: ' . $e->getMessage());
            return $e;
        }
        $this->fail("Expected an ApiException with status $status");
    }
}
