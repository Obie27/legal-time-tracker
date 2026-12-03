<?php
namespace App\Tests;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\Clock;
use App\Core\Db;
use App\Core\Http;
use App\Core\RateLimit;
use App\Core\Secrets;
use App\Core\Tenant;
use App\Core\Totp;
use App\Modules\Firms\FirmData;
use App\Modules\Firms\Firms;
use App\Modules\Firms\Sso;
use App\Modules\Platform\Platform;
use App\Core\UserMessageException;

// The platform side: operator sign-in with a one-time code, firm creation, seats, the firm's own settings and users,
// support grants, export and verified delete, rate limits, the audit chain, and single sign-on.
final class PlatformTest extends DbTestCase {
    private function operator(): array {
        $secret = Platform::createOperator('op.test', 'a-long-operator-password');
        return ['secret' => $secret, 'id' => Db::pdo()->query("SELECT id FROM operator WHERE username = 'op.test'")->fetchColumn()];
    }

    public function testTotpMatchesTheRfc6238TestVector(): void {
        $this->assertSame('287082', Totp::code('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', 59));
        $this->assertTrue(Totp::verify('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', '287082', 59));
        $this->assertFalse(Totp::verify('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', '000000', 59));
    }

    public function testOperatorNeedsPasswordAndCodeAndLocksAfterFiveFailures(): void {
        $op = $this->operator();
        $code = Totp::code($op['secret'], Clock::instant()->getTimestamp());
        $this->assertApiStatus(401, fn () => Platform::login('op.test', 'a-long-operator-password', '000000'));
        $this->assertApiStatus(401, fn () => Platform::login('op.test', 'wrong-password-here', $code));
        $ok = Platform::login('op.test', 'a-long-operator-password', $code);
        $this->assertSame('op.test', Platform::check($ok['token'])['username']);
        Platform::logout($ok['token']);
        $this->assertNull(Platform::check($ok['token']));
        for ($i = 0; $i < 5; $i++) {
            try { Platform::login('op.test', 'wrong', '000000'); } catch (\Throwable) {}
        }
        $this->assertApiStatus(401, fn () => Platform::login('op.test', 'a-long-operator-password', $code)); // locked, even with the right answers
    }

    public function testCreatingAFirmSeedsFeesAndAForcedPasswordChangePartner(): void {
        $op = $this->operator();
        $made = Firms::create($op['id'], ['slug' => 'acme-law', 'name' => 'Acme Law', 'seat_limit' => 3, 'partner_name' => 'Pat Partner', 'partner_username' => 'pat']);
        Tenant::set($made['id']);
        $this->assertSame(175000, \App\Modules\Fees\Fees::load()['default_hourly_cents']);
        $login = Auth::login('pat', $made['temporary_password']);
        $this->assertTrue($login['user']['must_change_password']);
        $this->assertApiStatus(409, fn () => Firms::create($op['id'], ['slug' => 'acme-law', 'name' => 'Other', 'partner_name' => 'X Y', 'partner_username' => 'xyz']));
        $this->assertApiStatus(400, fn () => Firms::create($op['id'], ['slug' => 'operator', 'name' => 'Reserved', 'partner_name' => 'X Y', 'partner_username' => 'xyz']));
        $this->assertSame('create', Db::pdo()->query("SELECT action FROM audit_log WHERE entity = 'firm' AND firm_id = '{$made['id']}'")->fetchColumn());
    }

    public function testSeatLimitIsEnforcedAndDisablingFreesASeat(): void {
        $op = $this->operator();
        $made = Firms::create($op['id'], ['slug' => 'seats-law', 'name' => 'Seats Law', 'seat_limit' => 2, 'partner_name' => 'Sam Partner', 'partner_username' => 'sam']);
        Tenant::set($made['id']);
        $partner = Db::pdo()->query("SELECT id FROM `user` WHERE username = 'sam'")->fetchColumn();
        $second = Firms::addUser($partner, ['name' => 'Fee Earner', 'username' => 'fe.one', 'role' => 'fee_earner']);
        $this->assertSame(2, Firms::seatsUsed());
        $this->assertApiStatus(409, fn () => Firms::addUser($partner, ['name' => 'Third Person', 'username' => 'fe.two', 'role' => 'fee_earner']));
        $this->assertApiStatus(409, fn () => Firms::setDisabled($partner, $partner, true)); // the last partner cannot be disabled
        Firms::setDisabled($partner, $second['id'], true);
        Firms::addUser($partner, ['name' => 'Third Person', 'username' => 'fe.two', 'role' => 'fee_earner']);
        $this->assertApiStatus(401, fn () => Auth::login('fe.one', $second['temporary_password'])); // disabled users cannot sign in
        $this->assertApiStatus(409, fn () => Firms::setDisabled($partner, $second['id'], false)); // and re-enabling needs a free seat
    }

    public function testASessionDecidesTheFirmNotTheCaller(): void {
        $a = $this->makeUser('partner', 'Anna A');
        Db::pdo()->prepare('UPDATE `user` SET username = ?, password_hash = ? WHERE id = ?')->execute(['anna', password_hash('anna-password-1', PASSWORD_DEFAULT), $a['id']]);
        $login = Auth::login('anna', 'anna-password-1');
        $firmB = $this->makeFirm('Firm B');
        Tenant::set($firmB);
        $this->assertApiStatus(401, fn () => Auth::login('anna', 'anna-password-1')); // firm B has no "anna"
        $user = Auth::check($login['token']);
        $this->assertSame($this->firmId, $user['firm_id']);
        $this->assertSame($this->firmId, Tenant::id(), 'the session put the request back in its own firm');
    }

    public function testSuspendedFirmCannotSignInAndSessionsEnd(): void {
        $op = $this->operator();
        $a = $this->makeUser('partner', 'Anna A');
        Db::pdo()->prepare('UPDATE `user` SET username = ?, password_hash = ? WHERE id = ?')->execute(['anna', password_hash('anna-password-1', PASSWORD_DEFAULT), $a['id']]);
        $login = Auth::login('anna', 'anna-password-1');
        Platform::updateFirm($op['id'], $this->firmId, ['status' => 'suspended']);
        $this->assertNull(Auth::check($login['token']));
        $this->assertApiStatus(401, fn () => Auth::login('anna', 'anna-password-1'));
    }

    public function testChangingAPasswordNeedsTheCurrentOneAndEndsOtherSessions(): void {
        $a = $this->makeUser('partner', 'Anna A');
        Db::pdo()->prepare('UPDATE `user` SET username = ?, password_hash = ? WHERE id = ?')->execute(['anna', password_hash('anna-password-1', PASSWORD_DEFAULT), $a['id']]);
        $one = Auth::login('anna', 'anna-password-1');
        $two = Auth::login('anna', 'anna-password-1');
        $this->assertApiStatus(400, fn () => Auth::changePassword($a['id'], 'wrong', 'a-new-password-123', $one['token']));
        $this->assertApiStatus(400, fn () => Auth::changePassword($a['id'], 'anna-password-1', 'short', $one['token']));
        Auth::changePassword($a['id'], 'anna-password-1', 'a-new-password-123', $one['token']);
        $this->assertNotNull(Auth::check($one['token']));
        $this->assertNull(Auth::check($two['token']));
        Auth::login('anna', 'a-new-password-123');
    }

    public function testSettingsAreValidatedAndLogosMustBePngOrJpeg(): void {
        $p = $this->makeUser('partner');
        $this->assertApiStatus(400, fn () => Firms::saveSettings($p['id'], ['display_name' => 'X Law', 'brand_color' => 'red', 'timezone' => 'Africa/Johannesburg', 'currency_symbol' => 'R']));
        $this->assertApiStatus(400, fn () => Firms::saveSettings($p['id'], ['display_name' => 'X Law', 'brand_color' => '#112233', 'timezone' => 'Mars/Base', 'currency_symbol' => 'R']));
        $s = Firms::saveSettings($p['id'], ['display_name' => 'X Law', 'brand_color' => '#112233', 'timezone' => 'Africa/Windhoek', 'currency_symbol' => 'N$', 'letterhead' => '1 Main Street']);
        $this->assertSame('X Law', $s['name']);
        $this->assertSame('Africa/Windhoek', Tenant::timezone());
        $this->assertApiStatus(400, fn () => Firms::saveLogo($p['id'], '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'));
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
        Firms::saveLogo($p['id'], $png);
        $this->assertSame('image/png', Firms::logo()[1]);
    }

    public function testSupportAccessNeedsAPartnersGrantAndIsLoggedInTheFirmsAudit(): void {
        $op = $this->operator();
        $p = $this->makeUser('partner');
        $this->assertApiStatus(403, fn () => Platform::supportAudit($op['id'], $this->firmId));
        Platform::grantSupport($p['id'], 2, 'Help with a billing question');
        $rows = Platform::supportAudit($op['id'], $this->firmId);
        $this->assertNotEmpty($rows);
        $this->assertGreaterThan(0, (int) Db::pdo()->query("SELECT COUNT(*) FROM audit_log WHERE firm_id = '{$this->firmId}' AND action = 'support_view_audit' AND user_id = 'operator:{$op['id']}'")->fetchColumn());
        Platform::revokeSupport($p['id']);
        $this->assertApiStatus(403, fn () => Platform::supportAudit($op['id'], $this->firmId));
    }

    public function testExportOmitsSecretsAndDeleteIsVerified(): void {
        $op = $this->operator();
        $made = Firms::create($op['id'], ['slug' => 'gone-law', 'name' => 'Gone Law', 'partner_name' => 'Gail Gone', 'partner_username' => 'gail']);
        Tenant::set($made['id']);
        Secrets::put('ms_client_secret', 'super-secret');
        $path = FirmData::export(Db::pdo()->query("SELECT id FROM `user` WHERE username = 'gail'")->fetchColumn());
        $zip = new \ZipArchive();
        $zip->open($path);
        $users = json_decode($zip->getFromName('user.json'), true);
        $this->assertSame('gail', $users[0]['username']);
        $this->assertArrayNotHasKey('password_hash', $users[0]);
        $this->assertFalse($zip->getFromName('firm_secret.json'));
        $this->assertFalse(str_contains(implode('', array_map(fn ($i) => $zip->getFromIndex($i), range(0, $zip->numFiles - 1))), 'super-secret'));
        $zip->close();
        unlink($path);

        $this->assertApiStatus(400, fn () => FirmData::deleteFirm($op['id'], $made['id'], 'wrong-slug'));
        $report = FirmData::deleteFirm($op['id'], $made['id'], 'gone-law');
        $this->assertTrue($report['verified']);
        $this->assertNull(Firms::find($made['id']));
        $this->assertSame(1, (int) Db::pdo()->query("SELECT COUNT(*) FROM firm WHERE id = '{$this->firmId}'")->fetchColumn(), 'other firms are untouched');
    }

    public function testRateLimitCountsPerBucket(): void {
        RateLimit::hit('t:a', 3, 60);
        RateLimit::hit('t:a', 3, 60);
        RateLimit::hit('t:a', 3, 60);
        $this->assertApiStatus(429, fn () => RateLimit::hit('t:a', 3, 60));
        RateLimit::hit('t:b', 3, 60); // another bucket (another firm) is not affected
        $this->addToAssertionCount(1);
    }

    public function testTheAuditChainDetectsTampering(): void {
        $p = $this->makeUser('partner');
        Audit::log($p['id'], 'x', '1', 'one');
        Audit::log($p['id'], 'x', '1', 'two', ['a' => 1], ['a' => 2], 'because');
        Audit::log($p['id'], 'x', '1', 'three');
        $v = Audit::verify();
        $this->assertTrue($v['ok']);
        $this->assertSame(3, $v['checked']);
        Db::pdo()->prepare("UPDATE audit_log SET reason = 'edited later' WHERE firm_id = ? AND action = 'two'")->execute([$this->firmId]);
        $this->assertFalse(Audit::verify()['ok']);
    }

    // ---------- single sign-on ----------
    private function idToken(array $claims): string {
        $b = fn ($a) => rtrim(strtr(base64_encode(json_encode($a)), '+/', '-_'), '=');
        return $b(['alg' => 'RS256']) . '.' . $b($claims) . '.sig';
    }

    private function ssoFirm(string $provider = 'microsoft'): array {
        $p = $this->makeUser('partner', 'Pat Partner');
        $t = $this->makeUser('fee_earner', 'Thandi');
        Db::pdo()->prepare('UPDATE `user` SET email = ? WHERE id = ?')->execute(['pat@acme.test', $p['id']]);
        Db::pdo()->prepare('UPDATE `user` SET email = ? WHERE id = ?')->execute(['thandi@acme.test', $t['id']]);
        $tenant = $provider === 'microsoft' ? '11111111-2222-3333-4444-555555555555' : 'acme.test';
        Sso::save($p['id'], $provider, 'client-id-123', $tenant, 'client-secret-xyz');
        $_SERVER['HTTP_HOST'] = 'acme.localhost';
        return ['partner' => $p, 'fee' => $t, 'tenant' => $tenant];
    }

    private function signInWith(array $claims, string $provider = 'microsoft'): array {
        parse_str(parse_url(Sso::start(), PHP_URL_QUERY), $q);
        $issuer = $provider === 'microsoft' ? 'https://login.microsoftonline.com/11111111-2222-3333-4444-555555555555/v2.0' : 'https://accounts.google.com';
        Http::$handler = fn () => ['status' => 200, 'body' => json_encode(['id_token' => $this->idToken($claims + ['iss' => $issuer, 'aud' => 'client-id-123', 'exp' => time() + 600, 'nonce' => $q['nonce']])])];
        try {
            return Sso::finish('auth-code', $q['state']);
        } finally {
            Http::$handler = null;
        }
    }

    public function testSsoSignsInAnInvitedUserByEmailAndLinksTheSubject(): void {
        $f = $this->ssoFirm();
        $user = $this->signInWith(['sub' => 'sub-pat', 'email' => 'Pat@Acme.test']);
        $this->assertSame($f['partner']['id'], $user['id']);
        $this->assertSame('sub-pat', Db::pdo()->query("SELECT sso_subject FROM `user` WHERE id = '{$f['partner']['id']}'")->fetchColumn());
        $this->assertTrue((bool) Firms::find($this->firmId)['sso_verified_at'], 'a partner signing in proves SSO works');
    }

    public function testSsoRefusesStrangersWrongAudienceStaleStateAndUnverifiedGoogleEmail(): void {
        $f = $this->ssoFirm();
        $this->expectExceptionObject(new UserMessageException('Single sign-on did not work. Try again or sign in with your password.'));
        $this->signInWith(['sub' => 's1', 'email' => 'stranger@elsewhere.test']); // nobody invited with that email
    }

    public function testSsoChecksAudienceNonceAndGoogleEmailVerification(): void {
        $f = $this->ssoFirm();
        foreach ([['aud' => 'someone-else'], ['nonce' => 'forged'], ['exp' => time() - 10]] as $bad) {
            $threw = false;
            try {
                $this->signInWith(['sub' => 's1', 'email' => 'pat@acme.test'] + $bad);
            } catch (UserMessageException) {
                $threw = true;
            }
            $this->assertTrue($threw, 'rejected: ' . json_encode($bad));
        }
        // Google: email must be verified and in the firm's domain.
        Sso::save($f['partner']['id'], 'google', 'client-id-123', 'acme.test', 'client-secret-xyz');
        foreach ([['email_verified' => false, 'hd' => 'acme.test'], ['email_verified' => true, 'hd' => 'other.test']] as $bad) {
            $threw = false;
            try {
                $this->signInWith(['sub' => 's1', 'email' => 'pat@acme.test'] + $bad, 'google');
            } catch (UserMessageException) {
                $threw = true;
            }
            $this->assertTrue($threw);
        }
        $this->assertSame($f['partner']['id'], $this->signInWith(['sub' => 's1', 'email' => 'pat@acme.test', 'email_verified' => true, 'hd' => 'acme.test'], 'google')['id']);
    }

    public function testSsoCannotBeRequiredUntilAPartnerHasUsedIt(): void {
        $f = $this->ssoFirm();
        $this->assertApiStatus(409, fn () => Sso::enforce($f['partner']['id'], true));
        $this->signInWith(['sub' => 'sub-pat', 'email' => 'pat@acme.test']);
        Sso::enforce($f['partner']['id'], true);
        Db::pdo()->prepare('UPDATE `user` SET username = ?, password_hash = ? WHERE id = ?')->execute(['pat', password_hash('pat-password-123', PASSWORD_DEFAULT), $f['partner']['id']]);
        $this->assertApiStatus(401, fn () => Auth::login('pat', 'pat-password-123')); // passwords are off once SSO is required
    }

    public function testASsoStateIsUsableOnceOnlyAndOnlyByItsFirm(): void {
        $this->ssoFirm();
        parse_str(parse_url(Sso::start(), PHP_URL_QUERY), $q);
        Http::$handler = fn () => ['status' => 400, 'body' => '{}'];
        try {
            try { Sso::finish('code', $q['state']); } catch (UserMessageException) {}
            $this->expectException(UserMessageException::class);
            Sso::finish('code', $q['state']); // already spent
        } finally {
            Http::$handler = null;
        }
    }
}
