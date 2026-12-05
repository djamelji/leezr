#!/usr/bin/env bash
# ADR-934.11 — READ ONLY : DEV/PROD configuration snapshots (no secret column, long values hashed) and the other-domain
# mailbox residual access. Changes nothing. Details encrypted to the operator key ; public log = status lines only.
main() {
PUB='-----BEGIN PUBLIC KEY-----
MIIBojANBgkqhkiG9w0BAQEFAAOCAY8AMIIBigKCAYEAvkO0/AtnfEe+6mkllrcc
Cfc01ORoozwDxE5Gc7KNP9byeHiQNC0dy4pKqpaoK+ZB0ap2iGubUpGFOwJViifN
BLMaF3WKzb9PyIVE5rKqQgdEUW0tHsSAYKsDSM+0WJBfqBvzDc3be/1oQ+2Fs0+F
grsZlEBc3c4rmhGGpLWufy7d5K+dukGqMVbbxhPTkWaZt27+EawluaIa2zQlmroF
d8FX5c7U1cFOljzB2r7MgKQqtbgP+4HgS3olnb+ez/SdY6Pz9co4Y+AeXj23WiRF
F/YKlsb/TZyB7gt0eepESywUUjJ2ZkilJ5IYS6BM3NRVX27X3mOv3Z95gKc5lqjT
u3zRzTCSlyFXajrNEt3uYl8J3sQkEB3QB3S6fL6pPzBysFT9EvVN9X1g2Nd+ePtT
0L14p/RqD0Q41FMjAcoV9cskPWXhFmaT0asRjeC1BhyMyo75Gg4qOQFh6mEOEHnS
EERymMB8OQPfXUPup0fg3EnaGOigQNgU5zCO1Bwa5O7/AgMBAAE=
-----END PUBLIC KEY-----'
R=$(mktemp); chmod 600 $R; S=$(mktemp --suffix=.php); chmod 600 $S
echo 'PD9waHAKLy8gcmVhZC1vbmx5IGNvbmZpZ3VyYXRpb24gc25hcHNob3QgOyBzZW5zaXRpdmUgY29sdW1ucyBkcm9wcGVkLCBsb25nIHZhbHVlcyBoYXNoZWQKJGVudiA9IFtdOyBmb3JlYWNoIChmaWxlKCRhcmd2WzFdKSBhcyAkbCkgaWYgKHByZWdfbWF0Y2goJy9eKFtBLVpfXSspPSguKikkLycsIHRyaW0oJGwpLCAkbSkpICRlbnZbJG1bMV1dID0gdHJpbSgkbVsyXSwgIlwiJyIpOwokcGRvID0gbmV3IFBETygibXlzcWw6aG9zdD17JGVudlsnREJfSE9TVCddfTtwb3J0PSIuKCRlbnZbJ0RCX1BPUlQnXSA/OiAzMzA2KS4iO2RibmFtZT17JGVudlsnREJfREFUQUJBU0UnXX07Y2hhcnNldD11dGY4bWI0IiwgJGVudlsnREJfVVNFUk5BTUUnXSwgJGVudlsnREJfUEFTU1dPUkQnXSwgW1BETzo6QVRUUl9FUlJNT0RFID0+IFBETzo6RVJSTU9ERV9FWENFUFRJT05dKTsKJHEgPSBbJ2pvYmRvbWFpbnMnID0+ICdTRUxFQ1QgKiBGUk9NIGpvYmRvbWFpbnMnLCAnam9iZG9tYWluX3ByZXNldF9saW5rcycgPT4gJ1NFTEVDVCAqIEZST00gam9iZG9tYWluX3ByZXNldF9saW5rcycsICdwcmVzZXRzJyA9PiAnU0VMRUNUICogRlJPTSBwcmVzZXRzJywKICdwbGF0Zm9ybV9tb2R1bGVzJyA9PiAnU0VMRUNUICogRlJPTSBwbGF0Zm9ybV9tb2R1bGVzJywgJ3BsYW5zJyA9PiAnU0VMRUNUICogRlJPTSBwbGFucycsICdwbGF0Zm9ybV9yb2xlcycgPT4gJ1NFTEVDVCAqIEZST00gcGxhdGZvcm1fcm9sZXMnLAogJ3BsYXRmb3JtX3Blcm1pc3Npb25zJyA9PiAnU0VMRUNUICogRlJPTSBwbGF0Zm9ybV9wZXJtaXNzaW9ucycsICdwbGF0Zm9ybV9yb2xlX3Blcm1pc3Npb24nID0+ICdTRUxFQ1Qgci5ga2V5YCByb2xlLCBwLmBrZXlgIHBlcm0gRlJPTSBwbGF0Zm9ybV9yb2xlX3Blcm1pc3Npb24gcnAgSk9JTiBwbGF0Zm9ybV9yb2xlcyByIE9OIHIuaWQ9cnAucGxhdGZvcm1fcm9sZV9pZCBKT0lOIHBsYXRmb3JtX3Blcm1pc3Npb25zIHAgT04gcC5pZD1ycC5wbGF0Zm9ybV9wZXJtaXNzaW9uX2lkJywKICdkb2N1bWVudF90ZW1wbGF0ZXNfcGxhdGZvcm0nID0+ICdTRUxFQ1QgKiBGUk9NIGRvY3VtZW50X3RlbXBsYXRlcyBXSEVSRSBjb21wYW55X2lkIElTIE5VTEwnLCAnZG9jdW1lbnRfdHlwZXNfZ2xvYmFsJyA9PiAnU0VMRUNUICogRlJPTSBkb2N1bWVudF90eXBlcyBXSEVSRSBjb21wYW55X2lkIElTIE5VTEwnLAogJ2ZpZWxkX2RlZmluaXRpb25zX2dsb2JhbCcgPT4gJ1NFTEVDVCAqIEZST00gZmllbGRfZGVmaW5pdGlvbnMgV0hFUkUgY29tcGFueV9pZCBJUyBOVUxMJywgJ25vdGlmaWNhdGlvbl90b3BpY3MnID0+ICdTRUxFQ1QgKiBGUk9NIG5vdGlmaWNhdGlvbl90b3BpY3MnLCAnbWFya2V0cycgPT4gJ1NFTEVDVCAqIEZST00gbWFya2V0cycsCiAnY29tcGFuaWVzJyA9PiAnU0VMRUNUIGlkLCBzbHVnLCBqb2Jkb21haW5fa2V5LCBwbGFuX2tleSwgc3RhdHVzLCBtYXJrZXRfa2V5IEZST00gY29tcGFuaWVzJywgJ2NvbXBhbnlfbW9kdWxlcycgPT4gJ1NFTEVDVCBjb21wYW55X2lkLCBtb2R1bGVfa2V5LCBpc19hY3RpdmUgRlJPTSBjb21wYW55X21vZHVsZXMnLAogJ2NvdW50cycgPT4gIlNFTEVDVCAoU0VMRUNUIENPVU5UKCopIEZST00gdXNlcnMpIHVzZXJzLCAoU0VMRUNUIENPVU5UKCopIEZST00gcGxhdGZvcm1fdXNlcnMpIHBsYXRmb3JtX3VzZXJzLCAoU0VMRUNUIENPVU5UKCopIEZST00gd29ya2ZvcmNlX2pvYl9yb2xlcykgam9iX3JvbGVzLCAoU0VMRUNUIENPVU5UKCopIEZST00gd29ya2ZvcmNlX2VtcGxveWVlcykgZW1wbG95ZWVzLCAoU0VMRUNUIENPVU5UKCopIEZST00gZG9jdW1lbnRfdGVtcGxhdGVzIFdIRVJFIGNvbXBhbnlfaWQgSVMgTk9UIE5VTEwpIGNvbXBhbnlfdGVtcGxhdGVzIl07CiRvdXQgPSBbXTsKZm9yZWFjaCAoJHEgYXMgJGsgPT4gJHNxbCkgeyB0cnkgeyAkcm93cyA9ICRwZG8tPnF1ZXJ5KCRzcWwpLT5mZXRjaEFsbChQRE86OkZFVENIX0FTU09DKTsgfSBjYXRjaCAoVGhyb3dhYmxlICRlKSB7ICRvdXRbJGtdID0gJ0VSUiAnLnN1YnN0cigkZS0+Z2V0TWVzc2FnZSgpLCAwLCAxMjApOyBjb250aW51ZTsgfQogIGZvcmVhY2ggKCRyb3dzIGFzICYkcikgeyBmb3JlYWNoICgkciBhcyAkYyA9PiAkdikgewogICAgaWYgKHByZWdfbWF0Y2goJy9wYXNzfHRva2VufHNlY3JldHxoYXNofGNyZWRlbnRpYWx8ZW1haWx8cGhvbmV8aWJhbnxzaXJldHxzdHJpcGV8YXBpX2tleS9pJywgJGMpKSB7IHVuc2V0KCRyWyRjXSk7IGNvbnRpbnVlOyB9CiAgICBpZiAoaW5fYXJyYXkoJGMsIFsnY3JlYXRlZF9hdCcsICd1cGRhdGVkX2F0JywgJ3B1Ymxpc2hlZF9hdCcsICdkZWxldGVkX2F0J10sIHRydWUpKSB7IHVuc2V0KCRyWyRjXSk7IGNvbnRpbnVlOyB9CiAgICBpZiAoaXNfc3RyaW5nKCR2KSAmJiBzdHJsZW4oJHYpID4gMTYwKSAkclskY10gPSAnbWQ1OicubWQ1KCR2KS4nIGxlbj0nLnN0cmxlbigkdik7IH0gfQogICRvdXRbJGtdID0gJHJvd3M7IH0KZWNobyBqc29uX2VuY29kZSgkb3V0LCBKU09OX1VORVNDQVBFRF9VTklDT0RFIHwgSlNPTl9QUkVUVFlfUFJJTlQpOwo=' | base64 -d > $S
for w in web2 web3; do echo "=== SNAPSHOT $w"; sudo /usr/bin/php8.4 $S /var/www/clients/client1/$w/shared/.env 2>&1; echo "=== END $w"; done > $R
echo "snapshots: $(grep -c '=== END' $R)/2"
{
echo "=== MAIL"
sudo mysql -N dbispconfig -e "SELECT mailuser_id, email, server_id, quota, cc, forward_in_lda, autoresponder, move_junk, postfix, disableimap, disablepop3, disablesmtp, disablesieve, disabledeliver FROM mail_user" 2>&1
echo "--- forwarding"; sudo mysql -N dbispconfig -e "SELECT source, destination, type, active FROM mail_forwarding" 2>&1
echo "--- fetchmail (getmail)"; sudo mysql -N dbispconfig -e "SELECT type, source_server, source_username, destination, active FROM mail_get" 2>&1
echo "--- remote API users"; sudo mysql -N dbispconfig -e "SELECT remote_username, active, remote_ips FROM remote_user" 2>&1
echo "--- dovecot/postfix logins 30d (user ip count)"
sudo zgrep -hE "imap-login: Login|pop3-login: Login|sasl_username=" /var/log/mail.log* 2>/dev/null | grep -oE "user=<[^>]+>.*rip=[0-9a-f.:]+|sasl_username=[^ ,]+|client=[^ ,]+" | sed -E 's/, method=[A-Z]+//; s/, lip=[^,]*//' | sort | uniq -c | sort -rn | head -40
echo "--- auth failures 30d"; sudo zgrep -hcE "auth failed|authentication failed|Password mismatch" /var/log/mail.log* 2>/dev/null | paste -sd+ | bc
sudo zgrep -hE "authentication failed" /var/log/mail.log* 2>/dev/null | grep -oE "sasl_username=[^ ,]+|\[[0-9.]+\]" | sort | uniq -c | sort -rn | head -10
echo "--- vhost referencing novamoov"; sudo grep -rlis novamoov /etc/apache2/sites-enabled 2>/dev/null | head
} >> $R 2>&1
K=$(openssl rand -hex 32)
echo "-----BEGIN OPS KEY-----"; printf '%s' "$K" | openssl pkeyutl -encrypt -pubin -inkey <(printf '%s\n' "$PUB") -pkeyopt rsa_padding_mode:oaep | base64 -w0; echo; echo "-----END OPS KEY-----"
echo "-----BEGIN OPS DATA-----"; gzip -c $R | openssl enc -aes-256-cbc -pbkdf2 -salt -pass pass:"$K" | base64 -w0; echo; echo "-----END OPS DATA-----"
rm -f $R $S
echo "RUN_MARKER: config-snapshot-v1"
}
main </dev/null
