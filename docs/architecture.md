# AldidsWifi — architecture & operations

Multi-tenant MikroTik hotspot management: each **tenant (Team) = one
business/site = one MikroTik router**. Self-hosted on a LAN/private
network; no cloud dependency for core features (POS + voucher login
work with zero internet).

## Decisions adopted in code

| Area                    | Decision                                                                                                                                                                                                                                                                                                                                                                                                   |
| ----------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Tenancy                 | Single database, `team_id` column (= tenant), `BelongsToTenant` global scope. `Team` is the tenant model; `team_members` is the `tenant_user` pivot.                                                                                                                                                                                                                                                       |
| Tenant ↔ router         | **1 : 1** — unique index on `routers.team_id` (relaxable to 1:N later), plus a global unique `(host, port)` so the same router can't be registered twice.                                                                                                                                                                                                                                                  |
| Multiple teams per user | Yes — different role per team, team switcher in the header, routes scoped under `/{team-slug}/…`.                                                                                                                                                                                                                                                                                                          |
| Router API              | RouterOS **v7 REST** (`/rest`, HTTPS) via `App\Router\RestDriver`, and **v6 binary API** (8728/8729) via the pure-PHP `App\Router\BinaryApiDriver` (legacy MD5 + plain login, REST→binary path translation). `RouterClient` interface + `FakeRouterClient` for tests. For binary API set port 8728 (SSL off) or 8729 (SSL on); a saved WebFig port (80/443) is translated automatically.                   |
| Online payments         | **Redirect checkout** + server-side verify + polling reconciliation (`sales:reconcile-pending`). Webhooks optional (signature-validated) for servers reachable from the internet (tunnel/reverse proxy).                                                                                                                                                                                                   |
| Offline sales           | POS (cash / bank transfer / POS terminal, split payments) never calls a gateway. Bank-transfer release timing is a tenant setting (`transfer_requires_confirmation`).                                                                                                                                                                                                                                      |
| Ledger                  | One `sales` + `payments` ledger for portal, POS and (future) reseller channels; reports read from it.                                                                                                                                                                                                                                                                                                      |
| Source of truth         | App holds desired state; router state is scanned/diffed (`RouterScanner`); app-managed router objects are tagged `managed-by:aldidswifi`.                                                                                                                                                                                                                                                                  |
| Printing                | Server-side QR **SVG** (`bacon/bacon-qr-code`) + browser print CSS (A4 grid, 58/80 mm thermal), DomPDF exports + queued chunked PDFs, and **direct ESC/POS thermal printing** (`mike42/escpos-php`, LAN printer host/port/paper in tenant settings under Print templates → printer; one-click thermal buttons on Vouchers/POS, failures shown to the cashier and vouchers only marked printed on success). |
| QR default              | Auto-login URL (`http://<hotspot>/login?username=…&password=…`); plain-code, Wi-Fi-join and portal-link modes are supported per template `layout.qr_mode`.                                                                                                                                                                                                                                                 |

Still open for the operator (see TODO "Open Questions"): actual
RouterOS versions on site, printer models, whether resellers/wallets
are needed in v1, tax/receipt legal format, and whether the platform
charges tenants.

## Network topologies

The app server needs a **static IP** (or DHCP reservation) reachable
from every tenant router.

```
Topology A — single LAN (typical)
  hotspot clients ──Wi-Fi── MikroTik ──LAN── App server (static IP)
                                    └── WAN ── Internet (optional, for gateways)

Topology B — multi-site VPN
  Site 1 MikroTik ──WireGuard──┐
  Site 2 MikroTik ──WireGuard──┴── App server ── Internet (optional)

Topology C — router-hosted fallback (planned, §8B)
  If the app server is down, router-hosted login.html still accepts
  pre-provisioned vouchers. The external portal (strategy A) is the
  implemented path today.
```

Admin UI must not be reachable from hotspot clients: only the portal
(`/p/{tenant}/*`, `/payment callback`) and gateway callbacks belong in
the walled garden; restrict admin by management-network/IP allow-list
at the firewall/nginx level.

## Walled garden

Per router, app-managed (see `RouterConfigApplier`):

- app server IP (portal + callback)
- `*.paystack.co`, `*.paystack.com`
- `*.flutterwave.com`, `*.flutterwave.co`
- tenant extras: `teams.settings.walled_garden_extra_hosts`
  (bank/3DS/USSD domains are operator-specific — add them per tenant
  after watching hotspot logs for blocked hosts)

Troubleshooting captive detection: test iOS/Android/Windows; ensure
the hotspot DNS name resolves to the router, and that `login.html`
redirects to `http://<app-ip>/p/{slug}?mac=$(mac)&ip=$(ip)&link-login=$(link-login)&link-orig=$(link-orig)&portal_token=<signed>`.

## Router onboarding

1. Add the tenant (Team) — owner is created as team owner.
2. Router page → add router (host/IP, port, SSL), then generate the
   **bootstrap snippet** and run it on the router in a terminal. It
   enables REST/API restricted to the app server IP and creates the
   least-privilege `app-api` user.
3. Save the generated `app-api` password in the router form, then
   discard the full-admin credentials used to paste the script.
4. **Test connection**, **Scan** (health checklist), **Dry-run apply**,
   review the diff, then **Apply**. A full `/export` snapshot is stored
   before every apply. Applies/repairs are commit-confirm guarded:
   a pre-flight reachability check runs first, and after writing the
   app reconnects on a fresh connection to verify the management path
   survived (plus a best-effort ping of the app server from the
   router). If the management connection is gone, managed changes are
   automatically rolled back to the pre-apply state snapshot; if the
   router is unreachable entirely, the run is marked lockout-suspected
   with recovery instructions (RouterOS safe mode is not exposed over
   the API, and the applier never touches `/ip/service` or firewall
   rules). Rollback of managed objects to any state snapshot is also
   available manually from the Router page; export snapshots are
   download-only for WebFig restores.

    **Disconnect / reconnect / remove:** Disconnecting a router
    (Router page, RouterManage) pauses health checks, session sync,
    drift scans and provisioning without touching the MikroTik;
    reconnecting re-verifies the connection and catch-up-provisions
    vouchers sold while paused. Removing the router wipes ALL of
    the tenant's database records (plans, vouchers, sales, payments,
    customers, shifts, print data, gateways, summaries, settings
    rows and the audit trail — the removal itself is then logged)
    and resets the team's settings/limits/receipt counter, leaving
    an empty tenant ready to set up again; other tenants are
    untouched and tenant files under `storage/app/tenants/{id}`
    remain on disk. The MikroTik configuration is never changed by
    removal — its existing hotspot users keep working. Re-add any
    time from the Router form.

**Already-configured routers (adopt, don't overwrite):** use
**Import existing profiles & users** first — hotspot user profiles
become (inactive, price-0) plans and hotspot users become vouchers
with inferred status; User Manager profiles become priced plans and
its users become vouchers. The applier never overwrites objects that
are not tagged `managed-by:aldidswifi`; same-name unmanaged objects
are reported as conflicts in the dry-run diff. If the hotspot uses
RADIUS/User Manager (`use-radius=true`, detected by the scanner as
`radius` + `user-manager` components), sale provisioning creates both
a local hotspot user and a User Manager user (best-effort). Note:
RouterOS v6 exposes no user→profile assignment over the API, so
Userman users are created unassigned.

Prerequisites: RouterOS v6 (binary API) or v7 (REST), hotspot licence
level sufficient for the user count, system clock sync (NTP) —
expiry depends on router time.

### Conflict policy (app vs router)

- **App-managed objects** (tagged `comment=managed-by:aldidswifi`):
  the app wins. Applies/repairs update them to the desired state;
  rollback restores or deletes them per the state snapshot.
- **Unmanaged objects** (anything pre-existing without the tag):
  never overwritten or deleted. If an unmanaged object has the same
  identity (name/interface/address) as a desired managed object, the
  apply reports a **conflict** in the dry-run/apply diff and skips it
  for a human to resolve. Documented exceptions: the DNS singleton
  row (updated in place) and NAT (skipped when any masquerade rule
  already exists).
- **Router-only objects** (hotspot users, User Manager users, extra
  profiles): read-only imports. Import adopts them into plans/
  vouchers with inferred status; re-import refreshes router-owned
  fields (rates, validity, usage) but never deletes app-only records.
- **Session/usage pull** is one-way router → app (`router:sync-sessions`):
  the router’s active/disabled state wins for voucher status.

### Runbook A — newly purchased MikroTik (fresh)

1. Power on, connect a PC to a LAN port, open `http://192.168.88.1`
   (user `admin`, password blank on classic models — newer hardware
   prints a unique password on the sticker). **Change the admin
   password immediately** and keep it out of this app.
2. Cabling/WAN first: ensure the router has internet/DHCP on WAN and
   clients get addresses on LAN (factory defaults usually suffice for
   a first test). Note the IP the app server will use to reach the
   router (static IP or DHCP reservation on the LAN).
3. Router page → **Bootstrap snippet**: enter the app-server IP, plus
   identity and timezone for a fresh unit, generate, and paste the
   script into the router Terminal. On RouterOS v6 delete the
   `rest`/`api-ssl` lines (v6 binary API only). Enable NTP per the
   snippet comments — voucher expiry depends on router time.
4. Save the generated `app-api` password in the router form (never the
   admin password). Driver by version: **v7 → REST, port 443, SSL on**;
   **v6 → Binary API, port 8728, SSL off**.
5. **Test connection** (green banner = success) → **Scan config** →
   **Dry-run apply** → review diff → **Apply config**. Fill the
   optional **Fresh-router network** fields first (bridge name, LAN
   ports/IP, WAN interface, hotspot profile/server names): the apply
   then also creates the bridge + port assignments, LAN address, DHCP
   server/network, NAT masquerade, and hotspot server/profile
   (dependency order: bridge → ports → LAN IP → pool → DHCP → DNS/NAT →
   hotspot profile/server → user profiles → walled garden). Leave
   those fields blank on already-configured routers. A full `/export`
   snapshot is stored before applying.
6. Create plans (with prices), generate/print vouchers.
7. **Hotspot login page:** download `login.html` (Router page, enter
   the app-server base URL reachable from hotspot clients), back up
   the router's existing `hotspot/login.html`, upload the new file to
   the hotspot html directory (WebFig → Files), and allow the
   app-server IP in the walled garden
   (`/ip hotspot walled-garden add dst-address=<app-ip> action=accept`).
8. Test with a phone: join the SSID, open an HTTP site — the plan
   advert portal should load; buy/login with a voucher.

### Runbook B — already configured MikroTik (adopt existing)

1. **Do not factory reset.** Note the current hotspot/Userman setup,
   version (`/system resource print`), and a backup export
   (`/export file=pre-aldidswifi`) before changes.
2. Generate the bootstrap snippet with just the app-server IP (no
   identity/timezone needed) and run it in a terminal: it only adds
   the least-privilege `app-api` user restricted to the app server
   (delete `rest`/`api-ssl` lines on v6). Save that password in the
   router form and stop using full-admin credentials in the app. If
   the API is blocked, check the accept rule sits **above** any
   input-chain drop rule.
3. Driver by version as in Runbook A step 4. **Test connection** →
   **Scan config** and review the health checklist (green/yellow/red
   per component, incl. `radius`/`user-manager` detection).
4. **Import existing profiles & users**: local hotspot profiles →
   inactive price-0 plans, hotspot users → vouchers; User Manager
   profiles → priced plans, Userman users → vouchers (status inferred
   from active/disabled/usage). Set prices and activate what you sell.
   Re-running the import never duplicates rows.
5. **Dry-run apply** only to fill gaps (e.g. DNS, walled garden for the
   portal). Existing objects not tagged `managed-by:aldidswifi` are
   reported as **conflicts** and are never overwritten.
6. Optional portal advert: back up `hotspot/login.html`, upload the
   generated one, and walled-garden the app-server IP (Runbook A
   step 7). Existing local/RADIUS voucher auth keeps working — the
   redirect only changes where the login page sends clients.
7. RADIUS/Userman note: new sales provision both a local hotspot user
   and a Userman user (best-effort). Because v6 has no API for
   user→profile assignment, new Userman users are unassigned —
   package limits may need manual assignment in WebFig/Userman until
   that gap is closed.

### Router-hosted fallback pages (strategy B, optional)

Router page → **Download fallback pages (.zip)**: self-contained `login.html`, `status.html`, `logout.html`, `alogin.html`, `error.html` branded from tenant settings. Upload all files into the hotspot html directory (WebFig → Files) and use this bundle's `login.html` **instead of** the strategy-A redirect version when you want the router itself to serve the login form — voucher login then works with the app server down (online sales and the advert portal still need the app). Preview links render each page in the browser (RouterOS `$(...)` variables remain literal in preview; the router substitutes them when serving).

## Payments

- Per-tenant keys in **Payments → Gateways** (owner only). Secrets are
  encrypted at rest, masked in the UI (`sk_live_****abcd`), replaced
  only by entering a new key.
- Flow: portal purchase → `sales` row (pending, unique reference) →
  gateway `initialize` → redirect to hosted checkout → callback →
  **server-side verify** (amount/currency/reference checked) →
  idempotent completion (callback, webhook and poller may race;
  row-locked, provisioned once) → voucher + auto-login button.
- Webhooks (optional, needs internet reachability or a tunnel such as
  Cloudflare Tunnel): `POST /webhooks/{tenant}/paystack|flutterwave`.
  Paystack HMAC-SHA512 (`x-paystack-signature`); Flutterwave
  `verif-hash` secret hash. Payloads are never trusted — completion
  always re-verifies server-side.
- "Recover my ticket" on the portal finds a paid sale by phone or
  payment reference.

## Printing

- A4: choose vouchers (or unprinted), Print → grid with cut lines.
- Thermal: set a default print template type `thermal_voucher` /
  `thermal_receipt`; paper 58/80 mm, margins 0, scale 100% in the
  print dialog.
- QR codes are generated server-side as SVG (no CDN). High error
  correction (M) scans reliably from thermal prints; test with a
  low-end phone camera. Reprints are flagged `DUPLICATE` and counted
  (`print_count`, `print_jobs` audit).

## Backup & restore

Back up **together**: database dump, `.env` (contains `APP_KEY` —
without it encrypted router/gateway secrets are unrecoverable),
`storage/app/tenants/*` (logos, proofs), and any router exports
(`router_snapshots`). Document where `APP_KEY` is kept. Losing
`APP_KEY` means re-entering all router/gateway secrets.

## Update & recovery

1. Pull code, `composer install`, `npm ci`, `npm run build`.
2. `php artisan migrate --force`.
3. Restart queue workers + scheduler (`schedule:run` via cron/systemd).
4. Power loss: services are stateless apart from MySQL/Redis; pending
   gateway sales reconcile on the next `sales:reconcile-pending` pass,
   failed router writes retry from the provisioning queue.

## Deployment

### Docker Compose (quickest)

```bash
cp .env.example .env   # then set DB_* to the compose service names
#   DB_HOST=mysql DB_DATABASE=aldidswifi DB_USERNAME=aldidswifi DB_PASSWORD=secret
#   REDIS_HOST=redis CACHE_STORE=database QUEUE_CONNECTION=database SESSION_DRIVER=database
docker compose build
docker compose up -d
docker compose exec app php artisan aldidswifi:install --url=http://<server-ip>
```

Services: `nginx` (host port `${APP_PORT:-8080}` → 80), `app` (php-fpm),
`mysql` 8.0, `redis`, `queue` (queue:work), `scheduler` (schedule:run loop).
Frontend assets must be built on the host (`npm ci && npm run build`) — they
are volume-mounted from `./public/build`.

### Bare metal (Ubuntu/Debian)

1. Install PHP 8.3+ FPM with `pdo_mysql mbstring xml gd zip bcmath pcntl`,
   Composer, MySQL 8 (or MariaDB) and Redis; clone into `/var/www/aldidswifi`.
2. `composer install --no-dev --optimize-autoloader`, copy `.env.example`
   to `.env` with server DB/Redis values, `npm ci && npm run build`.
3. `php artisan aldidswifi:install --url=http://<server-ip-or-domain>`
   — runs migrations, APP_KEY, storage link, and creates the first
   platform admin (password generated and printed once if not supplied;
   `--force` resets it on re-runs).
4. Point nginx at `deploy/nginx.conf` (adjust `fastcgi_pass` to your
   php-fpm socket), then:
   `sudo install -m644 deploy/systemd/aldidswifi-* /etc/systemd/system/`
   `sudo systemctl daemon-reload && sudo systemctl enable --now aldidswifi-queue aldidswifi-scheduler.timer`
5. Scheduler alternative without systemd: cron
   `* * * * * www-data php /var/www/aldidswifi/artisan schedule:run`.
6. Backups are scheduled by the app itself: `backup:router-export`
   (daily 01:00), `db:backup` (daily 01:30, mysqldump), `logs:prune`
   (weekly). Copy `storage/app/backups/` + `.env` (APP_KEY!) off-box.

The app server needs a **static IP/DHCP reservation** reachable from
every tenant MikroTik (see Network topologies), and hotspot clients
must be able to reach the portal + gateway checkouts (walled garden).

## Local development (this repo)

Lerd: `aldidswifi.test` on MySQL (`aldidswifi` DB), Vite via the
`vite` worker. Tests use in-memory SQLite regardless of the dev DB
engine. Queue/scheduler are Lerd workers locally; in production use
Supervisor/systemd units for `queue:work` and the scheduler.
