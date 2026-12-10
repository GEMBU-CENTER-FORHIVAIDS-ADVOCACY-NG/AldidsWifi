# AldidsWifi

**Sell Wi-Fi tickets and run the whole MikroTik hotspot business from one
self-hosted panel.**

AldidsWifi is a multi-tenant hotspot management system for ISPs, hotels,
schools and community Wi-Fi operators. Each tenant (business/site) connects
one MikroTik router; the app handles the captive portal, voucher sales
(offline POS + online gateways), router configuration and sync, printing,
resellers, reports and backups — on your own LAN server, with no cloud
dependency for core features.

- **Routers:** RouterOS **v7 (REST)** and **v6 (binary API)**, auto-detected
  on first connect. Fresh routers get a guided bootstrap + conflict-guarded
  auto-config; existing routers are **adopted by import, never overwritten**.
- **Sales:** offline-first POS (cash, bank transfer with proof upload,
  POS terminal, split payments, discounts, shifts/Z-report) plus online
  checkout via **Paystack** and **Flutterwave** (redirect → server-side
  verify → polling reconciliation), and wallet-funded **resellers**.
- **Printing:** A4 card grids, 58/80 mm thermal slips, receipt + ticket
  combos, queued large-batch PDFs and direct **ESC/POS** network printing —
  with a template editor, live preview and tenant logo.
- **Safety:** snapshot-before-write, dry-run diffs, per-step run logs,
  commit-confirm lockout protection with auto-rollback, single-component
  repair, state-snapshot rollback, disconnect/remove lifecycle.
- **Operations:** per-minute health checks with load samples, session sync,
  drift detection, hourly peak-session analytics, daily DB + router-export
  backups, audit log, dashboard alerts and scheduled email reports.

## Stack

| Layer            | Technology                                               |
| ---------------- | -------------------------------------------------------- |
| Backend          | PHP 8.3+, Laravel 13                                     |
| Frontend         | React + Inertia, Tailwind, Vite, Recharts                |
| Database         | MySQL 8 / MariaDB (SQLite for tests & single-tenant dev) |
| Cache/queue      | Redis or database driver; queue worker + scheduler       |
| PDFs             | DomPDF, PhpSpreadsheet (XLSX)                            |
| Thermal printing | `mike42/escpos-php` (ESC/POS over LAN, port 9100)        |
| QR codes         | `bacon/bacon-qr-code` (server-side SVG)                  |

## Quick start (Docker Compose)

```bash
git clone <your repo> AldidsWifi && cd AldidsWifi
npm ci && npm run build            # frontend assets are volume-mounted

cp .env.example .env
# edit .env: DB_CONNECTION=mysql DB_HOST=mysql DB_DATABASE=aldidswifi
#            DB_USERNAME=aldidswifi DB_PASSWORD=<strong-secret>
#            REDIS_HOST=redis APP_URL=http://<server-static-ip>

docker compose build
docker compose up -d
docker compose exec app php artisan aldidswifi:install --url=http://<server-ip>
```

Services: `nginx` (`${APP_PORT:-8080}` → 80), `app` (php-fpm), `mysql`,
`redis`, `queue` and `scheduler`.

Bare metal (Ubuntu/Debian/Raspberry Pi): install PHP 8.3-FPM + MySQL +
Redis, `composer install --no-dev --optimize-autoloader`, `npm ci && npm run build`,
then `php artisan aldidswifi:install` and the systemd units in `deploy/systemd/`.
Full step-by-step for both paths: **[docs/architecture.md → Deployment](docs/architecture.md#deployment)**.

> ⚠️ Back up `.env` (especially `APP_KEY`) and `storage/app/backups/` off-box.
> Losing `APP_KEY` makes every encrypted router/gateway secret unrecoverable.
> The app server needs a **static IP/DHCP reservation** reachable from every
> MikroTik, and hotspot clients must reach the portal + payment checkouts
> through the walled garden.

## First run

1. **Platform admin** — created by `aldidswifi:install` (generated password
   printed once). Logs in to the platform console.
2. **Tenant + owner** — Platform → New tenant (wizard: tenant → owner →
   optional router → first plan → Paystack key).
3. **Router** — tenant owner opens the Router page, generates the bootstrap
   snippet (least-privilege `app-api` user), pastes it into the MikroTik
   terminal, saves that password in the app, then **Test connection → Scan →
   Dry-run apply → Apply**. Already-configured routers: use **Import
   existing profiles & users** first (adopt, don't overwrite).
4. **Hotspot pages** — download `login.html` from the Router page and upload
   it to the router's hotspot folder (WebFig → Files); allow the app-server
   IP in the walled garden.
5. **Sell** — create plans, generate/print vouchers, open a POS shift and
   take the first cash sale. Enable gateways per tenant under
   Payments → Gateways (test connection button included).

See **[Router onboarding runbooks](docs/architecture.md#router-onboarding)**
for fresh-router and adopt-existing step-by-steps.

## Router lifecycle & safety

- **Scan** is read-only and reports every component `ok | missing | drifted`
  (WAN type, VLANs, bridge/ports, DHCP, NAT, firewall app-server rule,
  hotspot profiles/server, html-directory, NTP/timezone, walled garden,
  User Manager, scheduler/logging).
- **Apply/Repair** are idempotent, snapshot-backed (full `/export` + state
  snapshot), conflict-guarded (unmanaged objects are flagged, never
  overwritten) and run under a per-router lock. A failed write is recorded
  per step with the raw RouterOS error and doesn't abort the rest.
- **Lockout protection (commit-confirm):** pre-flight reachability check,
  then post-apply verification on a fresh connection (plus router→app-server
  ping). On management-connection loss the change auto-rolls back; if the
  router is unreachable entirely, the run is marked lockout-suspected with
  recovery instructions. (RouterOS safe mode itself is only available in
  interactive terminals.)
- **Rollback** to any pre-apply state snapshot (managed objects only);
  export snapshots are download-only for manual WebFig restores.
- **Disconnect** pauses health checks/sync/provisioning without touching
  the MikroTik; **Reconnect** re-verifies and catch-up-provisions vouchers
  sold while paused. **Remove router** deletes the router record **and all
  of the tenant's DB records** (the MikroTik config is untouched; tenant
  files under `storage/app/tenants/{id}` remain on disk).
- Conflict policy, topologies (LAN / VPN / router-hosted fallback) and
  troubleshooting: **[docs/architecture.md](docs/architecture.md)**.

## Payments

Per-tenant Paystack/Flutterwave settings (encrypted, masked, testable),
default-gateway selection, per-gateway min/max amounts and optional
service-fee pass-through. Flow: portal purchase → pending sale → hosted
checkout → server-side verify (amount/currency/reference) → voucher
provisioning, idempotent across callback/webhook/poller. POS sales never
depend on gateways or the internet. Admin tools (Transactions page):
re-verify, manual mark-paid with reason, ticket reprints — all audited.

Details: **[docs/architecture.md → Payments](docs/architecture.md#payments)** ·
**[Printing](docs/architecture.md#printing)** ·
**[Backup & restore](docs/architecture.md#backup--restore)** ·
**[Update & recovery](docs/architecture.md#update--recovery)**.

## Configuration notes

Copy `.env.example` to `.env` and set at least:

| Variable                                            | Notes                                                                                                       |
| --------------------------------------------------- | ----------------------------------------------------------------------------------------------------------- |
| `APP_URL`                                           | Static LAN IP or hostname of the server (portal links, walled garden)                                       |
| `DB_*`                                              | MySQL connection (compose: host `mysql`)                                                                    |
| `ADMIN_ALLOWLIST`                                   | Comma-separated IPs/CIDRs allowed into admin UI (empty = allow all) — keep hotspot clients out of the admin |
| `QUEUE_CONNECTION`, `CACHE_STORE`, `SESSION_DRIVER` | `database` works everywhere; `redis` if you run it                                                          |
| `MAIL_*`                                            | SMTP for daily report emails and router-offline alerts (optional)                                           |

Backups are scheduled by the app itself: `db:backup` (daily 01:30),
`backup:router-export` (daily 01:00), `logs:prune` (weekly).

## Local development

This repo is developed on [Lerd](https://lerd.ninja) (`aldidswifi.test`,
MySQL database `aldidswifi`, Vite via the `vite` worker):

```bash
npm run build        # frontend production assets
npm run check:fix    # frontend formatting/lint (auto-fix)
npm run types:check  # TypeScript
php vendor/bin/pest  # full test suite (in-memory SQLite)
php vendor/bin/pint  # PHP formatting
php vendor/bin/phpstan analyse   # static analysis (level 7)
php artisan queue:work           # locally, or via Lerd workers
php artisan schedule:run         # scheduler tick (cron/systemd in prod)
```

Useful commands: `aldidswifi:install`, `router:health-check`,
`router:sync-sessions`, `router:detect-drift`, `sales:reconcile-pending`,
`vouchers:expire`, `reports:aggregate [--days=N]`, `reports:email`,
`shifts:remind-close`, `db:backup`, `backup:router-export`, `logs:prune`.

## Project layout

```
app/            Controllers, models, services (router, payments, POS, reports), jobs
resources/js/   Inertia/React pages (dashboard, POS, portal, router, reports…)
resources/views/ DomPDF blades (voucher sheets, reports)
deploy/         nginx config + systemd units
docs/architecture.md  Decisions, topologies, runbooks, deployment, backup/update
todo.md         Full feature checklist and gap audit
```
