# Legal Time Tracker: Scope One-Pager

**Portfolio project · Updated 2026-12-04 · Owner: Jean Oberholzer**

## Problem
Fee-earners lose billable time because it is reconstructed from memory at month end. The firm's Schedule of Fees mixes hourly, per-page, flat-fee and prepaid-bundle pricing, so time alone doesn't give you an invoice.

## Solution
A timer beside the document viewer. Open a document, pick an activity, start the timer, work. Stopping saves a time log (GUID, fee-earner, client, matter, document, date, duration). A monthly billing run prices the logs by the fee schedule and produces one draft invoice per client, ready for review and approval, then synced one way to the firm's Xero. Many firms share one system, each fully isolated.

## In scope (MVP)
| Area | What we build |
|---|---|
| **Shared core** | Timer, time-log store, audit trail, pricing rules, billing run, invoices. One codebase; the only fork-specific code is a document-source adapter. |
| **Fork A: own viewer** | Upload PDF or Word (.docx, converted to PDF once with LibreOffice) per matter, view in-browser (PDF.js), timer panel on the right. |
| **Fork B: DMS-connected** | Same core behind a DMS adapter. **Deferred**: no DMS integration yet; built once a DMS is chosen. |
| **Timer** | One timer per user. Server-side start time. Idle detection (prompt after 5 min: keep time, or stop at the last activity). Recovery after a closed browser or sleep (stop at last heartbeat, or keep). |
| **Editing** | Edit or void a log with a mandatory reason. Every change is audited (before/after, who, when). Logs on an approved invoice are locked until the invoice is voided. Manual entry with a reason. |
| **Rounding rule** | Default: each log rounds **up** to the next whole minute (setting: up / nearest / down); hourly amount = exact rate ÷ 60, rounded to the cent per line. |
| **Pricing** | Hourly R1,750 · short drafting under 15 min total per document: R185/page (450 words/page, nearest half page) · R2,000 fixed-fee contracts with a revision counter · hourly after 2 revisions or negotiation, once written notice is recorded · bundle credits with tiers and expiry · non-billable. VAT added at invoice level. **All of this is set on the Fees page** (partner only): rates, per-fee-earner hourly rate, activities and how each is billed, VAT, rounding, bundle tiers. Every change needs a reason and is audited; approved invoices keep their amounts and VAT rate. |
| **Billing screen** | Per client, per month: priced lines with date and duration, warnings (running timers, unapproved disbursements, missing word counts), line override or write-off with a reason, approve, void, CSV export. The server recomputes all amounts on approval. |
| **Reports** | Partner and billing admin: unbilled work in progress (valued as billing would), billed per month (billed, paid, outstanding, voided), fee-earner utilisation, client value (invoiced vs time, write-offs, realisation), debtor ageing. Date-range filter, CSV export. "Paid" is marked by hand in Billing; payments are not read from Xero. |
| **Xero sync** | One-way sync of approved invoices to the firm's own Xero organisation (Settings > Xero): single-use refresh tokens, check-before-create, totals check, never edits an invoice already in Xero. Tested against a fake Xero only; South African VAT handling is unproven against a live organisation. |
| **Help and UX** | Searchable role-aware FAQ with `?` buttons, running timer in the header on every tab (Alt+T), tabs shown by role, "why this price" tooltips, clear void confirmation. |
| **Precedent banks** | Read-only browsing of a firm's precedent folder in **OneDrive/SharePoint** or **Google Drive**, viewed in the viewer, with time billed to a matter. Confined to one partner-chosen folder per source, audited, never copied, and never shown on invoices. Tested against stub drives only; needs the firm's own Azure app / Google service account. |
| **Compliance defaults** | Invoice lines show activity and matter reference only (no document titles or free text, to protect privilege). Roles: fee-earner, billing admin, partner. PDF-only uploads, validated server-side. No stack traces to the browser. |

## Deferred (next)
- **Reporting**: bundle balances, per-matter value (needs invoice lines linked to a matter).
- **Xero**: payment status read back (ageing currently relies on a hand-set paid flag), credit notes, scheduled sync. **Fork B** DMS adapter, Sage, log splitting.

## Out of scope
Trust accounting, payment collection, client portal, e-signature.

## Assumptions to confirm with the firm
1. Rounding up per log (vs nearest minute or 6-minute units).
2. The 15-minute threshold applies to total time on one document, not per log.
3. One hourly rate for all fee-earners (the rate is stored per user if that changes).
4. Page counts come from a word count the fee-earner enters when stopping the timer.
5. Bundle prepayments may fall under trust-account rules: needs the firm's compliance lead.
6. Hourly amounts use exact rate ÷ 60, so 15 min is R437.50, not 15 × R29.17 = R437.55.

## Risks
- The demo accounts (`demo_admin` and others) have fixed passwords and exist only when `APP_ENV=local`; the production pre-flight refuses to start with them. Real firms sign in with their own passwords or Microsoft/Google single sign-on.
- Idle detection only sees activity inside the app window.
- Xero sync was tested against a fake Xero only; South African VAT is unproven.

## Done when
A fee-earner can time work on an uploaded PDF, survive an idle break and a closed browser, edit with an audit trail; a billing admin can run a month, override a line, approve invoices, export them; and the automated tests (pricing, rollback, timer, audit, billing) pass.

## Stack and status
PHP 8.2+, MariaDB 10.11, PHPUnit, reversible SQL migrations with tested rollbacks (the earlier Node prototype is kept in `prototype-node/`). Core, Fork A screens, help, precedent banks, username/password login, multi-tenant firms with an operator console and per-firm single sign-on, Xero invoice sync (fake-tested), reports and a light/dark legal-style theme are built; 105 automated tests plus browser tests (`app/tests/e2e`) pass. Run from `app/`: `php scripts/seed.php`, then `php -S 127.0.0.1:8097 -t public public/index.php`. Fork B is next.
