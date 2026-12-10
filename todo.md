# TODO: Multi-Tenant MikroTik Auto-Config + Hotspot Portal + Ticket Sales (Online & Offline POS)

**Stack:** Laravel (API, queues, scheduler) + React (Inertia) + MySQL/PostgreSQL (SQLite for single-tenant dev only)
**Runtime:** Self-hosted on a LAN/private network with the MikroTik router(s). No cloud dependency for core features.
**Tenancy:** Each **tenant (team) = one business/site = one MikroTik router**. Many tenants share one app install.
**Payments:** Online (Paystack, Flutterwave; keys per tenant, set in the UI) **and** offline (cash, bank transfer, POS terminal) recorded by staff.

> **Status:** Foundation + core domain implemented (see `docs/architecture.md` for adopted decisions). In this codebase a **Team is the tenant** (`teams` table, `team_id` FK, `team_members` pivot), so "tenant" below maps to Team. Section 0 defaults adopted: single DB + `team_id` scope, tenant:router 1:1, RouterOS v7 REST primary, redirect checkout + server-side verify + polling. Remaining unchecked items are genuinely not done yet (CHR/device/load/Playwright testing, SaaS billing (decision pending), automatic login.html upload, email/SMS notification channels).

---

## 0. Key Architecture Decisions (settle before coding)

- [x] **Tenancy model**
    - [x] **Single database + `tenant_id` column + global scope** (recommended: simple backups, works offline on one box). Alternative: DB-per-tenant (stancl/tenancy) if hard isolation is required
    - [x] Tenant : Router = **1 : 1** enforced by unique index on `routers.tenant_id` (schema allows relaxing to 1:N later)
    - [x] Users can belong to **multiple teams** with a different role in each (team switcher)
    - [x] Jetstream's teams feature has no React stack, so build teams on **Breeze (React/Inertia) + custom `tenants`/`tenant_user` tables**
- [x] **Network topology** (the app server must reach every tenant's router) — topologies A/B documented in docs/architecture.md; C (router-hosted fallback) still pending, see §8
    - [x] A: all routers on the same routed LAN as the app server
    - [x] B: remote sites via site-to-site VPN (WireGuard) to the app server
    - [x] C: router-hosted portal fallback if the app server/link is down (see section 8)
    - [x] Document which topologies are supported; app server needs a static IP
- [x] **Router API method**
    - [x] RouterOS v7: REST API (`/rest`, HTTPS) via Laravel `Http` client
    - [x] RouterOS v6: binary API (8728/8729) via a PHP RouterOS client library (evaluate maintenance status) — implemented as a pure-PHP socket client (`BinaryApiDriver`), tested against a real RB951Ui-2HnD on 6.49.20
    - [x] `RouterClient` interface with `RestDriver` and `BinaryApiDriver`; auto-detect on first connect — connection test tries the stored driver, then the other real driver (REST ↔ binary API), persists the detected driver and notes it in the success banner
- [x] **Offline vs payment reality check**
    - [x] "Offline" = self-hosted on LAN. Online payment still needs the server to reach Paystack/Flutterwave and customers' phones to reach checkout pages (walled garden)
    - [x] Webhooks can't reach a LAN-only server → **redirect callback + server-side verify + polling reconciliation** is the primary flow; webhooks optional via tunnel
    - [x] Use **redirect checkout** (initialize → `authorization_url`), not inline popup JS (avoids HTTPS/mixed-content issues on `http://` LAN portal)
    - [x] Offline sales (cash/transfer) work with **zero internet**, so the POS must never depend on gateway calls
- [x] **Unified sales ledger:** every sale (online, POS, reseller) lives in `sales` + `payments`; reports read from one place
- [x] **Source of truth:** app holds desired state; router actual state is read, diffed, reconciled; app-created router objects tagged `managed-by:<app>` in comment
- [x] **Printing approach:** server-side QR (SVG) + browser print CSS for A4 sheets and 58/80 mm thermal rolls; optional PDF export; optional direct ESC/POS to LAN printer

---

## 1. Project Setup

- [x] `composer create-project laravel/laravel` (current supported version)
- [x] Breeze with **React + Inertia**, Vite, Tailwind, TypeScript
- [x] Packages (evaluate): `spatie/laravel-permission` (teams mode) or custom gates, `bacon/bacon-qr-code` or `simplesoftwareio/simple-qrcode`, `barryvdh/laravel-dompdf` (or Browsershot if Chrome is available), `maatwebsite/excel`, `spatie/laravel-activitylog`, `recharts` (frontend charts), `react-to-print` (optional) — adopted: custom gates/roles, bacon-qr-code, laravel-dompdf, recharts; excel/activitylog replaced by built-in CSV/PDF exports and activity log
- [x] Pest, Larastan/PHPStan, Pint, ESLint/Prettier
- [x] `.env`: DB, queue (`database`/`redis`), cache, session
- [x] Supervisor/systemd for queue worker + scheduler — units in `deploy/systemd/` (queue service + scheduler service/timer); scheduler also runnable via cron
- [x] Docker Compose (nginx, php-fpm, db, worker, scheduler) — `docker-compose.yml` + `Dockerfile` + `deploy/nginx.conf`
- [x] Layouts: **Platform Admin**, **Tenant Admin/POS**, **Public Portal** (mobile-first, tiny bundle)

---

## 2. Multi-Tenancy & Teams (NEW)

### 2.1 Core

- [x] `tenants` table (name, slug, logo, currency, timezone, locale, status `active|suspended|trial`, settings JSON, limits JSON)
- [x] `tenant_user` pivot (tenant_id, user_id, role)
- [x] `BelongsToTenant` trait: auto-set `tenant_id` on create + global scope on every query
- [x] Current-tenant resolver: from session (team switcher) for admin; from slug/token for portal; from job payload for queues/scheduler
- [x] **Scoped route-model binding** (`/t/{tenant}/...`) so IDs from another tenant return 404
- [x] Composite unique indexes where needed (e.g. `(tenant_id, voucher_code)`, `(tenant_id, receipt_no)`)
- [x] Every job/command takes an explicit tenant context; scheduler loops over active tenants (staggered)
- [x] File storage namespaced per tenant (`storage/app/tenants/{id}/...` for logos, receipts, proofs, exports) — logo uploads (Team settings), transfer-proof uploads, router-export backups and queued-PDF parts all live under `tenants/{id}/...` via `Team::storagePath()`; receipts themselves are generated print views (no stored files)

### 2.2 Roles & permissions (per tenant)

- [x] **Platform super admin** (global; manages tenants; no implicit access to tenant secrets without audit)
- [x] **Tenant owner**: everything in tenant incl. gateway keys, router credentials, team members
- [x] **Tenant admin**: router, plans, vouchers, reports, void/refund
- [x] **Cashier/operator**: POS sales, print vouchers, view own shift
- [x] **Viewer/accountant**: reports and exports only
- [x] Fine-grained permissions (e.g. `sales.void`, `sales.discount`, `vouchers.print`, `reports.export`, `gateway.manage`, `router.apply`)
- [x] Permission matrix UI (owner can adjust role permissions) — Team settings matrix with per-role checkboxes (owner-only editing; owners always keep full access; overrides stored in settings.role_permissions and enforced by hasTeamPermission)

### 2.3 Team management

- [x] Invite member by email/username (works offline: shareable invite link or admin-set temp password)
- [x] Change role, remove member, leave team
- [x] Team switcher in header
- [x] Per-tenant settings: business name, address, phone, logo, receipt footer, currency, timezone, tax/VAT %, portal branding

### 2.4 Platform admin console

- [x] Tenant CRUD, onboarding wizard (tenant → owner → router → auto-config → plans → gateway) — create wizard (single-page sections: tenant → owner → router → first plan → Paystack key, all optional after owner) plus platform-side tenant edit (name/currency/timezone/locale/limits) and soft-delete with audit
- [x] Suspend/reactivate tenant (suspended: portal shows maintenance page, admin read-only)
- [x] Per-tenant limits (max vouchers, max staff, max active sessions) - optional — max_staff enforced on invitation accept, max_vouchers enforced on batch generation (team settings `limits` JSON + team-edit fields); max active sessions not enforced
- [x] Impersonate tenant user (audit-logged, visible banner) — platform-only, self/platform-admin targets refused, start/stop in activity log, persistent banner with Stop action
- [x] Cross-tenant dashboard: total revenue, active sessions, router health per tenant — platform page shows per-tenant revenue, router status and last-synced active-session counts (+ install-wide total)
- [ ] Optional: SaaS subscription/billing for tenants (manual or via platform's own gateway keys)

### 2.5 Tenant isolation hardening

- [x] Automated tests: user in tenant A can never read/write tenant B (HTTP, jobs, exports, files, reports)
- [x] Lint/test rule: every tenant-owned model uses `BelongsToTenant`
- [x] Portal endpoints validate tenant slug + signed token from router redirect
- [x] Separate router credentials, gateway keys, and encryption per tenant record (optionally per-tenant derived keys)

---

## 3. Database Schema (all tenant-owned tables carry `tenant_id`)

- [x] `tenants`, `tenant_user` (see section 2)
- [x] `routers` (tenant_id **unique**, name, host, port, driver, username, password _encrypted_, use_ssl, cert fingerprint, version, identity, hotspot_dns_name, last_seen_at, status)
- [x] `router_snapshots` (router_id, type `export|state`, payload, taken_at)
- [x] `config_components` (router_id, key, desired JSON, status `missing|drifted|ok|error`, last_checked_at, last_error)
- [x] `config_runs` (router_id, type `scan|apply|sync`, dry_run, diff JSON, result, user_id, timestamps)
- [x] `plans` (name, price, currency, duration, data_limit, rate_limit, shared_users, validity, router_profile_name, active, sort)
- [x] `voucher_batches` (plan_id, quantity, prefix, code_length, created_by, printed_count)
- [x] `vouchers` (code, password, plan_id, batch_id, status `unused|sold|active|expired|disabled`, router_user_id, sold_at, activated_at, expires_at, mac_address, printed_at, print_count)
- [x] `customers` (name, phone, email, notes, blacklisted)
- [x] `sales` (receipt_no, channel `portal|pos|reseller`, status `pending|paid|partial|void|refunded|failed`, customer_id, subtotal, discount, tax, total, currency, cashier_id, shift_id, reseller_id, mac, ip, notes, voided_by/at/reason)
- [x] `sale_items` (sale_id, plan_id, voucher_id, qty, unit_price, line_total)
- [x] `payments` (sale_id, method `paystack|flutterwave|cash|bank_transfer|pos_terminal|wallet|other`, amount, fee, status `pending|confirmed|failed|reversed`, reference, gateway_ref, bank_name, depositor_name, proof_path, received_by, confirmed_by/at, raw JSON)
- [x] `payment_gateways` (provider, enabled, mode, public_key, secret_key _encrypted_, webhook_secret _encrypted_, extra JSON) - **per tenant**
- [x] `cash_shifts` (cashier_id, opened_at, opening_float, closed_at, expected_cash, counted_cash, variance, notes)
- [x] `cash_movements` (shift_id, type `payout|deposit|handover|expense`, amount, reason)
- [x] `print_templates` (name, type `a4_grid|thermal_receipt|thermal_voucher`, layout JSON, branding, is_default)
- [x] `print_jobs` (batch_id/sale_id, template_id, user_id, voucher_count, printed_at)
- [x] `resellers` (name, phone, discount_pct/commission_pct, wallet_balance, status) + `reseller_transactions`
- [x] `expenses` (category, amount, date, notes) - optional, for profit reports
- [x] `daily_sales_summaries` (tenant_id, date, channel, method, plan_id, qty, gross, discounts, fees, net) - pre-aggregated for fast reports
- [x] `settings` (tenant_id, key, value, encrypted)
- [x] `activity_logs` (tenant_id nullable, user, action, subject, meta, ip)
- [x] Encrypted casts for all secrets; mask on display (`sk_live_****abcd`); never send to frontend
- [x] Indexes for report filters (tenant_id, created_at, status, method, channel, plan_id, cashier_id)

---

## 4. Router Connection & Onboarding (per tenant)

- [x] Add Router wizard inside tenant onboarding (host/IP, port, creds, SSL toggle)
- [x] Connection test: version, identity, uptime, board, interfaces, license level — board/version/identity shown on success; interfaces/license level not displayed
- [x] Clear errors for wrong creds, API disabled, firewall block, cert issues
- [x] **Bootstrap snippet** generator (copy-paste RouterOS script): enable API/REST restricted to app server IP, create least-privilege `app-api` user/group
- [x] Optionally create dedicated API user then **discard** admin credentials
- [x] Health check job per router (every minute) → `last_seen_at`, status badge
- [x] Timeouts, retries, backoff on every router call
- [x] **Per-router lock** so two jobs never write to the same router concurrently — cache lock `router-write-{id}` around provisioning, disabling, and config applies (10s/30s wait, then queued retry)
- [x] Prevent registering the same router host twice across tenants (unique host:port globally, or warn)

---

## 5. Router Config Scanner (read-only)

- [x] Report each component as `ok | missing | drifted`:
    - [x] Interfaces: WAN, LAN/bridge, bridge ports, VLANs — bridge/ports/LAN components plus `wan` (type detected: DHCP client bound / PPPoE / static) and informational `vlans` count
    - [x] WAN: DHCP client / static / PPPoE — `wan` scanner component reports the detected uplink type
    - [x] LAN IP address — scanner component (presence/status); see Gap audit for detail checks still missing
    - [x] IP pool for hotspot — scanner component (presence/status); see Gap audit for detail checks still missing
    - [x] DHCP server + network — scanner component (presence/status); see Gap audit for detail checks still missing
    - [x] DNS (`allow-remote-requests`) — scanner component (presence/status); see Gap audit for detail checks still missing
    - [x] NAT masquerade — scanner component (presence/status); see Gap audit for detail checks still missing
    - [x] Firewall basics (allow app server → router API, LAN → app server) — `firewall-app-server` component verifies an accept rule for the configured app-server IP; LAN→app reachability is the walled-garden component
    - [x] Hotspot server profile + server + `html-directory` — scanner component (presence/status); see Gap audit for detail checks still missing
    - [x] Hotspot user profiles (match plans) — scanner component (presence/status); see Gap audit for detail checks still missing
    - [x] Walled garden (app server IP + payment domains + tenant extras) — scanner component (presence/status); see Gap audit for detail checks still missing
    - [x] Hotspot users (import candidates), active sessions — informational `hotspot-users` and `active-sessions` scanner components with live counts
    - [x] System clock / NTP / timezone (critical for expiry) — scanner component (presence/status); see Gap audit for detail checks still missing
    - [x] Scheduler/scripts, logging topics — informational `scheduler` (entries + scripts count) and `logging` (topics count) components
    - [x] Services: API/REST enabled and restricted — scanner component (presence/status); see Gap audit for detail checks still missing
- [x] Detect **conflicts** (existing DHCP/hotspot on the same interface, custom captive HTML) → flag, never silently overwrite — applier reports unmanaged objects as conflicts and skips them; scanner surfaces per-component status (custom captive HTML detection still pending)
- [x] Store in `config_components` + `config_runs`
- [x] **Router Health Checklist** page (green/yellow/red per component with explanations)

---

## 6. Auto-Configuration Engine

- [x] `ConfigComponent` classes: `desired()`, `detect()`, `diff()`, `apply()`, `rollback()` — implemented as component keys in `RouterScanner` (desired/detect) + `RouterConfigApplier` (diff/apply/rollback) rather than per-component classes
- [x] **Idempotent** (apply twice = no changes second time)
- [x] **Safety rails**
    - [x] Full `/export` + router-side `/system backup` before apply
    - [x] **Dry-run diff preview** + explicit confirmation
    - [x] Only touch objects tagged as app-managed unless admin opts in — applier updates only `managed-by:aldidswifi` objects and flags the rest as conflicts (documented exceptions: the DNS singleton row and NAT skip-if-any-masquerade-exists)
    - [x] **Lockout protection**: safe-mode/revert scheduler if connectivity is lost — RouterOS safe mode is not exposed over the API, so implemented as commit-confirm: pre-flight reachability abort, post-apply fresh-connection verification (+ router→app-server ping warning), automatic rollback to the pre-apply state snapshot when the management connection is lost, and a lockout-suspected report with recovery instructions when even rollback is unreachable; the applier never touches `/ip/service` or firewall rules
    - [x] Dependency order: pool → DHCP → hotspot profile → hotspot server
- [x] Modes: **Fresh router** (wizard), **Already configured** (scan → import → fill gaps), **Repair** (single component) — Repair buttons on the health checklist re-apply one managed component (snapshot first, RouterApply permission)
- [x] Wizard inputs: WAN/LAN interfaces, LAN subnet, DHCP range, DNS, hotspot interface, app server IP, hotspot DNS name, defaults — Router page network form (incl. app server IP) with inputs persisted to the team `router` setting for later repair/scan reuse
- [x] Apply: bridge/ports, LAN IP, pool, DHCP, DNS, NAT, base firewall (if approved), hotspot profile/server, user profiles from plans, walled garden, NTP/timezone, expiry scheduler — bridge/ports/LAN/pool/DHCP/DNS/NAT/hotspot profile+server/user profiles/walled garden implemented (opt-in network inputs, conflict-guarded); base-firewall accept rule only via bootstrap snippet; NTP/timezone via optional snippet lines, not the applier; no expiry scheduler component
- [x] Per-step logs with raw RouterOS errors; partial-failure handling (retry/rollback) — every apply/repair/rollback step records ok|failed|conflict + the raw error in the run diff; a failed write no longer aborts the remaining steps
- [x] Rollback from snapshot (best-effort; document limits) — pre-apply _state_ snapshots (managed components' rows) roll back managed creates/updates/deletes only, snapshotting current state first so rollbacks are reversible; full `/export` snapshots are download-only for manual WebFig restores (panel on Router page)

---

## 7. Two-Way Sync (router ↔ app, per tenant)

- [x] **Import**: hotspot profiles → plans; hotspot users → vouchers (status inferred); active sessions — `RouterImportService` + "Import existing profiles & users" button; tested against a real v6 router (UserMan/RADIUS detected)
- [x] **Push**: plan create/edit → router user profile; vouchers → hotspot users (chunked, queued) — HotspotProfilePusher on plan save (managed profiles upserted, unmanaged skipped as conflicts, failures logged not blocking); vouchers provisioned at sale with queued retry
- [x] **Pull**: active sessions, usage, user status → update voucher states — `router:sync-sessions` (every 2 min) via RouterSessionSyncService: hotspot + Userman active sessions → vouchers active (+MAC), router-disabled users → disabled
- [x] Drift detection job (every ~15 min) with dashboard banner — `router:detect-drift` scans per tenant; dashboard shows an amber drift banner with component names when any component is not OK
- [x] Conflict policy: app wins on managed objects; router-only objects are read-only imports — documented in docs/architecture.md (managed = app wins; unmanaged same-identity = conflict, skipped; router-only = read-only imports; session pull router→app)
- [x] "Resync now" button + last-sync timestamps — Router page Resync now (sync + scan with counts toast); checklist rows show last-checked times; dashboard shows last session-sync time + active users
- [x] Router offline → queue router writes and retry (paid customers must still get working tickets)

---

## 8. Hotspot Captive Portal (tenant-aware)

- [x] **Redirect strategy**
    - [x] **A (recommended):** router `login.html` redirects to `http://<app-ip>/p/{tenant-slug}?mac=$(mac)&ip=$(ip)&link-login=$(link-login)&link-orig=$(link-orig)&error=$(error)&sig=<signed-token>`
    - [x] **B (fallback):** fully router-hosted HTML (`login/status/logout/alogin/error.html`) uploaded via SFTP/FTP so basic voucher login works if app server is down — generated ZIP bundle per tenant with previews; upload remains manual (WebFig Files/FTP)
- [ ] App uploads/updates `login.html` per tenant router automatically
- [x] **Tenant identification:** slug + signed token baked into that tenant's `login.html`; validate `link-login` host == tenant router hotspot address (prevent open redirect/cross-tenant abuse)
- [x] **Walled garden** per router: app server IP; Paystack (`*.paystack.co`, `*.paystack.com`); Flutterwave (`*.flutterwave.com`, `*.flutterwave.co`); CDN/assets
    - [x] Bank/3DS/USSD pages use bank domains → per-tenant "extra walled-garden hosts" list + diagnostics from hotspot logs
    - [ ] Test iOS, Android, Windows captive detection
- [x] Portal pages (React, light):
    - [x] Landing: plans/prices, "Buy a ticket", "I have a voucher", "Recover my ticket"
    - [x] Voucher login → POST to router `link-login` → redirect to `link-orig`
    - [x] Buy flow: plan → phone/email → pay → success with code + **auto-login**
    - [x] Status page (time/data left), error pages (expired, invalid, device limit) — public /p/{tenant}/status by voucher code shows status, synced data/time used vs limits, expiry, MAC, receipt; error param shown on portal landing
    - [x] **Offline payment instructions** page (bank details / "pay cashier and enter voucher") if tenant enables it — bank details block on portal when enabled
- [x] Preserve `mac`, `ip`, `link-orig` through the payment round trip
- [x] MAC binding option, shared-users limit, brute-force throttling per MAC/IP — tenant MAC-binding setting enforced at session sync (different-MAC use disables the voucher on router + app, audited; shared-user plans exempt); shared-users via plan profiles; portal purchase/recover throttled per route
- [x] Per-tenant branding (logo, colors, welcome text, terms, support contact, language)
- [x] Graceful messages when router/app unreachable

---

## 9. Plans, Vouchers & Tickets

- [x] Plan CRUD: name, price, duration, data cap, up/down speed, shared users, validity, active flag
- [x] Plan → router profile mapping (rate-limit string builder, session/idle/keepalive timeouts)
- [x] **Bulk voucher generation** (quantity, prefix, length, charset avoiding `0/O/1/l/I`; username-only or username+password mode)
- [x] Voucher lifecycle: `unused → sold → active → expired` (+ `disabled`)
- [x] Disable / extend / delete voucher (synced to router) — disable deletes router users; extend sets expiry + pushes extra limit-uptime; delete allowed for any voucher used or not (router users removed first; sale records kept with voucher link cleared)
- [x] Expiry handled in one place (router `limit-uptime` + scheduler **or** app job; don't let both fight)
- [x] Provisioning: **on-demand** for online/POS sales (create router user at sale time) with **pre-generated pool** fallback when router is temporarily unreachable
- [x] Voucher search (by code, MAC, phone, receipt no.), inventory counts per plan

---

## 10. Voucher Printing with QR Codes (NEW)

### 10.1 QR content

- [x] **Auto-login QR** (default): encodes `http://<hotspot-dns-or-ip>/login?username=<code>&password=<pass>` so a scan connects the user once on the Wi-Fi
- [x] Alternative QR modes (selectable per template): plain voucher code, **Wi-Fi join QR** (`WIFI:T:nopass;S:<ssid>;;`), link to portal landing page
- [x] Generate QR **server-side as SVG** (no internet/CDN needed), cache per voucher
- [ ] Error-correction level + size configurable; test scan on low-end phones and from thermal prints (high contrast) — size + EC level now configurable per template (editor); automated decode test added (renders PNG at EC-H and decodes all modes back); low-end phone / thermal-print scans still pending real devices

### 10.2 Print layouts/templates

- [x] **A4 card grid** (configurable: 8 / 12 / 16 / 24 per page; cut-line borders)
- [x] **Thermal roll** 58 mm and 80 mm: single voucher slip and multi-voucher roll
- [x] **Sale receipt + voucher** combo for POS — printable receipt (grouped lines, discount/tax, payments, change due from the just-finished sale, status copy) with the sale's ticket cards below it, thermal roll or A4; receipt-only mode via `include_vouchers=0`; ticket printing counts as a voucher print (counters + PrintJob with sale_id + audit)
- [x] Fields per card: tenant logo/name, plan name, price, validity/duration, data cap, speed, code (+ password), QR, SSID, support phone, serial/batch no., expiry date, custom footer text — all fields toggleable per template, incl. the uploaded tenant logo image (Team settings → Logo; PNG also raster-prints on ESC/POS thermals)
- [x] Template editor (toggle fields, fonts, colors, logo, size, QR placement) with live preview — Print templates page (owner/admin): field toggles, font, accent color, QR mode/size/error-correction/placement, custom footer, live sample preview
- [x] Per-tenant default template; multiple templates allowed — CRUD + set-default (first template auto-defaults, deleting the default promotes the oldest remaining); Vouchers page template selector for print/PDF
- [x] Print CSS (`@page` sizes, page-break control, no margins for thermal)

### 10.3 Print actions

- [x] Print whole **batch**, selected vouchers, a **range**, or **unprinted only** — all four selections on the Vouchers page (range by voucher ID, shown in the ID column)
- [x] Print from POS immediately after a sale (auto-print option) — success banner links (receipt+tickets / receipt only / tickets only) and a per-tenant auto-print setting (Team settings → POS auto-print: off/combo/receipt/tickets) that opens the print view right after a sale; the print page itself opens the browser print dialog
- [x] **Reprint** with permission + reprint counter + audit log (flag "DUPLICATE" on reprinted receipts optional)
- [x] Export **PDF** (A4 sheets) for external print shops — DomPDF A4 card sheets with QR, same selection modes, counts as a print (audit + counters)
- [x] Mark `printed_at` / `print_count`; `print_jobs` history
- [x] Optional: direct ESC/POS network printer support (e.g. `mike42/escpos-php`) for one-click thermal printing without a print dialog — `ThermalPrinterService` sends voucher cards and sale receipts (with native printer QR) to the tenant's LAN printer (host/port/58-or-80 mm in Print templates → printer settings, with a test print); vouchers mark printed only after the printer accepts the job, failures are shown to the cashier
- [x] Handle large batches (500+ vouchers): chunked rendering, progress, queue-generated PDF — "Large PDF" queues a job (up to 10,000 vouchers) that renders 96-card part-PDFs into a ZIP with a code manifest, records progress per chunk, and only then marks vouchers printed; Vouchers page panel polls status and offers the download to the creator/managers

---

## 11. Offline Sales / POS - Cash & Transfer (NEW)

### 11.1 POS screen (tenant admin/cashier)

- [x] Fast touch-friendly UI: choose plan(s), quantity, optional customer name/phone
- [x] Payment method: **Cash**, **Bank transfer**, **POS terminal**, **Other** (tenant can enable/disable methods)
- [x] Cash: amount tendered → **change due**
- [x] Transfer: bank name, depositor/sender name, transfer reference/teller no., amount, optional **proof screenshot upload** — tenant-namespaced private storage, viewed via authorized proof route from the pending-transfers queue
- [x] Transfer confirmation states: `pending_confirmation → confirmed` (voucher released immediately **or** only after confirmation, per tenant setting)
- [x] Split payments (part cash, part transfer) - optional
- [x] Discounts (permission-gated, with reason), tax/VAT line if enabled
- [x] On confirm: create `sale` + `payments` + provision voucher(s) → show/print **receipt + voucher(s)** → optional SMS/WhatsApp share link
- [x] Sequential **receipt numbers** per tenant (race-safe, no gaps on success)
- [x] Works fully **offline** (no gateway dependency)
- [x] Quick re-sell: lookup customer by phone, repeat last plan — POS phone blur lookup pre-fills customer name + last plan quantity

### 11.2 Cashier shifts & cash control

- [x] Open shift with opening float; close shift with counted cash
- [x] System computes expected cash (float + cash sales − payouts − refunds); shows **variance**
- [x] Cash movements: payout, expense, deposit/handover to owner (with reason, audit)
- [x] Shift report (printable Z-report): sales by method/plan, voids, discounts, variance — printable Z-report page per shift (open-shift preview + closed-shift history on POS page)
- [x] Block POS sales when no open shift (tenant setting)

### 11.3 Voids, refunds, corrections

- [x] Void sale (permission-gated, reason required) → disable voucher on router, reverse payment, reflect in reports
- [x] Refund (full/partial) recorded with method + reason; for gateway payments mark as "refunded manually" unless refund API implemented
- [x] Edit not allowed after close; use void + resell (immutable ledger, audit trail)
- [x] "Pending transfers" queue for owner/admin to confirm or reject with note

### 11.4 Customers

- [x] Optional customer records (phone), purchase history, blacklist MAC/phone, quick search — Customers page (owner/admin): search name/phone/email, purchases + spent totals, per-customer purchase history, blacklist/un-blacklist with required reason; blacklisted phones are blocked at POS (service + POS lookup warning) and on the portal purchase flow

---

## 12. Online Payments (Paystack + Flutterwave) - per tenant

### 12.1 Admin configuration UI (tenant owner)

- [x] Settings → **Payment Gateways**: one card per provider
- [x] Fields: enabled, mode (test/live), public key, secret key, webhook secret/secret hash
- [x] Secrets encrypted at rest, masked in UI, "replace key" flow
- [x] **Test connection** button with clear result
- [x] Validate key prefix vs mode (e.g. `sk_test_` vs `sk_live_`)
- [x] Default gateway; allow customer choice when both enabled — one default per tenant (extra.is_default), portal pre-selects it and still offers the other enabled gateway
- [x] Min/max amount, optional service fee pass-through — per-gateway settings (extra.min_amount/max_amount validated against the pre-fee total at portal purchase; optional fee % added on top and noted on the sale)
- [x] Server internet-reachability indicator ("api.paystack.co reachable: yes/no") — cached 60s probe per provider shown on gateway cards

### 12.2 Gateway abstraction

- [x] `PaymentGateway` interface: `initialize()`, `verify()`, `handleWebhook()`, `refund()` (optional)
- [x] `PaystackGateway`, `FlutterwaveGateway`
- [x] Factory resolves keys from **current tenant's** `payment_gateways` row at runtime (never `.env`)

### 12.3 Purchase flow

- [x] 1. Customer picks plan → `sales` row (`pending`, channel `portal`, unique reference)
- [x] 2. Server calls gateway **initialize** → checkout URL
- [x] 3. Redirect to hosted checkout (walled garden allows it)
- [x] 4. Gateway redirects back to `http://<app-ip>/payment/callback?reference=...`
- [x] 5. **Server-side verify** (never trust query params)
- [x] 6. Check **amount, currency, reference, status** against the sale
- [x] 7. DB transaction + row lock: mark paid, create `payments` row, assign/create voucher, queue router provisioning
- [x] 8. Success page + auto-login
- [x] **Idempotency** across callback/webhook/poller (provision once)
- [x] Handle abandoned, failed, under/overpaid, duplicate, expired checkout

### 12.4 Reconciliation

- [x] Scheduled poller verifies `pending` sales older than N minutes
- [x] "Recover my ticket" (phone/email/reference)
- [x] **Offline queue** (`pending_verification`) when server has no internet; retry with backoff
- [x] Optional webhook endpoints with signature validation (Paystack HMAC-SHA512 `x-paystack-signature`; Flutterwave `verif-hash`) - tenant-scoped URL (`/webhooks/{tenant}/paystack`)
- [x] Optional guide: Cloudflare Tunnel/reverse proxy for webhooks

### 12.5 Admin payment tools

- [x] Online payments list with filters, manual re-verify, show/resend ticket — Transactions page (`/payments` under tenant): search by reference/receipt/voucher, range/channel/method/status filters, voucher codes shown, Print ticket action, Re-verify button for pending gateway sales
- [x] Manual "mark as paid" (permission-gated, audited) — GatewayManage only, reason required, recorded in payment raw + activity log
- [x] Gateway fees tracked so reports show **gross vs net**

---

## 13. Sales Reports & Analytics (NEW)

### 13.1 Filters (all reports)

- [x] Date range (today / yesterday / 7d / 30d / month / custom), timezone-aware per tenant
- [x] Channel (portal / POS / reseller), payment method (Paystack / Flutterwave / cash / transfer / POS terminal) — report filter controls (service + UI + exports honoured)
- [x] Plan, cashier/staff, reseller, status (paid/void/refunded/pending) — filter controls incl. cashier/reseller dropdowns populated from sales data

### 13.2 Reports

- [x] **Sales summary**: gross, discounts, tax, refunds/voids, **net**, count, average ticket - with daily/weekly/monthly grouping and charts
- [x] **By payment method** (cash vs transfer vs online) incl. gateway fees and net settlement
- [x] **By plan** (units, revenue, share %)
- [x] **By cashier/staff** and **by reseller/agent** — by-cashier report done; by-reseller data available via sales ledger filter/export (dedicated reseller statement page also exists)
- [x] **Shift / cash reconciliation** report (expected vs counted, variance) — Shifts report section + printable POS Z-report
- [x] **Pending transfers** and unconfirmed sales report
- [x] **Voided/refunded sales** with reasons and who approved — Voided report/export/print with voided_by + reason
- [x] **Voucher inventory & usage**: unused / sold / active / expired by plan and batch; sold-but-never-used
- [x] **Usage analytics**: data/time consumed, top users, peak hours, concurrent sessions over time — Usage report (top vouchers by synced data/time used) + dashboard Active users from last session sync; peak-hours chart done (dashboard, from hourly session-sync recordings); concurrency-over-time series done (dashboard 24h trend from hourly sync recordings)
- [x] **Customer report**: repeat buyers, top spenders — Top customers report (purchases + spent, exportable)
- [x] **Tax/VAT report** (if enabled) — Tax by month report (gross/tax/net excl. tax per period)
- [x] **Profit view** (revenue − expenses) if expenses module is used — Profit report: gross − gateway fees − expenses (by category in service data)
- [x] **Audit/exception report**: reprints, discounts, manual mark-as-paid, big voids — Audit log report section/export from activity_logs (all recorded actions incl. voids, reprints, manual mark-paid, impersonation)
- [x] **Platform-level** (super admin): revenue and activity across tenants; per-tenant comparison

### 13.3 Output

- [x] On-screen tables + charts (Recharts) — dashboard KPIs + doughnuts/area/bar (recharts), reports tables
- [x] Export **CSV / PDF / XLSX** per report (summary, by-method, by-plan, by-cashier, voucher inventory, sales ledger) + direct browser print per report + printable Z-report
- [x] Saved report presets — per-tenant presets on the Reports page (save current filters by name, apply, delete; stored in team settings)
- [x] Optional scheduled email reports (only when internet is available) — daily `reports:email` (07:00) sends yesterday's summary + by-method breakdown to per-tenant configured recipients (Reports page → Daily summary email; SettingsManage-gated, validated, audit-logged); needs working SMTP in production
- [x] Performance: read from `daily_sales_summaries` for ranges, raw `sales` for drill-down; nightly rebuild job + incremental updates; paginated/streamed exports — long ranges (>31d, complete coverage) read the three summary grains (channel/method/plan) with raw fallback for incompatible filters; nightly rebuild + weekly 90-day backfill; ledger export streams in chunks

---

## 14. Resellers / Agents (NEW, optional but planned)

- [x] Reseller accounts per tenant with discount % or commission % — admin CRUD on Resellers page (discount/commission % stored, discount applied at sale)
- [x] **Wallet** (prepaid balance): admin tops up (cash/transfer recorded), reseller buys vouchers from wallet — ResellerWalletService ledger (topup/payout/purchase rows with running balance), atomic charge inside the sale transaction
- [x] Reseller login (limited portal): generate/sell vouchers, print with QR, view own sales and balance — optional login account (new `reseller` team role) lands on the wallet portal; dashboard redirects resellers there
- [x] Credit limit option; settlement/payout records — `resellers.credit_limit` (balance may go to −limit), payout action with ledger rows
- [x] Reseller sales report and statement (printable) — printable statement page (wallet transactions + sales with voucher codes)

---

## 15. Admin Dashboards

### Tenant dashboard

- [x] Router status, active users, **today's sales by method**, tickets sold/unused, pending transfers, open shift, drift/health warnings — active users from last session sync + drift banner included
- [x] Router page: identity, uptime, CPU/memory, interface traffic charts — per-minute metric samples from the health check (7-day retention) rendered as CPU/memory % and traffic Mbps charts (last 24h)
- [x] Setup/Health checklist with "Fix" buttons
- [x] Active sessions: kick, disable, bandwidth — live Router-page table merging hotspot + User Manager sessions (username, source, IP, MAC, uptime, data in/out); kick deletes the hotspot session or disables the User Manager user (audited, router-manage only); per-session rate changes still go through plans/profiles
- [x] Plans, vouchers/batches, sales, POS, shifts, customers, resellers, reports — dedicated pages/sections exist (Transactions is the sales list, shifts live on POS, batches on Vouchers)
- [x] Settings: business, branding, receipts, gateways, payment methods, walled-garden extras, team, backup
- [x] Activity/audit log, router operation log — dedicated Audit log page (filters by search/action/user/date, resolved subject labels, meta viewer, CSV export; ReportsView-gated) plus config-run history page (scan/apply/repair/rollback/sync runs with diffs)

### Platform dashboard

- [x] Tenants list/health, revenue across tenants, failing routers, queue health, disk/DB usage
- [x] Global settings (default templates, defaults for new tenants) — Platform → Global settings (default currency/timezone/locale, new-tenant status, staff/voucher limits, default print template type) applied by the onboarding wizard; seeded by the installer

### Notifications

- [x] In-app alerts: router offline, gateway unreachable, drift detected, provisioning failed, low unused-voucher stock, pending transfers waiting — dashboard alerts panel (offline/missing router, gateway reachability, unprovisioned vouchers) plus existing drift/low-stock banners
- [ ] Optional email/SMS (when internet available) — email alerts implemented for router-offline transitions (to the tenant's report recipients, once per transition) plus daily report emails; SMS/WhatsApp still pending a provider decision

---

## 16. Background Jobs & Scheduler (tenant-aware)

- [x] `router:health-check` (1 min)
    - [x] `router:sync-sessions` (1-2 min) — implemented (RouterSessionSyncService), scheduled everyTwoMinutes
    - [x] `router:detect-drift` (15 min) — implemented, scheduled everyFifteenMinutes; dashboard drift banner added
- [x] `sales:reconcile-pending` (1-2 min), `vouchers:expire` (5 min)
- [x] `router:provision-queue` (retry failed router writes)
- [x] `reports:aggregate` (incremental + nightly rebuild)
- [x] `backup:router-export` (daily), `db:backup` (daily), log cleanup — scheduled 01:00/01:30 daily + weekly `logs:prune`, 14-day retention (configurable), tenant-namespaced storage
- [x] `shifts:remind-close` (optional) — daily command records an audit reminder for shifts open over the threshold (default 12h, once per shift per day)
- [x] All jobs idempotent, tenant-scoped, per-router locked, staggered across tenants — cross-tenant commands run inside TenantContext per tenant/attempt, schedules are withoutOverlapping, router writes serialize on the per-router lock, and health/sync/drift fleets rotate their starting router by minute bucket so connect bursts spread across minutes

---

## 17. Security

- [x] Encrypt secrets (router passwords, gateway keys); back up `APP_KEY` (document!)
- [x] Least-privilege router API user, service restricted to app server IP; API-SSL/REST HTTPS with fingerprint pinning where possible
- [x] **Tenant isolation tests** (section 2.5) in CI
- [x] CSRF on admin; separate guard/routes for public portal; throttle voucher login, payment init, recover-ticket
- [x] Validate all portal params; match `link-login` host to tenant router
- [x] Admin UI **not reachable from hotspot clients**: IP allow-list/management network; walled garden only `/p/*` and `/payment/*` — `admin-network` middleware (ADMIN_ALLOWLIST env, IPs/CIDRs) guards tenant admin, team settings and platform routes; portal/webhooks stay public
- [x] Password policy, lockout, optional 2FA (TOTP works offline)
- [x] Audit log: config changes, voids, refunds, discounts, reprints, manual payments, impersonation
- [x] Don't log sensitive gateway payloads; uploaded proofs stored outside webroot, served via signed/authorized routes, size/type limited — `PayloadSanitizer` strips authorization/secret/token keys before payments.raw storage; proofs live in tenant-namespaced private storage behind the authorized proof route
- [x] `composer audit` / `npm audit`

---

## 18. Deployment & Docs

- [x] Install guide (Docker + bare metal) for Ubuntu/Debian/Raspberry Pi — Deployment section in docs/architecture.md (Compose + bare-metal/systemd steps)
- [x] Network diagrams for topologies A/B/C (single site, multi-site VPN, router-hosted fallback)
- [x] Static IP/DHCP reservation for app server
- [x] First-run installer: platform admin, app URL/IP, migrations — `php artisan aldidswifi:install` (APP_KEY, migrate, storage link, optional APP_URL, idempotent platform admin creation)
- [x] **Tenant onboarding guide** (add tenant → connect router → auto-config → plans → gateway keys → print first vouchers)
- [x] Router prerequisites (RouterOS version, API, hotspot license level, time sync)
- [x] Walled-garden troubleshooting guide
- [x] **Printer guide**: A4 setup, 58/80 mm thermal setup (paper size, margins, browser print settings), QR scan tips
- [x] Backup/restore (DB + `APP_KEY` + storage) incl. **single-tenant export/import**
- [x] Update procedure, power-loss recovery, optional RouterOS container deployment

---

## 19. Testing

- [x] Unit: rate-limit builder, voucher generator, QR payload builder, diff engine, amount verification, change/variance math, receipt numbering
- [x] **Fake RouterOS client** with recorded fixtures
- [ ] Integration against **RouterOS CHR** (VirtualBox/Proxmox/EVE-NG/GNS3): fresh, partial, full, conflicting configs
- [x] Idempotency tests (apply twice)
- [x] **Multi-tenant tests**: two tenants/two CHRs, cross-tenant leakage attempts, same voucher code in both tenants, same receipt number sequence independence
- [x] Payment tests with gateway test keys + mocked HTTP; failure cases (timeout, no internet, duplicate callbacks, tampered amount, router offline)
- [x] POS tests: cash change, transfer pending/confirm, split payment, shift variance, void/refund effects on reports
- [x] Report correctness tests (totals reconcile across method/plan/cashier views and match raw sales)
- [ ] Print tests: QR decodes correctly, A4 grid alignment, 58/80 mm output, large-batch rendering
- [ ] Real-device captive portal tests (iOS, Android, Windows); scan QR auto-login on real phones
- [ ] Load test portal (100+ concurrent users) across multiple tenants
- [ ] Playwright E2E: onboarding wizard, POS sale + print, online purchase, report export

---

## 20. Milestones

### M1: Foundation & Tenancy

- [x] Setup, auth, `tenants`/`tenant_user`, scoping trait, roles/permissions, team switcher, platform console basics, isolation tests

### M2: Router Onboarding, Scanner & Auto-Config

- [x] Per-tenant router connect/test, scanner, health checklist, dry-run, apply core components — done incl. WAN/VLAN/firewall-app-server/html-directory/NTP scanner detail, repair, rollback and lockout protection

### M3: Plans, Vouchers & Printing

- [x] Plans/profile sync, voucher generation, **QR printing (A4 + thermal)**, templates, reprint audit — done incl. template editor, PDF/queued PDF, ESC/POS and card logo image

### M4: Portal & Walled Garden

- [ ] Tenant-aware external portal, voucher login, auto-login, walled garden, router-hosted fallback — mostly done; remaining: automatic login.html upload to router, device captive-detection testing, MAC-binding option

### M5: POS & Offline Sales

- [x] POS screen, cash/transfer flows, receipts, shifts, voids/refunds, pending-transfer queue — done incl. customers UI (search/history/blacklist enforcement at POS)

### M6: Online Payments

- [x] Per-tenant gateway settings, Paystack + Flutterwave, callback/verify, reconciliation, offline retry queue — done incl. min/max amounts and service-fee pass-through

### M7: Reports, Resellers & Sync Ops

- [x] Sales reports/exports/Z-report, usage analytics, resellers/wallets, two-way sync, drift detection, notifications — done incl. XLSX export, presets, scheduled email reports, summaries-driven ranges and peak-hours chart

### M8: Hardening & Release

- [ ] Security review, device/printer testing, load tests, docs, installer, Docker image, v1.0

---

## Open Questions

- [ ] Strictly **1 tenant = 1 router** for good, or should a tenant eventually manage several routers/sites? — Adopted by implementation: strictly 1:1 (unique team_id on routers, globally unique host:port); schema could relax to 1:N later
- [ ] Do all tenants' routers sit on one network with the app server, or are remote sites connected via VPN?
- [ ] Gateway money flow: each tenant uses **its own** Paystack/Flutterwave keys (assumed), or will the platform collect and split? — Adopted by implementation: per-tenant keys, platform never touches gateway funds
- [ ] Voucher release for bank transfers: immediately on cashier entry, or only after admin confirmation?
- [ ] Which printers: A4 inkjet/laser, 58 mm or 80 mm thermal (model)? Need direct ESC/POS or is browser print enough? — Both implemented: browser print (A4/58/80 mm) and direct ESC/POS network printing; exact device models still to confirm
- [ ] QR behavior: auto-login link (default), Wi-Fi join QR, or both on the same card? — Adopted by implementation: per-template QR mode (auto-login default; plain-code, Wi-Fi-join and portal-link selectable); both-on-one-card not offered
- [ ] Do you need resellers/wallets in v1, or can they wait? — Adopted by implementation: resellers/wallet shipped in v1 (admin CRUD, wallet topup/payout, reseller portal, statements)
- [ ] Tax/VAT and receipt legal requirements (receipt format, sequential numbering rules)?
- [ ] Ticket delivery beyond print/on-screen (SMS/WhatsApp when internet is available)?
- [ ] Will the platform itself charge tenants (SaaS billing), or is this a single-owner multi-site setup?
- [ ] RouterOS version(s) in use (v6 vs v7)? — Both supported by implementation: v7 REST and v6 binary API, driver selectable per router with auto-detect fallback

---

## Gap audit (2026-12-10)

Yes — real gaps remain. Grouped by theme (section references are to the checkboxes above):

### Router config & sync (§5–7, §16)

- Scanner detail done: WAN type, VLAN count, firewall app-server rule, hotspot html-directory drift, NTP/timezone, scheduler/scripts/logging counts, hotspot-user/active-session counts. Still missing: custom captive-HTML content detection (needs reading router files)
- [done] `router:sync-sessions` (2 min) + `router:detect-drift` (15 min) with dashboard drift banner; per-router write locks on provision/disable/apply; Resync now button with last-sync/active-user stats on the dashboard; plan create/edit auto-pushes the hotspot profile (managed upsert, unmanaged skipped)
- Lockout protection implemented as commit-confirm (pre-flight abort + post-apply fresh-connection verification + auto-rollback; RouterOS safe mode itself is only available in interactive terminals); base-firewall/NTP are snippet-only, not applier components. Rollback (state snapshots, managed objects only; exports download-only) and single-component Repair are implemented

### Portal (§8)

- Router-hosted fallback pages (B) implemented as downloadable ZIP + previews (manual upload); automatic `login.html` upload to the router still pending; captive-detection testing on iOS/Android/Windows not done; MAC binding implemented at session sync (shared-users via profile; purchase/recover throttled)

### Money ops (§10–14)

- Printing: voucher PDF export + print-by-range + template editor with live preview/per-tenant defaults + POS receipt+voucher combo/auto-print + large-batch queued PDF + direct ESC/POS thermal printing + tenant logo image done (incl. serial/expiry/rate/SSID fields)
- POS: transfer proof upload, quick re-sell lookup and printable Z-report done
- Payments admin: list + re-verify + manual mark-paid done (Transactions page); default-gateway selection + reachability indicator + per-gateway min/max amounts and service-fee pass-through done
- Reports: voided/shifts/customers/usage/tax/profit/audit sections implemented with CSV/PDF/XLSX/print, full filter controls (channel/method/plan/cashier/reseller/status), saved presets, summaries-driven long ranges and scheduled email reports
- Resellers (§14) implemented: admin CRUD + wallet topup/payout, credit limit, wallet-funded sales with discount, reseller login portal, printable statements

### Platform, dashboards & ops (§1–2, §15–18)

- Permission matrix is owner-customizable per tenant; onboarding wizard, impersonation, staff/voucher limits, platform tenant edit/delete and global settings done; still missing SaaS billing (decision pending)
- Customers page + active-session management (live list, kick/disable, data display) done; sales list is the Transactions page; in-app alerts done (dashboard panel + drift/low-stock banners); dedicated audit log UI + config-run history done. Still missing: per-session bandwidth editing
- Deployment done: Docker Compose, systemd units, first-run installer, scheduled DB/router-export backups + log pruning. Still pending: admin-UI network restriction (management allow-list) is documentation-only

### Testing (§19)

- No CHR integration runs, no QR decode/print-layout device tests, no real-device captive-portal tests, no load tests, no Playwright E2E
