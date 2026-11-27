#!/usr/bin/env bash
# ADR-915 — dedicated entry for the convention catalogue synchronisation (NOT the global scheduler).
# Install as its own cron / launchd job only where it was explicitly enabled (CONVENTIONS_SYNC_ENABLED=true) after a GO.
#   scripts/conventions-sync.sh [snapshot|legifrance]
set -euo pipefail
cd "$(dirname "$0")/.."
exec php artisan conventions:sync --market="${CONVENTIONS_MARKET:-FR}" --source="${1:-${CONVENTIONS_SYNC_SOURCE:-snapshot}}"
