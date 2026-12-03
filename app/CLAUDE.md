# Legal Time Tracker (PHP)

Portfolio MVP: timer beside a PDF viewer, fee-schedule billing run, invoices. Multi-tenant (many firms, one database), with reports.

## Commands
- `composer install`; tests: `./vendor/bin/phpunit` (only ever runs against `legal_time_tracker_test`)
- Migrations: `php scripts/migrate.php status|up|down` (paired `_rollback.sql`)
- One-off DB/account setup: `scripts/db-setup.sh`; demo data: `php scripts/seed.php` (APP_ENV=local only)
- Browser e2e: with the server running, `cd tests/e2e && npm install && npm test` (reseeds the demo DB; needs Chrome)
- Run: `php -S 127.0.0.1:8097 -t public public/index.php` (router script is required, or vendor assets 404)
- MariaDB 10.11 (local dev uses port 3308; set `DB_PORT` in `.env`). `scripts/db-setup.sh` creates the databases and account.

## Rules
- Money is integer cents in code, DECIMAL(12,2) in the DB. Times are UTC in the DB; SAST only for day/month assignment.
- Pricing reads every rate from `Fees::load()`; never hard-code rates.
- Login: username + password (`core/Auth.php`), bcrypt, server-side sessions (cookie `ltt_session`, only the SHA-256 is stored; 8 h idle / 7 d max), 5 bad passwords lock 15 min, CSRF header `X-CSRF-Token` on every non-GET. Demo accounts from `seed.php`: `demo_admin` (partner), `demo_billing`, `demo_fee_earner`; password = username + `_password`. Fixed demo credentials: do not deploy; the real plan is Microsoft/Google single sign-on.
- Xero sync is in `modules/Xero/Xero.php` (fake-tested only). The earlier Node prototype in ../prototype-node is kept for reference.

## Front end
- `views/app.html` + `views/app.js`: one page, no build step. Assets are served only through the allow-list in `public/index.php` (add new files there, e.g. `/help.json`).
- Help centre: FAQ lives in `views/help.json` (`id, role, topic, q, a`). Answers may use `{{hourly}} {{vat}} {{short_limit}} {{page}} {{flat}} {{rounds}}`, filled from `/api/fees` so they never go stale. `HelpTest` checks ids are unique. Add a `helpBtn('<id>')` to put a `?` on a screen.
- Tabs are shown by role (fee-earner: Documents, Time logs, Help; office roles add Billing, Fees, Setup). Hiding is cosmetic; the API enforces roles.
- Browser checks (tests/e2e): use `signIn(p, role)` from `tests/e2e/lib.mjs` to switch role (it signs out and in through the real form); an initial 401 on `/api/me` is expected before sign-in. Fee-edit and billing e2e runs change demo data, so reseed afterwards (`php scripts/migrate.php down` once per migration (`tests/e2e/run.sh` does it), `up`, `php scripts/seed.php`).

## Precedent banks (Microsoft 365 / Google Drive)
- Code: `core/Precedent/{Provider,Cloud,Microsoft,Google}.php` (read-only, app-only access), `core/Http.php` (tests replace `Http::$handler`), `modules/Tracker/Precedents.php`. A partner sets one root folder per provider (Settings > Precedents); every browse/open/time-log reference is checked to be inside it.
- Credentials are per firm: a partner enters the Microsoft tenant/client id/secret or pastes the Google service account JSON in Settings > Precedents; they are stored encrypted (`core/Secrets.php`) and never shown again. The Google key's own `token_uri` is ignored (a firm-supplied key must not aim the server at an address). Short-lived tokens are cached in `storage/` per firm and provider (`TOKEN_DIR` overrides).
- Never store file contents; time logs keep provider, item id and title only. Previewable: PDF, Word/Excel/PowerPoint/text (Microsoft); PDF and native Google Docs/Sheets/Slides (Google).
- Tests: `PrecedentsTest` (fake provider and fake HTTP). `tests/e2e/run.sh` starts stub drives (8095) and a second app (8096, `APP_ENV_OVERLAY`) so no real Microsoft or Google account is needed. Not yet verified against real Microsoft or Google (R13).

## Word (.docx) files
- `core/Convert.php` converts .docx to PDF with LibreOffice (`SOFFICE_PATH` in .env, or found on the usual paths). Used by `Directory::upload` (converted once, only the PDF is stored) and `core/Precedent/Google.php` (converted per view, nothing stored). Microsoft converts server-side itself.
- Checked by contents (zip with `word/document.xml`), isolated LibreOffice profile, 60 s limit, output must start with `%PDF-`. `.doc` (old binary) is not accepted. Without LibreOffice the upload says to use a PDF; `ConvertTest` skips the real conversion.

## Backups
`scripts/backup.sh` dumps the DB to `storage/backups/` (0600, keeps 14). `php scripts/migrate.php down` refuses unless a dump is under an hour old; the e2e reseed sets `SKIP_BACKUP_CHECK=1` because it only touches demo data.

## Xero
`modules/Xero/Xero.php` (one-way invoice sync to one organisation; routes `/api/xero/*`; UI in Settings > Xero). Tokens are encrypted per firm (`core/Secrets.php`, under `APP_MASTER_KEY`); refresh is single use, guarded by a MariaDB `GET_LOCK`. OAuth state lives in `xero_oauth_state` and is bound to the signed-in partner. Tests use `Http::$handler` fakes (`XeroTest`), never the real Xero (risk R4). The callback arrives on one fixed address with no session: the one-use state in `xero_oauth_state` names the firm and partner (`Xero::stateOwner`, the only lookup that starts without a firm), and the redirect goes back to the firm's own address.

## Look and theme
Styles are in `views/style.css` (tokens at the top: light parchment/navy, dark ink-navy/brass; both AA). `views/theme.js` runs in `<head>`, follows the system setting on first visit and saves the choice in `localStorage`. Never hard-code a colour in `app.js` or `app.html`: use the CSS variables. `tests/e2e/theme.mjs` screenshots every tab in both themes.

## Reports
`modules/Reports/Reports.php`: five read-only reports (`wip`, `billed`, `utilisation`, `profitability`, `ageing`) for partner and billing admin, `GET /api/reports/{name}?from=YYYY-MM&to=YYYY-MM[&format=csv]`. All return one shape (title, note, params, columns with a type, rows, totals) so the Reports tab and the CSV writer are generic. WIP is priced by calling `Billing::preview` per month, so it always agrees with the billing run. `invoice.paid_at` is set by hand (`POST /api/invoices/{id}/paid`); payments are not read from Xero. Tests: `ReportsTest`, e2e `reports.mjs`.

## Multi-tenant (many firms, one database) — read before touching any query
Design and decisions: `../docs/MULTI_TENANT_SCOPE.md`; running it: `../docs/OPERATIONS.md`; legal drafts: `../docs/LEGAL_PACK.md`; tester brief: `../docs/PENTEST_BRIEF.md`.
- **Every row of firm data has `firm_id`, and every query on a firm table filters or inserts it** (`Tenant::id()`). `SqlScopeTest` reads the source and fails on any SQL that touches a firm table without `firm_id` (a deliberate exception carries a `firm-scope-ok: reason` comment). The database backs this up with composite foreign keys `(firm_id, x_id)`, so a link across firms is refused even if code is wrong.
- **The firm of a request comes only from the session** (`Auth::check` sets `Tenant`), never from the URL, body or a header. The host name (`<slug>.APP_DOMAIN`, `core/Host.php`) only picks the sign-in page and must match the session's firm. A lookup miss is a 404, never a 403 (it must not reveal that another firm's record exists).
- Unauthenticated routes get their firm from the host (login, brand, SSO) or from a one-use state (Xero callback). The operator console (`modules/Platform`, `/operator`, cookie `ltt_operator`, password + one-time code, own tables) has no firm; it sees counts only, and firm audit logs only under a partner's support grant.
- Modules: `modules/Firms/{Firms,Sso,FirmData}.php` (creation, settings, users and seats, logo, SSO, export and verified delete), `modules/Platform/Platform.php` (operator), `core/{Tenant,Host,Secrets,RateLimit,Totp,Preflight}.php`. Audit rows are hash-chained per firm (`Audit::verify`).
- Local dev: `APP_DOMAIN=localhost` and `DEFAULT_FIRM_SLUG=demo`; `acme.localhost:8097` reaches firm "acme". `APP_ENV=production` serves only when `scripts/preflight.php` passes (HTTPS, master key, no demo accounts, an operator, backups, sandboxed conversion).
- Tests: `DbTestCase` makes a fresh firm per test and acts as it; `TenantIsolationTest` (two firms), `PlatformTest`, `SqlScopeTest`, `FirmBackfillTest` (the foundation migration on a database with data, and its rollback). `tests/e2e/multitenant.mjs` runs two firms in a browser.
- New firm-owned table: add `firm_id` + `FOREIGN KEY (firm_id) REFERENCES firm (id)`, composite keys to its parents, add it to `SqlScopeTest::TABLES` and `FirmData::DELETE_ORDER`, and to the export.
- Scripts: `scripts/operator-create.php`, `scripts/preflight.php`, `scripts/monitor.php` (cron), `scripts/move-files.php` (one-off: documents into `storage/<firm_id>/`).
