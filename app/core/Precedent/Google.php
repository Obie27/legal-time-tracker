<?php
namespace App\Core\Precedent;

use App\Core\ApiException;
use App\Core\Convert;
use App\Core\Env;
use App\Core\Secrets;

// Google Drive with a service account (app-only, read-only). The firm shares the precedents folder with the
// service account's email as Viewer. PDFs and native Google Docs/Sheets/Slides are exported by Google; Word (.docx)
// files are downloaded and converted here. Other Office files (Excel, PowerPoint) cannot be previewed from Drive.
class Google extends Cloud {
    private const FOLDER = 'application/vnd.google-apps.folder';
    private const DOCX = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
    private const NATIVE = ['application/vnd.google-apps.document', 'application/vnd.google-apps.spreadsheet', 'application/vnd.google-apps.presentation'];
    private const FIELDS = 'id,name,mimeType,size,parents';

    protected function name(): string { return 'google'; }

    private function key(): ?array {
        $key = json_decode((string) Secrets::get('google_sa_key'), true); // the firm's own service account key, stored encrypted
        return is_array($key) && !empty($key['client_email']) && !empty($key['private_key']) ? $key : null;
    }

    public function configured(): bool { return $this->key() !== null; }

    // The address the firm must share the folder with.
    public function serviceEmail(): ?string { return $this->key()['client_email'] ?? null; }

    private function api(): string { return rtrim(Env::get('GOOGLE_API_BASE') ?: 'https://www.googleapis.com', '/'); }

    private function b64(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }

    protected function fetchToken(): array {
        $key = $this->key() ?? $this->fail('service account key is missing or invalid');
        // Never the key file's own token_uri: the key is supplied by a firm, and a hostile one could aim this server at an internal address.
        $uri = Env::get('GOOGLE_TOKEN_URL') ?: 'https://oauth2.googleapis.com/token';
        $now = time();
        $unsigned = $this->b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT'])) . '.' . $this->b64(json_encode([
            'iss' => $key['client_email'], 'scope' => 'https://www.googleapis.com/auth/drive.readonly', 'aud' => $uri, 'iat' => $now, 'exp' => $now + 3600,
        ]));
        if (!openssl_sign($unsigned, $signature, $key['private_key'], OPENSSL_ALGO_SHA256)) {
            $this->fail('could not sign the service account JWT');
        }
        return $this->postForm($uri, ['grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $unsigned . '.' . $this->b64($signature)]);
    }

    // Ids come from the browser, so they are checked before going anywhere near a URL or a query.
    private function cleanId(string $id): string {
        if (!preg_match('/^[A-Za-z0-9_-]{5,100}$/', $id)) {
            throw ApiException::bad('Not a valid Google Drive id');
        }
        return $id;
    }

    private function raw(string $id): array {
        return $this->getJson($this->api() . '/drive/v3/files/' . $this->cleanId($id) . '?supportsAllDrives=true&fields=' . self::FIELDS);
    }

    private function viewable(array $i): bool {
        return $i['mimeType'] === self::FOLDER || $i['mimeType'] === 'application/pdf' || $i['mimeType'] === self::DOCX || in_array($i['mimeType'], self::NATIVE, true);
    }

    private function shape(array $i): array {
        return ['id' => $i['id'], 'name' => $i['name'], 'folder' => $i['mimeType'] === self::FOLDER, 'viewable' => $this->viewable($i), 'size' => isset($i['size']) ? (int) $i['size'] : null];
    }

    public function resolveRoot(string $link): array {
        if (!preg_match('#/folders/([A-Za-z0-9_-]+)#', $link, $m) && !preg_match('#[?&]id=([A-Za-z0-9_-]+)#', $link, $m) && !preg_match('/^([A-Za-z0-9_-]{10,})$/', trim($link), $m)) {
            throw ApiException::bad('Paste the Google Drive folder link');
        }
        $i = $this->raw($m[1]);
        if ($i['mimeType'] !== self::FOLDER) {
            throw ApiException::bad('That link is a file. Paste the link to the precedents folder.');
        }
        return ['id' => $i['id'], 'name' => $i['name'], 'drive_id' => null, 'path' => null];
    }

    public function children(array $root, string $folderId): array {
        $q = rawurlencode("'" . $this->cleanId($folderId) . "' in parents and trashed=false");
        $url = $this->api() . "/drive/v3/files?q=$q&pageSize=200&orderBy=folder,name&supportsAllDrives=true&includeItemsFromAllDrives=true&fields=files(" . self::FIELDS . ')';
        return array_map(fn ($i) => $this->shape($i), $this->getJson($url)['files'] ?? []);
    }

    public function item(array $root, string $id): array {
        return $this->shape($this->raw($id));
    }

    // Walks up through the parents (a Drive file can have several) looking for the root. Bounded, so a odd tree cannot loop.
    public function isUnder(array $root, string $id): bool {
        $queue = [$this->cleanId($id)];
        $seen = [];
        for ($lookups = 0; $queue && $lookups < 40; $lookups++) {
            $current = array_shift($queue);
            if ($current === $root['root_id']) {
                return true;
            }
            if (isset($seen[$current])) {
                continue;
            }
            $seen[$current] = true;
            array_push($queue, ...($this->raw($current)['parents'] ?? []));
        }
        return false;
    }

    public function pdf(array $root, string $id): string {
        $i = $this->raw($id);
        $base = $this->api() . '/drive/v3/files/' . $this->cleanId($id);
        if ($i['mimeType'] === 'application/pdf') {
            return $this->get($base . '?alt=media&supportsAllDrives=true');
        }
        if ($i['mimeType'] === self::DOCX) {
            return Convert::docxToPdf($this->get($base . '?alt=media&supportsAllDrives=true'));
        }
        if (in_array($i['mimeType'], self::NATIVE, true)) {
            return $this->get($base . '/export?mimeType=application%2Fpdf');
        }
        throw ApiException::bad('This file type cannot be previewed. Supported: PDF, Word (.docx) and Google Docs, Sheets and Slides.');
    }
}
