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
