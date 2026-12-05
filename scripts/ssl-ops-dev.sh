#!/usr/bin/env bash
# ADR-934.12 — READ ONLY : fail2ban / postfix protections / mail queue / SMTP usage per mailbox / PROD Platform
# recovery prerequisites. Details go to a PRIVATE file (web3 private dir, chmod 600) fetched by the operator's key ;
# public log = status lines only. Changes nothing.
main() {
O=/var/www/clients/client1/web3/private/ops-934-12.txt; R=$(mktemp); chmod 600 $R
F=$(ls /var/log/mail.log* 2>/dev/null)
{
echo "=== FAIL2BAN"; command -v fail2ban-client >/dev/null && { sudo systemctl is-active fail2ban; sudo fail2ban-client status; for j in $(sudo fail2ban-client status | sed -n 's/.*Jail list:\s*//p' | tr ',' ' '); do echo "-- $j"; sudo fail2ban-client status $j | grep -E 'Currently|Total'; sudo fail2ban-client get $j maxretry; sudo fail2ban-client get $j findtime; sudo fail2ban-client get $j bantime; done; } || echo "fail2ban NOT installed"
echo "-- jail config files"; for f in /etc/fail2ban/jail.local /etc/fail2ban/jail.d/*; do [ -f "$f" ] && { echo "# $f"; sudo grep -vE '^\s*(#|;|$)' "$f"; }; done
echo "-- filters present"; ls /etc/fail2ban/filter.d 2>/dev/null | grep -E '^(sshd|postfix|dovecot|postfix-sasl)' | tr '\n' ' '; echo
echo "-- firewall"; sudo iptables -S 2>/dev/null | grep -c . ; sudo nft list ruleset 2>/dev/null | grep -c . ; sudo ufw status 2>/dev/null | head -2
echo "=== POSTFIX"; sudo postconf -n 2>/dev/null | grep -E '^(smtpd_(recipient|relay|client|helo|sender|sasl)|smtpd_client_(connection|message|recipient)|anvil|message_size|smtpd_tls_auth_only|disable_vrfy|smtpd_sasl_auth_enable|content_filter|smtpd_milters|default_process)'
echo "-- filters running"; for s in amavis rspamd spamassassin clamav-daemon postgrey; do printf '%s=%s ' $s $(systemctl is-active $s 2>/dev/null); done; echo
echo "=== QUEUE"; sudo postqueue -p 2>/dev/null | tail -1; echo "deferred: $(sudo find /var/spool/postfix/deferred -type f 2>/dev/null | wc -l) · active: $(sudo find /var/spool/postfix/active -type f 2>/dev/null | wc -l) · hold: $(sudo find /var/spool/postfix/hold -type f 2>/dev/null | wc -l)"
sudo postqueue -j 2>/dev/null | python3 -c "import sys,json,collections; c=collections.Counter(); [c.update([(json.loads(l).get('sender','').split('@')[-1], json.loads(l).get('queue_name'))]) for l in sys.stdin]; print('queue by sender domain:', dict(c))" 2>&1
echo "=== SMTP AUTH USAGE (all mailboxes, last 30d)"
sudo zcat -f $F 2>/dev/null | python3 -c '
import sys,re,collections
q={}; ip=collections.defaultdict(lambda: collections.Counter()); first={}; last={}; day=collections.defaultdict(collections.Counter)
rc=collections.defaultdict(collections.Counter); st=collections.defaultdict(collections.Counter); snd=collections.defaultdict(collections.Counter); nm=collections.Counter()
for l in sys.stdin:
    m=re.search(r"postfix/\S*smtpd\[\d+\]: (\w+): client=([^\[,]*)\[([^\]]+)\].*sasl_username=(\S+)",l)
    if m:
        qid,host,a,u=m.groups(); q[qid]=u; ip[u][(a,host)]+=1; t=l[:10]; first.setdefault(u,t); last[u]=t; day[u][t]+=1; nm[u]+=1; continue
    m=re.search(r": (\w+): from=<([^>]*)>",l)
    if m and m.group(1) in q: snd[q[m.group(1)]][m.group(2)]+=1; continue
    m=re.search(r": (\w+): to=<[^>@]*@([^>]+)>.*status=(\w+)",l)
    if m and m.group(1) in q: u=q[m.group(1)]; rc[u][m.group(2).lower()]+=1; st[u][m.group(3)]+=1
for u in sorted(nm, key=lambda x:-nm[x]):
    print("## mailbox", u, "messages", nm[u], "from", first[u], "to", last[u])
    print("   statuses", dict(st[u]), "recipients", sum(rc[u].values()), "distinct recipient domains", len(rc[u]))
    print("   top recipient domains", rc[u].most_common(12))
    print("   envelope senders", snd[u].most_common(5))
    print("   client IPs", len(ip[u]))
    for (a,h),n in ip[u].most_common(25): print("     ", n, a, h)
    print("   per day", sorted(day[u].items()))
'
echo "=== IMAP/POP SESSIONS PER MAILBOX (IP, count)"
sudo zcat -f $F 2>/dev/null | grep -E 'Login: user=<' | sed -E 's/.*user=<([^>]+)>.*rip=([0-9a-f.:]+).*/\1 \2/' | sort | uniq -c | sort -rn | head -30
echo "=== FAILED AUTH TOP SOURCES"
sudo zcat -f $F 2>/dev/null | grep -E 'SASL (LOGIN|PLAIN) authentication failed' | grep -oE '\[[0-9.]+\]' | sort | uniq -c | sort -rn | head -10
echo "=== SSH FAILURES 7d"; sudo journalctl -u ssh --since -7d 2>/dev/null | grep -cE 'Invalid user|Failed|Connection closed by authenticating'
} > $R 2>&1
echo 'PD9waHAKLy8gUkVBRCBPTkxZIDogYXV0aGVudGljYXRlcyB0byB0aGUgU01UUCBzZXJ2ZXIgd2l0aCB0aGUgUFJPRCBQbGF0Zm9ybSBzZXR0aW5ncyAoRUhMTyArIEFVVEgpLCBzZW5kcyBub3RoaW5nLgpyZXF1aXJlICRhcmd2WzFdLicvdmVuZG9yL2F1dG9sb2FkLnBocCc7ICRhcHAgPSByZXF1aXJlICRhcmd2WzFdLicvYm9vdHN0cmFwL2FwcC5waHAnOwokYXBwLT5tYWtlKElsbHVtaW5hdGVcQ29udHJhY3RzXENvbnNvbGVcS2VybmVsOjpjbGFzcyktPmJvb3RzdHJhcCgpOwokcyA9IChhcnJheSkgKEFwcFxQbGF0Zm9ybVxNb2RlbHNcUGxhdGZvcm1TZXR0aW5nOjppbnN0YW5jZSgpLT5lbWFpbCA/PyBbXSk7CmVjaG8gJ3BsYXRmb3JtIHNtdHAgY29uZmlndXJlZDogJy4oZW1wdHkoJHNbJ3NtdHBfaG9zdCddKSA/ICdOTycgOiAneWVzJykuJyDCtyBmcm9tIHNldDogJy4oZW1wdHkoJHNbJ2Zyb21fZW1haWwnXSkgPyAnTk8nIDogJ3llcycpLiJcbiI7CmFwcChBcHBcQ29yZVxFbWFpbFxFbWFpbFNlcnZpY2U6OmNsYXNzKS0+Y29uZmlndXJlU210cCgpOwp0cnkgeyBhcHAoJ21haWwubWFuYWdlcicpLT5tYWlsZXIoY29uZmlnKCdtYWlsLmRlZmF1bHQnKSktPmdldFN5bWZvbnlUcmFuc3BvcnQoKS0+c3RhcnQoKTsgZWNobyAic210cCBhdXRoIHdpdGggUFJPRCBzZXR0aW5nczogT0sgKG5vdGhpbmcgc2VudClcbiI7IH0KY2F0Y2ggKFRocm93YWJsZSAkZSkgeyBlY2hvICdzbXRwIGF1dGggd2l0aCBQUk9EIHNldHRpbmdzOiBLTyAnLmdldF9jbGFzcygkZSkuIlxuIjsgfQpmb3JlYWNoIChBcHBcUGxhdGZvcm1cTW9kZWxzXFBsYXRmb3JtVXNlcjo6d2l0aCgncm9sZXMnKS0+Z2V0KCkgYXMgJHUpIGVjaG8gJ3BsYXRmb3JtIHVzZXIgIycuJHUtPmlkLicgJy5wcmVnX3JlcGxhY2UoJy9eKC4pLiooQC4qKSQvJywgJyQx4oCmJDInLCAkdS0+ZW1haWwpLicgcm9sZXM9Jy4kdS0+cm9sZXMtPnBsdWNrKCdrZXknKS0+am9pbignLCcpLicgc3RhdHVzPScuKCR1LT5zdGF0dXMgPz8gJy0nKS4iXG4iOwplY2hvICdyZXNldCByb3V0ZTogJy4oY29sbGVjdChhcHAoJ3JvdXRlcicpLT5nZXRSb3V0ZXMoKSktPmNvbnRhaW5zKGZuICgkcikgPT4gc3RyX2NvbnRhaW5zKCRyLT51cmkoKSwgJ3BsYXRmb3JtL2ZvcmdvdC1wYXNzd29yZCcpKSA/ICdwcmVzZW50JyA6ICdNSVNTSU5HJykuIlxuIjsK' | base64 -d > /tmp/ops-smtpcheck.php; chmod 644 /tmp/ops-smtpcheck.php
echo "=== PROD PLATFORM RECOVERY" >> $R
sudo -u web2 /usr/bin/php8.4 /tmp/ops-smtpcheck.php /var/www/clients/client1/web2/current >> $R 2>&1; rm -f /tmp/ops-smtpcheck.php
sudo install -o web3 -g client1 -m 600 $R $O; rm -f $R
echo "report written (private, $(sudo stat -c %s $O) bytes) · fail2ban: $(systemctl is-active fail2ban 2>/dev/null) · jails: $(sudo fail2ban-client status 2>/dev/null | sed -n 's/.*Jail list:\s*//p')"
echo "RUN_MARKER: mail-f2b-inventory-v1"
}
main </dev/null
