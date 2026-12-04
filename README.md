# Legal Time Tracker

A multi-firm time-tracking and billing system for law firms. A fee-earner opens a client document, starts a timer beside it, and the time becomes a priced line on a monthly invoice, following the firm's own Schedule of Fees.

Built with plain PHP, MariaDB and vanilla JavaScript (no framework, no build step). All data in the screenshots is invented.

**Live demo:** https://timetracker.oberholzerhaus.com (invented data, resets every night; the sign-in details are shown on the page).

![Timer beside the document viewer](docs/screenshots/01-documents-and-timer.png)

## Why it exists

Fee-earners lose billable time because it is reconstructed from memory at month end. A law firm's fee schedule also mixes hourly rates, per-page drafting, fixed-fee contracts and prepaid bundles, so a list of hours is not yet an invoice. This app records time as the work happens and prices it by the rules.

## What it does

**Time**
- A server-side timer next to a PDF viewer (Word files are converted to PDF once). The start time lives on the server, so the clock stays right if the browser closes.
- Idle detection and recovery after a closed browser or a sleeping laptop.
- Manual entries and edits need a reason and are audited with before and after values. Time on an approved invoice is locked.

**Billing**
- A monthly billing run prices each log from the firm's Schedule of Fees: hourly, per page (short drafting), fixed-fee contracts with a revision counter, bundle credits with tiers and expiry, disbursements, non-billable.
- Every rate is a setting, not code. Each line explains its price ("why this price").
- Approve per client, write off or adjust a line with a reason, void an invoice (its time becomes billable again), export CSV.
- One-way sync of approved invoices to Xero.
- Invoice lines show the activity and matter reference only, never document titles, to protect privilege.

**Reports** (partner and billing admin, with date range and CSV export)

| Report | Answers |
|---|---|
| Unbilled work | What is waiting to be billed, valued as the billing run would value it |
| Billed per month | Billed, paid, outstanding and voided by month |
| Utilisation | Billable and non-billable time per person |
| Client value | Time against invoiced amount, write-offs, realisation |
| Debtor ageing | Unpaid invoices in 30 / 60 / 90 / 90+ day buckets |

![Billing run](docs/screenshots/03-billing-run.png)

**Precedents**
- Read-only browsing of a firm's precedent folder in OneDrive/SharePoint or Google Drive, opened in the same viewer, with the time billed to a matter. Confined to one chosen folder, audited, never copied.

**Many firms, one system**
- Each firm has its own address, branding, users, seat limit, fee schedule, drive and accounting connections, and optional single sign-on (Microsoft or Google).
- A platform operator console creates firms and sets limits. The operator sees counts, never a firm's documents or time.

| | |
|---|---|
| ![Reports](docs/screenshots/05-report-billed-per-month.png) | ![Debtor ageing](docs/screenshots/08-report-debtor-ageing.png) |
| ![Operator console](docs/screenshots/12-operator-console.png) | ![Light theme](docs/screenshots/11-billing-light-theme.png) |

More screenshots are in [docs/screenshots](docs/screenshots).

## How it is built

- **Tenant isolation is the main design concern.** Every firm-owned row carries `firm_id`, every query filters on it, and the database enforces it with composite foreign keys (`(firm_id, matter_id)` references `matter (firm_id, id)`), so a row cannot even point at another firm's record. The firm comes from the signed-in session, never from the request. Another firm's record is a 404, not a 403.
- **A test fails the build if a query forgets the filter.** `SqlScopeTest` reads the PHP source and requires `firm_id` in any SQL that touches a firm table. A mutation test proves it catches a missing filter. `TenantIsolationTest` runs two firms side by side and tries to read, change and link across them.
- **Money is integer cents** in code and `DECIMAL(12,2)` in the database. Times are stored in UTC and shown in the firm's own time zone.
- **Per-firm secrets** (drive keys, SSO secrets, accounting tokens) are encrypted with a per-firm key that is itself encrypted under a master key, using AES-256-GCM. Stored secrets are never sent back to the browser.
- **Audit log** with a hash chain per firm, and a check that verifies it.
- **Sign-in:** bcrypt, server-side sessions (only a hash is stored), lockout after repeated failures, CSRF tokens, per-user and per-IP rate limits. The operator signs in with a password plus a one-time code (TOTP).
- **Data custody:** schema changes are versioned migrations, each with a tested rollback. A firm can export all its data and can be deleted with a verified recount.
- **Production gate:** in production the app refuses to serve until a pre-flight check passes (HTTPS, master key, no demo accounts, recent backup, and more).

## Tech

PHP 8.2+, MariaDB 10.11, vanilla JavaScript, PDF.js. LibreOffice for Word conversion (optional). PHPUnit 10 for tests, Puppeteer with Chrome for browser tests.

## Run it locally

You need PHP 8.2+ with `pdo_mysql` and `mbstring`, Composer, and MariaDB 10.x.

```sh
cd app
composer install

# Two empty databases and a user that owns only them
mariadb -u root -p -e "
  CREATE DATABASE legal_time_tracker CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
  CREATE DATABASE legal_time_tracker_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
  CREATE USER 'legal_time_tracker'@'127.0.0.1' IDENTIFIED BY 'choose-a-password';
  GRANT ALL ON legal_time_tracker.* TO 'legal_time_tracker'@'127.0.0.1';
  GRANT ALL ON legal_time_tracker_test.* TO 'legal_time_tracker'@'127.0.0.1';"

cp .env.example .env
# edit .env: DB_PORT (3306 for a default install), DB_PASS, and APP_MASTER_KEY (run: openssl rand -hex 32)

php scripts/migrate.php up       # create the tables
php scripts/seed.php             # demo firm, three users, two clients, two PDFs
php -S 127.0.0.1:8097 -t public public/index.php
```

Open http://127.0.0.1:8097 and sign in with one of the demo accounts. The password is the username plus `_password`.

| Username | Role |
|---|---|
| `demo_admin` | Partner (everything, including settings and reports) |
| `demo_billing` | Billing admin (billing and reports) |
| `demo_fee_earner` | Fee-earner (documents and time) |

These fixed accounts exist only when `APP_ENV=local`. The production pre-flight refuses to start if they exist.

To try the operator console, create an operator (there is deliberately no web page for this) and add the printed key to an authenticator app:

```sh
OPERATOR_PASSWORD='a-password-of-14-or-more-characters' php scripts/operator-create.php my.operator
# then open http://127.0.0.1:8097/operator
```

### Tests

```sh
./vendor/bin/phpunit                  # 105 tests; uses only legal_time_tracker_test
cd tests/e2e && npm install && sh run.sh   # browser tests; needs Chrome; reseeds the demo database
```

## Documentation

- [Scope and features](docs/SCOPE.md)
- [Multi-tenant design and build status](docs/MULTI_TENANT_SCOPE.md)
- [Operations runbook](docs/OPERATIONS.md): hosting, backups, monitoring, incident steps
- [Penetration-test brief](docs/PENTEST_BRIEF.md)
- [Deploying the public demo on cPanel](docs/DEPLOY_DEMO.md)
- Marketing videos: `node app/tests/e2e/make-video.mjs 1|2|3` renders them from [docs/marketing/video.html](docs/marketing/video.html)
- [Risk register](docs/project-management/RISK_REGISTER.md) and [issue log](docs/project-management/ISSUE_LOG.md)

## Status

A portfolio project. It is built and tested end to end locally, but it is **not production-ready**, and these limits are stated plainly:

- No independent penetration test has been done.
- Microsoft and Google sign-in, the drive connections and the Xero sync have only been tested against fakes, not live accounts.
- The container sandbox for Word conversion is implemented but has not been run with a real image.
- The legal documents in `docs/LEGAL_PACK.md` are drafts that no attorney has reviewed.
- Backups and monitoring are scripts that nothing schedules yet, and no hosting provider has been chosen.
- Debtor ageing depends on invoices being marked paid by hand. Payments are not read from Xero or a bank.

The full list, with owners and mitigations, is in the [risk register](docs/project-management/RISK_REGISTER.md).
