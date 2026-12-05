#!/usr/bin/env bash
# ADR-934.12 — READ ONLY : log-format samples (private file only) and fail2ban filter match test. Changes nothing.
main() {
O=/var/www/clients/client1/web3/private/ops-934-12b.txt; R=$(mktemp); chmod 600 $R
F=$(ls /var/log/mail.log* 2>/dev/null)
{
M=$(sudo mysql -N dbispconfig -e "SELECT email FROM mail_user WHERE email NOT LIKE '%@leezr.com' LIMIT 1")
echo "=== samples sasl"; sudo zgrep -hF "sasl_username=$M" $F | tail -3
echo "=== samples near a sasl line (same queue id)"; L=$(sudo zgrep -hF "sasl_username=$M" $F | tail -1); Q=$(echo "$L" | grep -oE ' [0-9A-Za-z]{6,}: ' | head -1 | tr -d ' :'); echo "qid=$Q"; [ -n "$Q" ] && sudo zgrep -hF "$Q" $F | head -12 | cut -c1-260
echo "=== samples dovecot ok"; sudo zgrep -hF "<$M>" $F | grep -iE 'logged in|login' | tail -3 | cut -c1-260
echo "=== samples dovecot failed"; sudo zgrep -hF "<$M>" $F | grep -iE 'auth failed|mismatch' | tail -2 | cut -c1-260
echo "=== fail2ban-regex dovecot"; sudo fail2ban-regex /var/log/mail.log /etc/fail2ban/filter.d/dovecot.conf 2>&1 | grep -E '^Lines|^Failregex' | head -3
echo "=== fail2ban recidive available"; ls /etc/fail2ban/filter.d/recidive.conf 2>&1; sudo fail2ban-client get dbfile 2>&1; sudo fail2ban-client get dbpurgeage 2>&1
} > $R 2>&1
sudo install -o web3 -g client1 -m 600 $R $O; rm -f $R
echo "report written (private)"; echo "RUN_MARKER: mail-samples-v1"
}
main </dev/null
