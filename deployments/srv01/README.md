# Production on srv01.ma.ttias.be

GiveTwice runs on srv01.ma.ttias.be, a server it shares with a few other small sites.
Cloudflare sits in front of it.

| Part | How it runs |
|---|---|
| Web | srv01's Caddy, then PHP-FPM 8.5 (pool `givetwice`, at most 5 workers) |
| Queues | Horizon, as the systemd service `givetwice-horizon` |
| WebSockets | Reverb on 127.0.0.1:6001, as `givetwice-reverb`; Caddy proxies `/app` and `/apps` |
| Scheduler | `/etc/cron.d/givetwice`, every minute |
| Data | MySQL (`givetwice_prod`) and Redis on the same server |

The code lives in `/home/givetwice/givetwice.app`: `releases/`, the `current` symlink,
`persistent/storage` and the `.env` file. `envoy run deploy` builds a new release there.

## Installing or changing the server configuration

The files in this folder are the server configuration. Change them here, then copy
the folder to the server and run, as root:

    ./install.sh
    systemctl reload php8.5-fpm && systemctl restart caddy

`install.sh` checks the PHP-FPM, sudoers and Caddy files before it finishes.

- Caddy on srv01 has `admin off`, so a change needs `systemctl restart caddy`. A restart
  briefly drops every site on the server.
- Validate Caddy as the `caddy` user, never as root. Validating as root creates missing
  log files owned by root, and Caddy then fails to start.
- Cloudflare's SSL/TLS mode for givetwice.app must stay on "Full". The origin uses
  Caddy's own certificate authority, which "Full (strict)" rejects with a 526.
