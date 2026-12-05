#!/usr/bin/env bash
# ADR-934.11 — READ ONLY : mailbox access statistics (counts and dates only, no address, no IP). Changes nothing.
main() {
Q() { sudo mysql -N dbispconfig -e "$1" 2>&1; }
F=$(sudo ls /var/log/mail.log* 2>/dev/null); echo "mail logs: $(echo "$F" | wc -l) file(s), oldest line: $(sudo zcat -f $(echo "$F" | tail -1) 2>/dev/null | head -1 | cut -c1-15)"
echo "ISPConfig remote API users: $(Q "SELECT COUNT(*) FROM remote_user")"
for m in $(Q "SELECT email FROM mail_user"); do
  id=$(Q "SELECT mailuser_id FROM mail_user WHERE email='$m'"); dom=$([ "${m##*@}" = leezr.com ] && echo leezr || echo other)
  L=$(sudo zgrep -hF "<$m>" $F 2>/dev/null)
  OK=$(echo "$L" | grep -E -- '-login: Login: user=<')
  BAD=$(echo "$L" | grep -E 'auth failed|Password mismatch|authentication failed')
  echo "mailbox #$id ($dom) : successful imap/pop logins $(echo "$OK" | grep -c .) from $(echo "$OK" | grep -oE 'rip=[0-9a-f.:]+' | sort -u | wc -l) IP(s), last $(echo "$OK" | tail -1 | cut -c1-15)"
  echo "    failed $(echo "$BAD" | grep -c .) from $(echo "$BAD" | grep -oE 'rip=[0-9a-f.:]+' | sort -u | wc -l) IP(s), last $(echo "$BAD" | tail -1 | cut -c1-15) ; since 2026-12-05 22:50 : $(echo "$BAD" | awk '$0 >= "Dec  5 22:50"' | grep -c .) failed, $(echo "$OK" | awk '$0 >= "Dec  5 22:50"' | grep -c .) ok"
  echo "    smtp sasl ok $(sudo zgrep -hF "sasl_username=$m" $F 2>/dev/null | grep -c .), last $(sudo zgrep -hF "sasl_username=$m" $F 2>/dev/null | tail -1 | cut -c1-15)"
done
for m in $(Q "SELECT email FROM mail_user"); do id=$(Q "SELECT mailuser_id FROM mail_user WHERE email='$m'")
  S=$(sudo zgrep -hF "sasl_username=$m" $F 2>/dev/null)
  echo "mailbox #$id smtp : $(echo "$S" | grep -oE 'client=[^,]+' | sort -u | wc -l) distinct client(s), first $(echo "$S" | head -1 | cut -c1-15), per day: $(echo "$S" | cut -c1-10 | uniq -c | awk '{printf "%s=%s ", substr($2,6), $1}')"
done
echo "dovecot successful logins (any form) last 30d : $(sudo zgrep -hcE 'Login: user=|Logged in' $F 2>/dev/null | paste -sd' ')"
echo "smtp sasl failures (all users) $(sudo zgrep -hE 'SASL (LOGIN|PLAIN) authentication failed' $F 2>/dev/null | grep -c .)"
echo "RUN_MARKER: mail-stats-v2"
}
main </dev/null
