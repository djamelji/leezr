#!/usr/bin/env bash
# ADR-934.12 — READ ONLY : webmail logins of the other-domain mailbox (private report only). Changes nothing.
main() {
O=/var/www/clients/client1/web3/private/ops-934-12f.txt; R=$(mktemp); chmod 600 $R
M=$(sudo mysql -N dbispconfig -e "SELECT email FROM mail_user WHERE email NOT LIKE '%@leezr.com' LIMIT 1")
{
echo "=== webmail installs"; ls -d /usr/share/roundcube /var/lib/roundcube /opt/roundcube /usr/share/squirrelmail /var/www/*/webmail /usr/share/rainloop 2>/dev/null
echo "=== webmail login logs mentioning the mailbox"
for f in $(sudo find /var/log/roundcube /var/lib/roundcube/logs /opt/roundcube/logs /var/log/apache2 -maxdepth 2 -type f 2>/dev/null); do n=$(sudo zgrep -cF "$M" "$f" 2>/dev/null); [ "${n:-0}" -gt 0 ] && { echo "-- $f ($n)"; sudo zgrep -hF "$M" "$f" | tail -8 | cut -c1-220; }; done
echo "=== apache access to webmail on 2026-11-28 (IP, count)"
sudo zgrep -hE '28/Nov/2026:0[78]:' /var/log/apache2/*access*.log* /var/log/ispconfig/httpd/*/access.log* 2>/dev/null | grep -iE 'webmail|roundcube|/mail/|\?_task=' | awk '{print $1}' | sort | uniq -c | sort -rn | head -10
echo "=== dovecot rip of local sessions that day"; sudo zgrep -hE '2026-11-28T08:3' /var/log/mail.log* | grep -E 'login: Login|rip=' | grep -F "$M" | head -3 | cut -c1-220
} > $R 2>&1
sudo install -o web3 -g client1 -m 600 $R $O; rm -f $R; echo "report written (private)"; echo "RUN_MARKER: webmail-check-v1"
}
main </dev/null
