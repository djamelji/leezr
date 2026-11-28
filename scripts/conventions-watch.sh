#!/usr/bin/env bash
# ADR-921 — dedicated entry of the recurring convention watch (NOT the global scheduler).
# Install as its own cron / launchd job / systemd timer only where CONVENTIONS_WATCH_ENABLED=true was set after a GO :
#   0 4 * * *  /path/to/leezr/scripts/conventions-watch.sh legifrance
# The command holds its own lock, retries each step with back-off, records the run and raises / resolves one alert.
set -euo pipefail
cd "$(dirname "$0")/.."
exec php artisan conventions:watch --market="${CONVENTIONS_MARKET:-FR}" --source="${1:-${CONVENTIONS_SYNC_SOURCE:-snapshot}}"
