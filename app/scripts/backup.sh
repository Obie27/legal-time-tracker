#!/usr/bin/env bash
# Dump the tracker database to storage/backups/ (0600), keep the newest 14. Run before any migration down.
# Usage: scripts/backup.sh   (reads DB_* from .env)
set -euo pipefail
cd "$(dirname "$0")/.."
set -a; . ./.env; set +a
B=/opt/homebrew/opt/mariadb@10.11/bin
DUMP="${MYSQLDUMP_PATH:-$B/mariadb-dump}"
mkdir -p storage/backups
umask 077
OUT="storage/backups/${DB_NAME}-$(date +%Y%m%d-%H%M%S).sql"
MYSQL_PWD="$DB_PASS" "$DUMP" --no-defaults -h "$DB_HOST" -P "$DB_PORT" -u "$DB_USER" --single-transaction --routines "$DB_NAME" > "$OUT" || { rm -f "$OUT"; echo "dump failed" >&2; exit 1; }
[ -s "$OUT" ] || { echo "backup is empty: $OUT" >&2; rm -f "$OUT"; exit 1; }
ls -1t storage/backups/*.sql | tail -n +15 | xargs -r rm -f
echo "backup written: $OUT ($(wc -c < "$OUT") bytes)"
