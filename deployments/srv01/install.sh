#!/usr/bin/env bash
# Installs GiveTwice's server configuration on srv01.ma.ttias.be. Run it as root from
# this directory. It only copies the committed files into place, then checks them.
set -euo pipefail
cd "$(dirname "$0")"

install -m 644 -o root -g root caddy-givetwice.app.conf /etc/caddy/conf.d/givetwice.app.conf
install -m 644 -o root -g root php-fpm-givetwice.conf /etc/php/8.5/fpm/pool.d/givetwice.conf
install -m 644 -o root -g root givetwice-horizon.service /etc/systemd/system/givetwice-horizon.service
install -m 644 -o root -g root givetwice-reverb.service /etc/systemd/system/givetwice-reverb.service
install -m 644 -o root -g root cron-givetwice /etc/cron.d/givetwice

install -m 440 -o root -g root sudoers-givetwice /etc/sudoers.d/givetwice.new
visudo -cf /etc/sudoers.d/givetwice.new
mv /etc/sudoers.d/givetwice.new /etc/sudoers.d/givetwice

systemctl daemon-reload
php-fpm8.5 -t
# As the caddy user: validating as root creates missing log files owned by root, and
# Caddy then fails to start.
sudo -u caddy HOME=/var/lib/caddy caddy validate --config /etc/caddy/Caddyfile

echo "Installed. Apply with: systemctl reload php8.5-fpm && systemctl restart caddy"
echo "Start the workers with: systemctl enable --now givetwice-horizon givetwice-reverb"
