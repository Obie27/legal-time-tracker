<?php
namespace App\Tests;

use App\Core\Clock;
use App\Core\Db;
use App\Core\Uuid;
use App\Modules\Tracker\Directory;
use App\Modules\Tracker\Logs;
use App\Modules\Tracker\Timer;

class TrackerTest extends DbTestCase {
    private function at(string $time): void {
        Clock::$now = new \DateTimeImmutable("2026-01-15 $time", new \DateTimeZone('UTC'));
    }

    public function testOnlyOneTimerAtATimeAndStopStoresTheDuration(): void {
        $user = $this->makeUser();
        $matter = $this->makeMatter();
        $this->at('08:00:00');
        Timer::start($user, ['matter_id' => $matter, 'activity' => 'consultation']);
        $second = $this->assertApiStatus(409, fn () => Timer::start($user, ['matter_id' => $matter, 'activity' => 'research']));
        $this->assertArrayHasKey('running', $second->extra);

        $this->at('08:25:30');
        $this->assertTrue(Timer::heartbeat($user)['running']);
        $log = Timer::stop($user, ['words' => null]);
        $this->assertSame(25 * 60 + 30, $log['duration_seconds']);
        $this->assertNull(Timer::current($user)['log']);
    }

    public function testTheDatabaseItselfRefusesASecondRunningTimer(): void {
        $user = $this->makeUser();
        $matter = $this->makeMatter();
        $insert = fn () => Db::pdo()->prepare("INSERT INTO time_log (firm_id, id, user_id, matter_id, activity, started_at, source) VALUES (?,?,?,?,'consultation','2026-01-15 08:00:00','timer')")
            ->execute([$this->firmId, Uuid::v4(), $user['id'], $matter]);
        $insert();
        $this->expectException(\PDOException::class);
        $insert();
    }

    public function testStopAtClampsBetweenStartAndNow(): void {
        $user = $this->makeUser();
        $matter = $this->makeMatter();
        $this->at('08:00:00');
        Timer::start($user, ['matter_id' => $matter, 'activity' => 'consultation']);
        $this->at('08:30:00');
        $log = Timer::stop($user, ['at' => '2000-01-01T00:00:00Z', 'stop_reason' => 'idle']);
        $this->assertSame(0, $log['duration_seconds'], 'an earlier "stop at" is clamped to the start, never negative');

        $this->at('09:00:00');
        Timer::start($user, ['matter_id' => $matter, 'activity' => 'consultation']);
        $this->at('09:10:00');
        $log = Timer::stop($user, ['at' => '2030-01-01T00:00:00Z']);
        $this->assertSame(600, $log['duration_seconds'], 'a later "stop at" is clamped to now');
    }

    public function testIdleTimeCanBeRemovedByStoppingAtTheLastActivity(): void {
        $user = $this->makeUser();
        $matter = $this->makeMatter();
        $this->at('08:00:00');
        Timer::start($user, ['matter_id' => $matter, 'activity' => 'consultation']);
        $this->at('08:20:00');
        $this->at('09:00:00'); // forty minutes of silence, then the person says "stop at 08:20"
        $log = Timer::stop($user, ['at' => '2026-01-15T08:20:00Z', 'stop_reason' => 'idle']);
        $this->assertSame(20 * 60, $log['duration_seconds']);
    }

    public function testARunningTimerSurvivesAClosedBrowserAndCanBeRecoveredAtTheLastHeartbeat(): void {
        $user = $this->makeUser();
        $matter = $this->makeMatter();
        $this->at('08:00:00');
        Timer::start($user, ['matter_id' => $matter, 'activity' => 'consultation']);
        $this->at('08:10:00');
        Timer::heartbeat($user);
        $this->at('11:00:00'); // browser closed at 08:10, reopened at 11:00

        $current = Timer::current($user);
        $this->assertNotNull($current['log'], 'the server still has the timer');
        $this->assertSame('2026-01-15T08:10:00.000Z', $current['log']['last_seen_at']);
        $log = Timer::stop($user, ['at' => $current['log']['last_seen_at'], 'stop_reason' => 'recovered']);
        $this->assertSame(600, $log['duration_seconds']);
    }

    public function testAFixedFeeActivityNeedsAContractOnTheSameMatter(): void {
        $user = $this->makeUser();
        $matter = $this->makeMatter();
        $this->assertApiStatus(400, fn () => Timer::start($user, ['matter_id' => $matter, 'activity' => 'standard_contract']));
    }

    public function testEditNeedsAReasonIsAuditedAndLimitedToOwnLogs(): void {
        $owner = $this->makeUser('fee_earner', 'Owner');
        $other = $this->makeUser('fee_earner', 'Other');
        $partner = $this->makeUser('partner', 'Partner');
        $matter = $this->makeMatter();
        $log = $this->manual($owner, $matter);

        $this->assertApiStatus(400, fn () => Logs::edit($owner, $log['id'], ['note' => 'x']));
        $this->assertApiStatus(403, fn () => Logs::edit($other, $log['id'], ['note' => 'x', 'reason' => 'ok']));
        $edited = Logs::edit($owner, $log['id'], ['ended_at' => '2026-01-15T08:45:00+02:00', 'reason' => 'Call ran longer']);
        $this->assertSame(45 * 60, $edited['duration_seconds']);
        Logs::edit($partner, $log['id'], ['note' => 'partner fix', 'reason' => 'Tidy up']);

        $trail = Logs::audit('time_log', $log['id']);
        $this->assertSame(['manual_create', 'edit', 'edit'], array_column($trail, 'action'));
        $this->assertSame(30 * 60, json_decode($trail[1]['before_json'], true)['duration_seconds']);
        $this->assertSame('Call ran longer', $trail[1]['reason']);
    }

    public function testManualTimeCannotEndInTheFutureOrExceedSixteenHours(): void {
        $user = $this->makeUser();
        $matter = $this->makeMatter();
        $this->assertApiStatus(400, fn () => $this->manual($user, $matter, ['started_at' => '2099-01-01T08:00:00+02:00']));
        $this->assertApiStatus(400, fn () => $this->manual($user, $matter, ['minutes' => 961]));
        $this->assertApiStatus(400, fn () => $this->manual($user, $matter, ['reason' => '']));
    }

    public function testVoidKeepsTheLogButHidesItFromBilling(): void {
        $user = $this->makeUser();
        $matter = $this->makeMatter();
        $log = $this->manual($user, $matter);
        Logs::void($user, $log['id'], ['reason' => 'Wrong matter']);
        $this->assertApiStatus(409, fn () => Logs::void($user, $log['id'], ['reason' => 'again']));
        $this->assertNotNull(Logs::find($log['id'])['voided_at']);
    }

    public function testUploadAcceptsRealPdfsOnly(): void {
        $user = $this->makeUser();
        $matter = $this->makeMatter();
        $this->assertApiStatus(400, fn () => Directory::upload($user['id'], $matter, 'Doc', '<html>nope</html>'));
        $this->assertApiStatus(400, fn () => Directory::upload($user['id'], $matter, 'Doc', ''));
        $pdf = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF";
        $doc = Directory::upload($user['id'], $matter, 'Doc', $pdf);
        $this->assertSame($pdf, Directory::fileBytes($doc['id']));
    }
}
