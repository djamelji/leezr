#!/bin/bash
# ADR-962.39 — REAL concurrency proof of the « last super admin » rule (MySQL ; the PHPUnit suite runs on SQLite where
# row locks do nothing). Two processes remove a DIFFERENT super admin at the same moment, out of exactly two.
# Usage : RACE_DB=<scratch mysql database, migrated + PlatformSeeder> tests/concurrency/last-super-admin-race.sh
# Never point RACE_DB at a real or shared database : the setup removes every super admin of that database.
set -u
: "${RACE_DB:?set RACE_DB to a scratch database}"
D=$(cd "$(dirname "$0")" && pwd)
tk() { DB_DATABASE="$RACE_DB" "$@" php artisan tinker --execute="require '$D/$F';" </dev/null 2>/dev/null | tail -1; }
left() { DB_DATABASE="$RACE_DB" php artisan tinker --execute='echo DB::table("platform_role_user")->where("platform_role_id", \App\Platform\Models\PlatformRole::where("key","super_admin")->value("id"))->count();' </dev/null 2>/dev/null | tail -1; }
race() {
  F=last-super-admin-setup.php; ids=$(tk env); a=${ids%,*}; b=${ids#*,}
  F=last-super-admin-remove.php
  (tk env RACE_MODE="$1" RACE_TARGET="$a"; echo) & (tk env RACE_MODE="$1" RACE_TARGET="$b"; echo) & wait
  echo "super admins left : $(left)"
}
echo "== without lock (former logic) — expected : both 200, 0 left"; race unlocked
echo "== with the hotfix lock — expected : one 200, one 409, 1 left"; for i in 1 2 3; do race locked; done
