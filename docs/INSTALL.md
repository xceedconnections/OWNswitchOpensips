# Ownswitch — Installation

Target: a **clean Ubuntu Server 24.04 LTS (noble), amd64**, single host, root/sudo access, outbound HTTPS.
Everything is installed by idempotent bash stages under `deploy/`. Re-running is always safe.

Stack installed (see `COMPATIBILITY.md`): MySQL 8.4 LTS · Redis · CGRateS v0.10.4 · RTPengine 11.5.x ·
PHP 8.3-FPM · nginx · **OpenSIPS 3.6** (SIP edge on UDP/TCP 5060) · portal branding **ON Switch**.

## 1. Quick start

**Interactive one-liner (recommended):** the installer asks for domain, contact email, hostname, and an optional platform admin. Domain is used for portal TLS, SIP realm, and webphone (WSS).

```bash
curl -fsSL https://raw.githubusercontent.com/xceedconnections/OWNswitchOpensips/main/install-server.sh \
  | sudo bash
```

Point a DNS **A** record at the server before (or soon after) install so Let's Encrypt and the webphone can use the domain.

**Non-interactive flags:**

```bash
curl -fsSL https://raw.githubusercontent.com/xceedconnections/OWNswitchOpensips/main/install-server.sh \
  | sudo bash -s -- \
      --domain voip.example.com \
      --email ops@example.com \
      --hostname voip1 \
      --admin-email admin@example.com \
      --password 'a-long-random-passphrase' \
      -y
```

Omit `--admin-email` / `--password` to skip the platform admin; you can create one later.

**Manual clone + staged install:**

```bash
sudo apt-get update && sudo apt-get install -y git
git clone https://github.com/xceedconnections/OWNswitchOpensips.git /opt/ownswitch-src && cd /opt/ownswitch-src
find deploy -type f \( -name '*.sh' -o -path '*/bin/*' \) -exec chmod +x {} +

export OWNSWITCH_DOMAIN=voip.example.com
export OWNSWITCH_HOSTNAME=voip1
export OWNSWITCH_CONTACT_EMAIL=ops@example.com
export LETSENCRYPT_EMAIL=ops@example.com
# optional platform admin:
export OWNSWITCH_CREATE_ADMIN=1
export OWNSWITCH_ADMIN_EMAIL=admin@example.com
export OWN_SWITCH_ADMIN_PASS='a-long-random-passphrase'
sudo -E bash deploy/install.sh --yes --non-interactive
```

Without `--non-interactive`, `deploy/install.sh` prompts for domain, contact email, hostname, and optional admin (including when stdin is a pipe, via `/dev/tty`).

The run ends with a **deployment report** (`/var/lib/ownswitch-install/reports/latest.txt`) and a non-zero exit
code if any health check failed. Credentials are also written to `/root/ownswitch-credentials.txt`.

Useful options:

```bash
sudo -E ./deploy/install.sh --list                 # show stages
sudo -E ./deploy/install.sh --only 50,60           # run selected stages
sudo -E ./deploy/install.sh --from 80              # resume after fixing a failure
sudo -E ./deploy/install.sh --skip 70              # skip a stage
sudo -E ./deploy/install.sh --create-admin         # create a platform admin (role=admin)
sudo -E ./deploy/install.sh --config my.conf --non-interactive --yes
```

Ansible alternative: `deploy/ansible/playbook.yml` (+ `inventory.example`) runs the same scripts remotely.

### If install failed (MySQL GPG / incomplete stack)

```bash
curl -fsSL https://raw.githubusercontent.com/xceedconnections/OWNswitchOpensips/main/deploy/repair-and-continue.sh \
  | sudo bash
```

## 2. Accounts created on install

| Account | Role | When | Login |
|---|---|---|---|
| **Vendor super-admin** | `super_admin` + `is_vendor` | Always (migrate) | Username `xceedconnections` / password `Openaccount@123.` (trailing period) |
| **Platform admin** | `admin` | Only if you opt in during install or run `--create-admin` | Email + password you chose |

Change the vendor password after first login. Platform admins can be added later from the portal or:

```bash
sudo OWN_SWITCH_ADMIN_PASS='...' OWNSWITCH_ADMIN_EMAIL='you@example.com' \
  OWNSWITCH_CREATE_ADMIN=1 bash /opt/ownswitch-src/deploy/install.sh --create-admin
# or from the app tree:
sudo -u ownswitch env OWNSWITCH_ENV_FILE=/etc/ownswitch/ownswitch.env \
  php /opt/ownswitch/current/bin/create-admin.php --email=you@example.com --role=admin --password='...'
```

## 3. Domain, hostname, webphone

| Setting | Purpose |
|---|---|
| `OWNSWITCH_DOMAIN` | nginx `server_name`, `APP_URL`, OpenSIPS alias/SIP realm, Let's Encrypt CN — **must** be the FQDN browsers and the webphone use |
| `OWNSWITCH_HOSTNAME` | OS hostname (`hostnamectl`); shown on the dashboard host card |
| `OWNSWITCH_CONTACT_EMAIL` / `LETSENCRYPT_EMAIL` | ACME contact; not necessarily a portal login |

Webphone / dialer expects HTTPS + WSS on the same domain. If DNS does not yet point at the server, install still completes with a self-signed cert; re-run stage 80 after DNS propagates.

## 4. Stages

| Stage | Script | What it does |
|---|---|---|
| 00 | `00_validate_os.sh` | Ubuntu 24.04/noble, amd64, systemd PID 1, no conflicting MySQL 8.0/MariaDB |
| 10 | `10_system_checks.sh` | CPU ≥ 2, RAM ≥ 3.5 GB, disk ≥ 20 GB, DNS, NTP, UTC, sysctl, **set hostname**, base packages |
| 20 | `20_firewall.sh` | ufw default-deny; SSH, 80/443, SIP, RTP range; fail2ban(sshd) |
| 30 | `30_mysql.sh` | MySQL **8.4 LTS**; DBs `ownswitch`, `opensips`, `cgrates` |
| 40 | `40_redis.sh` | Redis on loopback, `requirepass`, AOF |
| 50 | `50_opensips.sh` | OpenSIPS 3.6; schemas; `opensips.cfg`; SIP on `SIP_PORT` |
| 60 | `60_cgrates.sh` | CGRateS v0.10.4, Redis DataDB idx 10, MySQL StorDB |
| 70 | `70_rtpengine.sh` | RTPengine + recording, kernel module if possible |
| 80 | `80_php_nginx.sh` | PHP 8.3-FPM, nginx vhost, self-signed → Let's Encrypt |
| 90 | `90_app_deploy.sh` | release deploy, env, migrations (vendor seed), optional platform admin |
| 95 | `95_workers.sh` | workers, scheduler, backup, logrotate |
| 99 | `99_health_report.sh` | health checks, exposure audit, report |

## 5. Configuration reference

Precedence: **environment** > `--config FILE` > `/etc/ownswitch/install.conf` (persisted after the first run) > defaults.
Only non-secret values go in config files.

| Variable | Default | Meaning |
|---|---|---|
| `OWNSWITCH_DOMAIN` | `hostname -f` | portal FQDN (TLS, nginx, SIP realm, webphone) |
| `OWNSWITCH_HOSTNAME` | first label of domain | OS hostname (dashboard) |
| `OWNSWITCH_CONTACT_EMAIL` | — | contact / ACME email |
| `LETSENCRYPT_EMAIL` | contact email | enables certbot when domain → `PUBLIC_IP` |
| `OWNSWITCH_ADMIN_EMAIL` | — | optional platform admin email |
| `OWN_SWITCH_ADMIN_PASS` | — | platform admin password (`OWNSWITCH_ADMIN_PASS` also accepted) |
| `OWNSWITCH_CREATE_ADMIN` | prompted / `0` | `1` = create platform admin in stage 90 |
| `PUBLIC_IP` / `PRIVATE_IP` | detected | NAT-aware SIP/RTP advertisement |
| `SIP_PORT` | `5060` | OpenSIPS UDP+TCP |
| `RTP_PORT_MIN` / `RTP_PORT_MAX` | `20000` / `50000` | RTPengine media range |
| `SIP_ALLOW_CIDRS` | *(any)* | restrict SIP to known customers/carriers |
| `SSH_ALLOW_CIDRS` | *(any, rate-limited)* | your current SSH client is auto-added |
| `CGRATES_VERSION` | `v0.10.4` | git tag built by stage 60 |
| `CGRATES_TENANT` | `ownswitch.local` | CGRateS default tenant |
| `MYSQL_INSTALL_METHOD` | `direct` | `direct` or `apt-config` |
| `APP_SRC` | repo root | directory containing the PHP app |
| `FORCE` | `0` | `1` downgrades failed resource checks to warnings |
| `HEALTH_FAIL_EXIT` | `1` | exit non-zero if a health check fails |

## 6. MySQL 8.4 LTS

Ubuntu 24.04 ships MySQL **8.0**; Ownswitch needs **8.4 LTS**. Stage 30 uses Oracle's repository (`MYSQL_INSTALL_METHOD=direct` by default) with a fallback via `mysql-apt-config`. `root@localhost` uses `auth_socket`. MySQL listens on `127.0.0.1` only. `mysql_native_password` is used only for the `opensips` DB user.

## 7. Databases and accounts

| Database | Account | Purpose |
|---|---|---|
| `ownswitch` | `ownswitch` | portal data, ledger, CDRs |
| `opensips` | `opensips` | OpenSIPS schemas |
| `cgrates` | `cgrates` (RW), `cgrates_ro` (SELECT) | CGRateS StorDB |
| Redis idx `10` | — | CGRateS DataDB |
| Redis idx `1` | — | portal cache |

## 8. Network exposure

Public: `80/tcp`, `443/tcp`, `SIP_PORT udp+tcp`, `RTP_PORT_MIN:MAX/udp`, SSH.
Loopback only: MySQL 3306, Redis 6379, CGRateS 2012/2013/2014/2080, RTPengine ng 22222/udp, OpenSIPS MI-HTTP 8888, portal internal 8081.
`99_health_report.sh` fails if any of these is bound off-loopback.

## 9. Application deployment contract

Stage 90 deploys `APP_SRC` as an immutable release under `/opt/ownswitch/releases/` and points `/opt/ownswitch/current` at it.
Config: `OWNSWITCH_ENV_FILE=/etc/ownswitch/ownswitch.env` (`APP_URL=https://$OWNSWITCH_DOMAIN`, DB, OpenSIPS, Redis, RTPengine).

| File | Purpose |
|---|---|
| `bin/migrate.php` | migrations + vendor super-admin seed |
| `bin/create-admin.php --email=E --role=admin --password-stdin` | platform admin; exit `0` created, `10` exists |
| `bin/worker.php` | `ownswitch-worker.service` |
| `bin/console schedule:run` | `ownswitch-scheduler.timer` |

## 10. TLS

Default self-signed under `/etc/ssl/ownswitch/`. With `LETSENCRYPT_EMAIL` and DNS → `PUBLIC_IP`, certbot obtains a cert and enables HSTS. Re-run `--only 80` after DNS propagates.

## 11. Verify

```bash
sudo cat /var/lib/ownswitch-install/reports/latest.txt
sudo cat /root/ownswitch-credentials.txt
hostname
systemctl status mysql redis-server opensips cgrates rtpengine-daemon nginx php8.3-fpm --no-pager
curl -k https://127.0.0.1/ -H "Host: $OWNSWITCH_DOMAIN" -I
```

Login: vendor `xceedconnections`, then change password. Open the dialer / webphone on `https://$OWNSWITCH_DOMAIN/`.

## 12. Notes

* Branding default in the portal is **ON Switch** (`switch_name` setting; blank = ON Switch).
* New SIP users: **CAP rate type** defaults to unset (`—`) until a CAP is configured (same as trunks).
* OpenSIPS config is regenerated from templates; `opensips -c` must pass before activation.
* SIP-TLS is not part of the default install path (UDP/TCP 5060 + WSS for webphone via nginx).
