#!/usr/bin/env bash
# ADR-966.29 (P1c-3 ter) — run PHPUnit on MySQL in an EPHEMERAL base : created for this run, dropped at the end, never a
# business base (tests/bootstrap.php refuses any other name). Uses the MySQL server and account of the local environment.
#   scripts/test-mysql.sh [phpunit arguments…]      e.g. scripts/test-mysql.sh tests/Feature/DataExtractEngineTest.php
#   TEST_KEEP_DB=1 keeps the base for inspection.
set -euo pipefail
cd "$(dirname "$0")/.."
RUN="${TEST_RUN_ID:-$$-$(openssl rand -hex 3)}"
DB="leezr_test_${RUN//[^a-zA-Z0-9]/_}"
sql() { php artisan tinker --execute "DB::statement('$1');" >/dev/null; }
sql "CREATE DATABASE \`$DB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
cleanup() { [ -n "${TEST_KEEP_DB:-}" ] && echo "kept: $DB" || sql "DROP DATABASE IF EXISTS \`$DB\`"; }
trap cleanup EXIT
DB_CONNECTION=mysql DB_DATABASE="$DB" TEST_RUN_ID="$RUN" php -d memory_limit=-1 vendor/bin/phpunit "$@"
