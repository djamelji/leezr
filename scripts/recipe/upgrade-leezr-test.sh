#!/usr/bin/env bash
# Workforce 6.0 RC — controlled local upgrade of leezr.test (doc 40).
#
#   scripts/recipe/upgrade-leezr-test.sh --defaults-file=<mysql option file>            # PLAN : read only (pending migrations, counts)
#   scripts/recipe/upgrade-leezr-test.sh --defaults-file=<f> --rehearse=leezr_recipe_rc  # fresh clone of leezr, full upgrade ON THE CLONE
#   scripts/recipe/upgrade-leezr-test.sh --defaults-file=<f> --apply --i-have-go          # leezr : verified backup, then upgrade
#
# Steps on the target : pending list → migrate --force → system:sync --force → notifications:check-topics → no pending →
# business row counts unchanged (time entries, leave ledger, contracts, amendments, expenses, notifications). Any failure
# stops the script (set -e) ; the backup taken before --apply is the rollback (see doc 40 §11).
set -euo pipefail
MODE=plan; GO=0
for a in "$@"; do case "$a" in
  --defaults-file=*) CNF="${a#*=}";; --rehearse=*) MODE=rehearse; CLONE="${a#*=}";; --apply) MODE=apply;; --i-have-go) GO=1;;
  *) echo "unknown argument $a" >&2; exit 2;; esac; done
: "${CNF:?--defaults-file required}"
cd "$(dirname "$0")/../.."
SRC=leezr
TABLES="workforce_time_entries workforce_leave_ledger_entries workforce_employment_contracts workforce_contract_amendments workforce_expenses notification_events"

counts() { for t in $TABLES; do printf '%s=%s ' "$t" "$(mysql --defaults-extra-file="$CNF" -N "$1" -e "SELECT COUNT(*) FROM \`$t\`" 2>/dev/null || echo absent)"; done; echo; }
artisan() { env APP_ENV=local DB_DATABASE="$1" php artisan "${@:2}"; }
upgrade() {
  local db="$1" stamp; stamp=$(date -u +%Y%m%dT%H%M%SZ)
  echo "== target $db"; [ "$(artisan "$db" tinker --execute='echo DB::connection()->getDatabaseName();' 2>/dev/null | tail -1)" = "$db" ] || { echo "refused : the application does not resolve $db" >&2; exit 3; }
  echo "-- before : $(counts "$db")"; local before; before=$(counts "$db")
  artisan "$db" migrate:status | grep Pending || echo "(no pending migration)"
  artisan "$db" migrate --force
  artisan "$db" system:sync --force --json="storage/logs/system-sync-$db-$stamp.json"
  artisan "$db" notifications:check-topics
  if artisan "$db" migrate:status | grep -q Pending; then echo "FAILED : migrations still pending" >&2; exit 4; fi
  local after; after=$(counts "$db"); echo "-- after  : $after"
  [ "$before" = "$after" ] || { echo "FAILED : business row counts changed" >&2; exit 5; }
  echo "== $db upgraded ; system-sync report storage/logs/system-sync-$db-$stamp.json"
}

case "$MODE" in
  plan)
    echo "PLAN (read only) — $SRC"; artisan "$SRC" migrate:status | grep Pending || echo "(no pending migration)"
    echo "counts : $(counts "$SRC")"; artisan "$SRC" notifications:check-topics || true ;;
  rehearse)
    bash scripts/recipe/make-clone.sh --defaults-file="$CNF" --source="$SRC" --clone="$CLONE"
    upgrade "$CLONE" ;;
  apply)
    [ "$GO" = 1 ] || { echo "refused : --apply needs --i-have-go (a distinct GO from the owner)" >&2; exit 2; }
    DIR=storage/app/upgrade-backups; mkdir -p "$DIR"; DUMP="$DIR/$SRC-$(date -u +%Y%m%dT%H%M%SZ).sql"
    mysqldump --defaults-extra-file="$CNF" --single-transaction --set-gtid-purged=OFF --routines --triggers --hex-blob "$SRC" > "$DUMP"
    shasum -a 256 "$DUMP" > "$DUMP.sha256"; grep -q "Dump completed" "$DUMP" || { echo "FAILED : incomplete backup" >&2; exit 6; }
    echo "backup $DUMP ($(cut -d' ' -f1 "$DUMP.sha256"))"
    upgrade "$SRC" ;;
esac
