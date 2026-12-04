<?php
require __DIR__ . '/../vendor/autoload.php';

use App\Core\ApiException;
use App\Core\Auth;
use App\Core\Db;
use App\Core\Env;
use App\Core\Host;
use App\Core\Preflight;
use App\Core\RateLimit;
use App\Core\Tenant;
use App\Modules\Firms\Firms;
use App\Modules\Platform\Platform;
use App\Core\ErrorHandler;
use App\Core\UserMessageException;

Env::load(__DIR__ . '/../.env');
if ($overlay = getenv('APP_ENV_OVERLAY')) {
    Env::load($overlay); // e2e only: stub drive settings on top of .env
}
date_default_timezone_set('Africa/Johannesburg');
$logFile = Env::get('LOG_FILE') ?: __DIR__ . '/../logs/app.log';
ErrorHandler::register($logFile);

// On a real host the server stays closed until every pre-flight check passes (HTTPS, keys, no demo data, an operator, backups...).
if (Env::get('APP_ENV', 'production') === 'production') {
    $problems = Preflight::cachedProblems();
    if ($problems) {
        error_log('Production pre-flight failed: ' . implode('; ', $problems), 3, $logFile);
        http_response_code(503);
        exit('Not available yet.');
    }
    if (!Host::isHttps()) {
        header('Location: ' . Env::get('APP_URL') . ($_SERVER['REQUEST_URI'] ?? '/'), true, 301);
        exit;
    }
    header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
}

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; font-src 'self' data:; frame-ancestors 'none'");

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

if ($path === '/favicon.ico') {
    http_response_code(204);
    exit;
}

if ($path === '/health') {
    header('Content-Type: text/plain');
    exit('ok');
}

// The front end. An allow-list, so nothing else on disk can be fetched by name.
$assets = [
    '/' => ['app.html', 'text/html; charset=utf-8'],
    '/help.json' => ['help.json', 'application/json'],
    '/style.css' => ['style.css', 'text/css'],
    '/theme.js' => ['theme.js', 'text/javascript'],
    '/app.js' => ['app.js', 'text/javascript'],
    '/vendor/pdf.min.js' => ['vendor/pdf.min.js', 'text/javascript'],
    '/vendor/pdf.worker.min.js' => ['vendor/pdf.worker.min.js', 'text/javascript'],
];
// The operator console is a separate page, served only on the operator host.
$operatorAssets = ['/operator' => ['operator.html', 'text/html; charset=utf-8'], '/operator.js' => ['operator.js', 'text/javascript']];
if ($method === 'GET' && isset($operatorAssets[$path]) && Host::isOperator()) {
    header('Content-Type: ' . $operatorAssets[$path][1]);
    readfile(__DIR__ . '/../views/' . $operatorAssets[$path][0]);
    exit;
}
if ($method === 'GET' && isset($assets[$path])) {
    header('Content-Type: ' . $assets[$path][1]);
    $page = (string) file_get_contents(__DIR__ . '/../views/' . $assets[$path][0]);
    if ($path === '/' && Env::get('DEMO_INSTANCE') === '1') {
        $bar = '<div id="demobar">Public demo with invented data, reset every night. Sign in as <b>demo_admin</b> (partner), <b>demo_billing</b> or <b>demo_fee_earner</b>; the password is the username followed by <b>_password</b>.</div>';
        $page = str_replace('<body>', '<body>' . $bar, $page);
    }
    echo $page;
    exit;
}

function send_json(int $status, mixed $data): never {
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    exit;
}

// The firm named by the host (sign-in page, branding, SSO). Null when the host names no firm.
function host_firm(): ?array {
    $slug = Host::slug();
    return $slug ? Firms::findBySlug($slug) : null;
}

try {
    $routes = require __DIR__ . '/../routes/api.php';
    $rawRoutes = ['POST /api/documents', 'POST /api/firm/logo'];
    // Reachable without a session. Each one works out its firm from the host (or, for the Xero callback, from its one-use state).
    $publicRoutes = ['POST /api/login', 'GET /api/brand', 'GET /api/brand/logo', 'GET /api/sso/start', 'GET /api/sso/callback', 'GET /api/xero/callback', 'POST /api/operator/login'];
    // Allowed while the user still has to choose a new password.
    $passwordGateOk = ['POST /api/password', 'GET /api/me', 'POST /api/logout', 'GET /api/brand', 'GET /api/brand/logo'];

    foreach ($routes as $key => $handler) {
        [$routeMethod, $routePath] = explode(' ', $key, 2);
        $pattern = '#^' . preg_replace('/\{(\w+)\}/', '(?P<$1>[^/]+)', $routePath) . '$#';
        if ($routeMethod !== $method || !preg_match($pattern, $path, $m)) {
            continue;
        }
        $user = null;
        $operator = null;
        $isOperatorRoute = str_starts_with($routePath, '/api/operator/');
        if ($isOperatorRoute) {
            // Platform operator routes: their own host, their own cookie, no firm.
            if (!Host::isOperator()) {
                throw ApiException::notFound('Not found');
            }
            if ($key !== 'POST /api/operator/login') {
                $operator = Platform::check((string) ($_COOKIE[Platform::COOKIE] ?? ''));
                if (!$operator) {
                    throw ApiException::unauthorised('Sign in first');
                }
                if ($method !== 'GET' && !hash_equals($operator['csrf'], (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
                    throw ApiException::forbidden('Session check failed. Reload the page.');
                }
            }
        } elseif (in_array($key, $publicRoutes, true)) {
            if ($key !== 'GET /api/xero/callback' && ($firm = host_firm())) {
                Tenant::set($firm['id']);
            }
        } else {
            $user = Auth::check((string) ($_COOKIE[Auth::COOKIE] ?? ''));
            if (!$user) {
                throw ApiException::unauthorised('Sign in first');
            }
            // A session only works on its own firm's address (a cookie replayed against another firm's host is refused).
            $hostFirm = host_firm();
            if ($hostFirm && $hostFirm['id'] !== $user['firm_id']) {
                throw ApiException::unauthorised('Sign in first');
            }
            // CSRF: every change must carry the token the page got at sign-in (a cross-site form cannot read it).
            if ($method !== 'GET' && !hash_equals($user['csrf'], (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
                throw ApiException::forbidden('Session check failed. Reload the page.');
            }
            if ($user['must_change_password'] && !in_array($key, $passwordGateOk, true)) {
                throw ApiException::forbidden('Choose a new password first');
            }
            // Per user per minute, counted separately for every firm.
            RateLimit::hit('api:' . $user['firm_id'] . ':' . $user['id'], 600, 60);
        }
        $body = [];
        $raw = '';
        if (in_array($key, $rawRoutes, true)) {
            if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > \App\Modules\Tracker\Directory::MAX_UPLOAD_BYTES) {
                throw new ApiException(413, 'File is too large (20 MB limit)');
            }
            $raw = (string) file_get_contents('php://input');
        } elseif (in_array($method, ['POST', 'PATCH', 'PUT'], true)) {
            $text = (string) file_get_contents('php://input');
            $body = $text === '' ? [] : json_decode($text, true);
            if (!is_array($body)) {
                throw ApiException::bad('Request body is not valid JSON');
            }
        }
        $query = [];
        parse_str($_SERVER['QUERY_STRING'] ?? '', $query);
        $params = array_filter($m, 'is_string', ARRAY_FILTER_USE_KEY);
        $result = $handler(['user' => $user, 'operator' => $operator, 'params' => $params, 'query' => $query, 'body' => $body, 'raw' => $raw]);
        if (is_array($result) && isset($result['__redirect'])) {
            header('Location: ' . $result['__redirect']);
            exit;
        }
        if (is_array($result) && array_key_exists('__file', $result)) {
            // A temporary file (a firm export): sent, then deleted.
            header('Content-Type: ' . $result['type']);
            header('Content-Disposition: attachment; filename="' . $result['filename'] . '"');
            header('Content-Length: ' . filesize($result['__file']));
            readfile($result['__file']);
            unlink($result['__file']);
            exit;
        }
        if (is_array($result) && array_key_exists('__raw', $result)) {
            header('Content-Type: ' . $result['type']);
            if (!empty($result['filename'])) {
                header('Content-Disposition: attachment; filename="' . $result['filename'] . '"');
            }
            echo $result['__raw'];
            exit;
        }
        send_json(200, $result);
    }
    send_json(404, ['error' => 'Not found']);
} catch (ApiException $e) {
    send_json($e->status, ['error' => $e->getMessage()] + $e->extra);
} catch (UserMessageException $e) {
    send_json(400, ['error' => $e->getMessage()]);
} catch (Throwable $e) {
    // Full detail goes to the log; the browser gets a request id only (database errors can contain SQL).
    send_json(500, ['error' => ErrorHandler::handle($e, $logFile, false)]);
}
