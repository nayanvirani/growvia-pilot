#!/usr/bin/env bash
# Enables http://growvia-pilot.test on this machine. Run: sudo bash deploy/setup-vhost.sh
set -euo pipefail

HOST=growvia-pilot.test
IP=127.0.1.9
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
CONF=/etc/apache2/sites-available/$HOST.conf

[[ $EUID -eq 0 ]] || { echo "Run with sudo: sudo bash deploy/setup-vhost.sh"; exit 1; }

install -m 644 "$HERE/$HOST.conf" "$CONF"
grep -qE "[[:space:]]$HOST([[:space:]]|\$)" /etc/hosts || printf '\n%s\t%s\n' "$IP" "$HOST" >> /etc/hosts
a2enmod -q rewrite
a2ensite -q "$HOST"

if ! apache2ctl configtest; then
    a2dissite -q "$HOST"
    echo "Apache rejected the configuration. The site was disabled again and Apache was not reloaded."
    exit 1
fi
systemctl reload apache2
echo "Ready: http://$HOST"
