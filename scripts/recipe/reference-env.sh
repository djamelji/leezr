#!/usr/bin/env bash
# R0 (ChatGPT, 2026-12-16) — a REPRODUCIBLE recipe environment, built FROM AN EMPTY DATABASE by the candidate's own code :
# no historical clone, no dump, no state left by earlier specs.
#
#   scripts/recipe/reference-env.sh --defaults-file=<mysql option file> --clone=leezr_recipe_<name> \
#       --password-file=<fixture password file> [--clock=<ISO UTC>]
#
# --password-file (or LEEZR_SEED_PASSWORD_FILE) is REQUIRED : every account the seeders create gets its content
# (SeedCredentials : local + loopback database only, >= 12 characters, never a public value). At run time the browser
# specs read the SAME file : AUDIT_PASSWORD_FILE, P2_PASSWORD_FILE, P2_OWNER_PASSWORD_FILE and
# P2_RECIPIENT_PASSWORD_FILE all point to it (tests/e2e/helpers.js FIXTURE_PASSWORD). The value is never printed.
#
# 1. creates the database (convention leezr_recipe_…, must not exist) and MARKS it (_recipe_clone_identity) BEFORE any
#    write : every recipe step — RecipeReferenceSeeder included — refuses an unmarked base, the shared DEV and PROD ;
# 2. migrate --force with the candidate code of this checkout ;
# 3. the ordinary local seed (DatabaseSeeder, APP_ENV=local : system data + demo companies) then RecipeReferenceSeeder
#    (every profile of the reference journeys, by stable keys) ;
# 4. system:sync --force → notifications:check-topics (the PROD deploy sequence) ;
# 5. writes the recipe clock (default 2027-01-20T06:00:00Z, the reference journeys' date, RUNNING from the build) under
#    storage/app — before the seed, so the data is dated on the recipe day ;
# 6. prints the environment identity : candidate SHA, schema fingerprint, data fingerprint (exact row count per table).
# The PHP environment of the recipe (recipe APP_KEY, drivers) is the caller's (RECIPE env file, never committed) : data
# is encrypted while seeding with that same key, so it stays readable. Never touches a server or PROD.
#
# Serving and running the reference specs on it (same PHP environment ; the spec fixtures — e2e:php, e2e:* — use it too) :
#   DB_DATABASE=<clone> CACHE_STORE=database RECIPE_CLOCK_FILE=$PWD/storage/app/recipe-clock-<clone>.txt
#   QUEUE_CONNECTION=sync SESSION_DRIVER=database DOCUMENT_SCANNER=simulated COMPANY_EXCEPTIONAL_EXPORT_ENABLED=true (ADR-982)
#   APP_URL / SANCTUM_STATEFUL_DOMAINS = the served address ; REDIS_PREFIX / CACHE_PREFIX of the clone ;
#   php -d variables_order=EGPCS -S 127.0.0.1:<port> vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php (from public/)
#   E2E_BASE_URL=http://127.0.0.1:<port> E2E_DB_DATABASE=<clone> AUDIT_PASSWORD_FILE=<file> P2_PASSWORD_FILE=<file> \
#     P2_OWNER_PASSWORD_FILE=<file> P2_RECIPIENT_PASSWORD_FILE=<file> npx playwright test <specs> --workers=1
# Ids are never hard-coded by the specs : tests/e2e/recipe-refs.js resolves them by stable keys.
set -euo pipefail
CLOCK="2027-01-20T06:00:00Z"; PWFILE="${LEEZR_SEED_PASSWORD_FILE:-}"
for a in "$@"; do case "$a" in
  --defaults-file=*) CNF="${a#*=}";; --clone=*) DST="${a#*=}";; --clock=*) CLOCK="${a#*=}";; --password-file=*) PWFILE="${a#*=}";;
  *) echo "unknown argument $a" >&2; exit 2;; esac; done
: "${CNF:?--defaults-file required}" "${DST:?--clone required}"
[ -n "$PWFILE" ] && [ -r "$PWFILE" ] || { echo "refused : --password-file=<readable file> (or LEEZR_SEED_PASSWORD_FILE) required" >&2; exit 2; }
[ "$(tr -d '[:space:]' < "$PWFILE" | wc -c)" -ge 12 ] || { echo "refused : the fixture password file holds fewer than 12 characters" >&2; exit 2; }
PWFILE="$(cd "$(dirname "$PWFILE")" && pwd)/$(basename "$PWFILE")"
export LEEZR_SEED_PASSWORD_FILE="$PWFILE"
# the recipe clock only applies with a cache isolated from the machine's file cache (App\Core\System\RecipeClock)
export CACHE_STORE="${CACHE_STORE:-database}"
[ "$CACHE_STORE" != file ] || { echo "refused : CACHE_STORE=file (the recipe clock needs an isolated cache)" >&2; exit 2; }
[[ "$DST" =~ ^leezr_recipe_[a-z0-9_]+$ ]] || { echo "refused : $DST does not follow the recipe clone convention" >&2; exit 2; }
case "$DST" in *prod*|*dev*) echo "refused : $DST looks like DEV / PROD" >&2; exit 2;; esac
cd "$(dirname "$0")/../.."
mysqlc() { mysql --defaults-extra-file="$CNF" "$@"; }
[ -z "$(mysqlc -N -e "show databases like '$DST'")" ] || { echo "refused : $DST already exists (scripts/recipe/drop-clone.sh)" >&2; exit 4; }

mysqlc -e "CREATE DATABASE \`$DST\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
mysqlc "$DST" -e "CREATE TABLE _recipe_clone_identity (database_name VARCHAR(64) NOT NULL PRIMARY KEY, source_database VARCHAR(64) NOT NULL, source_dump_sha256 CHAR(64) NOT NULL, created_at DATETIME NOT NULL);
  INSERT INTO _recipe_clone_identity VALUES ('$DST', 'empty:reference@$(git rev-parse --short HEAD)', REPEAT('0', 64), UTC_TIMESTAMP());"

export DB_DATABASE="$DST"
# jobs run inline while building : otherwise the caller's queue left jobs behind (InvoiceCreated…) and the data
# fingerprint depended on the caller's environment (Release Guardian, 3d9cdc74)
export QUEUE_CONNECTION=sync
# a RUNNING clock (App\Core\System\RecipeClock) : it starts at $CLOCK now and advances in real time — a frozen clock never
# closes a limiter window (15 logins per minute…), so a full campaign, or its second run, would stay throttled
CLOCK_FILE="storage/app/recipe-clock-$DST.txt"; printf '%s\nrunning\n' "$CLOCK" > "$CLOCK_FILE"; export RECIPE_CLOCK_FILE="$PWD/$CLOCK_FILE"
php artisan migrate --force --no-interaction > /dev/null
APP_ENV=local php artisan db:seed --force --no-interaction > /dev/null
APP_ENV=local php artisan db:seed --class='Database\Seeders\RecipeReferenceSeeder' --force --no-interaction > /dev/null
php artisan system:sync --force --no-interaction | tail -1
php artisan notifications:check-topics | tail -1

SCHEMA=$(mysqlc -N -e "set session group_concat_max_len = 16777216; select sha2(group_concat(concat(table_name,'.',column_name,':',column_type) order by table_name, ordinal_position separator '|'), 256) from information_schema.columns where table_schema='$DST'")
# the EXACT row count of every table (information_schema.table_rows is an InnoDB estimate : two identical bases differ),
# kept next to the clock file so two environments can be compared table by table
COUNT_SQL=""
for t in $(mysqlc -N -e "select table_name from information_schema.tables where table_schema='$DST' and table_type='BASE TABLE' order by table_name"); do
  COUNT_SQL+="select '$t', count(*) from \`$t\` union all "
done
COUNTS_FILE="storage/app/recipe-identity-$DST.txt"
mysqlc -N "$DST" -e "${COUNT_SQL% union all }" | awk '{print $1"="$2}' > "$COUNTS_FILE"
COUNTS=$(cat "$COUNTS_FILE")
echo "== reference recipe environment ready"
echo "clone     : $DST"
echo "candidate : $(git rev-parse HEAD)$( [ -n "$(git status --porcelain -- app config database routes resources)" ] && echo ' (+ uncommitted changes)')"
echo "clock     : $CLOCK, running since $(date -u -r "$CLOCK_FILE" +%Y-%m-%dT%H:%M:%SZ) real time ($CLOCK_FILE)"
echo "schema    : $SCHEMA"
echo "users     : $(mysqlc -N "$DST" -e 'select count(*) from users') · companies $(mysqlc -N "$DST" -e 'select count(*) from companies')"
echo "data      : $(printf '%s' "$COUNTS" | shasum -a 256 | cut -d' ' -f1) (exact row count per table : $COUNTS_FILE)"
