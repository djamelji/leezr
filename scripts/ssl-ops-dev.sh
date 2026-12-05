#!/usr/bin/env bash
# fed through `bash -s` : the whole body is parsed before it runs and never reads the script stream
main() {
# ADR-934.8 — S1 security inventory, READ ONLY (root via the existing ssl-ops channel). Changes nothing.
# Public logs : only non-sensitive summary lines in clear ; details (hashes, IPs, key comments) are encrypted
# to an operator public key (hybrid RSA-OAEP + AES-256), readable only on the operator's machine.
set +e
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
R=$(mktemp); chmod 600 $R
sudo -n true && echo "sudo: OK as $(id -un)" || { echo "sudo: KO"; exit 1; }
{
echo "## whoami $(id -un)"
echo "## sshd -T"; sudo sshd -T 2>&1 | grep -Ei '^(passwordauthentication|kbdinteractiveauthentication|pubkeyauthentication|permitrootlogin|usepam|authenticationmethods|port) '
echo "## sshd_config.d"; for f in /etc/ssh/sshd_config.d/*; do echo "--- $f"; sudo grep -vE '^\s*(#|$)' "$f"; done
echo "## Include/Match in sshd_config"; sudo grep -nE '^\s*(Include|Match)' /etc/ssh/sshd_config
echo "## users with a login shell"
getent passwd | awk -F: '$7 !~ /(nologin|false|sync)$/ {print $1":"$3":"$6}' | while IFS=: read u uid h; do
  st=$(sudo passwd -S "$u" 2>/dev/null | awk '{print $2" "$3}')
  echo "### $u uid=$uid status=$st"
  echo "shadow: $(sudo getent shadow "$u" | cut -d: -f2)"
  for ak in "$h/.ssh/authorized_keys" "$h/.ssh/authorized_keys2"; do sudo test -f "$ak" && { echo "keys $ak:"; sudo ssh-keygen -lf "$ak" 2>&1; }; done
done
echo "## sudoers (non-comment)"; sudo grep -rhvE '^\s*(#|$)' /etc/sudoers /etc/sudoers.d 2>/dev/null
echo "## ispconfig sys_user"; sudo mysql -N dbispconfig -e "SELECT userid, username, active, passwort FROM sys_user" 2>&1
echo "## ispconfig shell_user"; sudo mysql -N dbispconfig -e "SELECT shell_user_id, username, active, password FROM shell_user" 2>&1
echo "## ispconfig mail_user"; sudo mysql -N dbispconfig -e "SELECT mailuser_id, email, password, disableimap, disablesmtp FROM mail_user" 2>&1
echo "## ispconfig datalog (shell/mail/sys_user updates, recent)"; sudo mysql -N dbispconfig -e "SELECT FROM_UNIXTIME(tstamp), dbtable, dbidx, action FROM sys_datalog WHERE dbtable IN ('shell_user','mail_user','sys_user') ORDER BY tstamp DESC LIMIT 25" 2>&1
for w in web2 web3; do E=/var/www/clients/client1/$w/shared/.env; echo "## env $w"
  sudo grep -E '^(APP_ENV|APP_DEBUG|APP_URL|LEEZR_SEED_TEST_ADMINS|DOCUMENT_SCANNER)=' $E
  sudo grep -E '^[A-Z_]*(PASS|SECRET|KEY)[A-Z_]*=' $E | while IFS='=' read k v; do v=${v%\"}; v=${v#\"}; echo "$k sha256=$(printf '%s' "$v" | sha256sum | cut -c1-64) len=${#v}"; done
  echo "backups:"; sudo ls -lt /var/www/clients/client1/$w/shared/backups 2>/dev/null | head -4
  echo "current: $(readlink /var/www/clients/client1/$w/current)"
done
echo "## last logins"; sudo last -n 40 -i 2>/dev/null | head -45
echo "## sshd accepted (journal 30d)"; sudo journalctl -u ssh -u sshd --since "-30 days" 2>/dev/null | grep -E 'Accepted (password|publickey)' | awk '{for(i=1;i<=NF;i++) if($i=="Accepted") print $(i+1), $(i+3), $(i+5)}' | sort | uniq -c | sort -rn | head -30
} > $R 2>&1
echo "summary: $(sudo sshd -T | grep -Ei '^passwordauthentication ')"
K=$(openssl rand -hex 32)
echo "-----BEGIN OPS KEY-----"; printf '%s' "$K" | openssl pkeyutl -encrypt -pubin -inkey <(printf '%s\n' "$PUB") -pkeyopt rsa_padding_mode:oaep | base64 -w0; echo; echo "-----END OPS KEY-----"
echo "-----BEGIN OPS DATA-----"; openssl enc -aes-256-cbc -pbkdf2 -salt -pass pass:"$K" -in $R | base64 -w0; echo; echo "-----END OPS DATA-----"
rm -f $R
echo "RUN_MARKER: s1-inventory-v1"
}
main </dev/null
