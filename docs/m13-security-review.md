# M13 security review (Aegis)

## M13a: reservations and waitlist

Scope: `git diff 5656b54..1ab1530`, spec `docs/m13-spec.md` §a. Date: 2026-12-25.
Verdict: **no High. 1 Medium (fixed). 3 Low (open).**

### M1: per-device PIN limit bypassed by a parallel burst (fixed)
`backend/app/Modules/Staff/AttendanceController.php` `clock()`: the device check was `tooManyAttempts` then `hit` after the PIN compare. The employee row lock (M12 M1) serialises one code only. Parallel guesses across many codes, which is exactly the spraying this limit exists for, all passed the check before any hit was counted.
Fix: the attempt is now reserved atomically with `RateLimiter::increment($device, 600)` before the check (the database cache increments under a row lock). A correct PIN gives its reservation back with `decrement`, so a busy terminal is not locked by good clock-ins. A refusal by the per-code lock also gives it back. A correct PIN still never resets the counter.
Test: `tests/Feature/M13/ReservationsTest.php` "counts device PIN attempts when they are made…". The existing device and per-code lockout tests still pass. The parallel case itself is not testable in single-process Pest.

### L1: `recent_reservations` on customer detail ignores the reservations licence
`backend/app/Modules/Customers/CustomerController.php` (show, `recent_reservations`): this is filtered by `reservations.view` branch scope but not by the `reservations` module entitlement. After a downgrade it still lists past reservations (date, size, status, branch). Same tenant, same permission holders. Low.

### L2: table-tile `next_reservation` exposes guest name to every table viewer holding reservations.view
`backend/app/Modules/Tables/TableController.php` index: this is gated correctly by `reservations.view` at the branch. Noted only because the Cashier role holds it (by design, spec decision 3).

### L3: device key is the client IP
Behind the shipped Nginx, `TRUSTED_PROXIES` is empty and Nginx overwrites `X-Forwarded-*`, so the header cannot be spoofed (checked `config/trustedproxy.php`, `deploy/README.md`). Several terminals behind one NAT share one counter, which is availability rather than security. If a CDN or proxy is ever added without `set_real_ip_from`, every device shares the proxy IP.

### Checked and OK
- **Routes:** all 8 new routes sit inside `tenant` + `auth:sanctum` + `module:reservations`, each with `permission:reservations.view|manage` and `whereUuid`. Each controller method calls `authorizeBranch`, and lookups are `where('branch_id', …)`.
- **Seat with `open_order`:** `PosService::authorize($user, 'orders.manage', $branch)` runs before `OrderActions::open`, inside the transaction, so a refusal rolls back the seating. Attaching the customer also needs `customers.view`.
- **Double booking:** `checkTable` locks the `dining_tables` row (`lockForUpdate`) before the overlap query, on create, update and seat. Waitlist seat uses `claimTable` (availability) plus a capacity check. The reservation and waitlist rows are locked for status changes.
- **Customer link:** `customer()` restricts to the branch's business and refuses anonymised customers.
- **PII:** customer notes on reservation detail need `customers.view` at the branch. Customer `recent_reservations` is limited to the caller's `reservations.view` branches. Guest phone is normalised and shown only to reservation viewers.
- **Frontend:** `ExpensesPage` `ThresholdForm` uses `api()` from `shared/api.ts` for both GET and PUT. There is no direct `fetch`.

### Unverified
- Frontend files other than `ExpensesPage` were not reviewed in depth.
- The migration (`2026_12_26_000001_m13a_reservations.php`) was not reviewed for indexes or FKs. That is for Dax.

### Checks run
`php artisan test --filter="M13|Security"`: 115 tests, 114 passed. The one failure is `ReservationsQaTest` "lists a Sunday rota shift for a Mon–Sun week in branch time". That file is untracked (Vera's QA work in progress) and the failure is a rota week-boundary bug, unrelated to this fix. The first run had shared-DB errors and was rerun once. `vendor\bin\pint --test`: passed.

## M13b: online ordering

Scope: `git diff 65061fd..2f26b38`, spec `docs/m13-spec.md` §b and "### b. API". Date: 2026-12-25.
Verdict: **no High. 1 Medium (fixed). 3 Low (open).**

### M2: online tracking tokens written to the nginx access log (fixed)
`deploy/web/nginx.conf.template`, `map $uri $rms_log_uri`: only `/api/public/qr/…` was redacted. The tracking page calls `GET /api/public/online/track/{token}`, so every poll logged the live token. Anyone with log access could then follow the order's status, first name and ETA. The `/o/` location by itself is fine, because `try_files` rewrites `$uri` to `/online.html` before logging.
Fix: added `"~^/api/public/online/track/[^/]+$" /api/public/online/track/:token;` to the map.
Test: `backend/tests/Security/M13/NginxLogRedactionTest.php` parses the map from the template and applies it to an online tracking path, a QR path, and a non-token store path that must stay unchanged.

### L4: idempotency replay returns the tracking token to anyone holding the key
`backend/app/Modules/Online/OnlineService.php` `place()` / `byKey()`: a replay with the same `(branch, idempotency_key)` returns the first response, tracking token included. The key is client-generated, at least 8 characters of `[A-Za-z0-9_-]`, and only the client should know it. That is acceptable if the frontend uses a random UUID. Suggest a minimum of 16 characters.

### L5: quote opens a real POS order inside a rolled-back transaction
`OnlineService::quote()`: rollback undoes the rows. Side effects outside the tenant transaction (order-number sequences, any broadcasts or logs fired by `OrderActions::open`) are not rolled back. It is throttled to 30/min/IP, so the impact is gaps in numbering at worst. Not verified in detail.

### L6: per-IP public limits share one key behind NAT
`PublicOnlineController::LIMITS`: `order` is 5 per 10 minutes per IP, which can block several real customers on one mobile carrier NAT. The `order-store` cap (120 per 10 minutes per branch) is the real abuse limit. This is availability, not security.

### Checked and OK
- **Public routes** (`backend/bootstrap/app.php`): `api` + `tenant` + `GuardPublicQr:online_ordering`. The licence parameter is reused correctly and the QR error message is unchanged for `qr`. Slug and token have regex limits.
- **Throttles:** each throttle runs before the work. Keys carry the tenant id. Unknown slug, disabled store and inactive branch all give the same 404 (`resolve()`), and a 404 limiter stops enumeration of slugs and tokens.
- **Honeypot:** `website` refuses with a neutral 422 and logs the IP only.
- **Pricing:** `clean()` keeps only ids, qty and notes. Prices come from `PosService::addLines(channel: 'online')`, the delivery fee from the zone, and the minimum and the LKR 100,000 cap are checked on server totals.
- **Never paid:** no public path creates a payment. Staff cancel refuses once a completed payment exists.
- **Tracking token:** 40 random characters, stored as an HMAC (APP_KEY) for lookup plus an `encrypted` cast for replay, with both `$hidden`. The tracking response holds status, ETA, first name, order number and branch only, with no phone or address.
- **Staff routes:** all 9 are inside `module:online_ordering` with `permission:online.*` and `whereUuid`, every method calls `authorizeBranch`, and lookups use `where('branch_id', …)` + `lockForUpdate`.
- **Rider:** must be an active employee of the business, assigned to this branch, on an open delivery order.
- **FOH broadcast:** `online.order.created` sends ids, order number and fulfilment only, with no PII.
- **Frontend `online-public/onlineApi.ts`:** its own `fetch` to the fixed `/api/public/online` base, with the token `encodeURIComponent`-ed. It is the same pattern as the QR page.

### Unverified
- The migration's nullable `orders.opened_by` / `order_status_history.changed_by` and the `orders_opened_by_check` constraint were not read line by line. They are covered only by the passing M13 tests. Dax should confirm.
- Whether the frontend idempotency key is a random UUID (L4) was not checked.
- The staff queue/settings frontend pages were not reviewed.

### Checks run
`php artisan test --filter="M13|Security"`: 125 tests, 125 passed (test DB used alone). `vendor\bin\pint --test`: passed.

## M13c — kiosk (diff `6bd24f7..963e9d0`)

Reviewer: Aegis, 2026-12-25. Diff only. Verdict: **no Critical/High/Medium issues.** Safe to ship after Vera's QA.

### Checked and fine
- **Pairing:** 48-char `Str::random` token, stored only as HMAC-SHA256 (`kiosk|` + app key); `token_hash` is `$hidden`, shown once in the pair response, and left out of audit rows (`Audit::SECRET`). Re-pair rotates the hash under `lockForUpdate`, so the old device gets 401 at once. Disabled kiosk or inactive branch → 401 with no detail.
- **Public routes:** `tenant` middleware runs first, the kiosk is found inside the current tenant DB, branch comes from the kiosk row (never the client). `GuardPublicQr:kiosk` gives the licence gate (423) and the Origin write guard.
- **Throttles:** per kiosk (menu 60/min, quote 30/min, order 10/min) and 20 failed tokens per IP per 10 min; all keys carry the tenant id.
- **Price tampering:** `clean()` whitelists keys; prices come only from `PosService::addLines` on channel `kiosk`; LKR cap reused from online. Money via `Money`/BigDecimal.
- **Idempotency:** `(kiosk_id, idempotency_key)` unique, 16–64 chars `[A-Za-z0-9_-]` in API and DB check; race caught on unique violation. Online carry-over now `min:16`.
- **Auto-cancel:** loops active tenants via `TenantManager::run`, re-checks under row lock, skips paid/part-paid and kitchen-sent orders.
- **Broadcast:** `kiosk.order.created` on `foh` carries ids, number and kiosk id only (no name).
- **Frontend:** setup code is in the URL hash (not sent to servers, not in nginx logs) and removed with `history.replaceState` after reading; stored in `localStorage` on the device only.

### Added tests — `backend/tests/Security/M13/KioskSecurityTest.php`
1. Licence gate: tenant without `kiosk` → 423 `kiosk_not_licensed` on menu and order.
2. Re-pair revokes the old token; disabling the kiosk → 401.
3. Client `price`/`unit_price`/`grand_total` are ignored on quote and place.

### Low (open)
- **L1 — 401 throttle is checked before the token.** A device on the same IP as someone spraying bad tokens gets 429 for up to 10 min. Fix: only apply the IP limit when the token is invalid, or key it on IP + token prefix.
- **L2 — device token lives in `localStorage`.** Any XSS on the kiosk origin can read it. Acceptable for a locked kiosk; keep strict CSP on `/k/` and re-pair if a device is lost.
- **L3 — `on_place` on a held order** marks `kitchen_sent_at` without sending, so the order then never goes to the kitchen automatically and is also skipped by auto-cancel. Kiosk orders are not normally held; set `kitchen_sent_at` only when actually sent.
- **L4 — quotes build and roll back a real order** (same as M13b Low): order-number gaps; bounded by 30 quotes/min per kiosk.
