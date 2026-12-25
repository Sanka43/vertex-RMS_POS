# M12 security review (Aegis)

Scope: `git diff 839f1e4..HEAD` (b535457 M12a, f048bd9 M12b, 2875033 M12c), backend only. Date: 2026-12-25.
Verdict: **no High. 1 Medium (fixed). 4 Low (open).**

## Findings

### M1: PIN lockout could be bypassed with parallel requests (fixed)
`app/Modules/Staff/AttendanceController.php` `clock()`: the code ran `RateLimiter::tooManyAttempts` **before** it locked the employee row. A burst of N concurrent guesses all passed the check before any `hit()` landed, so the attempts per window were not capped at `pin_max_attempts`. With 4-digit PINs that matters.
Fix: the code now locks the employee row (`lockForUpdate`) first and runs the limiter check after it. Guesses for one code now run one at a time behind the check. The limiter uses the control-DB cache (`CACHE_STORE=database`, default connection `control`), so a hit stays recorded even when the tenant transaction rolls back.
Test: `tests/Feature/M12/StaffTest.php` "keeps the PIN lockout when the employee code case changes". The existing lockout test still passes. The concurrency itself is **not** covered by a test: Pest runs one process.

### L1: PIN spraying across employee codes
The limiter key is per branch and per code. An attacker can try one common PIN against many codes. Suggest a second per-device/IP limiter on the clock endpoint.

### L2: Lockout window is a fixed 60 s
`RateLimiter::hit($key, 60)`. Suggest backing off further after repeated lockouts.

### L3: Search `ilike` with unescaped `%`/`_`
`EmployeeController::index`. This is a wildcard-only issue, not SQL injection. Low.

### L4: Segment export filename
`SegmentController::export` sanitises the segment name to `[A-Za-z0-9-]`, which is OK. A name made only of non-ASCII characters gives `segment--.csv`. Cosmetic.

## Checked and OK
- **Routes:** every new route has `permission:*` and `whereUuid` (dates/months use `where` regex). Controllers call `authorizeBranch` or business resolution from grants.
- **staff.pay.view:** `present()` nulls `hourly_rate` without pay access. `guardRate` blocks writes. Payroll needs `attendance.manage` + `staff.pay.view` (route + controller).
- **Receipts:** `mimes` + 5 MB limit. Stored on the private `local` disk under `receipts/{tenant}/{branch}/` with a hashed name, so there is no path traversal. Download is scoped by `branch_id` + `finance.view`. The file is deleted if the transaction fails.
- **CSV:** segment, payroll, journal, tax and staff performance all go through `Reports\Csv::cell` (formula prefix `= + - @ \t \r` neutralised, quotes escaped).
- **Loyalty:** `post()` holds the customer row lock and refuses negative balances. Redeem is under the order lock with a `version` check and releases the earlier redemption first, so no double redeem. Changing the customer on a redeemed order is refused (`CustomerService.php:89`). Earn runs once per order. Refund reversal is capped at the balance.
- **Closed periods:** expense create/decide/void and petty cash call `FinanceService::assertOpen` inside the transaction.
- **Append-only:** `loyalty_transactions` and `petty_cash_movements` were added to `TenantProvisioner::APPEND_ONLY`.
- **NIC:** stored encrypted, returned only masked, audit records only `nic_set`/`nic_changed`.

## Unverified
- Frontend diff not reviewed. FinanceService journal/close logic and FeedbackController were read only at a skim level.
- Append-only grants on existing tenants depend on `rms:tenant:migrate`/provision re-applying grants. Not checked on a live tenant.

## Checks run
`php artisan test --filter="M12|Security"`: the first run failed with missing control tables (shared test DB). Rerun: 130 passed, 0 failed (131 total). `vendor\bin\pint --test`: passed.
