#!/usr/bin/env bash
# M-A (2026-12-14) — PROD migration rehearsal, ON AN ISOLATED LOCAL CLONE ONLY. Never touches a server or PROD.
#
#   scripts/recipe/prod-rehearsal.sh --defaults-file=<mysql option file> --old=<checkout at the PROD sha> --seed
#       synthetic: the PROD code builds and seeds the schema (migrate + db:seed), then the candidate upgrades it.
#   scripts/recipe/prod-rehearsal.sh --defaults-file=<f> --old=<checkout> --dump=<copy of a PROD backup .sql[.gz]>
#       real data: ONLY with the owner's explicit authorisation to use a PROD backup. The copy stays local; the clone
#       is dropped at the end unless --keep.
#
# Steps (stop at the first failure):
#   1. clone leezr_recipe_prodreh_<stamp>, loaded by the old code (seed) or from the dump;
#   2. the OLD code sees 0 pending migration (the clone IS the PROD schema);
#   3. business row counts before;
#   4. the CANDIDATE runs the PROD deploy sequence: migrate --force (timed) → system:sync --force → notifications:check-topics;
#   5. 0 pending; business row counts unchanged;
#   6. application rollback: the OLD code boots on the migrated schema (route:list, migrate:status), then
#      scripts/recipe/old-code-smoke.php reads and re-inserts (rolled back) one row of every model.
# The candidate is the checkout this script lives in. Report: storage/logs/prod-rehearsal-<stamp>.log
set -euo pipefail
SEED=0; KEEP=0; DUMP=""
for a in "$@"; do case "$a" in
  --defaults-file=*) CNF="${a#*=}";; --old=*) OLD="${a#*=}";; --seed) SEED=1;; --dump=*) DUMP="${a#*=}";; --keep) KEEP=1;;
  *) echo "unknown argument $a" >&2; exit 2;; esac; done
: "${CNF:?--defaults-file required}" "${OLD:?--old required (a checkout at the PROD sha, with its own vendor)}"
[ "$SEED" = 1 ] || [ -n "$DUMP" ] || { echo "--seed or --dump=<file> required" >&2; exit 2; }
NEW="$(cd "$(dirname "$0")/../.." && pwd)"; OLD="$(cd "$OLD" && pwd)"
[ "$NEW" != "$OLD" ] || { echo "--old must be another checkout" >&2; exit 2; }
STAMP=$(date -u +%Y%m%dT%H%M%SZ); DB="leezr_recipe_prodreh_$(date -u +%Y%m%d%H%M%S)"
LOG="$NEW/storage/logs/prod-rehearsal-$STAMP.log"; mkdir -p "$(dirname "$LOG")"
exec > >(tee -a "$LOG") 2>&1

mysqlc() { mysql --defaults-extra-file="$CNF" "$@"; }
# APP_ENV=production : same code paths as PROD (seeders, flags) ; the clone name is checked by every step
# one key for the whole run (data encrypted while seeding stays readable) ; a PROD copy keeps PROD-encrypted values the
# smoke cannot decrypt — reported as such, never as an incompatibility. Local MySQL credentials (REHEARSAL_DB_*).
export REH_ENV="APP_ENV=production APP_KEY=base64:$(openssl rand -base64 32) DB_CONNECTION=mysql DB_HOST=${REHEARSAL_DB_HOST:-127.0.0.1} DB_PORT=${REHEARSAL_DB_PORT:-3306} DB_USERNAME=${REHEARSAL_DB_USER:-root} DB_PASSWORD=${REHEARSAL_DB_PASSWORD:-} QUEUE_CONNECTION=sync CACHE_STORE=array SESSION_DRIVER=array BROADCAST_CONNECTION=null MAIL_MAILER=array"
art() { local dir="$1"; shift; (cd "$dir" && env $REH_ENV DB_DATABASE="$DB" php artisan "$@" --no-interaction < /dev/null); }
TABLES="companies users subscriptions invoices payments company_modules workforce_employment_contracts workforce_time_entries workforce_leave_ledger_entries documents notification_events"
counts() { for t in $TABLES; do printf '%s=%s ' "$t" "$(mysqlc -N "$DB" -e "SELECT COUNT(*) FROM \`$t\`" 2>/dev/null || echo absent)"; done; echo; }
cleanup() { [ "$KEEP" = 1 ] && { echo "kept: $DB"; return; }; mysqlc -e "DROP DATABASE IF EXISTS \`$DB\`"; echo "dropped: $DB"; }
trap cleanup EXIT

echo "== rehearsal $STAMP : old $(git -C "$OLD" rev-parse --short HEAD) → candidate $(git -C "$NEW" rev-parse --short HEAD), clone $DB"
[ -z "$(git -C "$NEW" status --porcelain --untracked-files=no)" ] || { echo "candidate checkout not clean" >&2; exit 3; }
mysqlc -e "CREATE DATABASE \`$DB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
if [ -n "$DUMP" ]; then
  echo "== 1. load the PROD copy (owner authorisation required) — and prove the RESTORE, not only the backup"
  # B3/B6 — a PROD copy holds real companies : nothing may leave this machine. Jobs are discarded (null queue), mail is
  # kept in memory, broadcasting is off, and every outbound HTTP call (webhooks, Stripe, Urssaf, AI) goes to a dead proxy.
  # The PROD-encrypted secrets are unreadable anyway (random APP_KEY). The scheduler is never run by this script.
  export REH_ENV="$REH_ENV QUEUE_CONNECTION=null HTTP_PROXY=http://127.0.0.1:9 HTTPS_PROXY=http://127.0.0.1:9 http_proxy=http://127.0.0.1:9 https_proxy=http://127.0.0.1:9 NO_PROXY= no_proxy="
  echo "neutralised: queue=null mail=array broadcast=null outbound-http=dead-proxy scheduler=not-run"
  cat_dump() { case "$DUMP" in *.gz) gunzip -c "$DUMP";; *) cat "$DUMP";; esac; }
  case "$DUMP" in *.gz) gzip -t "$DUMP" || { echo "FAILED: corrupted gzip" >&2; exit 6; };; esac
  cat_dump | tail -c 4096 | grep -q "Dump completed" || { echo "FAILED: incomplete dump (no 'Dump completed' marker)" >&2; exit 6; }
  CT=$(cat_dump | grep -c "^CREATE TABLE" || true)
  # a MySQL (GTID) dump restored on a GTID server : the GTID_PURGED line is filtered (MariaDB dumps carry none)
  cat_dump | sed '/^SET @@GLOBAL.GTID_PURGED/,/;$/d' | mysqlc "$DB"
  RT=$(mysqlc -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$DB' AND table_type='BASE TABLE'")
  echo "restore: $RT tables restored / $CT CREATE TABLE in the dump"
  [ "$RT" = "$CT" ] && [ "$RT" -gt 0 ] || { echo "FAILED: the restore is incomplete" >&2; exit 6; }
else
  echo "== 1. synthetic PROD : the old code migrates and seeds (system data + the local demo dataset : companies, people, billing)"
  art "$OLD" migrate --force | tail -1
  (cd "$OLD" && env $REH_ENV APP_ENV=local DB_DATABASE="$DB" php artisan db:seed --force --no-interaction < /dev/null | tail -1)
fi

echo "== 2. the old code sees the PROD schema complete"
P=$(art "$OLD" migrate:status | grep -c Pending || true); echo "pending for the old code: $P"; [ "$P" = 0 ] || { echo "FAILED: the clone is not at the PROD schema" >&2; exit 4; }
echo "candidate pending: $(art "$NEW" migrate:status | grep -c Pending || true)"

echo "== 3. counts before"; BEFORE=$(counts); echo "$BEFORE"

echo "== 4. PROD deploy sequence with the candidate"
T0=$(date +%s); art "$NEW" migrate --force | grep -E "DONE|FAIL|ERROR" | sed -E 's/\.{3,}/ /'; T1=$(date +%s)
echo "migrate duration: $((T1-T0)) s"
art "$NEW" system:sync --force --json="$NEW/storage/logs/prod-rehearsal-$STAMP-system-sync.json" | tail -2
art "$NEW" notifications:check-topics | tail -2

echo "== 5. complete and lossless"
P=$(art "$NEW" migrate:status | grep -c Pending || true); echo "pending after: $P"; [ "$P" = 0 ] || { echo "FAILED: pending migrations" >&2; exit 5; }
AFTER=$(counts); echo "$AFTER"; [ "$BEFORE" = "$AFTER" ] || { echo "FAILED: business row counts changed" >&2; exit 5; }

echo "== 6. application rollback: the old code on the migrated schema"
art "$OLD" route:list > /dev/null && echo "old code boots (route:list OK)"
echo "old code sees pending: $(art "$OLD" migrate:status | grep -c Pending || true) (expected 0: it ignores newer migrations it does not know)"
(cd "$OLD" && env $REH_ENV DB_DATABASE="$DB" php "$NEW/scripts/recipe/old-code-smoke.php") | grep -vE "^OK " | tail -40

echo "== REHEARSAL OK — report $LOG"
