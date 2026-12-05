#!/usr/bin/env bash
# ADR-934.8 — S1 remediation, ONE-OFF (root via the existing ssl-ops channel). Public logs : status lines only ;
# new credentials leave the server ONLY encrypted to the operator public key.
#  1. backups (root-only) ; 2. SSH key-only, kept only if a NEW key login is confirmed, else automatic rollback ;
#  3. shell users : random unknown password (key-only access) ; 4. ISPConfig panel users : new passwords ;
#  5. Platform mailbox : new password, then Platform › Messagerie settings of PROD and DEV. Never reads nor tests S1.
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
NONCE='afa28e18dd9b9dcc'
SEC=$(mktemp); chmod 600 $SEC
B=/root/ops-backup-934-8-$(date +%Y%m%d%H%M%S); sudo mkdir -m 700 $B || exit 1
genpw() { openssl rand -base64 36 | tr -d '/+=\n' | cut -c1-24; }
hashpw() { printf '%s' "$1" | openssl passwd -6 -stdin; }
db() { sudo grep -E '^DB_DATABASE=' /var/www/clients/client1/$1/shared/.env | cut -d= -f2 | tr -d '"'; }

echo "[1] backups"
sudo cp -a /etc/ssh/sshd_config.d /etc/shadow $B/ && sudo sh -c "mysqldump dbispconfig sys_user shell_user mail_user > $B/ispconfig.sql"   && sudo sh -c "mysqldump $(db web2) platform_settings > $B/prod-platform_settings.sql" && sudo sh -c "mysqldump $(db web3) platform_settings > $B/dev-platform_settings.sql"   && echo "  OK (root-only)" || { echo "  backup FAILED — nothing changed"; exit 1; }

echo "[2] SSH key-only"
OK=1
sudo grep -q 'github-actions-deploy' /root/.ssh/authorized_keys || OK=0
for u in jliouidevleezr jliouiprodleezr; do h=$(getent passwd $u | cut -d: -f6); sudo grep -q 'jlioui-rsa-key' "$h/.ssh/authorized_keys" || OK=0; done
echo "  key access present: root(CI) + owner key on both deploy accounts = $OK ; console route: OVH KVM/rescue (independent of sshd)"
C=/etc/ssh/sshd_config.d/00-leezr-hardening.conf
if [ "$OK" = 1 ]; then
  printf '# ADR-934.8 — key-only SSH (first value wins over 50-cloud-init.conf)\nPasswordAuthentication no\nKbdInteractiveAuthentication no\n' | sudo tee $C >/dev/null
  if sudo sshd -t; then
    sudo systemd-run --unit=leezr-ssh-rollback --on-active=12min /bin/sh -c "rm -f $C; systemctl reload ssh" >/dev/null 2>&1
    sudo systemctl reload ssh
    echo "  applied: $(sudo sshd -T | grep -Ei '^passwordauthentication ')"
    echo "  WAITING for a NEW key login to confirm (marker $NONCE), automatic rollback otherwise"
    M=/tmp/.ops-confirm-$NONCE; i=0
    while [ $i -lt 60 ] && ! { [ -f $M ] && [ "$(stat -c %u $M)" = 5006 ]; }; do sleep 10; i=$((i+1)); done
    if [ -f $M ]; then sudo systemctl stop leezr-ssh-rollback.timer 2>/dev/null; sudo rm -f $M; echo "  CONFIRMED by a new key login : key-only KEPT"
    else sudo rm -f $C; sudo systemctl reload ssh; sudo systemctl stop leezr-ssh-rollback.timer 2>/dev/null; echo "  NOT confirmed : ROLLED BACK ($(sudo sshd -T | grep -Ei '^passwordauthentication '))"; fi
  else sudo rm -f $C; echo "  sshd -t FAILED : not applied"; fi
else echo "  key access incomplete : NOT applied"; fi

echo "[3] shell users : random unknown passwords (S1 dead for su/sftp ; key access unchanged)"
for u in jliouidevleezr jliouiprodleezr; do H=$(hashpw "$(genpw)"); sudo usermod -p "$H" $u && sudo mysql dbispconfig -e "UPDATE shell_user SET password='$H' WHERE username='$u'" && echo "  $u rotated"; done

echo "[4] ISPConfig panel users"
for u in $(sudo mysql -N dbispconfig -e "SELECT username FROM sys_user WHERE active='1'"); do P=$(genpw); H=$(hashpw "$P")
  sudo mysql dbispconfig -e "UPDATE sys_user SET passwort='$H' WHERE username='$u'" && { echo "ispconfig $u $P" >> $SEC; echo "  $u rotated"; }; done

echo "[5] Platform mailbox"
S=$(mktemp /tmp/ops-mbx-XXXX.php); chmod 644 $S
cat > $S <<'PHP'
<?php
require $argv[1].'/vendor/autoload.php'; $app = require $argv[1].'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$s = App\Platform\Models\PlatformSetting::instance(); $e = (array) ($s->email ?? []);
if ($argv[2] === 'get') { echo strtolower($e['imap_username'] ?? $e['smtp_username'] ?? ''); exit; }
$n = 0; foreach (['smtp', 'imap'] as $k) { if (strcasecmp((string) ($e[$k.'_username'] ?? ''), getenv('MBX')) === 0) { $e[$k.'_password'] = getenv('NEWPW'); $n++; } }
if ($n) { $s->email = $e; $s->save(); } echo $n;
PHP
MBX=$(sudo -u web2 /usr/bin/php8.4 $S /var/www/clients/client1/web2/current get 2>/dev/null)
[ -n "$MBX" ] || MBX=$(sudo -u web3 /usr/bin/php8.4 $S /var/www/clients/client1/web3/current get 2>/dev/null)
EXISTS=$(sudo mysql -N dbispconfig -e "SELECT COUNT(*) FROM mail_user WHERE email='$MBX'")
if [ -n "$MBX" ] && [ "$EXISTS" = 1 ]; then
  P=$(genpw); H=$(hashpw "$P")
  sudo mysql dbispconfig -e "UPDATE mail_user SET password='$H' WHERE email='$MBX'" && echo "mailbox $MBX $P" >> $SEC && echo "  mailbox rotated"
  command -v doveadm >/dev/null && { sudo doveadm auth test "$MBX" "$P" >/dev/null 2>&1 && echo "  new password accepted by dovecot" || echo "  dovecot auth test FAILED"; }
  for w in web2 web3; do n=$(sudo -u $w env MBX="$MBX" NEWPW="$P" /usr/bin/php8.4 $S /var/www/clients/client1/$w/current set 2>&1 | tail -1); echo "  $w Platform › Messagerie : $n credential(s) updated"
    sudo -u $w /usr/bin/php8.4 /var/www/clients/client1/$w/current/artisan queue:restart >/dev/null 2>&1
    sudo -u $w timeout 60 /usr/bin/php8.4 /var/www/clients/client1/$w/current/artisan email:fetch-inbox >/dev/null 2>&1; echo "  $w email:fetch-inbox rc=$?"; done
else echo "  Platform mailbox not found in ISPConfig : not rotated"; fi
rm -f $S
K=$(openssl rand -hex 32)
echo "-----BEGIN OPS KEY-----"; printf '%s' "$K" | openssl pkeyutl -encrypt -pubin -inkey <(printf '%s\n' "$PUB") -pkeyopt rsa_padding_mode:oaep | base64 -w0; echo; echo "-----END OPS KEY-----"
echo "-----BEGIN OPS DATA-----"; openssl enc -aes-256-cbc -pbkdf2 -salt -pass pass:"$K" -in $SEC | base64 -w0; echo; echo "-----END OPS DATA-----"
rm -f $SEC
echo "RUN_MARKER: s1-remediation-v1"
}
main </dev/null
