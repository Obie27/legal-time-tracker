# Multi-tenant scope: several law firms on one installation

Status: proposal, nothing built. Decision already taken: **one shared database, with a `firm_id` on every firm-owned row and every query.** The other decisions below are recommendations for sign-off.

**Rule that governs everything:** one firm must never see, change or infer another firm's data. A cross-firm leak is a critical defect, not a minor bug. Isolation is enforced in three layers (database, code, tests) so that no single forgotten `WHERE` can leak data.

## 1. Where the app is single-firm today

| Area | Today | Needed |
|---|---|---|
| Tables owned by a firm | `user`, `client`, `matter`, `document`, `time_log`, `contract`, `bundle`, `disbursement`, `invoice`, `invoice_line`, `audit_log`, `fee_schedule`, `fee_activity`, `fee_tier`, `precedent_source`, `session`, `xero_*` (6 tables) | `firm_id NOT NULL` on all of them (`invoice_line` and `fee_*` children carry it too, so every row is checkable on its own) |
| Global lookups | none that are firm-neutral | `firm` table; platform-level `platform_admin` kept out of firm tables |
| Invoice numbers | one global `INV-00001` sequence, unique across the table | unique per firm: `UNIQUE (firm_id, number)`, counter per firm, optional firm prefix |
| Usernames | globally unique | unique per firm: `UNIQUE (firm_id, username)` |
| Xero | single row `id = 1` | one connection per firm (`firm_id` primary key) |
| Precedent banks | one root per provider | one root per provider per firm |
| Files | `storage/documents/<id>.pdf`, shared token cache files | `storage/<firm_id>/...`; token cache keyed by firm |
| Settings | `.env` (Microsoft, Google, Xero secrets), SAST, ZAR, DD/MM/YYYY | per-firm settings row; secrets encrypted per firm (section 4) |
| Help text | figures read from the one fee schedule | read from the signed-in firm's schedule |
| Session | user id only | firm resolved from the session; never from a request parameter |

## 2. Isolation design (three layers)

**Layer 1: the database refuses cross-firm links.**
- Every firm-owned table gets `firm_id`, and child tables reference their parent with a composite foreign key, for example `FOREIGN KEY (firm_id, matter_id) REFERENCES matter (firm_id, id)`. A time log in firm A can then never point at a matter in firm B, even through a bug.
- Add `UNIQUE (firm_id, id)` to each parent. IDs stay UUIDs, so they cannot be guessed or enumerated.
- MariaDB has no row-level security, so this plus layer 2 is the substitute.

**Layer 2: one place decides the firm, and all code reads it.**
- `Tenant::id()` is set once per request from the session (`session.firm_id`), never from the URL, body or a header. If it is not set, the request stops with 401. Background jobs and scripts must pass a firm explicitly.
- Every module function takes its firm from `Tenant::id()` and includes `firm_id = ?` in every `SELECT`, `UPDATE` and `DELETE`, and sets it on every `INSERT`. Fetching by id alone (`WHERE id = ?`) is no longer allowed, because a guessed id from another firm would succeed. A lookup that misses returns 404, never 403, so existence is not revealed.
- The same applies to `Audit::log`, file paths, cache keys, Xero and precedent calls, Word conversion temp folders, and log lines.
- A small `Scoped` helper builds `WHERE firm_id = ? AND ...` so code stays readable and the rule is not repeated by hand.

**Layer 3: automated proof (the build fails if isolation breaks).**
- **Static check:** a unit test scans `modules/`, `core/` and `routes/` SQL strings and fails on any statement touching a firm-owned table without `firm_id`. Allow-list entries need a written reason.
- **Two-firm fixture:** every module test runs with firm A and firm B holding look-alike data. For every route, as firm A, try firm B's ids and expect 404 and no change. This runs in CI for every new route.
- **Migration test:** after the backfill, no firm-owned table has a null or mismatched `firm_id`, and every composite foreign key holds.

## 3. Recommendations for the other decisions

| Decision | Recommendation | Why |
|---|---|---|
| Identity | Single sign-on per firm (Microsoft Entra or Google), matched by verified email to a user the firm's partner added. Keep username/password only as a per-firm fallback and for the demo. | Firms already live in these; no passwords to store; the firm's own MFA applies. |
| Finding the firm at sign-in | Subdomain per firm (`firmname.app.example`). The firm is derived from the host, then checked against the user's `firm_id`; a mismatch is a failed sign-in. | Clean, bookmarkable, and a second check on top of the session. |
| Roles | Keep partner, billing admin, fee-earner per firm. Add a separate platform operator login on a separate host, with no access to firm data by default. | Least privilege. |
| Support access | Operator "view as" only by a time-limited grant the firm's partner approves, shown in that firm's audit log. | Privilege and POPIA. |
| Secrets (Microsoft, Google, Xero) | Stored in the database per firm, encrypted (AES-256-GCM, as Xero tokens are today) with a data key per firm wrapped by one master key in `.env` or a key service. Entered by the firm's partner in the front end ("Option A"). Never shown again. | Removes the need to edit server files, and one firm's leak does not expose another. |
| Settings per firm | Timezone, currency, date format, VAT rate, invoice prefix, letterhead, and the existing fee/rounding rules in `fee_*`. Defaults: SAST, ZAR, DD/MM/YYYY. | Today these are hard-coded. |
| Data residency | Host in South Africa (or a region the firms accept), stated in the data processing agreement. | POPIA, and firms will ask. |
| Backups and restore | Whole-database backup as now, plus a tested per-firm export and a per-firm restore procedure. Never restore a whole backup to fix one firm. | One firm's mistake must not roll back another firm's work. |
| Exit and deletion | Per-firm export (documents, logs, invoices, audit) and a verified hard delete after a retention period set in the contract. | POPIA and professional rules. |
| Audit log | Per-firm, append-only, with the hash chain skipped earlier now added. | Tamper evidence matters once you host other people's records. |
| Word conversion (R18) | Run LibreOffice in a locked container with no network and a read-only file system, one job at a time, temp folder named by random id. | Another firm's malformed file must not touch anything else. |
| Noisy neighbours | Rate limits per firm and per IP, an upload quota per firm, and a queue for conversions. | Fairness and abuse control. |
| Rollouts | One schema for all firms, so a migration applies once. Always take a full backup first and test the rollback. | Shared database advantage. |
| Commercial | Plan limits (seats, storage) in the `firm` table; billing for the service handled outside this app at first. | Keep scope small. |
| Compliance | Data processing agreement, privacy notice, breach procedure, sub-processor list (hosting, Microsoft, Google, Xero) before any firm onboards. | You are the operator; the firm is the responsible party. |

## 4. Build plan (each step shippable and tested)

1. **Foundation.** Add `firm`, backfill one firm for the current data, add `firm_id` plus composite keys and per-firm uniques (reversible migration, backup first, before/after counts shown before the data move). Add `Tenant`, `Scoped`, and the static SQL check.
2. **Scope every function.** Convert modules one at a time: Directory, Timer, Logs, Precedents, Billing, Fees, Xero, Audit, files. Each conversion ships with its two-firm tests.
3. **Sessions and login.** `session.firm_id`, subdomain resolution, per-firm username uniqueness, a platform operator login.
4. **Per-firm secrets and settings.** The "connect your drive" screens (Option A), Xero per firm, settings table, per-firm fee defaults seeded on creation.
5. **Provisioning.** Create a firm and its first partner from the operator console; invite users.
6. **Single sign-on.** Microsoft and Google per firm.
7. **Hardening before any real firm.** HTTPS, MFA through the provider, conversion sandbox, rate limits, per-firm export and delete, hash-chained audit, monitoring, an independent penetration test, the legal documents above.

Steps 1 to 3 are the core of the work and carry the highest risk; nothing is shown to a second firm until step 7 is done.

## 5. Risks (also in the risk register)

- A function is missed and reads or writes across firms (mitigated by layers 1 to 3 and the CI check).
- The backfill migration damages existing data (backup, before/after counts, rollback test).
- Per-firm secrets are exposed (encryption, least privilege, rotate on exposure).
- A shared conversion or Xero/Microsoft/Google app account becomes a cross-firm path (separate temp space, per-firm tokens, per-firm credentials).
- Performance: every index must lead with `firm_id`, or one large firm slows the rest.
- Compliance paperwork is not ready when the first firm wants to start.

## 6. Decisions (answered)

1. **White-label per firm.** Each firm gets its own logo, name, colours and letterhead, shown on the login page, header, invoices and emails. Stored in the `firm` row (`display_name`, `logo_path`, `brand_color`); the theme tokens in `views/style.css` already allow the accent colour to be overridden per firm. The subdomain-per-firm recommendation (section 3) now becomes the default, with an optional custom domain later. "Powered by" credit is optional per contract.
2. **Hosted in South Africa.** Primary database, files and backups stay in a South African region (POPIA, client confidentiality). Off-site backup copies must also stay in-country. Provider to be chosen; it must offer MariaDB or managed MySQL-compatible, private networking and encrypted disks.
3. **Each firm brings its own accounting software and Google accounts.** No shared Xero organisation or Google project is assumed. Credentials are entered by each firm's partner in the app (Option A) and stored encrypted per firm. The accounting side is therefore a per-firm connector (Xero first; other packages such as Sage or QuickBooks only if a firm needs them), so `xero_*` tables get `firm_id` and the sync code must not assume a single provider.
4. **Operator: you alone, for now.** One platform-operator login, separate from firm users and not tied to any `firm_id`. It can create, suspend and delete firms and see usage, never firm content, unless a firm partner grants time-limited support access. Because it is one person, MFA on that login and a break-glass recovery process are mandatory (single point of failure).
5. **Per-seat pricing.** `firm.seat_limit` caps active (non-disabled) users; adding a user over the limit is refused with a clear message and an upgrade prompt. Seats are counted per firm from the `user` table, so disabling a user frees a seat. Usage (seats in use, storage) is shown to the operator for billing. Storage and rate quotas remain as abuse protection, not as a pricing lever.

Effect on the build plan: step 4 adds branding fields and `seat_limit` to `firm`; step 5 (provisioning) sets them and enforces the seat check in user creation.

## 7. Build status (2026-12-04)
Steps 1 to 7 are built and tested locally. "Built" is not "ready for a real firm": see what is still outside the code at the end.

| Step | Built | Where |
|---|---|---|
| 1 Foundation | `firm` table, `firm_id` + composite keys + per-firm uniques on every firm table, backfill and rollback (tested with data), `Tenant`, static SQL scan | `database/migrations/2026-12-04_01_firm*`, `core/Tenant.php`, `tests/SqlScopeTest.php`, `tests/FirmBackfillTest.php` |
| 2 Scope every function | Directory, Timer, Logs, Precedents, Billing, Fees, Xero, Audit, files (`storage/<firm_id>/`) | `tests/TenantIsolationTest.php` |
| 3 Sessions and login | Session carries `firm_id` and decides the request's firm; firm from the host name and must match; per-firm usernames; separate operator login with a one-time code | `core/Auth.php`, `core/Host.php`, `modules/Platform/Platform.php` |
| 4 Per-firm secrets and settings | Encrypted per-firm secrets, drive credentials entered in the app (Option A), Xero per firm, settings, branding, logo, seat limit | `core/Secrets.php`, Settings > Firm and Precedents |
| 5 Provisioning | Operator console: create firm and first partner, limits, suspend, reset partner password; partners add and disable users within the seat limit | `views/operator.*`, Settings > Users |
| 6 Single sign-on | Microsoft Entra and Google per firm (OpenID Connect), match by email, enforce only after a partner has used it | `modules/Firms/Sso.php`, Settings > Single sign-on |
| 7 Hardening | HTTPS redirect + HSTS and a production pre-flight that refuses to serve until it passes, per-firm rate limits and storage quota, container sandbox for Word conversion, per-firm export and verified delete, hash-chained audit log, monitoring script, pen-test brief, legal drafts | `core/Preflight.php`, `core/RateLimit.php`, `modules/Firms/FirmData.php`, `scripts/monitor.php`, `PENTEST_BRIEF.md`, `LEGAL_PACK.md`, `OPERATIONS.md` |

**Differences from the plan above (and why):**
- No `Scoped` helper class: plain `AND firm_id = ?` in each statement is easier to read, and the static scan enforces it.
- Operator support access is read-only access to the firm's audit log under a partner's grant, not impersonation of a firm user (impersonation is a much larger risk for little gain).
- One shared Xero app for all firms (each firm connects its own organisation); the callback finds the firm from the one-use state because it arrives on one address.
- MFA for firm users comes from the firm's own identity provider through SSO; the operator has its own one-time code. Firm passwords have no second factor of their own.

**Still outside the code (needs you or a third party):** an independent penetration test (R27); an attorney's review of the legal drafts (R24); choosing the South African host (R30); real Microsoft/Google/Xero tests (R4, R13, R28); building the Word-conversion container image and exercising it (R23); scheduling monitoring and backups and doing a restore test (R34); a second operator or a written recovery step (R25).
