#!/usr/bin/env bash
# ADR-934.12 — (a) READ ONLY : real successful SMTP / IMAP authentications per mailbox (private report) ;
# (b) fail2ban : dovecot filter for the current "Login aborted … (auth_failed)" format, escalating bans, recidive jail.
#     Config tested (fail2ban-client -t + fail2ban-regex) before reload ; automatic rollback on any failure.
#     Local addresses and the server itself are never banned ; key-based SSH is never counted as a failure.
main() {
O=/var/www/clients/client1/web3/private/ops-934-12d.txt; R=$(mktemp); chmod 600 $R
F=$(ls /var/log/mail.log* 2>/dev/null)
{
echo "=== SUCCESSFUL SMTP AUTH (sasl_method=) per mailbox : count, distinct IPs, first, last"
sudo zgrep -hE 'sasl_method=' $F | sed -E 's/^(\S{10})\S* .*client=[^[]*\[([^]]+)\].*sasl_username=([^, ]+).*/\3 \2 \1/' | awk '{n[$1]++; ip[$1" "$2]++; if(!f[$1])f[$1]=$3; l[$1]=$3} END{for(u in n){c=0; for(k in ip) if(index(k,u" ")==1)c++; print u, n[u], c" IP(s)", f[u], l[u]}}'
echo "--- per IP"; sudo zgrep -hE 'sasl_method=' $F | sed -E 's/.*client=([^[]*)\[([^]]+)\].*sasl_username=([^, ]+).*/\3 \2 \1/' | sort | uniq -c | sort -rn | head -20
echo "=== SUCCESSFUL IMAP/POP LOGINS per mailbox (dovecot 'Login: user=' or 'Logged in')"
sudo zgrep -hE -- '-login: Login: user=<' $F | sed -E 's/.*user=<([^>]+)>.*rip=([^,]+).*/\1 \2/' | sort | uniq -c | sort -rn | head -10
sudo zgrep -hE 'imap\(|pop3\(' $F | grep -oE '(imap|pop3)\([^)]+\)' | sort | uniq -c | sort -rn | head -5
M2=$(sudo mysql -N dbispconfig -e "SELECT email FROM mail_user WHERE email NOT LIKE '%@leezr.com' LIMIT 1")
echo "=== OTHER-DOMAIN MAILBOX IMAP SESSIONS : per day, and the login lines of the same sessions"
sudo zgrep -hF "imap($M2)" $F | cut -c1-10 | uniq -c
for sid in $(sudo zgrep -hF "imap($M2)" $F | grep -oE 'session=<[^>]+>' | sort -u | head -20); do sudo zgrep -hF "$sid" $F | grep -E 'login' | head -1 | sed -E 's/^(\S{16}).*(Login|Logged in|login)[^:]*:?.*rip=([^,]+).*/\1 \3/'; done | sort | uniq -c | head -20
sudo zgrep -hF "imap($M2)" $F | head -2 | cut -c1-200
echo "=== FAILED (brute force) per mailbox, SMTP"; sudo zgrep -hE 'authentication failed.*sasl_username=' $F | grep -oE 'sasl_username=\S+' | sort | uniq -c | sort -rn | head -5
} > $R 2>&1

echo "== fail2ban"
J=/etc/fail2ban/jail.d/zz-leezr.local; FL=/etc/fail2ban/filter.d/dovecot-leezr.conf
sudo cp -a /etc/fail2ban /root/fail2ban-backup-934-12-$(date +%Y%m%d%H%M%S)
sudo tee $FL >/dev/null <<'FIL'
# ADR-934.12 — dovecot >= 2.3.21 logs "Login aborted: … (auth_failed): user=<…>, rip=IP" ; keeps the stock patterns.
[INCLUDES]
before = dovecot.conf
[Definition]
failregex = %(known/failregex)s
            ^.*dovecot: (?:imap|pop3|submission|managesieve)-login: (?:Login aborted|Aborted login|Disconnected)\b.*\(auth_failed\).*\brip=<HOST>
FIL
T=$(mktemp); sudo zcat -f $F > $T; M=$(sudo fail2ban-regex $T $FL 2>&1 | sed -n 's/^Lines: .* \([0-9]*\) matched.*/\1/p')
echo "dovecot-leezr filter matches in the 30-day mail logs: ${M:-?} (stock filter: $(sudo fail2ban-regex $T /etc/fail2ban/filter.d/dovecot.conf 2>&1 | sed -n 's/^Lines: .* \([0-9]*\) matched.*/\1/p'))"; rm -f $T
sudo tee $J >/dev/null <<'JAIL'
# ADR-934.12 — escalation for repeat offenders ; recidive ; dovecot filter fixed. Never bans local / the server.
[DEFAULT]
ignoreip = 127.0.0.1/8 ::1 213.32.20.37
bantime.increment = true
bantime.factor = 2
bantime.maxtime = 1w
[dovecot]
filter = dovecot-leezr
[recidive]
enabled = true
logpath = /var/log/fail2ban.log
banaction = %(banaction_allports)s
bantime = 1w
findtime = 1d
maxretry = 5
JAIL
if [ "${M:-0}" -gt 0 ] && sudo fail2ban-client -t >/dev/null 2>&1 && sudo fail2ban-client reload >/dev/null 2>&1 && sleep 3 && sudo fail2ban-client status | grep -q recidive; then
  echo "APPLIED : jails $(sudo fail2ban-client status | sed -n 's/.*Jail list:\s*//p')"
  for j in dovecot recidive sshd postfix-sasl; do echo "  $j : banned now $(sudo fail2ban-client status $j | sed -n 's/.*Currently banned:\s*//p')"; done
else
  sudo rm -f $J $FL; sudo fail2ban-client reload >/dev/null 2>&1; echo "NOT applied (test failed) : rolled back, jails $(sudo fail2ban-client status | sed -n 's/.*Jail list:\s*//p')"
fi
echo "ssh still key-only: $(sudo sshd -T | grep -Ei '^passwordauthentication ')"
sudo install -o web3 -g client1 -m 600 $R $O; rm -f $R; echo "report written (private)"
echo "RUN_MARKER: f2b-fix-v2"
}
main </dev/null
