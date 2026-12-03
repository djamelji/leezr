#!/usr/bin/env bash
# One-off DEV maintenance (ADR-934.4) — web3 ONLY : backup, APP_DEBUG=false, lock the accounts deploy:preflight refuses.
# Public logs : no secret, no hash, no public value, e-mails masked by the lock tool.   bash dev-934.sh <ops-dir> <expected-count>
set -euo pipefail
OPS="$1"; EXPECTED="$2"; APP=/var/www/clients/client1/web3; SH="$APP/shared"; ENVF="$SH/.env"; TS=$(date +%Y%m%d-%H%M%S)
PHP=php8.4; command -v $PHP >/dev/null || PHP=php
say() { echo "== $*"; }
v() { { $SUDO cat "$ENVF" | grep -E "^$1=" || true; } | head -1 | cut -d= -f2- | sed -e 's/[[:space:]]*#.*$//' -e 's/^"\(.*\)"$/\1/' -e "s/^'\(.*\)'\$/\1/" -e 's/[[:space:]]*$//'; }
SUDO=""; [ -r "$ENVF" ] && [ -w "$ENVF" ] || SUDO="sudo -n"
[ "$(v APP_ENV)" != production ] || { echo "REFUSED: APP_ENV=production on web3"; exit 1; }
DB=$(v DB_DATABASE); [ "$DB" = c1leezrdev ] || { echo "REFUSED: database is not c1leezrdev"; exit 1; }
say "target web3 / $DB (env file owner: $(stat -c '%U:%G %a' "$ENVF"))"

BK="$SH/backups/maintenance-934-$TS"; mkdir -p "$BK"; chmod 700 "$BK"
CNF=$(mktemp); chmod 600 "$CNF"; trap 'rm -f "$CNF"' EXIT
printf '[client]\nhost=%s\nport=%s\nuser=%s\npassword=%s\ndatabase=%s\n' "$(v DB_HOST)" "$(v DB_PORT || true)" "$(v DB_USERNAME)" "$(v DB_PASSWORD)" "$DB" > "$CNF"
sed -i 's/^port=$/port=3306/' "$CNF"

say "1. backups (server only, chmod 600) → $BK"
$SUDO cp -p "$ENVF" "$BK/env.bak"; $SUDO chmod 600 "$BK/env.bak"; $SUDO chown "$(id -un)" "$BK/env.bak" 2>/dev/null || true
TABLES=$(mysql --defaults-extra-file="$CNF" -N -e "SHOW TABLES" | grep -xE 'users|platform_users|sessions|personal_access_tokens|password_reset_tokens|platform_password_reset_tokens' | tr '\n' ' ')
mysqldump --defaults-extra-file="$CNF" --single-transaction --no-tablespaces "$DB" $TABLES | gzip -c > "$BK/accounts.sql.gz"
chmod 600 "$BK/accounts.sql.gz"; gzip -t "$BK/accounts.sql.gz"
echo "tables: $TABLES · dump $(stat -c %s "$BK/accounts.sql.gz") bytes · env backup ok"

say "2. target accounts (deploy:preflight's exact set)"
P="$PHP -d auto_prepend_file=$OPS/SeedCredentials.php"
OUT=$($P "$OPS/dev-934-targets.php" "$CNF" "$OPS/DeployPreflightCommand.php"); ONLY=$(echo "$OUT" | sed -n 1p); COUNTS=$(echo "$OUT" | sed -n 2p)
echo "$ONLY"; echo "$COUNTS"
N=$(echo "$COUNTS" | sed -E 's/^targets=([0-9]+).*/\1/'); KEEP=$(echo "$COUNTS" | sed -E 's/.*platform_private_remaining=([0-9]+).*/\1/')
LOCK=1
[ "$N" = "$EXPECTED" ] || { echo "STOP: $N accounts found, $EXPECTED expected — nothing locked"; LOCK=0; }
[ "$KEEP" -ge 1 ] || { echo "STOP: no Platform account with a private password would remain — nothing locked"; LOCK=0; }

if [ "$LOCK" = 1 ]; then
  say "3. export of the rows the lock changes (server only)"
  $P "$OPS/lock-demo-accounts.php" "$CNF" $ONLY --export > "$BK/locked-rows.json"; chmod 600 "$BK/locked-rows.json"; echo "export $(stat -c %s "$BK/locked-rows.json") bytes"
  say "4. simulation (rollback)"
  SIM=$($P "$OPS/lock-demo-accounts.php" "$CNF" $ONLY 2>&1) || true; echo "$SIM"
  if echo "$SIM" | grep -q "SIMULATION VERTE"; then
    say "5. application"
    $P "$OPS/lock-demo-accounts.php" "$CNF" $ONLY --apply --confirm-database="$DB"
  else echo "STOP: simulation not green — nothing applied"; LOCK=0; fi
fi

say "6. APP_DEBUG=false"
echo "before: APP_DEBUG=$(v APP_DEBUG)"
$SUDO sed -i 's/^APP_DEBUG=.*/APP_DEBUG=false/' "$ENVF"
echo "after:  APP_DEBUG=$(v APP_DEBUG) · owner $(stat -c '%U:%G %a' "$ENVF")"

say "7. verification (the two preflight refusals)"
$P "$OPS/dev-934-targets.php" "$CNF" "$OPS/DeployPreflightCommand.php" | sed -n 2p
[ "$(v APP_DEBUG)" = false ] && echo "APP_DEBUG off" || { echo "APP_DEBUG still on"; exit 1; }
[ "$LOCK" = 1 ] || exit 1
say "done — backups in $BK"
