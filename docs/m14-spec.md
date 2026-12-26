# M14: Integrations, analytics, hotel

Source: `docs/feature-roadmap.md` §M14 (R, Q, P, A/T). First release scope: Sri Lanka, LKR, English UI. Quill, 2026-12-26.
Builds on M8 reports (`Modules/Reports`: `ReportScope`, `ReportQueries`, `Csv`, `DashboardController`), M12b staff reports, M13 channels
(order `source`: pos / qr / online / kiosk), M9 ops. Same conventions as M13: uuid, timestampTz, BigDecimal money, `RuleViolation`,
branch scope, presenters, audit. Flow per slice: Forge backend → Dax migration review → Pixel UI → full suite (one at a time, never
`--parallel`) + `pint --test` + `npm run lint` + `npm run build` → commit. Aegis + Vera review each slice that touches secrets/outbound calls (b, c).
No push without Sanka's ok.

## Slices (build order)
| Slice | Content | Needs outside service |
|---|---|---|
| a | Analytics (Q) + M13 carry-overs | no |
| b | Notifications, webhooks, public API keys, integration logs (R) | email SMTP only |
| c | Payments and peripherals (R, H payment terminal) | PayHere sandbox |
| d | Hotel / room service (P) | none (fake PMS driver) |
| e | Platform gaps (A/T) | no |

---

## a. Analytics + M13 carry-overs

### Out of scope (a)
- AI API calls. "Estimates" are rule-based SQL/PHP only. Customer-facing analytics, scheduled report emails (b), PDF export (CSV only, as M8).

### Decisions
1. **Channel** (Forge, built): `orders` has **no** source column; `order_lines.source` (pos/qr/online/kiosk) does. Order channel = source of the
   order's **first line** (`created_at, id`), `pos` when none (`ReportQueries::CHANNEL`). Online/kiosk orders have only their own lines; a POS line added
   to a QR table order later does not move it. Nothing back-filled. AOV everywhere = **net sales ÷ paid orders** (net as `sales-summary.net_sales`).
2. **Counted orders:** same rule as existing sales reports (paid/closed, not void/cancelled; refunds netted as in `salesSummary`). Reuse `ReportQueries`; do not fork the definition.
3. **Time:** all bucketing in the **branch timezone** (Asia/Colombo for demo and Sri Lanka tenants), not UTC, via `ReportScope::timezone()`.
   Multi-branch reports with mixed timezones bucket each branch by its own zone, then merge by local date.
4. **Range:** `from`/`to` inclusive local dates, default last 7 days, max **366 days** (`range_too_large` 422), as `ReportScope`.
5. **Money** is decimal strings, never float. Averages round half-up to 2 dp. Division by zero returns `null`, not 0.
6. **Estimates** (trend, anomaly, forecast) always carry `"estimate": true` and `"method"` text; the UI shows an "Estimate" badge and a one-line
   method note. Never shown without the badge, never in CSV totals rows.
7. **Branch scope:** user sees only branches they are assigned to; a branch outside scope is 403. Owner sees all. "All branches" = all in scope.
8. **Permissions** (add to `PermissionCatalog`, group `reports`): `reports.view` (existing, covers a-reports),
   `reports.compare` "Compare branches and consolidated dashboard" (Owner, Manager). `dashboard.view` unchanged. `reports.export` covers CSV.
   Module code `reports` (licence).

### Reports

**Estimate rules (fixed, so tests are deterministic):**
- *Trend:* ordinary least squares slope over the daily series in range (min 7 points), reported as `direction` up/down/flat
  (flat if |slope per day| < 1% of mean) and `change_pct` first-half vs second-half mean.
- *Anomaly flag:* a day is flagged when |value − mean of the previous 28 local days (same weekday, min 3 samples)| > 2 × standard deviation
  of those samples. Output `{date, value, expected, deviation_pct}`. Fewer than 3 samples: not flagged.
- *Forecast:* next 7 days = mean of the same weekday over the last 4 weeks (needs ≥ 2 samples, else `null`) × 1.0; no growth factor. Range shown as min–max of those samples.

### a. API (built by Forge, 2026-12-26)
Code: `Modules/Reports/AnalyticsController.php`, `Estimates.php`, shared per-order query `ReportQueries::orders()` (M8 `sales-by-hour` now uses it too,
so peak hours and sales-by-hour count the same orders). All under `/api/v1`, `X-Tenant` + Sanctum, `module:reports`.
Query: `from`, `to` (local dates, default last 7 days, max 366), `branch_id` (one) **or** `branch_ids[]` (M8 style; omitted = all in scope), `format=csv`.
`meta` = `{definition, from, to, branch_ids, timezone ("Asia/Colombo" or "per branch"), timezones {branch_id: tz}, filters}`.
Money = strings `"1234.50"`; averages/percent strings 2 dp or `null` when dividing by zero. Weekday 0 = Monday.

| Method | Path | Permission | `data` |
|---|---|---|---|
| GET | `/reports/sales-by-channel[?granularity=day]` | reports.view | `rows[4]` (always pos, qr, online, kiosk) `{channel, orders, gross, discounts, net, tax, avg_order_value, share_pct}`, `totals` (same shape, channel `"total"`), `series[] {date, channel, orders, net}` only with `granularity=day` |
| GET | `/reports/peak-hours[?channel=]` | reports.view | `grid[168] {weekday, hour, orders, net}`, `top_hours[≤5]` (same shape, by orders desc), `busiest_weekday` (0-6 or null), `channel` |
| GET | `/reports/aov-trend[?granularity=day\|week\|month]` | reports.view | `granularity`, `series[] {date, orders, net, avg_order_value}` (week = Monday date, month = 1st), `estimate.trend` |
| GET | `/reports/branch-comparison` | reports.compare | `rows[] {rank, branch_id, name, orders, net, avg_order_value, discount_pct, void_pct, top_channel}` ranked by net |
| GET | `/reports/estimates[?metric=net\|orders\|aov]` | reports.view | `metric`, `trend`, `anomalies`, `forecast` (below) |
| GET | `/dashboard/consolidated` | reports.compare + dashboard.view | `today`, `yesterday`, `last_week` each `{net, orders, avg_order_value, by_channel[4] {channel, orders, net}, by_branch[] {branch_id, name, business_date, orders, net, avg_order_value}}`, `open_orders` (open + billed now), `low_stock_count` (null without inventory licence) |

Estimate blocks (all have `estimate: true`, `method` text):
- `trend {points, direction up\|down\|flat\|null (<7 points), slope_per_day, change_pct}`
- `anomalies {days[] {date, value, expected, deviation_pct}}`
- `forecast {days[7] {date, value, low, high, samples}}` (`value/low/high` null when < 2 samples)

Estimate details: days without paid orders have **no value** (treated as closed, not as 0) and are not samples; rules otherwise as "Estimate rules".
Estimates are computed in floating point and rounded to 2 dp (they are estimates, not money totals).
`discount_pct` = discounts ÷ gross; `void_pct` = voided lines ÷ all approved lines on orders of those business dates (any status).
CSV (`format=csv`, needs `reports.export` in every selected branch): sales-by-channel (rows + total row), peak-hours (grid), aov-trend (series),
branch-comparison (rows). No estimate columns or rows.
Errors: `range_too_large` 422, `from` after `to` 422 (validation), branch outside scope 403, `invalid_channel` 422, `invalid_metric` 422,
module off 403. Empty ranges return 200 with zero totals.
Permission `reports.compare` added to `PermissionCatalog` (group reports) and to the built-in Manager role; Owner holds everything.

### a. UI (Pixel)
- **Reports hub** gets 4 new tabs next to existing ones: *By channel*, *Peak hours*, *AOV trend*, *Branches* (Branches visible only with `reports.compare`).
  Shared filter bar: branch picker (incl. "All branches"), date range with presets (Today, 7 days, 30 days, This month), channel filter where relevant.
- **By channel:** stacked bar per day (4 fixed colours per channel), table below with share %; CSV button.
- **Peak hours:** weekday × hour heat grid (one hue light to dark), tooltip with orders and net; "Top 5 hours" list.
- **AOV trend:** line chart + "Estimate" badge with trend text ("Trending up about 4%, estimate"); anomaly days marked on the line.
- **Branches:** ranked table with inline bars; click a row to open that branch's dashboard.
- **Consolidated dashboard** (`/admin/dashboard`, Owner/Manager with `reports.compare`): KPI tiles (net, orders, AOV vs yesterday with ▲▼ and words),
  channel split, branch list, 7-day forecast strip with Estimate badge. Loading skeletons, empty state "No sales in this range", error with retry.
- Mobile 360 px: one column, tables scroll inside their own box.

### a. M13 carry-overs
10. **"Issue bill" dialog wording (Pixel):** when the branch kiosk/online send mode is `on_payment` and the order has unsent lines, the dialog says
    "Items will be sent to the kitchen when payment is taken", not "will be sent now". Orders with other modes keep the current text.
11. **Browser checks (Pixel + Vera, real API + Reverb, record result in the commit message):**
    a. kiosk 80 s idle warning then 90 s reset to the welcome screen, cart cleared;
    b. 30 s return from the order-number screen to welcome;
    c. revoked/invalid kiosk token (401) shows the "needs setting up" screen, no menu leaks;
    d. `kiosk_send_to_kitchen = on_place`: KDS ticket appears at place time, `kitchen_sent_at` set;
    e. menu item page "Kiosk" channel toggle saves and the item appears/disappears on `/k/` menu.
    Any defect found is fixed in the same slice (frontend) or reported to Atlas (backend).

### a. Tests (Forge/Vera; Pest, `tests/Feature/M14/`)
- Channel split sums to `sales-summary` net for the same range (invariant); each channel counted once; null source counts as `pos`.
- Timezone: an order at 23:30 UTC on day D appears on D+1 for Asia/Colombo; boundary at local midnight both sides.
- 366 days accepted, 367 → `range_too_large`; `from` after `to` → 422.
- Peak hours: known fixture lands in the right weekday/hour cell; Monday = 0.
- AOV: zero-order day gives `null` average, no divide error. Week granularity starts Monday.
- Estimates: fixture with a spike day flags exactly that day; fewer than 3 samples flags nothing; forecast `null` with < 2 samples; `estimate: true` on all blocks.
- Branch scope: user with one branch sees only it; other branch id 403; `reports.compare` missing → 403 on comparison and consolidated.
- Mixed-timezone branches bucket by own zone.
- CSV export needs `reports.export`; CSV has no estimate rows.
- Money values are strings with 2 dp; no float drift (e.g. 0.1 + 0.2 fixture).
- Licence: module `reports` off → 403.

### a. Acceptance
1. Manager sees net, orders and AOV split by pos/qr/online/kiosk for any ≤ 366-day range, matching the sales summary total to the cent.
2. Peak-hour grid and AOV trend render in Colombo local time; a late-night order lands on the right local day.
3. Owner compares all branches and sees one consolidated dashboard; a one-branch manager cannot see other branches.
4. Every trend, anomaly and forecast is labelled "Estimate" with its method; nothing calls an outside AI service.
5. "Issue bill" text is correct for `on_payment`; the five kiosk browser checks are done and recorded.
6. Full suite, pint, lint and build pass.

---

## b. Notifications, webhooks, public API, integration logs (outline)

**Scope:** (1) notification centre: in-app (bell, per-user read state), email via Laravel mail, SMS behind a `SmsDriver` interface with only a `log` driver
(writes to integration log, sends nothing); events: low stock, order failures, shift variance, reservation confirmed, online order status, integration failure.
Per-user and per-event preferences. (2) Outgoing webhooks: tenant-defined endpoints, event list, HMAC-SHA256 signature header, retries with backoff
(5 tries), delivery log, manual replay. (3) Public API keys: hashed at rest, shown once, scoped read-only permissions (orders, menu, sales), per-plan
rate limit and monthly quota, revoke/rotate, `/api/public/v1/*`. (4) Integration log + health page: last success, failure counts, alert to owners after 3 consecutive failures.
**Key decisions:** secrets encrypted with `APP_KEY` like tenant DB credentials; outbound calls only to https URLs, blocked private/loopback ranges (SSRF);
webhooks and notifications run on the queue with the tenant id in the job; keys never logged; no SMS provider code yet.
**Permissions (proposed):** `notifications.manage`, `integrations.manage`, `apikeys.manage`, `integrations.view`.

### b. API (built by Forge, 2026-12-26)

All under `/api/v1` (tenant + `auth:sanctum` + `module:foundation`). Lists are paginated (`meta.pagination`). Secrets/keys appear only in the create/rotate response.

| Method | Path | Permission | Notes |
|---|---|---|---|
| GET | `/notifications?unread=1` | (own) | 30/page; `meta.unread`; row `{id, event, title, body, data, branch_id, read_at, created_at}` |
| POST | `/notifications/{id}/read` · `/notifications/read-all` | (own) | 404 if not yours; read-all → `{marked}` |
| GET/PUT | `/notification-preferences` | (own) | `[{event, label, in_app, email, sms}]` × 6 events; PUT `{preferences:[...]}` |
| GET/PUT | `/users/{user}/notification-preferences` | `notifications.manage` (tenant-wide) | same shape |
| GET/POST | `/webhooks` | `integrations.manage` (both) | body `{name, url, events[], is_active}`; 201 includes `secret` once |
| PATCH/DELETE | `/webhooks/{id}` | `integrations.manage` | |
| POST | `/webhooks/{id}/rotate-secret` | `integrations.manage` | new `secret` once |
| POST | `/webhooks/{id}/test` | `integrations.manage` | queues `ping`, 202; 409 if disabled |
| GET | `/webhooks/{id}/deliveries?status=` | `integrations.view` | 50/page; `{id, event, payload, status, attempts, response_code, last_error, next_attempt_at, delivered_at, replay_of}` |
| POST | `/webhooks/{id}/deliveries/{d}/replay` | `integrations.manage` | new delivery, same payload id, 202; 409 if pending/disabled |
| GET/POST | `/api-keys` | `apikeys.manage` | body `{name, scopes[]}`; 201 includes `key` once; row `{id, name, prefix, scopes, status, last_used_at, revoked_at, created_at}` |
| POST | `/api-keys/{id}/rotate` · `/api-keys/{id}/revoke` | `apikeys.manage` | rotate revokes old, returns new key once |
| GET | `/integrations/logs?integration=&ok=&target=` | `integrations.view` | `{integration, target, action, ok, detail, created_at}` |
| GET | `/integrations/health` | `integrations.view` | `{integrations:[{integration, target, name, status ok/degraded/failing, last_success_at, last_failure_at, consecutive_failures, failures_24h, alerted_at}], sms_driver, mail_driver}` |

Public API `/api/public/v1` (header `Authorization: Bearer rms_<prefix>_<40>` + `X-Tenant`): `GET /orders?from&to[&branch_id&status]` (`orders.read`, ≤366 days, 100/page),
`GET /orders/{id}` (with lines), `GET /menu?branch_id` (`menu.read`), `GET /sales?from&to[&branch_id]` (`sales.read`). 401 unknown key, 403 missing scope, 429 + `Retry-After`.

Tables (tenant): `notifications`, `notification_preferences`, `webhook_endpoints`, `webhook_deliveries`, `api_keys`, `integration_logs`, `integration_health`.

### b. Decisions

- New permissions sit in module `foundation` (all plans). Integrations/keys need a tenant-wide grant (branch-scoped managers get 403). System Manager role gets `integrations.view` + `notifications.manage`.
- Notifications go to holders of the event permission for that branch: low_stock→`inventory.view`, order_failed→`sync.conflicts.manage`, shift_variance→`pos.shift.approve`,
  reservation_confirmed→`reservations.view`, online_order_status→`online.orders`, integration_failure→Owners. Defaults: in-app on, email/SMS off. Low stock fires only on crossing the threshold.
- Webhook events: `order.paid`, `online_order.status_changed`, `reservation.confirmed`, `stock.low`, `shift.closed` (every close), `ping`. Payloads carry no customer name/phone/email.
- Signature header `X-RMS-Signature: t=<unix>,v1=<hex hmac_sha256("<t>.<body>", secret)>`; also `X-RMS-Event`, `X-RMS-Delivery`. 5 attempts, backoff 30 s, 2 m, 10 m, 30 m. No redirects.
- SSRF: https only, no userinfo; every resolved A/AAAA must be public (private, loopback, link-local, CGNAT, multicast, documentation, IPv4-mapped blocked); connection pinned to the checked IP (CURLOPT_RESOLVE); checked at save and at each send.
- Keys: `rms_<8-char prefix>_<40>`, stored as HMAC-SHA256 with APP_KEY; webhook secrets `whsec_…` encrypted with APP_KEY; audit redacts both.
- Limits: 60 req/min per key; daily Starter 1,000, Standard ("Pro") 10,000 (spec's "monthly quota" implemented as daily, per Atlas). 401s throttled per IP.
- Health: 3 consecutive failures → one owner alert until a success resets it; alerts about email/SMS failures are in-app only (no loop). SMS uses the `log` driver only (`RMS_SMS_DRIVER`).
- Aegis L1 (peak/trend window capped at 365 days), L2 (consolidated cached 30 s per tenant+user+branches), L3 (`format=csv` on estimates → 422 `csv_not_supported`) fixed.

## c. Payments and peripherals (outline)

**Scope:** PayHere (sandbox) for online, kiosk and QR payments: checkout redirect, notify callback verified by md5sig, idempotent settle, refund = manual note in v1.
Card terminal = manual reference (cashier enters approval code / last 4 digits; no terminal SDK). Receipt printing via ESC/POS (network printer by IP:9100 and
browser-print fallback), cash drawer kick on cash payment, reprint. Barcode scanner = keyboard-wedge input in POS search and stock screens, SKU/barcode field on items.
**Key decisions:** PayHere merchant id/secret stored per tenant, encrypted; callback route public but signature-checked and rate-limited; payment never marked
paid from the browser return URL, only from the verified callback; printing is client-initiated through a small local print bridge or browser, not from the cloud server.
Pay-first for online/kiosk becomes an option per branch (keeps pay at counter as default). Aegis review mandatory.

## d. Hotel / room service (outline)

**Scope:** `room_service` order type, `room_number` + `guest_name` + `pms_folio_ref` on the order; PMS connector interface (`validateRoom`, `postCharge`) with a
`fake` driver (configurable rooms, simulated failures) only; outlets (bar, pool, restaurant) as service areas with their own menu channel and KDS station;
charge to room as a payment method (needs `payments.take` + `pms.post`); failed post leaves the order open with a retry queue.
**Key decisions:** room validation happens before kitchen send; posting is idempotent by order id; no real PMS vendor until Sanka names one.

## e. Platform gaps (outline)

**Scope:** operating hours per branch (weekly + exceptions) enforced on online and kiosk ordering and shown on the public pages; platform admin subscription pages
(plans, add-ons, billing status, manual invoices, no gateway); tenant data export (CSV/zip of all tenant data, owner-triggered, audited) and offboarding
(suspend, export, then purge after retention period); documented update procedure / script for self-hosted installs (backup, migrate control + tenants, rollback);
health dashboard (API, queue, Reverb, DB, disk, last backup, per-tenant migration status).
**Key decisions:** purge is two-step with a grace period and a typed confirmation; export is available while suspended; health endpoint has no tenant data.

---

## Decisions on open questions (Sanka, 2026-12-26: all defaults accepted)
1. SMS: which Sri Lankan gateway later (Dialog, Mobitel, Notify.lk, other)? [none now, `log` driver only]
2. PayHere: does the business have a merchant account, and live or sandbox only for release? [sandbox only]
3. Receipt printers: which models and connection (USB, LAN, Bluetooth)? [LAN ESC/POS 80 mm, browser print fallback]
4. Public API plans: monthly quota and rate per plan? [Starter 1k/day, Pro 10k/day, 60 req/min]
5. Hotel: any real PMS in mind (Opera, Cloudbeds, other) or fake only for the first release? [fake only]
6. Offboarding: how long to keep data after cancellation? [90 days, then purge]
7. Third-party delivery connectors (PickMe Food, Uber Eats) stay open under R; confirm they remain post-M14. [yes, post-M14]

## Carried into M14b
- Aegis M14a L1: cap estimates lookback so total read stays within 366 days (or document 366+28).
- Aegis M14a L2: cache `/dashboard/consolidated` per tenant+user for 30 s (tenant id in the key).
- Aegis M14a L3: `format=csv` on estimates returns 422 `csv_not_supported`.
- Aegis M14b L4 (open, later): `notifications.manage` in Manager lets a tenant-wide Manager turn off an Owner's `integration_failure` alerts; drop it from Manager or refuse edits to Owner users.
- Ops: full suite needs PHP `memory_limit=1G` (php.ini, CI, docs/setup.md); M9 deploy files to match.
