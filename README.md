# server-health-monitor

A small external heartbeat monitor for a Linux server. It alerts by email when:

- the last **successful** `apt update` is too old (default 72 h)
- unattended-upgrades hasn't run for too long (default 7 days, warning)
- an apt/dpkg/unattended-upgrade process has been running too long (default 2 h)
- chrony isn't synchronised, or the clock offset exceeds 1 s
- a reboot is pending (warning)
- **no heartbeat arrives at all** (server down, network down, or the agent stopped)

It also sends a **weekly summary**, so a failure of the monitor itself is noticed.

It was built after a hung daily update job silently blocked security updates for
seven months.

```text
 Monitored server (agent)                   Separate host (receiver)
 ────────────────────────                   ────────────────────────
 server-health.py  ── hourly HTTPS POST ──► public_html/hb/ping.php  (token-protected)
 (systemd timer)                               │
                                               ▼
                                            heartbeat-private/data/heartbeat.json
                                               │
                                               ▼
                                            heartbeat-private/check.php  (cron, 15 min)
                                               │
                                               ▼
                                            email: STALE / FAIL / WARN / RECOVERED
                                                   + weekly summary
```

## Design notes

- **External by design:** the receiver runs on a different host, ideally with a
  different provider, so it still alerts if the monitored server disappears.
- **Dead man's switch:** silence is an alert. A broken agent, timer or network
  is caught the same way as a real failure.
- **Monitoring the monitor:** a weekly summary email; if it stops arriving, the
  receiver itself needs attention.
- **Token auth:** the agent sends a random 256-bit token in `X-Heartbeat-Token`.
  The receiver stores only its SHA-256 hash and compares with `hash_equals`.
- **Private storage:** receiver config and state live outside the web root.
- **Least privilege:** the agent runs as a throwaway systemd `DynamicUser` in a
  locked-down sandbox and receives the token via `LoadCredential`.
- **No alert spam:** one email per new problem, a daily reminder while it
  persists, and one recovery email.

## Requirements

| Component | Needs |
|---|---|
| **Agent** (monitored server) | Ubuntu/Debian with systemd, Python 3, chrony, unattended-upgrades |
| **Receiver** (separate host) | PHP 8.1+, HTTPS, cron, outbound email (PHP `mail()`) |

The receiver works on typical shared hosting (tested on a cPanel/hPanel-style
host), a small VPS, or any web server with PHP and cron.

---

## Setup: receiver

The layout below assumes a web root called `public_html`, with a private folder
**next to it** (not inside it):

```text
<site folder>/
├── heartbeat-private/      ← private: config, state, check.php
└── public_html/            ← web root
    └── hb/
        └── ping.php        ← public endpoint
```

1. **PHP version:** select PHP 8.1 or newer in your hosting panel.
2. **Sending address:** create a mailbox on a domain hosted with the receiver,
   e.g. `monitor@<your-domain>`. Mail "from" other domains is often rejected.
3. **Private folder:** create `heartbeat-private/` next to the web root and upload
   `check.php`, `.htaccess`, and `config.example.php` renamed to **`config.php`**.
   Fill it in (the token hash comes from the agent setup below).
4. **Public endpoint:** create `public_html/hb/` and upload `ping.php` and `.htaccess`.
   (Or use a dedicated subdomain and put `ping.php` in its web root.)
5. **Cron:** run every 15 minutes:
   ```text
   */15 * * * *  php /path/to/heartbeat-private/check.php
   ```

## Setup: agent (monitored server)

Copy the `agent/` folder to the server, then from inside it:

```bash
# Install the script
sudo install -d -m 755 /usr/local/lib/server-health
sudo install -m 755 server-health.py /usr/local/lib/server-health/

# Create the token (no trailing newline) and show its hash
sudo install -d -m 700 /etc/server-health
openssl rand -hex 32 | tr -d '\n' | sudo tee /etc/server-health/token >/dev/null
sudo chmod 600 /etc/server-health/token
sudo sha256sum /etc/server-health/token
```

Paste the hash (the first part of the output) into `token_sha256` in the
receiver's `config.php`. Never copy the token itself anywhere else.

```bash
# Configure
sudo cp server-health.env.example /etc/server-health/server-health.env
sudo nano /etc/server-health/server-health.env     # set HEARTBEAT_URL and SERVER_LABEL

# Check the stamp files exist (names vary slightly between releases)
ls -l /var/lib/apt/periodic/

# Dry run: runs the checks, sends nothing
sudo python3 /usr/local/lib/server-health/server-health.py --dry-run

# Install and test the service
sudo cp server-health.service server-health.timer /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl start server-health.service
journalctl -u server-health.service -n 20 --no-pager

# Enable hourly runs
sudo systemctl enable --now server-health.timer
systemctl list-timers 'server-health*'
```

## Testing

- **Endpoint:** a browser visit to `https://<your-domain>/hb/ping.php` should
  return `{"result":"method not allowed"}` (HTTP 405).
- **Heartbeat:** after `systemctl start server-health.service`, `heartbeat.json`
  should appear in `heartbeat-private/data/`.
- **Email:** `php check.php --test-email`. Check your spam folder the first time.
- **Weekly summary:** `php check.php --test-summary`.
- **Stale alert:** `sudo systemctl stop server-health.timer`, wait ~2.5 h,
  confirm the STALE email, then start the timer again and confirm RECOVERED.

## Licence

MIT. See [LICENSE](LICENSE).
