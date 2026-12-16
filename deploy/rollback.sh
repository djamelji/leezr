#!/usr/bin/env bash
# ──────────────────────────────────────────────────────────────────
# deploy/rollback.sh — Instant rollback via symlink (ADR-076)
#
# Usage:
#   bash rollback.sh <app_path>              # rollback to previous release
#   bash rollback.sh <app_path> <release_id> # rollback to specific release
#   bash rollback.sh <app_path> --list       # list all releases
#
# Rollback only switches the symlink. It does NOT:
#   - Run migrations (may need manual intervention for down migrations)
#   - Delete any release
#   - Modify shared/.env
# ──────────────────────────────────────────────────────────────────
set -euo pipefail

APP_PATH="${1:?Usage: rollback.sh <app_path> [release_id|--list]}"
TARGET="${2:-}"

RELEASES_DIR="$APP_PATH/releases"
CURRENT_LINK="$APP_PATH/current"
WEB_LINK="$APP_PATH/web"
SHARED_DIR="$APP_PATH/shared"
LOG_FILE="$SHARED_DIR/storage/logs/deploy.log"

PHP_BIN="${PHP_BIN:-php}"
# ADR-973 — the tooling being run, resolved NOW (physically) : once `current` moves back, a path through it would point
# at the older release, which may not have the queue topology helpers.
TOOLING_DIR="$(cd "$(dirname "$0")" && pwd -P)"

log() { echo "[$(date '+%Y-%m-%d %H:%M:%S')] $*" | tee -a "$LOG_FILE"; }

# ─── List releases ───────────────────────────────────────────────
if [ "$TARGET" = "--list" ]; then
  CURRENT_REAL=$(readlink -f "$CURRENT_LINK" 2>/dev/null || echo "none")
  echo ""
  echo "Releases in $RELEASES_DIR:"
  echo "─────────────────────────────────────────"
  for dir in $(ls -1dt "$RELEASES_DIR"/*/ 2>/dev/null); do
    DIRNAME=$(basename "$dir")
    if [ "$(readlink -f "$dir")" = "$CURRENT_REAL" ]; then
      echo "  $DIRNAME  ← CURRENT"
    else
      echo "  $DIRNAME"
    fi
  done
  echo ""
  exit 0
fi

# ─── Determine target release ───────────────────────────────────
if [ -n "$TARGET" ]; then
  # Specific release requested
  ROLLBACK_DIR="$RELEASES_DIR/$TARGET"
  if [ ! -d "$ROLLBACK_DIR" ]; then
    echo "ERROR: release not found: $TARGET"
    echo "Use --list to see available releases."
    exit 1
  fi
else
  # Auto: rollback to previous release (second-newest)
  CURRENT_REAL=$(readlink -f "$CURRENT_LINK" 2>/dev/null || echo "")
  ROLLBACK_DIR=""

  for dir in $(ls -1dt "$RELEASES_DIR"/*/ 2>/dev/null); do
    REAL=$(readlink -f "$dir")
    if [ "$REAL" != "$CURRENT_REAL" ]; then
      ROLLBACK_DIR="$REAL"
      break
    fi
  done

  if [ -z "$ROLLBACK_DIR" ]; then
    echo "ERROR: no previous release found to rollback to."
    echo "Use --list to see available releases."
    exit 1
  fi
fi

# ─── Confirm ─────────────────────────────────────────────────────
CURRENT_NAME=$(basename "$(readlink -f "$CURRENT_LINK" 2>/dev/null)" 2>/dev/null || echo "none")
TARGET_NAME=$(basename "$ROLLBACK_DIR")

echo ""
echo "ROLLBACK"
echo "  Current : $CURRENT_NAME"
echo "  Target  : $TARGET_NAME"
echo ""
read -p "Proceed? [y/N] " -r CONFIRM
if [[ ! "$CONFIRM" =~ ^[Yy]$ ]]; then
  echo "Aborted."
  exit 0
fi

# ─── Switch symlinks ─────────────────────────────────────────────
log "ROLLBACK: $CURRENT_NAME → $TARGET_NAME"

ln -sfn "$ROLLBACK_DIR" "${CURRENT_LINK}.tmp"
mv -Tf "${CURRENT_LINK}.tmp" "$CURRENT_LINK"

ln -sfn "$CURRENT_LINK/public" "${WEB_LINK}.tmp"
mv -Tf "${WEB_LINK}.tmp" "$WEB_LINK"

# Clear caches
cd "$ROLLBACK_DIR"
$PHP_BIN artisan config:clear 2>/dev/null || true
$PHP_BIN artisan route:clear  2>/dev/null || true
$PHP_BIN artisan view:clear   2>/dev/null || true
$PHP_BIN artisan optimize     2>/dev/null || true

# Reload PHP-FPM
# the FPM matching the PHP binary of the app (as deploy_release.sh does), not a hard-coded version
if command -v systemctl &> /dev/null; then
  RB_PHP_VER=$($PHP_BIN -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;' 2>/dev/null)
  sudo systemctl reload "php${RB_PHP_VER:-8.4}-fpm" 2>/dev/null || true
fi

# ADR-964.5 — queue workers keep the code they started with : without a restart, billing jobs would run the release
# being rolled back FROM for up to an hour (--max-time=3600). Same services as deploy_release.sh [6/9].
ENV_TAG=$(basename "$APP_PATH")
# ADR-973 — rolling back to a release older than the queue topology : units must match it (no crash loop, nothing purged).
# The helper comes from THIS rollback script's directory (the tooling being run), never from the older release.
COMPAT="$TOOLING_DIR/queue-units-compat.sh"
if [ -x "$COMPAT" ] && command -v systemctl &> /dev/null; then
  while read -r action unit; do
    case "$action" in
      stop-and-disable)
        # jobs still waiting for these profiles are reported (kept, never purged) : deployment file §10 gives the drain
        [ -f "$TOOLING_DIR/../artisan" ] && (cd "$TOOLING_DIR/.." && $PHP_BIN artisan queue:topology --pending=exports,long 2>&1 | tee -a "$LOG_FILE") || true
        sudo systemctl stop --no-block "$unit" 2>/dev/null; sudo systemctl disable "$unit" 2>/dev/null
        log "  $unit stopped (target release predates ADR-973 ; its jobs stay in the table — see deployment §10 to drain them)" ;;
      rewritten) log "  $unit back to its pre-ADR-973 command" ;;
    esac
  done < <(sudo "$COMPAT" "$ROLLBACK_DIR" /etc/systemd/system "$ENV_TAG")
  sudo systemctl daemon-reload 2>/dev/null || true
fi
for svc in "leezr-queue-ai-${ENV_TAG}" "leezr-queue-default-${ENV_TAG}" "leezr-queue-exports-${ENV_TAG}"; do # ADR-973 : + exports
  if command -v systemctl &> /dev/null && sudo systemctl is-enabled "$svc" &>/dev/null; then
    sudo systemctl restart --no-block "$svc" 2>/dev/null && log "  queue worker restarted ($svc)" || log "  WARN: queue worker restart failed ($svc)"
  fi
done
$PHP_BIN artisan queue:restart 2>/dev/null || true # any non-systemd worker (crontab safety net) exits after its job

log "ROLLBACK OK: current → $TARGET_NAME"
echo ""
echo "Rollback complete: current → $TARGET_NAME"
echo ""
echo "NOTE: the database schema was NOT rolled back (no migrate:rollback in production : some down() methods"
echo "      refuse or cannot restore rewritten data). If the previous code cannot run on the migrated schema,"
echo "      restore the pre-deploy backup (docs/bmad/prod/PROD-DOSSIER-consolide.md §6), owner decision."
echo ""
