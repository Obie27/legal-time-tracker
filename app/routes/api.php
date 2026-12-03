<?php
use App\Core\ApiException;
use App\Core\Auth;
use App\Core\Audit;
use App\Core\Db;
use App\Core\Host;
use App\Core\RateLimit;
use App\Core\Tenant;
use App\Core\Time;
use App\Modules\Billing\Billing;
use App\Modules\Billing\Pricing;
use App\Modules\Fees\Fees;
use App\Modules\Firms\FirmData;
use App\Modules\Firms\Firms;
use App\Modules\Firms\Sso;
use App\Modules\Platform\Platform;
use App\Modules\Reports\Reports;
use App\Modules\Tracker\Directory;
use App\Modules\Tracker\Logs;
use App\Modules\Tracker\Precedents;
use App\Modules\Tracker\Timer;
use App\Modules\Xero\Xero;
use App\Core\UserMessageException;

// JSON API for the front end. Each handler gets $c: user, params, query, body, raw. It returns data (sent as JSON),
// or ['__raw' => bytes, 'type' => ..., 'filename' => ...] for a file. The acting user is chosen in the screen and sent
// from the session cookie (username + password; see core/Auth.php). Changes also need the X-CSRF-Token header.
function need(array $user, string ...$roles): void {
    if (!in_array($user['role'], $roles, true)) {
        throw ApiException::forbidden();
    }
}
const OFFICE = ['partner', 'billing_admin'];

return [
    // ---------- sign-in, firm branding ----------
    'GET /api/brand' => fn ($c) => Firms::brand(Tenant::isSet() ? Firms::find(Tenant::id()) : null),
    'GET /api/brand/logo' => function ($c) {
        $logo = Tenant::isSet() ? Firms::logo() : null;
        if (!$logo) {
            throw ApiException::notFound('No logo');
        }
        return ['__raw' => $logo[0], 'type' => $logo[1]];
    },
    'POST /api/login' => function ($c) {
        // The firm is the one the host names; with no firm the answer is the same as a wrong password.
        if (!Tenant::isSet()) {
            throw ApiException::unauthorised('Wrong username or password');
        }
        RateLimit::hit('login:ip:' . Host::ip(), 30, 900);
        $r = Auth::login((string) ($c['body']['username'] ?? ''), (string) ($c['body']['password'] ?? ''));
        setcookie(Auth::COOKIE, $r['token'], ['path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => Host::isHttps()]);
        return ['user' => $r['user'], 'csrf' => $r['csrf'], 'firm' => Firms::brand(Firms::find(Tenant::id()))];
    },
    'POST /api/logout' => function ($c) {
        Auth::logout((string) ($_COOKIE[Auth::COOKIE] ?? ''), $c['user']['id']);
        setcookie(Auth::COOKIE, '', ['expires' => 1, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => Host::isHttps()]);
        return ['ok' => true];
    },
    'GET /api/me' => fn ($c) => ['user' => ['id' => $c['user']['id'], 'name' => $c['user']['name'], 'role' => $c['user']['role'], 'must_change_password' => $c['user']['must_change_password']],
        'csrf' => $c['user']['csrf'], 'firm' => Firms::brand(Firms::find(Tenant::id()))],
    'POST /api/password' => function ($c) {
        Auth::changePassword($c['user']['id'], (string) ($c['body']['current'] ?? ''), (string) ($c['body']['new'] ?? ''), (string) ($_COOKIE[Auth::COOKIE] ?? ''));
        return ['ok' => true];
    },

    // Single sign-on (the firm's own Microsoft or Google account). Both routes are reached before a session exists.
    'GET /api/sso/start' => function ($c) {
        if (!Tenant::isSet()) {
            throw ApiException::notFound('Not found');
        }
        RateLimit::hit('sso:ip:' . Host::ip(), 30, 900);
        return ['__redirect' => Sso::start()];
    },
    'GET /api/sso/callback' => function ($c) {
        if (!Tenant::isSet()) {
            throw ApiException::notFound('Not found');
        }
        try {
            if (!empty($c['query']['error'])) {
                throw new UserMessageException('Single sign-on was not completed');
            }
            $r = Auth::startSession(Sso::finish((string) ($c['query']['code'] ?? ''), (string) ($c['query']['state'] ?? '')));
            setcookie(Auth::COOKIE, $r['token'], ['path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => Host::isHttps()]);
            return ['__redirect' => '/'];
        } catch (UserMessageException $e) {
            return ['__redirect' => '/?sso=error'];
        }
    },

    // ---------- the firm's own settings, users, seats (partner) ----------
    'GET /api/firm/settings' => function ($c) { need($c['user'], 'partner'); return Firms::settings() + ['support_grants' => Platform::supportGrants(), 'audit' => Audit::verify()]; },
    'PUT /api/firm/settings' => function ($c) { need($c['user'], 'partner'); return Firms::saveSettings($c['user']['id'], $c['body']); },
    'POST /api/firm/logo' => function ($c) { need($c['user'], 'partner'); Firms::saveLogo($c['user']['id'], $c['raw']); return ['ok' => true]; },
    'PUT /api/firm/sso' => function ($c) {
        need($c['user'], 'partner');
        Sso::save($c['user']['id'], (string) ($c['body']['provider'] ?? ''), (string) ($c['body']['client_id'] ?? ''), (string) ($c['body']['tenant'] ?? ''), (string) ($c['body']['client_secret'] ?? ''));
        return Firms::settings();
    },
    'POST /api/firm/sso/enforce' => function ($c) { need($c['user'], 'partner'); Sso::enforce($c['user']['id'], ($c['body']['on'] ?? false) === true); return Firms::settings(); },
    'GET /api/users' => function ($c) { need($c['user'], 'partner'); return ['users' => Firms::users(), 'seat_limit' => (int) Firms::find(Tenant::id())['seat_limit'], 'seats_used' => Firms::seatsUsed()]; },
    'POST /api/users' => function ($c) { need($c['user'], 'partner'); return Firms::addUser($c['user']['id'], $c['body']); },
    'POST /api/users/{id}/disable' => function ($c) { need($c['user'], 'partner'); Firms::setDisabled($c['user']['id'], $c['params']['id'], true); return ['ok' => true]; },
    'POST /api/users/{id}/enable' => function ($c) { need($c['user'], 'partner'); Firms::setDisabled($c['user']['id'], $c['params']['id'], false); return ['ok' => true]; },
    'PUT /api/users/{id}/role' => function ($c) { need($c['user'], 'partner'); Firms::setRole($c['user']['id'], $c['params']['id'], (string) ($c['body']['role'] ?? '')); return ['ok' => true]; },
    'POST /api/users/{id}/reset-password' => function ($c) { need($c['user'], 'partner'); return ['temporary_password' => Firms::resetPassword($c['user']['id'], $c['params']['id'])]; },
    'POST /api/support/grant' => function ($c) { need($c['user'], 'partner'); return Platform::grantSupport($c['user']['id'], (int) ($c['body']['hours'] ?? 0), (string) ($c['body']['reason'] ?? '')); },
    'POST /api/support/revoke' => function ($c) { need($c['user'], 'partner'); Platform::revokeSupport($c['user']['id']); return ['ok' => true]; },
    'GET /api/audit/verify' => function ($c) { need($c['user'], 'partner'); return Audit::verify(); },
    // All of the firm's data, as a zip. One per hour per firm: it reads every table.
    'GET /api/export' => function ($c) {
        need($c['user'], 'partner');
        RateLimit::hit('export:' . Tenant::id(), 1, 3600);
        return ['__file' => FirmData::export($c['user']['id']), 'type' => 'application/zip', 'filename' => 'firm-export.zip'];
    },

    'GET /api/setup' => fn ($c) => Directory::setup(),

    // Precedent banks (Microsoft 365 / Google Drive): read-only, confined to one folder per provider.
    'GET /api/precedents/status' => fn ($c) => Precedents::status(),
    'GET /api/precedents/{provider}/browse' => fn ($c) => Precedents::browse($c['params']['provider'], (string) ($c['query']['item'] ?? '')),
    'GET /api/precedents/{provider}/file' => fn ($c) => ['__raw' => Precedents::file($c['user']['id'], $c['params']['provider'], (string) ($c['query']['item'] ?? '')), 'type' => 'application/pdf'],
    'PUT /api/precedents/{provider}/credentials' => function ($c) { need($c['user'], 'partner'); Precedents::saveCredentials($c['user']['id'], $c['params']['provider'], $c['body']); return Precedents::status(); },
    'DELETE /api/precedents/{provider}/credentials' => function ($c) { need($c['user'], 'partner'); Precedents::removeCredentials($c['user']['id'], $c['params']['provider']); return Precedents::status(); },
    'PUT /api/precedents/{provider}/root' => function ($c) {
        need($c['user'], 'partner');
        return Precedents::setRoot($c['user']['id'], $c['params']['provider'], (string) ($c['body']['link'] ?? ''), (string) ($c['body']['reason'] ?? ''));
    },

    // Xero: one-way invoice sync. The callback is a normal signed-in request (the cookie is sent on the redirect back).
    'GET /api/xero/status' => function ($c) { need($c['user'], ...OFFICE); return Xero::status(); },
    'POST /api/xero/consent' => function ($c) { need($c['user'], 'partner'); Xero::consent($c['user']['id'], ($c['body']['accept'] ?? false) === true); return ['ok' => true]; },
    'POST /api/xero/connect' => function ($c) { need($c['user'], 'partner'); return ['url' => Xero::startConnect($c['user']['id'])]; },
    // Xero sends the browser back to one fixed address, so there is no firm host and no session: the one-use state says which firm and partner began it.
    'GET /api/xero/callback' => function ($c) {
        $owner = Xero::stateOwner((string) ($c['query']['state'] ?? ''));
        $firm = $owner ? Firms::find($owner['firm_id']) : null;
        if (!$owner || !$firm) {
            return ['__redirect' => '/?xero=error'];
        }
        Tenant::set($firm['id']);
        $back = Host::firmUrl($firm['slug'], '/?xero=');
        try {
            if (!empty($c['query']['error'])) throw new UserMessageException('Xero sign-in was not completed');
            Xero::finishConnect($owner['user_id'], (string) ($c['query']['code'] ?? ''), (string) ($c['query']['state'] ?? ''));
            Audit::log($owner['user_id'], 'xero', 'connection', 'connect');
            return ['__redirect' => $back . 'connected'];
        } catch (UserMessageException $e) {
            error_log('Xero callback failed: ' . $e->getMessage());
            return ['__redirect' => $back . 'error'];
        }
    },
    'GET /api/xero/tenants' => function ($c) { need($c['user'], 'partner'); return Xero::tenants(); },
    'POST /api/xero/tenant' => function ($c) {
        need($c['user'], 'partner');
        Xero::chooseTenant((string) ($c['body']['tenant_id'] ?? ''));
        Audit::log($c['user']['id'], 'xero', 'connection', 'choose_tenant', null, ['tenant_id' => $c['body']['tenant_id']]);
        return ['ok' => true];
    },
    'POST /api/xero/disconnect' => function ($c) { need($c['user'], 'partner'); Xero::disconnect(); Audit::log($c['user']['id'], 'xero', 'connection', 'disconnect'); return ['ok' => true]; },
    'POST /api/xero/refresh-reference' => function ($c) { need($c['user'], ...OFFICE); Xero::refreshReference(); return Xero::status(); },
    'POST /api/xero/mappings' => function ($c) {
        need($c['user'], ...OFFICE);
        Xero::saveMappings($c['user']['id'], (string) ($c['body']['sales_account'] ?? ''), (string) ($c['body']['tax_type'] ?? ''));
        return Xero::status();
    },
    'POST /api/xero/send' => function ($c) { need($c['user'], ...OFFICE); return Xero::sendInvoices($c['user']['id']); },

    'POST /api/clients' => function ($c) { need($c['user'], ...OFFICE); return Directory::addClient($c['user']['id'], $c['body']); },
    'POST /api/matters' => function ($c) { need($c['user'], ...OFFICE); return Directory::addMatter($c['user']['id'], $c['body']); },

    // Documents: the only document-source code. A DMS fork swaps these two routes.
    'POST /api/documents' => function ($c) {
        RateLimit::hit('upload:' . Tenant::id(), 60, 3600); // per firm per hour
        return Directory::upload($c['user']['id'], (string) ($c['query']['matter_id'] ?? ''), (string) ($c['query']['title'] ?? ''), $c['raw']);
    },
    'GET /api/documents/{id}/file' => fn ($c) => ['__raw' => Directory::fileBytes($c['params']['id']), 'type' => 'application/pdf'],

    'POST /api/bundles' => function ($c) { need($c['user'], ...OFFICE); return Directory::addBundle($c['user']['id'], $c['body']); },
    'POST /api/contracts' => fn ($c) => Directory::addContract($c['user']['id'], $c['body']),
    'POST /api/contracts/{id}/revision' => fn ($c) => Directory::addRevision($c['user']['id'], $c['params']['id']),
    'POST /api/contracts/{id}/hourly-notice' => fn ($c) => Directory::recordHourlyNotice($c['user']['id'], $c['params']['id'], $c['body']),
    'POST /api/disbursements' => fn ($c) => Directory::addDisbursement($c['user']['id'], $c['body']),
    'POST /api/disbursements/{id}/approve' => function ($c) { Directory::approveDisbursement($c['user']['id'], $c['params']['id']); return ['ok' => true]; },

    'GET /api/timer' => fn ($c) => Timer::current($c['user']),
    'POST /api/timer/start' => fn ($c) => Timer::start($c['user'], $c['body']),
    'POST /api/timer/heartbeat' => fn ($c) => Timer::heartbeat($c['user']),
    'POST /api/timer/stop' => fn ($c) => Timer::stop($c['user'], $c['body']),

    'GET /api/logs' => fn ($c) => Logs::list($c['user'], $c['query']['month'] ?? null, ($c['query']['mine'] ?? '') === '1'),
    'POST /api/logs' => fn ($c) => Logs::addManual($c['user'], $c['body']),
    'PATCH /api/logs/{id}' => fn ($c) => Logs::edit($c['user'], $c['params']['id'], $c['body']),
    'POST /api/logs/{id}/void' => function ($c) { Logs::void($c['user'], $c['params']['id'], $c['body']); return ['ok' => true]; },
    'GET /api/audit' => fn ($c) => Logs::audit((string) ($c['query']['entity'] ?? ''), (string) ($c['query']['id'] ?? '')),

    'GET /api/billing/preview' => function ($c) { need($c['user'], ...OFFICE); return Billing::preview($c['query']['month'] ?? null); },
    'POST /api/billing/approve' => function ($c) { need($c['user'], ...OFFICE); return Billing::approve($c['user'], $c['body']); },
    'GET /api/invoices' => fn ($c) => Billing::invoices(),
    'GET /api/invoices/{id}' => fn ($c) => Billing::invoice($c['params']['id']),
    'POST /api/invoices/{id}/void' => function ($c) { need($c['user'], ...OFFICE); return Billing::void($c['user'], $c['params']['id'], $c['body']); },
    'POST /api/invoices/{id}/paid' => function ($c) { need($c['user'], ...OFFICE); return Billing::markPaid($c['user'], $c['params']['id'], ($c['body']['paid'] ?? false) === true); },
    'GET /api/reports/{name}' => function ($c) {
        need($c['user'], ...OFFICE);
        $report = Reports::run($c['params']['name'], $c['query']);
        if (($c['query']['format'] ?? '') !== 'csv') {
            return $report;
        }
        return ['__raw' => Reports::csv($report), 'type' => 'text/csv', 'filename' => $c['params']['name'] . '-report.csv'];
    },
    'GET /api/invoices/{id}/csv' => function ($c) {
        $csv = Billing::csv($c['params']['id']);
        return ['__raw' => $csv['body'], 'type' => 'text/csv', 'filename' => $csv['filename']];
    },

    // The Fees settings page. Anyone can read it; only a partner can change it.
    'GET /api/fees' => fn ($c) => [
        'fees' => Fees::load(), 'bases' => Pricing::BASES,
        'history' => array_map(fn ($h) => ['at' => Time::iso($h['at'])] + $h, Fees::history()),
        'users' => array_map(fn ($u) => ['id' => $u['id'], 'name' => $u['name'], 'role' => $u['role'], 'rate_cents' => \App\Core\Money::cents($u['hourly_rate'])],
            (function () { $s = Db::pdo()->prepare('SELECT id, name, role, hourly_rate FROM `user` WHERE firm_id = ? ORDER BY name'); $s->execute([Tenant::id()]); return $s->fetchAll(); })()),
    ],
    'PUT /api/fees' => function ($c) { need($c['user'], 'partner'); return Fees::save($c['user']['id'], $c['body']); },
    // ---------- the platform operator (own host, own cookie; no firm) ----------
    'POST /api/operator/login' => function ($c) {
        RateLimit::hit('operator-login:ip:' . Host::ip(), 10, 900);
        $r = Platform::login((string) ($c['body']['username'] ?? ''), (string) ($c['body']['password'] ?? ''), (string) ($c['body']['code'] ?? ''));
        setcookie(Platform::COOKIE, $r['token'], ['path' => '/', 'httponly' => true, 'samesite' => 'Strict', 'secure' => Host::isHttps()]);
        return ['operator' => $r['operator'], 'csrf' => $r['csrf']];
    },
    'POST /api/operator/logout' => function ($c) {
        Platform::logout((string) ($_COOKIE[Platform::COOKIE] ?? ''));
        setcookie(Platform::COOKIE, '', ['expires' => 1, 'path' => '/', 'httponly' => true, 'samesite' => 'Strict', 'secure' => Host::isHttps()]);
        return ['ok' => true];
    },
    'GET /api/operator/me' => fn ($c) => ['operator' => ['id' => $c['operator']['id'], 'username' => $c['operator']['username']], 'csrf' => $c['operator']['csrf']],
    'GET /api/operator/firms' => fn ($c) => Platform::firms(),
    'POST /api/operator/firms' => fn ($c) => Firms::create($c['operator']['id'], $c['body']),
    'PATCH /api/operator/firms/{id}' => function ($c) { Platform::updateFirm($c['operator']['id'], $c['params']['id'], $c['body']); return ['ok' => true]; },
    'POST /api/operator/firms/{id}/reset-partner' => fn ($c) => ['temporary_password' => Platform::resetPartnerPassword($c['operator']['id'], $c['params']['id'], (string) ($c['body']['username'] ?? ''))],
    'GET /api/operator/firms/{id}/support-audit' => fn ($c) => Platform::supportAudit($c['operator']['id'], $c['params']['id']),
    'POST /api/operator/firms/{id}/delete' => fn ($c) => FirmData::deleteFirm($c['operator']['id'], $c['params']['id'], (string) ($c['body']['confirm_slug'] ?? '')),

    'PUT /api/users/{id}/rate' => function ($c) { need($c['user'], 'partner'); Fees::saveRate($c['user']['id'], $c['params']['id'], $c['body']); return ['ok' => true]; },
];
