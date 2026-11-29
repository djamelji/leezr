#!/usr/bin/env bash
# Leezr — server hardening run ONLY by the existing GitHub Actions pipeline (operation « harden », approval of the
# protected `production` environment), as root through the deployment account. Prints nothing secret : no password,
# no hash, no e-mail (masked), only fingerprints of PUBLIC keys and counts. GitHub Actions logs of this repository
# are public.
#
#   sudo bash harden-server.sh <check|apply> <ci-user> <ops-dir>
set -euo pipefail
MODE="${1:?check|apply}"; CI_USER="${2:?ci user}"; OPS="${3:?ops dir}"
[ "$(id -u)" = 0 ] || { echo "run as root"; exit 1; }
mask() { sed -E 's/[[:alnum:]._%+-]+@[[:alnum:].-]+/<e-mail>/g'; }
say() { echo "== $*"; }
APPS="/var/www/clients/client1/web3 /var/www/clients/client1/web2"

say "host key (pin as VPS_KNOWN_HOSTS)"
for k in /etc/ssh/ssh_host_ed25519_key.pub; do ssh-keygen -lf "$k"; done

say "S4 — SSH password authentication"
sshd -T 2>/dev/null | grep -Ei '^(passwordauthentication|kbdinteractiveauthentication|permitrootlogin) '
if [ "$MODE" = apply ]; then
  printf 'PasswordAuthentication no\nKbdInteractiveAuthentication no\nPermitRootLogin prohibit-password\n' > /etc/ssh/sshd_config.d/00-leezr-hardening.conf
  sshd -t && { systemctl reload ssh 2>/dev/null || systemctl reload sshd; }
  sshd -T | grep -Ei '^(passwordauthentication|kbdinteractiveauthentication|permitrootlogin) '
fi

say "S5 — authorized keys (public fingerprints only)"
for u in root "$CI_USER" jliouidevleezr jliouiprodleezr; do
  H=$(getent passwd "$u" | cut -d: -f6) || continue
  [ -f "$H/.ssh/authorized_keys" ] || { echo "$u : none"; continue; }
  echo "$u :"; ssh-keygen -lf "$H/.ssh/authorized_keys" 2>/dev/null | mask | sed 's/^/   /'
done

say "legacy webhook"
for f in /var/www/clients/client1/web2/web/webhook.php /var/www/clients/client1/web3/web/webhook.php; do
  [ -e "$f" ] || continue
  if grep -q "RETIRED (ADR-833" "$f"; then echo "$f : retired stub (410)"; else
    echo "$f : LIVE legacy endpoint"; [ "$MODE" = apply ] && { rm -f "$(readlink -f "$f")"; echo "   removed"; }; fi
done

say "least privilege — helper, sudoers, workers (deploy/root/provision.sh)"
if [ "$MODE" = apply ]; then bash "$OPS/provision.sh" "$CI_USER" "$CI_USER" | mask; else
  [ -x /usr/local/sbin/leezr-deploy-helper ] && echo "helper present" || echo "helper missing"; fi

say "S7 — accounts still accepting the PUBLIC demo password (ids and counts only)"
for APP in $APPS; do
  ENVF="$APP/shared/.env"; [ -f "$ENVF" ] || continue
  CNF=$(mktemp); chmod 600 "$CNF"
  php8.4 -r '$e=parse_ini_file($argv[1],false,INI_SCANNER_RAW);file_put_contents($argv[2],"[client]\nuser=".$e["DB_USERNAME"]."\npassword=".$e["DB_PASSWORD"]."\nhost=".($e["DB_HOST"]??"127.0.0.1")."\nport=".($e["DB_PORT"]??"3306")."\ndatabase=".$e["DB_DATABASE"]."\n");' "$ENVF" "$CNF"
  DB=$(php8.4 -r '$e=parse_ini_file($argv[1],false,INI_SCANNER_RAW);echo $e["DB_DATABASE"];' "$ENVF")
  # the ids of the accounts verifying the public password, computed here (never a hash printed)
  ONLY=$(php8.4 -r '$i=parse_ini_file($argv[1]);$p=new PDO("mysql:host=".($i["host"]??"127.0.0.1").";port=".($i["port"]??3306).";dbname=".$i["database"],$i["user"],$i["password"]);$o=[];foreach(["users","platform_users"] as $t){$ids=[];foreach($p->query("SELECT id,password FROM $t") as $r){if($r["password"]&&password_verify("password",$r["password"]))$ids[]=$r["id"];}if($ids)$o[]="--only=$t:".implode(",",$ids);}echo implode(" ",$o);' "$CNF")
  echo "$(basename "$APP") ($DB) : ${ONLY:-no exposed account}"
  if [ -n "$ONLY" ]; then
    ARGS="$ONLY"; [ "$(basename "$APP")" = web2 ] && ARGS="$ARGS --allow-production"
    [ "$MODE" = apply ] && ARGS="$ARGS --apply --confirm-database=$DB"
    php8.4 "$OPS/lock-demo-accounts.php" "$CNF" $ARGS 2>&1 | mask
  fi
  rm -f "$CNF"
done

say "read-only preflight of the LIVE releases (e-mails masked)"
for APP in $APPS; do
  echo "-- $(basename "$APP")"
  php8.4 "$OPS/dev-preflight-readonly.php" "$APP/current" 2>&1 | mask | tail -25 || true
done
say "done ($MODE)"
