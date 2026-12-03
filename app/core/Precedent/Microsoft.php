<?php
namespace App\Core\Precedent;

use App\Core\ApiException;
use App\Core\Env;
use App\Core\Secrets;

// OneDrive and SharePoint through Microsoft Graph, app-only (client credentials), read-only.
// Grant the app Sites.Selected (one site) or Files.Read.All in Azure; the firm's admin consents once.
// The firm's own tenant id, client id and secret are stored encrypted per firm (Settings > Precedents), not in .env.
class Microsoft extends Cloud {
    private const CONVERTIBLE = ['doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'rtf', 'odt', 'ods', 'odp', 'txt', 'csv'];

    protected function name(): string { return 'microsoft'; }

    public function configured(): bool {
        return Secrets::has('ms_tenant_id') && Secrets::has('ms_client_id') && Secrets::has('ms_client_secret');
    }

    private function graph(): string { return rtrim(Env::get('GRAPH_BASE_URL') ?: 'https://graph.microsoft.com/v1.0', '/'); }

    protected function fetchToken(): array {
        $login = rtrim(Env::get('MS_LOGIN_BASE') ?: 'https://login.microsoftonline.com', '/');
        return $this->postForm($login . '/' . rawurlencode((string) Secrets::get('ms_tenant_id')) . '/oauth2/v2.0/token', [
            'grant_type' => 'client_credentials', 'client_id' => Secrets::get('ms_client_id'),
            'client_secret' => Secrets::get('ms_client_secret'), 'scope' => 'https://graph.microsoft.com/.default',
        ]);
    }

    private function viewable(array $i): bool {
        if (isset($i['folder'])) {
            return true;
        }
        $ext = strtolower(pathinfo((string) ($i['name'] ?? ''), PATHINFO_EXTENSION));
        return $ext === 'pdf' || in_array($ext, self::CONVERTIBLE, true);
    }

    private function shape(array $i): array {
        return ['id' => (string) $i['id'], 'name' => (string) $i['name'], 'folder' => isset($i['folder']), 'viewable' => $this->viewable($i), 'size' => $i['size'] ?? null];
    }

    public function resolveRoot(string $link): array {
        if (!preg_match('#^https://#i', $link)) {
            throw ApiException::bad('Paste the SharePoint or OneDrive folder link (it starts with https://)');
        }
        $encoded = 'u!' . rtrim(strtr(base64_encode($link), '+/', '-_'), '=');
        $i = $this->getJson($this->graph() . '/shares/' . $encoded . '/driveItem?$select=id,name,folder,parentReference');
        if (!isset($i['folder'])) {
            throw ApiException::bad('That link is a file. Paste the link to the precedents folder.');
        }
        $drive = $i['parentReference']['driveId'] ?? null;
        if (!$drive) {
            $this->fail('driveItem for the pasted link had no driveId');
        }
        $parent = $i['parentReference']['path'] ?? "/drives/$drive/root:";
        return ['id' => $i['id'], 'name' => $i['name'], 'drive_id' => $drive, 'path' => $parent . '/' . $i['name']];
    }

    public function children(array $root, string $folderId): array {
        $url = $this->graph() . '/drives/' . rawurlencode($root['drive_id']) . '/items/' . rawurlencode($folderId) . '/children?$select=id,name,size,folder,file&$top=200';
        return array_map(fn ($i) => $this->shape($i), $this->getJson($url)['value'] ?? []);
    }

    private function raw(array $root, string $id): array {
        return $this->getJson($this->graph() . '/drives/' . rawurlencode($root['drive_id']) . '/items/' . rawurlencode($id) . '?$select=id,name,size,folder,file,parentReference');
    }

    public function item(array $root, string $id): array {
        return $this->shape($this->raw($root, $id));
    }

    public function isUnder(array $root, string $id): bool {
        if ($id === $root['root_id']) {
            return true;
        }
        $i = $this->raw($root, $id);
        $path = ($i['parentReference']['path'] ?? '') . '/' . $i['name'];
        return ($i['parentReference']['driveId'] ?? null) === $root['drive_id'] && str_starts_with($path, $root['root_path'] . '/');
    }

    public function pdf(array $root, string $id): string {
        $i = $this->item($root, $id);
        if ($i['folder'] || !$i['viewable']) {
            throw ApiException::bad('This file type cannot be previewed. Supported: PDF, Word, Excel, PowerPoint, text.');
        }
        $isPdf = strtolower(pathinfo($i['name'], PATHINFO_EXTENSION)) === 'pdf';
        $url = $this->graph() . '/drives/' . rawurlencode($root['drive_id']) . '/items/' . rawurlencode($id) . '/content' . ($isPdf ? '' : '?format=pdf');
        return $this->get($url);
    }
}
