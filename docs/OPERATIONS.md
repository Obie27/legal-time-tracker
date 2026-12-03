# Operating the platform (multi-tenant)

For the person running the service. Nothing here has been run on a real server yet: the app has only been run locally.

## 1. Hosting (decision: South Africa)
- Choose a South African provider or region (primary database, uploaded documents, backups and off-site copies all stay in the country: POPIA and client confidentiality).
- Needs: MariaDB 10.11 (own server or managed), PHP 8.2+ with `openssl`, `curl`, `zip`, `fileinfo`, `pdo_mysql`; Docker (for the Word-conversion sandbox); encrypted disks; private networking between app and database; a wildcard DNS record `*.yourdomain` and a wildcard TLS certificate; a firewall that exposes only 80/443.
- Record the provider, region and date chosen in the risk register (R30) once decided.

## 2. First deploy checklist
1. `cp .env.example .env`, then fill: `APP_ENV=production`, `APP_URL=https://yourdomain`, `APP_DOMAIN=yourdomain`, `APP_MASTER_KEY` (`openssl rand -hex 32`, keep an off-machine copy: losing it loses every firm's stored credentials), the database settings, `TRUST_PROXY=1` only if behind a proxy, `CONVERT_DOCKER_IMAGE`, Xero app id/secret/redirect, optional `ALERT_WEBHOOK_URL`. Do not set `DEFAULT_FIRM_SLUG`.
2. `php scripts/migrate.php up`.
3. Create the platform operator: `OPERATOR_PASSWORD='<14+ characters>' php scripts/operator-create.php <username>`. Add the printed key to an authenticator app. Store the password and a recovery copy of the key offline (the operator is one person: see R25).
4. `php scripts/backup.sh` once, then `php scripts/preflight.php` until it prints "Ready." The app answers 503 and logs the reasons until every check passes.
5. Sign in at `https://operator.yourdomain/operator` and create the first firm.

## 3. Day to day
- **Create a firm:** operator console > Create a firm. The first partner gets a one-time password and must change it at first sign-in. Pass it on by a different channel from the address.
- **Seats and storage:** Limits button. A partner cannot add a user past the seat limit; disabling a user frees the seat.
- **Locked-out partner:** Reset partner password (the operator never sets or sees a real password).
- **Suspend:** signs everyone out and blocks sign-in. Nothing is deleted.
- **Support:** the operator can read a firm's audit log only while the firm's partner has granted time-limited access (Settings > Firm > Support access). Each read appears in that firm's own audit log.
- **Export:** a partner can download everything from Settings > Firm. Passwords and stored credentials are not in it.
- **Leaving firm:** take the export, then Delete in the operator console (type the firm's address). The delete counts every table and the files folder again and reports whether anything is left. Keep the console's confirmation and the `PLATFORM:` log line as the record. Backups still hold the firm until they age out (14 copies): state that period to the firm.

## 4. Backups and restore
- `scripts/backup.sh` writes a whole-database dump (all firms) to `storage/backups/` (0600, newest 14). Schedule it daily (cron) and copy the files off the machine to storage that is also in South Africa. Uploaded documents live under `storage/<firm_id>/documents/` and need the same copy.
- Restore test (do this before the first firm, then every quarter): restore the newest dump into a scratch database, point a copy of the app at it, sign in as a demo partner, open a document, and run `php scripts/monitor.php`. Record the date.
- Restoring one firm: restore the whole dump to a scratch database, then use that firm's export from the scratch copy. Never restore a whole dump over a live database to fix one firm: it would roll back the others.

## 5. Monitoring
- Cron every 5 minutes: `php scripts/monitor.php` (database, migrations, audit chains, backup age, disk, errors, failed sign-in bursts, pre-flight). Set `ALERT_WEBHOOK_URL` to a chat webhook to be told when anything is not OK.
- Also watch from outside: an uptime check on `https://yourdomain/health` and on one firm address.
- Logs: `logs/app.log` holds errors (with a request reference the user can quote). `PLATFORM:` lines in the PHP error log record operator actions (sign-in, suspend, delete). Neither holds client data or passwords.

## 6. Word conversion sandbox
Build an image that has LibreOffice and nothing else, set `CONVERT_DOCKER_IMAGE`. Each conversion then runs `docker run --rm --network none --read-only --cap-drop ALL --memory 1g --pids-limit 128 --user 65534` on a throwaway folder. The pre-flight refuses to open the server for several firms without it.

## 7. Keys and secrets
- `APP_MASTER_KEY` protects each firm's own data key (stored encrypted in the `firm` table). Rotating it means decrypting every `data_key_enc` with the old key and encrypting with the new one in one maintenance step (not built: write it before the first rotation is needed).
- Operator one-time-code secrets are encrypted under the same key.

## 8. If something goes wrong
- A suspected leak between firms, or loss of the database or the master key, is a security incident: follow `LEGAL_PACK.md` section 4 (breach procedure).
- **Lost operator password or authenticator (break-glass):** the operator account is created only from a shell on the server, so the same shell can recover it. Make sure you have a backup first (section 4), then create a second operator with a new name: `OPERATOR_PASSWORD='<14+ characters>' php scripts/operator-create.php <new-username>`, add its printed key to an authenticator app, and sign in with it. The old operator can stay (it needs its own password and code, and locks for 15 minutes after 5 failures) or be removed in the database with a reviewed statement: `DELETE FROM operator_session WHERE operator_id = '<id>'` and `DELETE FROM operator WHERE id = '<id>'`; run it only as the one-off, after a backup, and keep a note of why. Anyone with shell access to the server can do this, so shell access is the real key: keep it to the operator only.
- **Second operator (recommended before the first paying firm):** create one more operator with its own password and key, seal the password and key in a separate offline place (a sealed envelope or a password manager entry that only a trusted second person can open), and never use it day to day. Check that it can sign in once, then leave it. Its sign-ins show in the `PLATFORM:` log lines, so any use is visible.
