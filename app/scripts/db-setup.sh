#!/usr/bin/env bash
# One-time local setup: creates the tracker's two databases and an account that owns ONLY those two.
# Usage: LTT_DB_PASS='a-long-random-password' scripts/db-setup.sh
# To connect as an admin differently from `-u root -p`, set LTT_ADMIN_ARGS, e.g. LTT_ADMIN_ARGS="-h 127.0.0.1 -P 3308 -u root".
set -euo pipefail
: "${LTT_DB_PASS:?set LTT_DB_PASS (a long random password)}"
# shellcheck disable=SC2086  # the admin arguments are meant to split into words
mariadb ${LTT_ADMIN_ARGS:--u root -p} <<SQL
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
