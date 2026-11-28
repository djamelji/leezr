#!/usr/bin/env bash
# ADR-921 / ADR-932 — dedicated entry of the recurring convention watch (NOT the global scheduler).
# Install as its own cron / launchd job / systemd timer only where CONVENTIONS_WATCH_ENABLED=true was set after a GO :
#   0 4 * * *  /path/to/leezr/scripts/conventions-watch.sh legifrance
# Local (macOS) : scripts/install-conventions-watch-launchd.sh installs a launchd agent reading the official KALI archive.
# The command holds its own lock, retries each step with back-off, records the run (source, rhythm) and raises / resolves one alert.
set -euo pipefail
cd "$(dirname "$0")/.."
exec php artisan conventions:watch --market="${CONVENTIONS_MARKET:-FR}" --source="${1:-${CONVENTIONS_SYNC_SOURCE:-snapshot}}" \
  ${CONVENTIONS_WATCH_EVERY:+--every="$CONVENTIONS_WATCH_EVERY"} ${CONVENTIONS_WATCH_RUNNER:+--runner="$CONVENTIONS_WATCH_RUNNER"}
