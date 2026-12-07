#!/usr/bin/env bash
# ADR-946 — add EXACT recipe addresses to DEV MAIL_RECIPIENT_ALLOWLIST (staging only ; ignored in production).
# Usage : dev946-allowlist.sh add <email1> <email2>   |   dev946-allowlist.sh rollback
# Backup of shared/.env first (chmod 600) ; existing entries kept ; values never printed (counts only).
set -euo pipefail
MODE=${1:?add|rollback}; shift || true
for e in "$@"; do [[ "$e" =~ ^[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}$ ]] || { echo "invalid address" >&2; exit 2; }; done
ssh -o BatchMode=yes leezr-dev bash -s -- "$MODE" "$@" <<'REMOTE'
set -euo pipefail
cd /var/www/clients/client1/web3
MODE=$1; shift
ENV=shared/.env; APP=current
grep -q '^APP_ENV=staging' "$ENV" || { echo "refused: not staging" >&2; exit 3; }
if [ "$MODE" = rollback ]; then
  B=$(ls -1t shared/.env.bak-946-* 2>/dev/null | head -1); [ -n "$B" ] || { echo "no backup" >&2; exit 4; }
  cat "$B" > "$ENV"; echo "restored from $(basename "$B")"
else
  B=shared/.env.bak-946-$(date +%Y%m%d%H%M%S); (umask 077; cp "$ENV" "$B")
  CUR=$(grep '^MAIL_RECIPIENT_ALLOWLIST=' "$ENV" | head -1 | cut -d= -f2- | tr -d '"')
  NEW=$(printf '%s\n' ${CUR//,/ } "$@" | awk 'NF && !seen[tolower($0)]++' | paste -sd, -)
  if grep -q '^MAIL_RECIPIENT_ALLOWLIST=' "$ENV"; then
    awk -v v="$NEW" 'BEGIN{FS=OFS="="} /^MAIL_RECIPIENT_ALLOWLIST=/{print "MAIL_RECIPIENT_ALLOWLIST=\"" v "\""; next} {print}' "$ENV" > "$ENV.tmp" && cat "$ENV.tmp" > "$ENV" && rm -f "$ENV.tmp"
  else echo "MAIL_RECIPIENT_ALLOWLIST=\"$NEW\"" >> "$ENV"; fi
  echo "backup $(basename "$B")"
fi
cd "$APP" && /usr/bin/php8.4 artisan config:cache >/dev/null
/usr/bin/php8.4 -r 'require "vendor/autoload.php"; $a=require "bootstrap/app.php"; $a->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); echo "entries=", count(App\Core\Email\RecipientAllowlist::entries()), " enforced=", var_export(App\Core\Email\RecipientAllowlist::enforced(), true), "\n";'
REMOTE
