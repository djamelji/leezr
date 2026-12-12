#!/usr/bin/env bash
# ADR-973 — queue worker units after a ROLLBACK across the queue topology change.
#
# deploy_release.sh writes the systemd units of the release it deploys ; rollback.sh only moves `current` back. A release
# older than ADR-973 has no `database-long` / `database-exports` connection : the ADR-973 units would crash-loop on it
# (« connection not configured »). This script makes the units match the release `current` points to :
#   - target WITH ADR-973    → nothing to do (units are the deployed ones) ;
#   - target WITHOUT ADR-973 → the AI unit gets its pre-ADR-973 command back, the exports unit is reported to stop.
# Nothing is purged : jobs already on `exports` / `long` stay in the table and run again once ADR-973 is redeployed.
#
# Usage : queue-units-compat.sh <release dir> <systemd unit dir> <env tag>
# Prints `stop-and-disable <unit>` for every unit the caller must stop and disable ; edits unit files in place.
# No sudo / systemctl inside : rollback.sh runs it with sudo and applies the printed actions (testable in isolation).
set -euo pipefail

RELEASE="$1"; UNIT_DIR="$2"; ENV_TAG="$3"
QUEUE_CONFIG="$RELEASE/config/queue.php"

if [ ! -f "$QUEUE_CONFIG" ]; then
  echo "error: $QUEUE_CONFIG not found" >&2
  exit 2
fi

if grep -q "'database-long'" "$QUEUE_CONFIG"; then
  echo "topology-ok"
  exit 0
fi

AI_UNIT="$UNIT_DIR/leezr-queue-ai-${ENV_TAG}.service"
if [ -f "$AI_UNIT" ]; then
  sed -i.bak \
    -e 's#queue:work database-long --queue=ai,long --sleep=3 --tries=3 --timeout=300#queue:work --queue=ai --sleep=3 --tries=3 --timeout=120#' \
    "$AI_UNIT"
  rm -f "$AI_UNIT.bak"
  echo "rewritten $(basename "$AI_UNIT")"
fi

EXPORTS_UNIT="leezr-queue-exports-${ENV_TAG}.service"
if [ -f "$UNIT_DIR/$EXPORTS_UNIT" ]; then
  echo "stop-and-disable ${EXPORTS_UNIT%.service}"
fi
echo "topology-legacy"
