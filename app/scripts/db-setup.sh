#!/usr/bin/env bash
# One-time local setup: creates the tracker's own databases and an account that owns ONLY those two,
# on the dedicated MariaDB 10.11 (port 3308, started with the accounting project's scripts/mariadb-local.sh).
# Never touches oh_accounting. Usage: LTT_DB_PASS='...' scripts/db-setup.sh
set -euo pipefail
: "${LTT_DB_PASS:?set LTT_DB_PASS (a long random password)}"
D="$HOME/.oh-accounting-mariadb"
B=/opt/homebrew/opt/mariadb@10.11/bin
"$B/mariadb" --socket="$D/mariadb.sock" -u "$(id -un)" <<SQL
CREATE DATABASE IF NOT EXISTS legal_time_tracker CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE DATABASE IF NOT EXISTS legal_time_tracker_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS 'legal_time_tracker'@'127.0.0.1' IDENTIFIED BY '$LTT_DB_PASS';
CREATE USER IF NOT EXISTS 'legal_time_tracker'@'localhost' IDENTIFIED BY '$LTT_DB_PASS';
GRANT ALL PRIVILEGES ON legal_time_tracker.* TO 'legal_time_tracker'@'127.0.0.1';
GRANT ALL PRIVILEGES ON legal_time_tracker_test.* TO 'legal_time_tracker'@'127.0.0.1';
GRANT ALL PRIVILEGES ON legal_time_tracker.* TO 'legal_time_tracker'@'localhost';
GRANT ALL PRIVILEGES ON legal_time_tracker_test.* TO 'legal_time_tracker'@'localhost';
FLUSH PRIVILEGES;
SQL
echo "databases legal_time_tracker and legal_time_tracker_test ready"
