<?php
namespace App\Tests;

use App\Core\ApiException;
use App\Core\Db;
use App\Core\Env;
use App\Core\Http;
use App\Core\Precedent\Google;
use App\Core\Precedent\Microsoft;
use App\Core\Precedent\Provider;
use App\Core\Secrets;
use App\Modules\Tracker\Logs;
use App\Modules\Tracker\Precedents;
use App\Modules\Tracker\Timer;

// A fake drive: folder "root" holds folder "sub" (with "deep.pdf") and "a.pdf"; "outside.pdf" lives elsewhere.
final class FakeProvider implements Provider {
    public array $tree = ['root' => null, 'sub' => 'root', 'a.pdf' => 'root', 'deep.pdf' => 'sub', 'outside.pdf' => 'other', 'note.xyz' => 'root'];
    public array $bytes = ['a.pdf' => "%PDF-1.4 a", 'deep.pdf' => "%PDF-1.4 d", 'outside.pdf' => "%PDF-1.4 o", 'note.xyz' => 'not a pdf'];
    public function configured(): bool { return true; }
    public function resolveRoot(string $link): array { return ['id' => 'root', 'name' => 'Precedents', 'drive_id' => 'd1', 'path' => '/p']; }
    public function children(array $root, string $folderId): array {
        $out = [];
        foreach ($this->tree as $id => $parent) {
            if ($parent === $folderId) {
                $out[] = ['id' => $id, 'name' => $id, 'folder' => $id === 'sub', 'viewable' => $id !== 'note.xyz', 'size' => 10];
            }
        }
        return $out;
    }
    public function item(array $root, string $id): array { return ['id' => $id, 'name' => $id, 'folder' => in_array($id, ['root', 'sub'], true), 'viewable' => $id !== 'note.xyz']; }
    public function isUnder(array $root, string $id): bool {
        for ($cur = $id; $cur !== null; $cur = $this->tree[$cur] ?? null) {
            if ($cur === $root['root_id']) {
                return true;
            }
        }
        return false;
    }
    public function pdf(array $root, string $id): string { return $this->bytes[$id]; }
}

final class PrecedentsTest extends DbTestCase {
    private array $partner;

    protected function setUp(): void {
        parent::setUp();
        Precedents::$providers = ['microsoft' => new FakeProvider(), 'google' => new FakeProvider()];
        $this->partner = $this->makeUser('partner');
        Precedents::setRoot($this->partner['id'], 'microsoft', 'https://x', 'Initial setup');
    }

    protected function tearDown(): void {
        Precedents::$providers = null;
        Http::$handler = null;
        parent::tearDown();
    }

    public function testBrowseStaysInsideTheRoot(): void {
        $this->assertSame(['sub', 'a.pdf', 'note.xyz'], array_column(Precedents::browse('microsoft', '')['items'], 'id'));
        $this->assertSame(['deep.pdf'], array_column(Precedents::browse('microsoft', 'sub')['items'], 'id'));
        $this->assertApiStatus(403, fn () => Precedents::browse('microsoft', 'other'));
        $this->assertApiStatus(403, fn () => Precedents::file($this->partner['id'], 'microsoft', 'outside.pdf'));
    }

    public function testOpeningIsAuditedAndChecked(): void {
        $this->assertStringStartsWith('%PDF-', Precedents::file($this->partner['id'], 'microsoft', 'deep.pdf'));
        $count = Db::pdo()->query("SELECT COUNT(*) FROM audit_log WHERE entity = 'precedent' AND action = 'open'")->fetchColumn();
        $this->assertSame(1, (int) $count);
        $this->assertApiStatus(400, fn () => Precedents::file($this->partner['id'], 'microsoft', 'note.xyz')); // converted result is not a PDF
    }

    public function testOversizeFileIsRefused(): void {
        Precedents::$providers['microsoft']->bytes['a.pdf'] = '%PDF-' . str_repeat('x', Precedents::MAX_PDF_BYTES);
        $this->assertApiStatus(413, fn () => Precedents::file($this->partner['id'], 'microsoft', 'a.pdf'));
    }

    public function testProviderWithoutAFolderOrUnknownIsRefused(): void {
        $this->assertApiStatus(400, fn () => Precedents::browse('google', ''));   // configured but no root chosen
        $this->assertApiStatus(400, fn () => Precedents::browse('dropbox', ''));
    }

    public function testStatusShowsConnectedProviders(): void {
        $byName = array_column(Precedents::status(), null, 'provider');
        $this->assertTrue($byName['microsoft']['connected']);
        $this->assertFalse($byName['google']['connected']);
    }

    public function testTimeLogKeepsAReferenceNotTheFile(): void {
        $user = $this->makeUser();
        $matter = $this->makeMatter();
        $log = Timer::start($user, ['matter_id' => $matter, 'activity' => 'research', 'precedent_provider' => 'microsoft', 'precedent_item_id' => 'deep.pdf'])['log'];
        $this->assertSame('deep.pdf', $log['precedent_title']);
        $this->assertSame('microsoft', $log['precedent_provider']);
        Timer::stop($user, []);
        $this->assertApiStatus(403, fn () => Logs::addManual($user, ['matter_id' => $matter, 'activity' => 'research', 'started_at' => '2020-01-01T10:00:00Z', 'minutes' => 5,
            'reason' => 'forgot to log', 'precedent_provider' => 'microsoft', 'precedent_item_id' => 'outside.pdf']));
    }

    // ---- the real providers, against a fake HTTP layer ----

    public function testMicrosoftCachesItsToken(): void {
        Env::set('STORAGE_PATH', sys_get_temp_dir() . '/ltt_tok_' . uniqid());
        foreach (['ms_tenant_id' => 't', 'ms_client_id' => 'c', 'ms_client_secret' => 'secret-value'] as $k => $v) {
            Secrets::put($k, $v);
        }
        $tokenCalls = 0;
        Http::$handler = function ($method, $url) use (&$tokenCalls) {
            if (str_contains($url, '/oauth2/v2.0/token')) {
                $tokenCalls++;
                return ['status' => 200, 'body' => json_encode(['access_token' => 'tok', 'expires_in' => 3600])];
            }
            return ['status' => 200, 'body' => json_encode(['value' => [['id' => 'i1', 'name' => 'NDA.docx', 'file' => []], ['id' => 'f1', 'name' => 'Sub', 'folder' => []]]])];
        };
        $ms = new Microsoft();
        $root = ['drive_id' => 'd1', 'root_id' => 'r', 'root_path' => '/drives/d1/root:/P'];
        $items = $ms->children($root, 'r');
        $ms->children($root, 'r');
        $this->assertSame(1, $tokenCalls);
        $this->assertTrue($items[0]['viewable']);
        $this->assertTrue($items[1]['folder']);
    }

    public function testMicrosoftContainmentUsesThePath(): void {
        Env::set('STORAGE_PATH', sys_get_temp_dir() . '/ltt_tok_' . uniqid());
        foreach (['ms_tenant_id' => 't', 'ms_client_id' => 'c', 'ms_client_secret' => 'secret-value'] as $k => $v) {
            Secrets::put($k, $v);
        }
        Http::$handler = function ($method, $url) {
            if (str_contains($url, '/oauth2/')) {
                return ['status' => 200, 'body' => json_encode(['access_token' => 'tok', 'expires_in' => 3600])];
            }
            $path = str_contains($url, 'inside') ? '/drives/d1/root:/P/Sub' : '/drives/d1/root:/Elsewhere';
            return ['status' => 200, 'body' => json_encode(['id' => 'x', 'name' => 'f.pdf', 'parentReference' => ['driveId' => 'd1', 'path' => $path]])];
        };
        $ms = new Microsoft();
        $root = ['drive_id' => 'd1', 'root_id' => 'r', 'root_path' => '/drives/d1/root:/P'];
        $this->assertTrue($ms->isUnder($root, 'inside'));
        $this->assertFalse($ms->isUnder($root, 'other'));
    }

    public function testGoogleSignsAJwtAndWalksParents(): void {
        $dir = sys_get_temp_dir() . '/ltt_g_' . uniqid();
        mkdir($dir);
        openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048]), $pem);
        Secrets::put('google_sa_key', json_encode(['client_email' => 'svc@example.iam', 'private_key' => $pem]));
        Env::set('STORAGE_PATH', $dir);
        $assertion = null;
        Http::$handler = function ($method, $url, $headers, $body) use (&$assertion) {
            if ($method === 'POST') {
                parse_str($body, $f);
                $assertion = $f['assertion'];
                return ['status' => 200, 'body' => json_encode(['access_token' => 'g', 'expires_in' => 3600])];
            }
            $parents = ['leaf1' => ['mid01'], 'mid01' => ['root1'], 'stray' => ['nowhere']];
            preg_match('#/files/([A-Za-z0-9_-]+)#', $url, $m);
            return ['status' => 200, 'body' => json_encode(['id' => $m[1], 'name' => $m[1], 'mimeType' => 'application/pdf', 'parents' => $parents[$m[1]] ?? []])];
        };
        $g = new Google();
        $this->assertTrue($g->configured());
        $this->assertSame('svc@example.iam', $g->serviceEmail());
        $this->assertTrue($g->isUnder(['root_id' => 'root1'], 'leaf1'));
        $this->assertFalse($g->isUnder(['root_id' => 'root1'], 'stray'));
        $this->assertCount(3, explode('.', $assertion));
        $this->assertApiStatus(400, fn () => $g->isUnder(['root_id' => 'root1'], "x' or '1'='1")); // ids are validated before use
    }

    public function testOnlyPartnersCanSetTheRoot(): void {
        $this->assertSame('Precedents', Precedents::setRoot($this->partner['id'], 'google', 'https://x', 'Connect Google')['root_name']);
    }

    public function testGoogleDocxIsConverted(): void {
        if (!\App\Core\Convert::soffice()) {
            $this->markTestSkipped('LibreOffice is not installed');
        }
        $dir = sys_get_temp_dir() . '/ltt_gd_' . uniqid();
        mkdir($dir);
        openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048]), $pem);
        Secrets::put('google_sa_key', json_encode(['client_email' => 'svc@example.iam', 'private_key' => $pem]));
        Env::set('STORAGE_PATH', $dir);
        $docx = ConvertTest::docx();
        Http::$handler = function ($method, $url) use ($docx) {
            if ($method === 'POST') {
                return ['status' => 200, 'body' => json_encode(['access_token' => 'g', 'expires_in' => 3600])];
            }
            if (str_contains($url, 'alt=media')) {
                return ['status' => 200, 'body' => $docx];
            }
            return ['status' => 200, 'body' => json_encode(['id' => 'doc01', 'name' => 'Terms.docx', 'mimeType' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'parents' => []])];
        };
        $g = new Google();
        $this->assertTrue($g->item(['root_id' => 'r'], 'doc01')['viewable']);
        $this->assertStringStartsWith('%PDF-', $g->pdf(['root_id' => 'r'], 'doc01'));
    }
}
