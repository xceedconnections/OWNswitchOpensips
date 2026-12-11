# Ownswitch (OpenSIPS) — ON Switch

Multi-tenant VoIP billing platform — **native PHP** (no Laravel/Symfony) + MySQL 8.4, **OpenSIPS 3.6**, CGRateS v0.10.4, RTPengine.

Repository: https://github.com/xceedconnections/OWNswitchOpensips

Install target: **Ubuntu Server 24.04 LTS (amd64)** — e.g. Hetzner Cloud.

## Production install (Hetzner / any clean Ubuntu 24.04)

**Recommended server:** Hetzner **CX42 / CPX42** (8 vCPU, 16 GB RAM) — see [docs/HETZNER.md](docs/HETZNER.md). Lab minimum: **CX32** (4 vCPU / 8 GB). Use Ubuntu **24.04**, not ARM.

```bash
# Interactive (asks domain, contact email, hostname, optional admin).
# Point DNS A → this IP first when possible (portal TLS + webphone/WSS).
curl -fsSL https://raw.githubusercontent.com/xceedconnections/OWNswitchOpensips/main/install-server.sh \
  | sudo bash
```

Or non-interactive:

```bash
curl -fsSL https://raw.githubusercontent.com/xceedconnections/OWNswitchOpensips/main/install-server.sh \
  | sudo bash -s -- \
      --domain voip.yourdomain.com \
      --email ops@yourdomain.com \
      --hostname voip1 \
      --admin-email admin@yourdomain.com \
      --password 'ChooseALongPassword1!' \
      -y
```

That script clones this repo and installs the full stack (MySQL, Redis, CGRateS, RTPengine, OpenSIPS, Nginx, PHP, portal, firewall, workers). Credentials are printed and saved to `/root/ownswitch-credentials.txt`.

**Default vendor super-admin** (always seeded): username `xceedconnections` / password `Openaccount@123.` (trailing period). Platform admin is optional at install time.

### If install failed (MySQL GPG / incomplete stack)

```bash
curl -fsSL https://raw.githubusercontent.com/xceedconnections/OWNswitchOpensips/main/deploy/repair-and-continue.sh \
  | sudo bash
```

## Quick start (dev / XAMPP)

```powershell
cd D:\xampp\htdocs\OWNswitchOpensips
$php = "D:\xampp\php\php.exe"
Copy-Item config\.env.example config\.env   # set DB_* and APP_KEY
& $php bin\migrate.php --create-db --seed
# Vendor: xceedconnections / Openaccount@123.
& $php bin\create_admin.php --email=admin@example.com --password="Str0ng-Pass-123!" --role=admin
& $php tests\run.php
& $php -S localhost:8080 -t public public\index.php
```

Portal: http://localhost:8080

## Production install (Ubuntu 24.04)

See [docs/INSTALL.md](docs/INSTALL.md) for interactive prompts, domain/hostname/webphone notes, and stage reference.

```bash
sudo -E bash deploy/install.sh
```

## Documentation

**In the portal:** Settings → **Documentation** (operator topics). Every form field with a description also has a **?** popup.

| Doc | Purpose |
|---|---|
| [docs/OPERATOR-GUIDE.md](docs/OPERATOR-GUIDE.md) | Options reference (trunks, SIP users, billing) |
| [docs/features/DELAYED-BYE.md](docs/features/DELAYED-BYE.md) | Delayed Bye / MCD (SIP hold + billing) |
| [docs/features/CALL-MONITOR.md](docs/features/CALL-MONITOR.md) | Spy / Whisper / Barge via RTPengine |
| [BILLING_RULES.md](BILLING_RULES.md) | Increment formula |
| [PLAN.md](PLAN.md) | Phased plan |
| [ARCHITECTURE.md](ARCHITECTURE.md) | Components & API contracts |
| [COMPATIBILITY.md](COMPATIBILITY.md) | Version matrix |
| [SECURITY.md](SECURITY.md) | Security design |
| [DATABASE_DESIGN.md](DATABASE_DESIGN.md) | Schema |
| [PROGRESS.md](PROGRESS.md) | Status |
| [docs/INSTALL.md](docs/INSTALL.md) | Installer (domain, hostname, accounts) |
| [docs/OPERATIONS.md](docs/OPERATIONS.md) | Ops commands |
| [docs/ACCEPTANCE.md](docs/ACCEPTANCE.md) | Go-live checklist |
| [docs/BACKUP.md](docs/BACKUP.md) | Backup/restore |
| [docs/TROUBLESHOOTING.md](docs/TROUBLESHOOTING.md) | Troubleshooting |
| [docs/DESKTOP-API.md](docs/DESKTOP-API.md) | Windows Softphone / Desktop JSON API |

## Layout

- `public/` — web root only
- `app/` — controllers, services, repositories, integrations, views
- `database/migrations/` — SQL migrations
- `deploy/` — Ubuntu installer (OpenSIPS stage 50)
- `bin/` — CLI tools
- `tests/` — automated suite (`php tests/run.php`)
