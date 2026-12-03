# Legal pack: drafts for a South African attorney to review

**These are working drafts, not legal advice and not signed off by anyone.** Each firm is a "responsible party" under POPIA and this service is its "operator" (processes on its behalf). Have a South African attorney review all of this before a real firm uses the service (R24). Law firms also owe confidentiality and privilege duties and hold trust-account rules: their own professional body's guidance on cloud storage applies.

## 1. Data processing agreement (operator agreement), outline
Parties: the firm (responsible party) and the platform owner (operator). Clauses to settle:
1. Subject, nature and purpose: time recording, billing, document viewing and accounting sync for the firm only.
2. Types of personal information: firm staff (names, usernames, emails), the firm's clients (names, emails, VAT numbers) and invoice content; documents the firm uploads may contain anything, including privileged material.
3. Processing only on the firm's instructions; no use for the operator's own purposes; no mixing of firms' data (technical isolation as described in `MULTI_TENANT_SCOPE.md`).
4. Security safeguards (POPIA s.19): per-firm isolation in the database and code, encryption of stored credentials, TLS, hashed passwords, rate limits, hash-chained audit log, backups, sandboxed conversion.
5. Confidentiality of the operator's staff; operator access to firm content only through a time-limited grant by the firm's partner, logged in the firm's own audit log.
6. Sub-processors: the hosting provider (South Africa), the firm's own accounting provider and identity provider that the firm connects itself. List and notice period for changes.
7. Location: stored in South Africa; no transfer abroad except at the firm's own instruction (for example a firm connecting its own Xero or Google account).
8. Breach notification (POPIA s.21): the operator tells the firm without delay, within 24 hours of becoming aware, with the details the firm needs to notify the Information Regulator and affected people.
9. Assistance with data-subject requests; return and deletion at the end: full export on request, then verified deletion; backups age out within 14 copies (state the time).
10. Audit rights; liability; term and termination; governing law.

## 2. Terms of service, points to cover
Per-seat pricing and what counts as a seat (an active, non-disabled user); the firm is responsible for its users and their credentials; acceptable use; availability target and support hours (set only what can be met); data ownership stays with the firm; the operator may suspend for non-payment or abuse with notice; limits (storage, rate limits) are stated.

## 3. Privacy notice, points to cover
Who the operator is and how to contact them; what the service collects about staff users (account details, sign-in times, audit trail of actions) and why; retention; who can see it (the firm's partners; the operator only under a grant); the information officer's details.

## 4. Breach response procedure (internal)
1. **Detect:** monitoring alert, a firm's report, or a log line. Record time and who found it.
2. **Contain:** suspend affected firms from the operator console; rotate `APP_MASTER_KEY` and operator credentials if keys may be exposed; revoke Xero, Microsoft and Google credentials through the firms.
3. **Assess:** which firms and which data (use each firm's audit log and the hash-chain check to see whether records were altered).
4. **Notify:** each affected firm within 24 hours (they notify the Information Regulator and data subjects as responsible party); keep a dated record of what was said to whom.
5. **Recover and learn:** restore from backup if needed (OPERATIONS.md section 4), fix, and add a test that would have caught it. Log it in `ISSUE_LOG.md`.

## 5. Sub-processor list (fill in when chosen)
| Sub-processor | Purpose | Location | Firm data touched |
|---|---|---|---|
| Hosting provider (to be chosen) | Servers, database, storage, backups | South Africa | All |
| Firm's own Xero / Microsoft / Google account | Accounting sync, precedent banks, sign-in | Chosen by the firm | Only what the firm connects |

## 6. Retention
Time, billing and audit records: kept for the life of the firm's subscription, then exported and deleted. Sessions: 8 hours idle, 7 days absolute. Rate-limit counters: 2 hours. Backups: the newest 14, so deleted data leaves backups within 14 backup cycles. Firms may need to keep their own records for longer under law; the export serves that.
