<?php
namespace App\Tests;

use App\Core\ApiException;
use App\Core\Clock;
use App\Core\Crypt;
use App\Core\Db;
use App\Core\Env;
use App\Core\Http;
use App\Core\UserMessageException;
use App\Modules\Billing\Billing;
use App\Modules\Xero\Xero;

// Xero is replaced by a fake that follows the real API's shape. Nothing here reaches the internet (risk R4).
final class XeroTest extends DbTestCase {
    private array $x;

    protected function setUp(): void {
        parent::setUp();
        Env::set('XERO_CLIENT_ID', 'cid');
        Env::set('XERO_CLIENT_SECRET', 'secret');
        Env::set('XERO_REDIRECT_URI', 'http://127.0.0.1/cb');
        Env::set('XERO_TOKEN_KEY', str_repeat('k', 32));
        Xero::$sleep = fn () => null;
        $this->x = ['access' => 'at-0', 'refresh' => 'rt-0', 'n' => 0, 'refreshCalls' => 0, 'contacts' => [], 'invoices' => [], 'posts' => 0,
            'skew' => 0.0, 'fail429' => false, 'failRefresh' => false];
        Http::$handler = fn ($m, $u, $h, $b) => $this->fake($m, $u, $h, $b);
    }

    protected function tearDown(): void {
        Http::$handler = null;
        Xero::$sleep = null;
        parent::tearDown();
    }

    private function reply(int $status, array $data): array { return ['status' => $status, 'body' => json_encode($data)]; }

    private function fake(string $method, string $url, array $headers, ?string $body): array {
        $x = &$this->x;
        if (str_contains($url, 'identity.xero.com')) {
            parse_str($body, $p);
            if ($p['grant_type'] === 'refresh_token') {
                $x['refreshCalls']++;
                if ($x['failRefresh'] || $p['refresh_token'] !== $x['refresh']) return $this->reply(400, ['error' => 'invalid_grant']); // single use
            } elseif ($p['code'] !== 'good-code') {
                return $this->reply(400, ['error' => 'invalid_grant']);
            }
            $x['n']++;
            $x['access'] = "at-{$x['n']}";
            $x['refresh'] = "rt-{$x['n']}";
            return $this->reply(200, ['access_token' => $x['access'], 'refresh_token' => $x['refresh'], 'expires_in' => 1800]);
        }
        if (!in_array('Authorization: Bearer ' . $x['access'], $headers, true)) return $this->reply(401, []);
        if (str_ends_with($url, '/connections')) return $this->reply(200, [['tenantId' => 't1', 'tenantName' => 'Demo Co']]);
        if (str_ends_with($url, '/Accounts')) return $this->reply(200, ['Accounts' => [
            ['Code' => '200', 'Name' => 'Sales', 'Class' => 'REVENUE', 'Status' => 'ACTIVE'], ['Code' => '400', 'Name' => 'Rent', 'Class' => 'EXPENSE', 'Status' => 'ACTIVE']]]);
        if (str_ends_with($url, '/TaxRates')) return $this->reply(200, ['TaxRates' => [
            ['TaxType' => 'OUTPUT3', 'Name' => 'VAT 15%', 'EffectiveRate' => 15, 'Status' => 'ACTIVE', 'CanApplyToRevenue' => true],
            ['TaxType' => 'INPUT3', 'Name' => 'Input VAT', 'EffectiveRate' => 15, 'Status' => 'ACTIVE', 'CanApplyToRevenue' => false]]]);
        if (str_contains($url, '/Contacts')) {
            if ($method === 'GET') {
                preg_match('/ContactNumber==\"([^\"]+)\"/', rawurldecode($url), $m);
                return $this->reply(200, ['Contacts' => array_values(array_filter($x['contacts'], fn ($c) => $c['ContactNumber'] === $m[1]))]);
            }
            $c = json_decode($body, true)['Contacts'][0] + ['ContactID' => 'xc-' . (count($x['contacts']) + 1)];
            $x['contacts'][] = $c;
            return $this->reply(200, ['Contacts' => [$c]]);
        }
        if (str_contains($url, '/Invoices')) {
            if ($method === 'GET') {
                $number = rawurldecode(explode('InvoiceNumbers=', $url)[1]);
                return $this->reply(200, ['Invoices' => array_values(array_filter($x['invoices'], fn ($i) => $i['InvoiceNumber'] === $number))]);
            }
            if ($x['fail429']) { $x['fail429'] = false; return $this->reply(429, []); }
            $x['posts']++;
            $inv = json_decode($body, true)['Invoices'][0];
            $total = array_sum(array_map(fn ($l) => $l['UnitAmount'] + $l['TaxAmount'], $inv['LineItems'])) + $x['skew'];
            $saved = $inv + ['InvoiceID' => 'xi-' . (count($x['invoices']) + 1), 'Total' => round($total, 2), 'Status' => 'AUTHORISED'];
            $x['invoices'][] = $saved;
            return $this->reply(200, ['Invoices' => [$saved]]);
        }
        return $this->reply(404, []);
    }

    private function connect(string $partnerId): void {
        Xero::consent($partnerId, true);
        $url = Xero::startConnect($partnerId);
        parse_str(parse_url($url, PHP_URL_QUERY), $q);
        Xero::finishConnect($partnerId, 'good-code', $q['state']);
        Xero::refreshReference();
        Xero::saveMappings($partnerId, '200', 'OUTPUT3');
    }

    private function invoice(): array {
        $admin = $this->makeUser('billing_admin');
        $matter = $this->makeMatter('M-X');
        $this->manual($admin, $matter);
        $this->manual($admin, $matter, ['activity' => 'short_drafting', 'minutes' => 10, 'words' => 450, 'started_at' => '2026-01-15T10:00:00+02:00']);
        return Billing::approve($admin, ['month' => '2026-01', 'client_id' => $this->clientOf($matter)]);
    }

    public function testPayloadTotalEqualsOursEvenWhenPerLineVatRoundsDifferently(): void {
        $inv = ['vat_rate' => 0.15, 'vat_cents' => 15, 'number' => 'INV-1', 'period' => '2026-01', 'created_at' => '2026-01-31T23:00:00+00:00'];
        $lines = [['amount_cents' => 30, 'description' => 'a'], ['amount_cents' => 30, 'description' => 'b'], ['amount_cents' => 40, 'description' => 'c']];
        $p = Xero::buildPayload($inv, $lines, 'c1', '200', 'OUTPUT3'); // per-line VAT: 5+5+6 = 16, ours is 15
        $tax = array_sum(array_column($p['LineItems'], 'TaxAmount'));
        $this->assertEqualsWithDelta(0.15, $tax, 0.0001);
        $this->assertSame('2026-02-01', $p['Date'], 'SAST is two hours ahead of UTC');
        $this->assertSame('2026-02-08', $p['DueDate']);
    }

    public function testTokenVaultRoundTripsAndRejectsWrongKey(): void {
        $stored = Crypt::encrypt('secret-token', str_repeat('a', 32));
        $this->assertStringNotContainsString('secret-token', $stored);
        $this->assertSame('secret-token', Crypt::decrypt($stored, str_repeat('a', 32)));
        $this->expectException(\RuntimeException::class);
        Crypt::decrypt($stored, str_repeat('b', 32));
    }

    public function testConnectNeedsConsentAndStateIsOneUseAndBoundToTheUser(): void {
        $p = $this->makeUser('partner');
        $other = $this->makeUser('partner', 'Other');
        $this->assertStringContainsString('POPIA', $this->message(fn () => Xero::startConnect($p['id'])));
        Xero::consent($p['id'], true);
        $url = Xero::startConnect($p['id']);
        $this->assertStringContainsString('scope=offline_access%20accounting.contacts', $url);
        parse_str(parse_url($url, PHP_URL_QUERY), $q);
        $this->assertStringContainsString('expired', $this->message(fn () => Xero::finishConnect($other['id'], 'good-code', $q['state'])), 'another user cannot use it');
        $this->assertStringContainsString('expired', $this->message(fn () => Xero::finishConnect($p['id'], 'good-code', $q['state'])), 'and it is spent');
        $q2 = [];
        parse_str(parse_url(Xero::startConnect($p['id']), PHP_URL_QUERY), $q2);
        Xero::finishConnect($p['id'], 'good-code', $q2['state']);
        $this->assertSame('Demo Co', Xero::status()['tenant_name'], 'the only organisation is chosen automatically');
    }

    public function testTokensAreStoredEncrypted(): void {
        $p = $this->makeUser('partner');
        $this->connect($p['id']);
        $row = Db::pdo()->query('SELECT access_enc, refresh_enc FROM xero_connection')->fetch();
        $this->assertStringStartsWith('v1:', $row['access_enc']);
        $this->assertStringNotContainsString('at-1', $row['access_enc'] . $row['refresh_enc']);
    }

    public function testMappingsMustComeFromXerosOwnLists(): void {
        $p = $this->makeUser('partner');
        $this->connect($p['id']);
        $this->assertStringContainsString('sales account', $this->message(fn () => Xero::saveMappings($p['id'], '400', 'OUTPUT3')), 'an expense account is not offered');
        $this->assertStringContainsString('tax rate', $this->message(fn () => Xero::saveMappings($p['id'], '200', 'INPUT3')));
    }

    public function testSendCreatesContactOnceInvoiceOnceAndRepeatIsNoOp(): void {
        $p = $this->makeUser('partner');
        $this->connect($p['id']);
        $inv = $this->invoice();
        $r = Xero::sendInvoices($p['id']);
        $this->assertSame([['number' => $inv['number'], 'status' => 'sent', 'message' => 'Sent']], $r);
        $this->assertCount(1, $this->x['contacts']);
        $this->assertSame(1, $this->x['posts']);
        $this->assertSame([], Xero::sendInvoices($p['id']), 'already sent: nothing pending');
        $this->assertSame('sent', Billing::invoices()[0]['xero_status']);
    }

    public function testAnInvoiceAlreadyInXeroIsLinkedNotDuplicated(): void {
        $p = $this->makeUser('partner');
        $this->connect($p['id']);
        $inv = $this->invoice();
        $this->x['skew'] = 0.0;
        Xero::sendInvoices($p['id']);
        Db::pdo()->query("DELETE FROM xero_sync WHERE entity = 'invoice'"); // our record is lost, Xero still has it
        $r = Xero::sendInvoices($p['id']);
        $this->assertSame('Already in Xero: linked', $r[0]['message']);
        $this->assertSame(1, $this->x['posts']);
    }

    public function testVoidedNumberAndTotalMismatchAreFlagged(): void {
        $p = $this->makeUser('partner');
        $this->connect($p['id']);
        $this->invoice();
        $this->x['skew'] = 0.05;
        $r = Xero::sendInvoices($p['id']);
        $this->assertSame('flagged', $r[0]['status']);
        $this->assertStringContainsString('Totals differ', $r[0]['message']);
        $this->assertSame([], Xero::sendInvoices($p['id']), 'flagged invoices are not retried');
    }

    public function testAVoidedNumberInXeroIsFlaggedAndNeverRetried(): void {
        $p = $this->makeUser('partner');
        $this->connect($p['id']);
        $inv = $this->invoice();
        $this->x['invoices'][] = ['InvoiceNumber' => $inv['number'], 'Status' => 'VOIDED', 'InvoiceID' => 'xi-v', 'Total' => 0];
        $r = Xero::sendInvoices($p['id']);
        $this->assertSame('flagged', $r[0]['status']);
        $this->assertSame(0, $this->x['posts']);
        $this->assertSame([], Xero::sendInvoices($p['id']));
    }

    public function testRefreshTokenIsSingleUseAndRotated(): void {
        $p = $this->makeUser('partner');
        $this->connect($p['id']);
        Clock::$now = new \DateTimeImmutable('+2 hours', new \DateTimeZone('UTC')); // access token expired
        Xero::tenants();
        Xero::tenants();
        $this->assertSame(1, $this->x['refreshCalls'], 'refreshed once, then the new token was reused');
        $this->assertSame('rt-2', $this->x['refresh']);
    }

    public function testA429IsRetriedAndARefusedRefreshNeedsReconnect(): void {
        $p = $this->makeUser('partner');
        $this->connect($p['id']);
        $this->invoice();
        $this->x['fail429'] = true;
        $this->assertSame('sent', Xero::sendInvoices($p['id'])[0]['status']);

        $this->x['failRefresh'] = true;
        Clock::$now = new \DateTimeImmutable('+2 hours', new \DateTimeZone('UTC'));
        $this->assertStringContainsString('reconnecting', $this->message(fn () => Xero::tenants()));
        $this->assertSame('needs_reconnect', Xero::status()['status']);
    }

    public function testVoidingAnInvoiceAlreadyInXeroWarns(): void {
        $p = $this->makeUser('partner');
        $this->connect($p['id']);
        $inv = $this->invoice();
        Xero::sendInvoices($p['id']);
        $res = Billing::void($p, $inv['id'], ['reason' => 'Wrong client']);
        $this->assertStringContainsString('void it there by hand', $res['xero_warning']);
    }

    private function message(callable $fn): string {
        try {
            $fn();
        } catch (UserMessageException | ApiException $e) {
            return $e->getMessage();
        }
        $this->fail('Expected a message exception');
    }
}
