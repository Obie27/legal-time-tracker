<?php
namespace App\Core\Precedent;

use App\Core\ApiException;
use App\Core\Env;
use App\Core\ErrorHandler;
use App\Core\Http;
use App\Core\Tenant;

// Shared plumbing for the cloud providers: a cached app-only access token and one GET helper.
// The token is short lived and kept in storage/ (not in the database, not in the web root), one file per firm and provider,
// so one firm's token is never used for another firm.
abstract class Cloud implements Provider {
    abstract protected function name(): string;

    // Returns [accessToken, secondsValid].
    abstract protected function fetchToken(): array;

    // Logs the full detail server-side. The user only ever sees a generic message (no tokens, no provider response bodies).
    protected function fail(string $detail): never {
        $logFile = Env::get('LOG_FILE') ?: __DIR__ . '/../../logs/app.log';
        ErrorHandler::handle(new \RuntimeException($this->name() . ': ' . $detail), $logFile, false);
        throw new ApiException(502, 'The precedent drive could not be reached. Try again, or ask an administrator to check the connection.');
    }

    private function tokenFile(): string {
        $dir = Env::get('TOKEN_DIR') ?: (Env::get('STORAGE_PATH') ?: __DIR__ . '/../../storage');
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        return $dir . '/token-' . Tenant::id() . '-' . $this->name() . '.json';
    }

    protected function token(): string {
        $file = $this->tokenFile();
        $cached = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (is_array($cached) && ($cached['expires'] ?? 0) > time() + 60) {
            return $cached['token'];
        }
        [$token, $seconds] = $this->fetchToken();
        file_put_contents($file, json_encode(['token' => $token, 'expires' => time() + $seconds]));
        chmod($file, 0600);
        return $token;
    }

    // GET with the bearer token. A 401 clears the cached token and retries once. Returns the raw body.
    protected function get(string $url): string {
        for ($try = 0; $try < 2; $try++) {
            $res = Http::request('GET', $url, ['Authorization: Bearer ' . $this->token()]);
            if ($res['status'] === 401 && $try === 0) {
                @unlink($this->tokenFile());
                continue;
            }
            if ($res['status'] >= 400) {
                $this->fail("GET $url returned {$res['status']}: " . substr($res['body'], 0, 300));
            }
            return $res['body'];
        }
        $this->fail("GET $url unauthorised after token refresh");
    }

    protected function getJson(string $url): array {
        $data = json_decode($this->get($url), true);
        return is_array($data) ? $data : $this->fail("GET $url returned something that is not JSON");
    }

    protected function postForm(string $url, array $fields): array {
        $res = Http::request('POST', $url, ['Content-Type: application/x-www-form-urlencoded'], http_build_query($fields));
        $data = json_decode($res['body'], true);
        if ($res['status'] >= 400 || !isset($data['access_token'])) {
            $this->fail("token request to $url returned {$res['status']}: " . substr($res['body'], 0, 300));
        }
        return [$data['access_token'], (int) ($data['expires_in'] ?? 3000)];
    }
}
