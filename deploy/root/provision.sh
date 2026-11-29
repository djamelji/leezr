#!/usr/bin/env bash
# Leezr — ONE-TIME (and on change) server provisioning, run by the ROOT administrator, never by CI.
# Moves out of every deployment what needed root : system packages, ImageMagick PDF policy, per-environment
# systemd workers (namespaced web2 / web3), the privileged helper and its sudoers rule.
#
#   sudo bash deploy/root/provision.sh <dev-deploy-user> <prod-deploy-user>
set -euo pipefail
DEV_USER="${1:?dev deploy user}"; PROD_USER="${2:?prod deploy user}"
[ "$(id -u)" = 0 ] || { echo "run as root"; exit 1; }
HERE="$(cd "$(dirname "$0")" && pwd)"

apt-get update -qq
apt-get install -y -qq imagemagick tesseract-ocr tesseract-ocr-fra tesseract-ocr-eng ghostscript poppler-utils python3 python3-pip python3-venv
for P in /etc/ImageMagick-6/policy.xml /etc/ImageMagick-7/policy.xml; do
  [ -f "$P" ] && sed -i 's/<policy domain="coder" rights="none" pattern="PDF"/<policy domain="coder" rights="read|write" pattern="PDF"/' "$P"
done

install -m 0755 -o root -g root "$HERE/leezr-deploy-helper" /usr/local/sbin/leezr-deploy-helper
TMP=$(mktemp); sed -e "s/__DEV_USER__/$DEV_USER/" -e "s/__PROD_USER__/$PROD_USER/" "$HERE/sudoers-leezr" > "$TMP"
visudo -cf "$TMP"; install -m 0440 -o root -g root "$TMP" /etc/sudoers.d/leezr-deploy; rm -f "$TMP"

unit() { # <name> <web dir> <queue> <timeout>
  cat > "/etc/systemd/system/$1.service" <<UNIT
[Unit]
Description=Leezr queue worker $3 ($(basename "$2"))
After=network.target
[Service]
User=$(basename "$2")
Group=client1
WorkingDirectory=$2/current
ExecStart=/usr/bin/php8.4 $2/current/artisan queue:work --queue=$3 --sleep=3 --tries=3 --timeout=$4 --max-jobs=100 --max-time=3600
Restart=always
RestartSec=5
StandardOutput=append:$2/shared/storage/logs/queue-$3.log
StandardError=append:$2/shared/storage/logs/queue-$3.log
[Install]
WantedBy=multi-user.target
UNIT
}
for W in web2 web3; do
  unit "leezr-queue-ai-$W" "/var/www/clients/client1/$W" ai 120
  unit "leezr-queue-default-$W" "/var/www/clients/client1/$W" default 60
done
for legacy in leezr-queue-ai leezr-queue-default leezr-scheduler-web2 leezr-scheduler-web3; do
  systemctl disable --now "$legacy" 2>/dev/null || true; rm -f "/etc/systemd/system/$legacy".{service,timer}
done
systemctl daemon-reload
for W in web2 web3; do systemctl enable --now "leezr-queue-ai-$W" "leezr-queue-default-$W"; done
echo "provisioned : helper, sudoers (dev=$DEV_USER, prod=$PROD_USER), packages, workers web2/web3"
