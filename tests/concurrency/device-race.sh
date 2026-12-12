#!/bin/bash
# ADR-967.2 (DM-2.1) — REAL concurrency proof of the device credentials (MySQL ; the PHPUnit suite runs on SQLite where
# row locks do nothing). Each scenario starts two independent PHP processes that act at the same instant.
# Usage : RACE_DB=leezr_live_cockpit tests/concurrency/device-race.sh   (migrated + PlatformSeeder ; never a shared or PROD base)
# The setup only ADDS rows (one operator, one role, pairings, devices tagged « race… »).
set -u
: "${RACE_DB:?set RACE_DB to the isolated, authorised database}"
# RACE_DRIVER=sqlite + RACE_DB=<scratch file> : REHEARSAL of the scripts only (SQLite serialises writers : no race proof).
DRIVER="${RACE_DRIVER:-mysql}"
if [ "$DRIVER" = mysql ]; then
  case "$RACE_DB" in leezr_live_cockpit|*_scratch|*_race) ;; *) echo "refused : RACE_DB=$RACE_DB is not an isolated database"; exit 2;; esac
fi
D=$(cd "$(dirname "$0")" && pwd)
TMP=$(mktemp -d)
tk() { DB_CONNECTION="$DRIVER" DB_DATABASE="$RACE_DB" php artisan tinker --execute="require '$D/$1';" </dev/null 2>/dev/null | tail -1; }
code() { echo "$1" | php -r '$s=json_decode(stream_get_contents(STDIN),true);echo $s[$argv[1]]??"";' "$2"; }
FAIL=0
check() { if echo "$2" | grep -Eq "$3"; then echo "  ok   $1 : $2"; else echo "  FAIL $1 : $2 (expected /$3/)"; FAIL=1; fi; }

race() { # name setup-mode actA actB
  local setup at
  setup=$(RACE_MODE="$2" tk device-race-setup.php)
  at=$(php -r 'printf("%.3f", microtime(true) + 3);')
  RACE_SETUP="$setup" RACE_AT="$at" RACE_ACT="$3" RACE_CODE="$(code "$setup" code_a)" tk device-race-act.php > "$TMP/a" &
  RACE_SETUP="$setup" RACE_AT="$at" RACE_ACT="$4" RACE_CODE="$(code "$setup" code_b)" tk device-race-act.php > "$TMP/b" &
  wait
  STATE=$(RACE_SETUP="$setup" tk device-race-check.php)
  echo "$1 — a=$(cat "$TMP/a") b=$(cat "$TMP/b")"
}

for i in ${RACE_ROUNDS:-1 2 3}; do
  race "double exchange #$i" exchange exchange exchange;           check "one device, one family" "$STATE" '"devices":1,.*"live_families":1'
  race "double refresh #$i" refresh refresh refresh;                check "no two live families" "$STATE" '"live_families":(0|1),'
  race "refresh vs suspend #$i" refresh refresh suspend;            check "suspended, nothing live" "$STATE" '"status":"suspended","live_refresh":0'
  race "refresh vs revoke #$i" refresh refresh revoke;              check "revoked, nothing live" "$STATE" '"status":"revoked","live_refresh":0'
  race "double re-pairing #$i" repair exchange exchange;            check "one device, one live family" "$STATE" '"devices":1,"status":"active","live_refresh":1,"live_families":1'
  race "rbac vs exchange #$i" rbac exchange detach;                 check "never usable while uncovered" "$STATE" '"usable_but_uncovered":0'
  race "double heartbeat #$i" heartbeat beat beat;                  check "one open session" "$STATE" '"open_sessions":1,'
  race "double sweep #$i" silent sweep sweep;                       check "one alert for the episode" "$STATE" '"offline_alerts":1,"mass_open":0,'
  race "double sweep, mass #$i" mass sweep sweep;                   check "one collective alert, no individual" "$STATE" '"offline_alerts":0,"mass_open":1,'
  race "prune vs rotation #$i" prune refresh prune;                 check "live family rotated, closed one purged" "$STATE" '"live_refresh":1,"live_families":1,"closed_left":0'
done
exit $FAIL
