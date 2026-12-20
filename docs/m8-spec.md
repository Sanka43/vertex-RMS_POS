# M8 — Customers, reports, dashboard, platform admin (spec §6.12, §6.18, §5.1, limited by §17.1)

Scope (first release): a simple customer book that can be attached to an order; read-only sales/payment/tax/void-refund/stock reports straight from the POS and inventory tables; an owner/manager dashboard; a platform operator console (login, tenant list and detail, status change, plan and add-on modules, platform audit). Sri Lanka, LKR, English UI.

**Findings from the code that shape this spec**
- `customers` and `reports` are already in `PlatformCatalogSeeder` (modules + `standard`/`starter` plans). **`customers` is only in `standard`**, `reports` is in both. No permission codes exist for them yet. `customer_name` / `customer_phone` on `orders` are free-text snapshots today.
- **There is no platform HTTP API.** `platform_users/roles/permissions/audit_logs` exist in the control DB, but nothing authenticates a platform user and `routes/api.php` has no `/platform` routes. Sanctum tokens live in the tenant DB (`PersonalAccessToken`, connection `tenant`), so platform tokens need their own table. `frontend/src/features/platform/` is empty and `/platform/*` is `NotBuilt`.
- No reporting/snapshot tables exist. Money tables: `orders` (`business_date`, `status`, totals, `refunded_total`), `bills` (`status issued|paid|void`, totals), `bill_lines`, `bill_taxes`, `payments` (`method cash|card`, `status completed|void`, `received_at`), `refunds` + `refund_lines`, `order_lines` (`voided_at`, `void_reason`), `stock_movements`, `stock_balances`.

**Out of scope (deferred, see list at the end):** loyalty/points, coupons, promotions, campaigns/marketing sends, customer app/QR; accountancy/finance reports; analytics/AI tables (§6.18); scheduled/emailed reports; PDF export; platform billing, invoices, tickets, announcements, impersonation, usage metering, backups UI.

## Decisions (Quill, to confirm in `docs/decisions.md`)
1. **Customers are per business** (matches decisions.md). One phone number = one active customer per business.
2. **Customer on an order is optional and set online only.** New `orders.customer_id`; `customer_name`/`customer_phone` stay as the snapshot printed on receipts. Offline POS keeps free text; matching a synced order to a customer is deferred.
3. **No cached customer totals.** Visits and spend are computed from `orders` on read. No loyalty ledger in M8.
4. **Reports are computed live** from the existing tables with added indexes. No `analytics_*` tables in M8 (revisit if a report exceeds ~2 s on 100k orders; M9 load test).
5. **Sales date = `orders.business_date`** of orders that reached `paid`. Payments and refunds are reported on their own timestamps (`received_at`, `refunded_at`) converted to the branch timezone (`branches.timezone`). A refund therefore reduces the day it happened, not the day of the sale. Both views are labelled on screen.
6. **Definitions** (one place, used by reports and dashboard; checked against `TaxCalculator` and the `bills` columns, Forge 2026-12-20):

| Term | Formula (orders in status `paid`, `partially_refunded`, `refunded`; bill not void) |
|---|---|
| Gross sales | `sum(bills.subtotal)`: line gross at menu price, **before** discounts, **including** any inclusive tax, **excluding** service charge and exclusive tax (`TaxCalculator` totals: `subtotal = Σ gross`) |
| Discounts | `sum(bills.discount_total)` (line + order discounts) |
| Net sales (ex tax) | `sum(bills.subtotal − bills.discount_total − bills.tax_inclusive_total)`: what the restaurant earned before service charge and tax |
| Service charge | `sum(bills.service_charge_total)` (exclusive service charge only; an inclusive service-charge profile is inside `tax_inclusive_total`, see `bill_taxes.tax_type`) |
| Tax | exclusive `sum(bills.tax_total)` + inclusive `sum(bills.tax_inclusive_total)`, shown separately; per profile from `bill_taxes` (`tax_type='tax'`) |
| Total billed | `sum(bills.grand_total)` = `subtotal − discount_total + service_charge_total + tax_total` (inclusive tax is already in subtotal) |
| Refunds | `sum(refunds.amount)` by `refunded_at` |
| Net collected | `sum(payments.amount)` where `status='completed'` (by `received_at`) − refunds (by `refunded_at`) |
| Average bill | total billed / paid orders |

7. **Permissions are branch-scoped** exactly like existing modules (same `Access` check as `PosService::authorize`). A manager sees only branches where they hold the code; Owner sees all. Reports that span branches include only permitted branches.
8. **Dashboard refreshes by polling** every 60 s (no Reverb channel in M8).
9. **Platform auth is separate from tenant auth:** own guard, own token table in the control DB, own login route, no `X-Tenant`. Platform tokens are never accepted on tenant routes and vice versa.
10. **Phone format:** stored normalised to `+94XXXXXXXXX` (accepts `07X…`, `+94…`, `94…`); other countries are stored as entered with a leading `+`.

**Decisions by Atlas (2026-12-20) on the open questions:**
11. **Net sales:** settled from `TaxCalculator`: `bills.subtotal` is gross **before** discounts and **includes** inclusive tax; service charge and exclusive tax are added on top. Definitions table above corrected.
12. **New tenant owner:** the platform UI creates the tenant only and shows the `rms:tenant:owner {slug} {email}` command. No temporary password in M8.
13. **Cashier and customers:** cashier may create and edit customers (`customers.manage`), not anonymise (`customers.erase`).
14. **Customers stay off `starter`** (standard only), as seeded.
15. **Provisioning runs synchronously** in the create request; there is no queue worker in setup, and `TenantProvisioner::provision` is already synchronous.
16. **One timezone per branch** (`branches.timezone`, default Asia/Colombo).
17. **Tax report is operational,** not a VAT/SSCL return. An accountant signs off before it is called one.

## Backend — tenant side

### Migrations (Dax; run `rms:tenant:migrate` after)
- `2026_12_21_000001_create_customers_tables.php`
  - `customers`: `id uuid PK`, `business_id uuid` FK `businesses`, `customer_code varchar(20)`, `first_name varchar(60)`, `last_name varchar(60) null`, `phone varchar(20) null` (E.164 `+94…`, normalised in the service), `email varchar(255) null`, `date_of_birth date null`, `notes text null`, `marketing_consent bool default false`, `consent_updated_at timestamptz null`, `status varchar(20) default 'active'` CHECK `IN ('active','inactive','anonymised')`, `created_by uuid` FK `users`, `anonymised_at timestamptz null`, `timestampsTz`.
    - Constraints: `UNIQUE (business_id, customer_code)`; `UNIQUE (id, business_id)` (target of the orders composite FK); CHECK `status = 'anonymised' OR length(trim(first_name)) > 0` (the name is required while not anonymised; anonymise sets `first_name` to `''`); CHECK `(status = 'anonymised') = (anonymised_at IS NOT NULL)`.
    - Indexes: `customers_phone_unique` partial `UNIQUE (business_id, phone) WHERE status <> 'anonymised' AND phone IS NOT NULL`; `customers_email_unique` partial `UNIQUE (business_id, lower(email)) WHERE status <> 'anonymised' AND email IS NOT NULL`; `(business_id, status, first_name)` for list/search. Name search uses `ILIKE` on at most 25 rows per page; no trigram index in M8 (`pg_trgm` is not installed and the tenant DB role cannot create extensions).
    - Rows are never deleted: add `customers` to the `forbid_history_change()` no-delete triggers (as for `orders`).
  - `business_customer_sequences` (`business_id uuid PK` FK `businesses`, `last_number integer default 0`), incremented with `UPDATE … RETURNING` inside the create transaction (same pattern as `branch_order_sequences`) → code `C-000001`.
  - `customer_addresses` is **not** built (deferred). Delivery is out of scope.
- `2026_12_21_000002_add_customer_to_orders.php`: `orders.customer_id uuid null`, composite FK `(customer_id, business_id)` → `customers (id, business_id)` (`orders.business_id` already exists and is NOT NULL, so a customer of another business is rejected by the DB), index `orders_customer_index (customer_id, business_date)`. The snapshot columns stay `orders.customer_name varchar(60)` / `customer_phone varchar(20)`: the service writes `trim(first_name || ' ' || last_name)` cut to 60 chars. Anonymise blanks them with an `UPDATE`; `orders` only has a no-delete trigger, so this is allowed.
- `2026_12_21_000003_add_reporting_indexes.php`. Checked against `2026_12_08_000001_create_pos_tables.php`: these already exist and are **not** recreated: `orders (branch_id, business_date, status)` (line 65), `payments (branch_id, received_at)` (line 254, full index; the `status='completed'` filter is cheap on it), `refunds (branch_id, refunded_at)` (line 287), `bills (branch_id, status)` (line 180), and `bills (order_id)` / `bill_lines (order_line_id)` / `refund_lines (bill_line_id)` for the joins. New indexes:
  - `order_lines_voided_index` on `order_lines (order_id, voided_at) WHERE voided_at IS NOT NULL` (voids report).
  - `payments_voided_index` on `payments (branch_id, voided_at) WHERE status = 'void'` (voided payments section).
  - `bills_voided_index` on `bills (branch_id, voided_at) WHERE status = 'void'` (voided bills section).
  - `orders_cancelled_index` on `orders (branch_id, cancelled_at) WHERE status = 'cancelled'` (cancelled orders by date).
  - `stock_movements (branch_id, created_at)` and `(reference_type, reference_id)` already exist in `2026_12_20_000001_create_inventory_tables.php`; nothing is added for stock.
  - Dax confirms the plans with `EXPLAIN` on a seeded 50k-order tenant in step 1; any index that is not used is dropped from this migration before commit.
- No schema change for stock reports: they read `stock_movements`, `stock_balances`, `inventory_item_branch_settings`.
- Seeders/provisioning: `PermissionCatalog` sync adds the new codes; `rms:tenant:migrate` must be re-run on demo, grill, demo2 (Manager role gets the new codes, as happened in M7).

### Permission codes (add to `PermissionCatalog::MODULES` under new keys `customers` and `reports`, matching the module codes in `PlatformCatalogSeeder`; add to `ROLES['Manager']` and `ROLES['Cashier']` as in the table; Owner holds all automatically)
| Code | Meaning | Owner | Manager | Cashier | Kitchen |
|---|---|---|---|---|---|
| `customers.view` | Search and open customers | yes | yes | yes | no |
| `customers.manage` | Create/edit customers and consent (not anonymise) | yes | yes | yes | no |
| `customers.erase` | Anonymise a customer (only when the role covers the whole business) | yes | yes | no | no |
| `reports.view` | Sales, payments, tax, void/refund, stock reports | yes | yes | no | no |
| `reports.export` | CSV download | yes | yes | no | no |
| `dashboard.view` | Owner/manager dashboard | yes | yes | no | no |
Module gates: customers routes `module:customers`; reports + dashboard routes `module:reports`. Both are new `Route::middleware('module:…')` groups inside the existing `auth:sanctum` + `module:foundation` group in `routes/api.php`, like `module:inventory` (`routes/api.php:171`). `reports` requires `pos` in `module_dependencies`, so it is only entitled with POS. Dashboard's stock tile and `stock` report additionally need `inventory` licensed and `inventory.view`; otherwise that tile/report is omitted (not a 403 for the whole dashboard).

### Endpoint contract (tenant + `auth:sanctum`; `whereUuid`; `ApiResponse::ok()`; refusals via `RuleViolation`)
**Customers** (`module:customers`)
- `GET /customers?q&status&page` — `customers.view`. `q` matches name, phone (normalised), email, code. Page size 25, max 100. Includes `visit_count`, `total_spend`, `last_visit_on` computed over paid orders (net of `refunded_total`) for the caller's permitted branches only.
- `GET /customers/{id}` — `customers.view`; adds last 20 orders (number, date, branch, total) limited to permitted branches.
- `POST /customers`, `PATCH /customers/{id}` — `customers.manage`. Refusals: `phone_taken` (409, returns the existing customer id so POS can attach it), `email_taken`, `customer_anonymised`, `phone_invalid`.
- `POST /customers/{id}/anonymise` — `customers.erase`. Clears names/phone/email/DOB/notes, sets `status=anonymised`, blanks `orders.customer_name/phone` for that customer; keeps order and money rows. Audited; irreversible; requires `reason`.
- `PUT /customers/{id}/consent` `{marketing_consent}` — `customers.manage`; audited with who/when. (No sending in M8.)
- **POS link:** `PATCH /branches/{branch}/orders/{order}` and `POST …/orders` accept `customer_id` (nullable). Allowed while order is `open|billed`; sets snapshot name/phone from the customer; 404 if the customer belongs to another business; 422 `customer_inactive`. Needs `orders.manage` + `customers.view`. Receipt shows the name only (never email/DOB).
- Audit actions: `customer.created|updated|anonymised|consent_changed|attached` (attach logged on the order).

**Reports** (`module:reports`, `permission:reports.view`, branch scope as above). Common query: `from`, `to` (dates, inclusive, max 366 days, default last 7 days), `branch_ids[]` (default all permitted; any non-permitted id → 403), `format=csv` needs `reports.export`. All amounts are decimal strings, LKR. Every response carries `meta.definition` (a short text from the table above) and `meta.timezone`. Row caps: 5 000, otherwise 422 `range_too_large`.
- `GET /reports/sales-summary?group=day|week|month` — per period and branch: orders, gross, discounts, service charge, tax, total billed, refunds (by refund date), net, average bill. Totals row.
- `GET /reports/sales-by-item` — per menu item/variant: qty, gross, discounts, void qty; top-N sort option. Source `order_lines` joined to paid orders; `bill_lines` supplies the allocated amounts.
- `GET /reports/sales-by-category` — same rolled up by `menu_categories`.
- `GET /reports/sales-by-hour` — orders and total billed per hour of day (branch timezone) and weekday.
- `GET /reports/payments` — per method (`cash`/`card`, the only values `payments_method_check` allows) and day: count, amount; voided payments listed separately; cash `change_due` excluded from amount (amount is what was applied to the bill).
- `GET /reports/tax` — per tax profile (`bill_taxes.tax_name/tax_type/rate/is_inclusive`): taxable amount, tax amount, per day/month. Printable layout. *Not a tax return; accountant to confirm rates and order (decisions.md).*
- `GET /reports/voids-refunds` — three sections: voided lines (`order_lines.voided_at`, reason, who), voided payments/bills, cancelled orders, refunds (amount, method, reason, who, restocked yes/no = a `stock_movements` row with `movement_type='sale_reversal' AND reference_type='refund' AND reference_id = refunds.id`, as `InventoryService` writes it). Filter by user.
- `GET /reports/cashiers` — per `received_by`/`opened_by`: orders, total billed, discounts given, voids, refunds.
- `GET /reports/stock` (needs `inventory` + `inventory.view`) — per branch: on hand, threshold, low flag (same rule as `InventoryService`), movements in range by type (`sale`, `sale_reversal`, `adjustment`, `opening`), count of negative-stock items. **Valuation is not shown** (no cost price until recipes/purchasing).
- CSV: UTF-8 with BOM (Excel), same columns as the table, a header row with the filters, no row cap beyond 5 000.
- Reports never write; no caching in M8 except a 30 s per-user cache key that includes tenant id (`CLAUDE.md` gotcha).

**Dashboard** (`module:reports`, `permission:dashboard.view`)
- `GET /dashboard?branch_id` — one branch (default: user's first permitted). Today = branch-local business date. Returns: `today` {orders, total billed, average bill, refunds, net collected}, `vs_yesterday` and `vs_same_weekday_last_week` as ratios or null when base is 0, `by_method`, `hourly` (today vs last week same day), `top_items` (5), `open_orders` {open, billed, oldest_open_minutes}, `low_stock_count` (if inventory), `offline_review` {rejected, conflicts} (counts from `offline_sync_events` where `status='rejected' AND dismissed_at IS NULL`, served by `offline_sync_events_review_index`, and from `offline_sync_conflicts` where `resolution_status='open'`), `generated_at`.
- `GET /dashboard/branches` — Owner/multi-branch manager: the same headline numbers per permitted branch for today and last 7 days (sparkline data).
- Response time target < 1 s at 10k orders/branch (checked in the M9 load test).

## Backend — platform side (control plane; `backend/app/Core/Platform/`)
Module code none (platform routes sit outside the `tenant` middleware). Routes under `/api/v1/platform` (the app's `apiPrefix` is `api/v1`, `bootstrap/app.php:22`), in their own group **without** the `tenant` middleware; rate limit `platform-login` (5/min per IP+email), other routes `throttle:120,1`.

### Control migrations (Dax; `php artisan migrate --path=database/migrations/control`)
- `2026_12_21_000001_create_platform_access_tokens.php`: `platform_access_tokens` with the same shape as tenant `personal_access_tokens` (`id bigint`, `uuidMorphs('tokenable')`, `name`, `token varchar(64) UNIQUE`, `abilities text null`, `last_used_at`, `expires_at`, `timestampsTz`), connection `control`. `platform_users.id` is uuid, so `uuidMorphs` fits; no FK (morph), the model scopes `tokenable_type` to `PlatformUser`. Extra index `(expires_at)` for pruning. New `PlatformAccessToken` model on connection `control`.
- **Guard (Forge):** not a second Sanctum guard. Sanctum keeps one global token model (`Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class)` in `AppServiceProvider`, tenant connection), so a `sanctum` guard cannot read two tables. Register a custom guard `platform` with `Auth::viaRequest('platform-token', …)`: parse the bearer `id|plain`, look up `PlatformAccessToken` by id, `hash_equals(sha256(plain), token)`, check `expires_at` and `platform_users.status='active'`, update `last_used_at`. Add `guards.platform` (driver `platform-token`) to `config/auth.php`. Platform routes use `auth:platform` plus a `platform.permission:<code>` middleware. Tenant routes keep `auth:sanctum`; a platform token there fails because its id is not in the tenant table, and a tenant token on `/platform` fails the control-table lookup. Both directions get a test.
- Platform catalog seeder additions: platform permissions `platform.tenants.view`, `platform.tenants.manage`, `platform.plans.view`, `platform.audit.view`; role `Platform Admin` holds all; role `Platform Support` holds the `.view` codes. `PlatformUser`, `PlatformRole` models (none exist yet in `app/`). Console `rms:platform:user {email} --role=` to create the first operator (prompts for the password; never printed).
- `platform_audit_logs` is used as is (no change). Every mutating platform call writes one row with `user_id`, `action`, `entity_type=tenant`, `entity_id`, `metadata` (old/new, reason).

### Endpoints
- `POST /platform/auth/login` `{email, password}` → token (8 h), constant-time check like tenant login (`AuthController::DUMMY_HASH` pattern). `POST /platform/auth/logout`, `GET /platform/auth/me` (name, role, permission codes).
- `GET /platform/tenants?q&status&page` — `platform.tenants.view`: code, name, slug, status, plan, primary domain, created_at, provisioning state. **Never** returns DB host, names or credentials.
- `GET /platform/tenants/{id}` — adds subscription (plan, status, dates), active module licences, entitled modules (`Entitlements::for`), status history, last 20 platform audit rows, provisioning job (step, error). Optional `?stats=1` (cached 5 min) opens the tenant DB through `TenantManager::run` read-only and returns counts of businesses, branches, users, orders in the last 30 days.
- `POST /platform/tenants` `{name, slug?, plan_code, owner_name, owner_email}` — `platform.tenants.manage`: calls `TenantProvisioner::register` then `TenantProvisioner::provision` **synchronously in the request** (as `rms:tenant:create` does; `ProvisioningJob` is a progress row in `tenant_provisioning_jobs`, not a queued job, and setup has no queue worker). Use `set_time_limit(120)` for that request. Returns 201 with the tenant `active`, or 422 `provisioning_failed` with the failed step; a failed tenant is retried with `rms:tenant:provision {slug}`. `owner_name`/`owner_email` do not create a login in M8 (decision 12): the response and UI show the `rms:tenant:owner {slug} {email}` command.
- `POST /platform/tenants/{id}/status` `{status: active|suspended|cancelled, reason}` — `platform.tenants.manage`; same rules as `rms:tenant:status` (`InvalidTenantTransition` → 422 `invalid_transition`), writes `tenant_status_history`.
- `PUT /platform/tenants/{id}/plan` `{plan_code}` — changes the subscription via `SubscriptionService`, audited. Permission sync runs synchronously afterwards (same code as `rms:tenant:migrate {slug}`; no queue).
- `PUT /platform/tenants/{id}/modules` `{modules:[{code, enabled, expires_at?}]}` — add-on licences in `tenant_module_licenses`; dependency check via `module_dependencies` (422 `module_dependency_missing`).
- `GET /platform/plans` — `platform.plans.view`: plans with modules; `GET /platform/modules` with dependencies. **Read-only** in M8 (seeded).
- `GET /platform/audit?tenant_id&action&from&to&page` — `platform.audit.view`.
- Refusals: `tenant_slug_taken` (409), `plan_unknown`, `invalid_transition`, `module_dependency_missing`, `owner_email_invalid`, `provisioning_failed`. A suspended tenant's tenant-side API keeps returning its existing 403 (no change).

## Frontend (Pixel; UI doc `docs/m8-ui.md` by Iris if time allows, else Pixel follows the patterns of M3–M7)
**Tenant admin** (`features/customers/`, `features/reports/`; lazy routes in `App.tsx`; nav items only with the permission **and** the module in `/tenant` entitlements, as `InventoryGate` does)
1. **Customers** `/admin/customers`: search box, table (code, name, phone, visits, spend, last visit), add/edit drawer, consent toggle, anonymise with typed confirmation and reason; detail page with recent orders linking to `/admin/orders/:id`.
2. **POS customer picker:** on the order screen a "Customer" chip: search by phone/name, "New customer" inline (name + phone only), clear. On `phone_taken` offer "Use existing". Hidden when the module or `customers.view` is missing and when offline.
3. **Reports** `/admin/reports/*`: one page shell with a date-range picker (today, yesterday, last 7, this month, custom), branch multi-select, tabs for the 8 reports, table first, small bar/line chart for summary and by-hour (no new charting dependency; simple SVG/CSS bars). "Download CSV" visible with `reports.export`. Shows the definition text and "amounts in LKR" caption. Empty, loading and error states; range-too-large message.
4. **Dashboard** `/admin` home (replaces `AdminHome` for users with `dashboard.view`): branch picker, KPI tiles (today total, orders, average bill, refunds, net collected, each with vs-yesterday delta and ▲▼ plus words), hourly chart, payment split, top items, open orders, low-stock and "N offline events need review" tiles linking to their pages. Refreshes every 60 s and on tab focus; shows "updated hh:mm". Users without `dashboard.view` keep today's home.
5. **Platform console** `features/platform/` at `/platform` (replaces `NotBuilt`): `/platform/login` (own form, token in its own storage key, never sent to tenant routes), tenants list (status filter, search, create dialog with plan select and owner fields, progress while provisioning), tenant detail (status with change dialog + reason, plan, modules with toggles, status history, audit tab, optional stats), plans & modules (read-only), platform audit. Nav and buttons follow `platform.*` codes from `/platform/auth/me`.
6. `shared/api.ts` gets a platform mode (base `/api/v1/platform`, platform token, no `X-Tenant`); no direct `fetch` in features. Money formatting through `shared/format.ts`.

## Tests (`tests/Feature/M8/`, Pest, one file per area; platform tests in `tests/Security/M8/` where noted)
- **Schema (Dax):** customers unique code, unique active phone (anonymised excluded), name CHECK, composite FK to orders rejects another business's customer, sequence concurrency-safe, reporting indexes exist.
- **Customers API:** create normalises `07X…` to `+94…`; `phone_taken` returns existing id; search by phone/name/code; spend = paid − refunded; branch-limited stats; cashier can create/edit but gets 403 on anonymise; anonymise blanks order snapshots and keeps money; consent change audited; module off → 403; customer of business B not visible to business A.
- **POS link:** attach on open/billed order; refused on paid order; wrong-business customer 404; inactive 422; snapshot copied; receipt shows no email/DOB.
- **Report numbers (the important ones):** a fixed fixture of orders (cash, card, split, discount, inclusive + exclusive tax, service charge, voided line, voided payment, cancelled order, partial and full refund) with hand-computed expected values for each report; sum of `payments` report − refunds = net collected in sales-summary; sum of day rows = totals row; refund on a later day reduces that day only; branch timezone boundary (order at 23:30 and 00:30 Colombo); unpaid/void bills excluded.
- **Report scope & limits:** manager of branch A gets 403 for branch B ids; owner sees all; range > 366 days 422; CSV needs `reports.export`, has BOM and the filter header; cashier 403 on every `/reports/*` and `/dashboard*`; `starter` plan without `customers` → customers routes 403 while reports work; stock report hidden when `inventory` unlicensed.
- **Stock report:** movements per type match `stock_movements`; low flag equals `/stock/low`; restocked flag on refund rows.
- **Dashboard:** tiles match the equivalent report for the same day; vs-yesterday null when base is 0; offline counts; `branch_id` outside scope 403; response budget asserted loosely (query count ≤ a fixed number to catch N+1).
- **Platform (security):** login throttled; wrong password and unknown email take the same path; tenant token rejected on `/platform/*` and platform token rejected on tenant routes; tenants list never contains credentials or DB names; Support role gets 403 on every mutation; status change writes `tenant_status_history` + `platform_audit_logs`; invalid transition 422; plan change updates entitlements; module add-on respects dependencies; create tenant provisions synchronously and ends `active`; slug taken 409.
- **Frontend:** no runner (CLAUDE.md). Pixel checks flows in the browser; `npm run lint` and `npm run build` must pass.

## Acceptance (Quill + Vera)
- Create customer "Nimal Perera", `0771234567` → stored `+94771234567`. Creating the same phone again offers the existing customer.
- On a POS order attach Nimal, pay Rs 2,500, refund Rs 500: customer page shows 1 visit, spend 2,000.00, and the order in recent orders.
- Reports for today: sales-summary total billed equals the sum of that day's paid bills; payments report cash + card − refunds equals net collected; tax report equals the tax lines on the receipts; voids-refunds lists the voided line and the refund with "restocked: yes/no".
- Manager of branch A cannot request a report for branch B; cashier sees no Reports/Dashboard.
- Dashboard shows today's numbers, a low-stock count that matches `GET /branches/{branch}/stock/low`, and updates within 60 s after a new payment.
- Platform: `rms:platform:user` creates an operator; log in at `/platform`; create tenant "Test Cafe" on `starter`: status moves provisioning → active; suspend it with a reason and the tenant's staff get the existing suspended response; reactivate; switch to `standard` and the customers module appears in `/tenant`; all steps appear in the platform audit tab.
- A tenant token cannot open `/platform`; a platform token cannot call `/api/v1/auth/me`.

## Deferred (not in M8, after first release)
Loyalty points/tiers/rewards, coupons, promotions, campaigns and any marketing send; customer addresses/delivery; customer matching for offline orders; customer segments; accountant/finance reports and journals; recipe/food-cost margin and stock valuation; supplier/purchase reports; analytics/AI tables and forecasts; scheduled and emailed reports, PDF export; live (Reverb) dashboard; platform invoices/payments, support tickets, announcements, usage metering and limits enforcement, backup records UI (M9), tenant impersonation, plan/module editing in the UI, 2FA for platform users.

## Suggested split (for Atlas)
1. **Dax:** the three tenant migrations, the control migration, models for customers; schema tests. Index review with `EXPLAIN`.
2. **Forge A:** customers module, POS link, permission codes/gates, then reports + dashboard services/controllers/CSV.
3. **Forge B (or Forge after A):** platform auth, tokens, tenants/plans/audit APIs, `rms:platform:user`.
4. **Pixel:** tenant screens (customers, picker, reports, dashboard), then platform console.
5. **Aegis:** branch scope on every report, token separation, credentials never exposed, anonymise, CSV injection (cells starting `= + - @` are prefixed with `'`).
6. **Vera:** fixture-based report number tests, scope tests, acceptance run.
Order: 1 → 2 → 4(tenant) in parallel with 3 → 4(platform) → 5, 6.

## Open questions
All seven resolved by Atlas on 2026-12-20: see decisions 11–17.

## Done when
`php artisan test` (full, one run at a time), `vendor\bin\pint --test`, `npm run lint`, `npm run build` pass after each step; Aegis + Vera review the M8 diff; HANDOFF updated; commit "M8: customers, reports, dashboard, platform admin".
