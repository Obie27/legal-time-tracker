<?php
namespace App\Tests;

use App\Core\Auth;
use App\Core\Clock;
use App\Core\Db;

final class AuthTest extends DbTestCase {
    private function userWithPassword(string $username = 'tester', string $password = 'secret-pass'): array {
        $u = $this->makeUser('partner');
        Db::pdo()->prepare('UPDATE `user` SET username = ?, password_hash = ? WHERE id = ?')
            ->execute([$username, password_hash($password, PASSWORD_BCRYPT, ['cost' => 4]), $u['id']]);
        return $u;
    }

    public function testLoginCheckAndLogout(): void {
        $u = $this->userWithPassword();
        $r = Auth::login('tester', 'secret-pass');
        $this->assertSame($u['id'], $r['user']['id']);
        $this->assertSame($u['id'], Auth::check($r['token'])['id']);
        $this->assertSame($r['csrf'], Auth::check($r['token'])['csrf']);
        $this->assertSame(1, (int) Db::pdo()->query("SELECT COUNT(*) FROM audit_log WHERE action = 'login' AND user_id = '{$u['id']}'")->fetchColumn());
        Auth::logout($r['token'], $u['id']);
        $this->assertNull(Auth::check($r['token']));
    }

    public function testWrongPasswordAndUnknownUserGetTheSameMessage(): void {
        $this->userWithPassword();
        $a = $this->assertApiStatus(401, fn () => Auth::login('tester', 'nope'));
        $b = $this->assertApiStatus(401, fn () => Auth::login('nobody', 'nope'));
        $this->assertSame($a->getMessage(), $b->getMessage());
        $this->assertNull(Auth::check(''));
        $this->assertNull(Auth::check('not-a-real-token'));
    }

    public function testUserWithoutPasswordCannotSignIn(): void {
        $u = $this->makeUser();
        Db::pdo()->prepare('UPDATE `user` SET username = ? WHERE id = ?')->execute(['nopass', $u['id']]);
        $this->assertApiStatus(401, fn () => Auth::login('nopass', ''));
    }

    public function testFiveFailuresLockEvenTheRightPassword(): void {
        $this->userWithPassword();
        for ($i = 0; $i < Auth::MAX_FAILS; $i++) {
            $this->assertApiStatus(401, fn () => Auth::login('tester', 'wrong'));
        }
        $this->assertApiStatus(401, fn () => Auth::login('tester', 'secret-pass'));
        Clock::$now = new \DateTimeImmutable('+16 minutes', new \DateTimeZone('UTC'));
        $this->assertArrayHasKey('token', Auth::login('tester', 'secret-pass'));
    }

    public function testIdleAndAbsoluteExpiry(): void {
        $this->userWithPassword();
        $r = Auth::login('tester', 'secret-pass');
        Clock::$now = new \DateTimeImmutable('+9 hours', new \DateTimeZone('UTC'));
        $this->assertNull(Auth::check($r['token']), 'idle for more than 8 hours');

        Clock::$now = null;
        $r = Auth::login('tester', 'secret-pass');
        for ($h = 6; $h <= 7 * 24 + 6; $h += 6) { // active every 6 hours, still ends after 7 days
            Clock::$now = new \DateTimeImmutable("+$h hours", new \DateTimeZone('UTC'));
            $user = Auth::check($r['token']);
            if ($h < 7 * 24) {
                $this->assertNotNull($user, "hour $h");
            }
        }
        $this->assertNull($user, 'older than 7 days');
    }
}
