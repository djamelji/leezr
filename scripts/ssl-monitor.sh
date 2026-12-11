#!/usr/bin/env bash
# External TLS monitor (SSL diagnostic 2026-12-11) — read-only, no secret : TLS handshakes and HTTP requests to public hosts.
# Exit 1 (→ failed GitHub Actions run → owner notified) when a certificate is invalid, does not match its name, its chain does
# not verify, it expires within 30 days, or a website still answers in clear over http:// instead of redirecting to https.
# Usage : scripts/ssl-monitor.sh            (web + mail)
set -u
WARN_DAYS=30
fail=0
report() { printf '%-6s %-28s %s\n' "$1" "$2" "$3"; [ "$1" = "FAIL" ] && fail=1; return 0; }

check_cert() { # name host port [starttls-proto]
  local name=$1 host=$2 port=$3 proto=${4:-}
  local opts=(-connect "$host:$port" -servername "$host" -verify_hostname "$host")
  [ -n "$proto" ] && opts+=(-starttls "$proto")
  local out; out=$(echo | timeout 20 openssl s_client "${opts[@]}" 2>&1)
  local code; code=$(grep -m1 -oE 'Verify return code: [0-9]+ \([^)]*\)' <<<"$out")
  local cert; cert=$(openssl x509 -noout -enddate -subject 2>/dev/null <<<"$out")
  if [ -z "$cert" ]; then report FAIL "$name" "no certificate (unreachable?)"; return; fi
  local end; end=$(sed -n 's/^notAfter=//p' <<<"$cert")
  if [[ "$code" != *" 0 ("* ]]; then report FAIL "$name" "$code — $(sed -n 's/^subject=//p' <<<"$cert")"; return; fi
  local pem; pem=$(sed -n '/-----BEGIN CERTIFICATE-----/,/-----END CERTIFICATE-----/{p;/-----END CERTIFICATE-----/q;}' <<<"$out")
  local left=""
  for d in 3 7 15 $WARN_DAYS; do
    if ! openssl x509 -noout -checkend $(( d * 86400 )) >/dev/null 2>&1 <<<"$pem"; then left=$d; break; fi
  done
  if [ -n "$left" ]; then report FAIL "$name" "expires within ${left} d (J-${left}) : $end — renewal should have happened"
  else report OK "$name" "valid until $end"; fi
}

check_redirect() { # host
  local r; r=$(curl -sS -m 20 -o /dev/null -w '%{http_code} %{redirect_url}' "http://$1/login?probe=1" 2>&1)
  case "$r" in
    301\ https://$1/login\?probe=1|308\ https://$1/login\?probe=1) report OK "http://$1" "→ https (path and query kept)" ;;
    *) report FAIL "http://$1" "not redirected to https : $r" ;;
  esac
}

echo "== Web"
for h in dev.leezr.com leezr.com www.leezr.com; do check_cert "$h:443" "$h" 443; check_redirect "$h"; done
echo "== Mail"
check_cert "mail.leezr.com:465" mail.leezr.com 465
check_cert "mail.leezr.com:587" mail.leezr.com 587 smtp
check_cert "mail.leezr.com:993" mail.leezr.com 993

exit $fail
