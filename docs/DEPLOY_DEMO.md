# Deploying the public demo (cPanel, shared hosting)

The demo runs at https://timetracker.oberholzerhaus.com as its own subdomain, folder, database and database user. It is a sandbox with invented data, not a real firm's server.

## How it is set up
- Code in `~/timetracker.oberholzerhaus.com/`, web root `…/public` (an `.htaccess` sends every non-file request to `index.php`). `.env` sits above the web root, mode 0600.
- `.env`: `APP_ENV=production`, `APP_URL=https://…`, `APP_DOMAIN=oberholzerhaus.com`, `DEMO_INSTANCE=1`, `DEMO_FIRM_SLUG=timetracker`, the database settings, a fresh `APP_MASTER_KEY`, `MYSQLDUMP_PATH=mysqldump`. The firm is reached at `<slug>.APP_DOMAIN`.
- `DEMO_INSTANCE=1` skips only two production checks (no demo accounts, an operator exists), shows a demo banner, and allows `seed.php`. All other checks (HTTPS, master key, backup within 26 hours, migrations) still apply. **Never set it on a server holding real clients.**
- Cron, 02:30 daily: `php scripts/demo-reset.php && bash scripts/backup.sh`. The reset drops every table in the demo database, migrates, seeds, adds sample history (`scripts/demo-history.php`) and names the firm.

## First deploy (as the cPanel user, over SSH)
1. `uapi SubDomain addsubdomain domain=timetracker rootdomain=oberholzerhaus.com dir=timetracker.oberholzerhaus.com/public`; set PHP 8.2+ with `uapi LangPHP php_set_vhost_versions`.
2. Create the database, a user and `ALL PRIVILEGES` on that one database with `uapi Mysql …`.
3. `rsync` the `app/` folder (excluding `.env`, `/vendor` (the Composer one only; `views/vendor` holds the PDF viewer and must go), `storage`, `logs`, `tests`, `node_modules`, `.git`), then `composer install --no-dev --optimize-autoloader`.
4. Write `.env` (secrets generated on the server), run `php scripts/demo-reset.php`, `bash scripts/backup.sh`, `php scripts/preflight.php` (must say Ready).
5. Save the crontab to `~/backups` first, add the cron line, and check the line count rose by exactly one.
6. `uapi SSL start_autossl_check`; the certificate arrives within minutes.

## Updating
`rsync` as in step 3, then `php scripts/demo-reset.php` if the schema changed. Nothing here touches another site on the account.
