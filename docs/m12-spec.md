# M12: Customers, staff, finance

Source: `docs/feature-roadmap.md` §M12 (M, N, O); spec §6 customers/staff/reports. First release scope: Sri Lanka, LKR, English UI.
Builds on M8 customers (`Modules/Customers`, `2026_12_21_000001_create_customers_tables`), M10 shifts/cash-up
(`2026_12_22_000001_create_shift_tables`), M8 reports, M11 conventions (uuid, timestampTz, decimal money via BigDecimal, string + CHECK,
composite FKs, history triggers, `RuleViolation`, branch scope). Atlas, 2026-12-25.
One slice at a time: Forge backend → Pixel UI → `php artisan test` + `pint --test` + `npm run lint` + `npm run build` → commit.
Aegis (+ Vera) review the M12 diff at the end; fixes + gap tests in one review commit. No push without Sanka's ok.

## Slices
| Slice | Content | Owner |
|---|---|---|
| a | Customer consent/opt-out, preferences/notes, loyalty (points, tiers, rewards, redemption at POS), feedback & service recovery, segments | Forge, then Pixel |
| b | Employee profiles, rota (shift schedules), clock in/out + timesheets, cashier shift links, staff performance report, payroll CSV export | Forge, then Pixel |
| c | Payment reconciliation, expenses & petty cash, VAT/SSCL tax summaries, accounting CSV export + account mapping, day close / month close | Forge, then Pixel |

Dax reviews each slice's tenant migration (indexes, constraints, history triggers) before Pixel starts.

## Out of scope (M12)
- Accounting connectors (QuickBooks, Xero), payroll integration/calculation (EPF/ETF, salary), SMS/email campaign sending (M14 / R).
  Campaigns in M12 = saved segment + linked promotion + CSV export of opted-in contacts only.
- Biometric/geo attendance, leave management, multi-currency, fiscal-device integration.

## Decisions
1. **Consent:** `customers.marketing_opt_in bool default false`, `opt_in_at`, `opt_out_at`, `consent_source` (pos|qr|admin|import).
   Opt-out is immediate and audited; opted-out customers never appear in campaign exports. Anonymise (M8) clears consent too.
2. **Loyalty:** one programme per business. Earn = floor(paid net total ÷ `earn_per_lkr`) points on order → paid (same hook as stock
   deduction, savepoint-isolated). Points ledger `loyalty_transactions` append-only (earn|redeem|adjust|expire|reverse); balance is a
   projection on the customer. Refund/void of a paid order writes `reverse`. Tiers by rolling 12-month spend, multiplier on earn.
   Redemption at POS: points → LKR discount line (`point_value_lkr`), capped at `max_redeem_percent` of bill; min balance rule.
   Codes: `loyalty_insufficient_points`, `loyalty_redeem_cap`, `loyalty_disabled`, `customer_required`.
3. **Feedback:** `customer_feedback` (order/customer optional, rating 1–5, channel, comment, status open|resolved, recovery action +
   optional goodwill points or voucher). Permission `customers.feedback`.
4. **Segments:** saved filter rules (tier, last visit before/after, spend range, visit count, opt-in) evaluated on read; no materialised table.
5. **Employees:** `employees` 1:1 optional with `users` (staff without login allowed): job title, branch assignments, phone, NIC
   (encrypted cast, masked in API), hourly rate decimal (permission `staff.pay.view`), employment status.
6. **Rota:** `rota_shifts` (employee, branch, starts_at, ends_at, role, published bool). Overlap per employee refused (`rota_overlap`).
7. **Attendance:** `attendance_records` clock_in/clock_out by PIN or by self (user) at branch; manager edits require reason and are audited.
   Timesheet = attendance joined to rota (late, early leave, overtime > scheduled). Open clock-in older than 16h flagged, not auto-closed.
8. **Cashier shifts:** M10 `shifts` get nullable `employee_id`; performance report = per staff: orders, net sales, avg bill, voids/refunds,
   discounts, cash-up variance, hours worked.
9. **Payroll export:** CSV per period (employee, hours regular/overtime, rate, gross estimate). No tax/EPF calculation.
10. **Reconciliation:** per branch per business day per payment method: expected (payments) vs counted (cash-up for cash; entered
    settlement amount for card/bank/other). Variance stored; status open|reconciled.
11. **Expenses / petty cash:** `expense_categories`, `expenses` (branch, date, category, amount, payment source petty_cash|bank|card,
    receipt photo optional, approval over branch threshold). Petty cash float per branch with top-up / payout `cash_movements` ledger;
    cash paid out from a drawer during an open shift also links to that shift so cash-up expected cash is correct.
12. **Tax:** VAT and SSCL summaries come from stored order tax lines (M2/M4 tax engine), never recomputed: per period, per rate, taxable
    base, tax, inclusive/exclusive split, refunds netted. CSV + on-screen. Expense input VAT field captured but not netted in M12.
13. **Accounting export:** account mapping table (sales by category, tax, payment methods, discounts, expenses categories, rounding →
    account code). Export CSV journal per day (balanced debit = credit, check enforced; `export_unbalanced`).
14. **Close:** day close per branch locks that business day (no backdated expenses/reconciliation edits; orders unaffected because they are
    already immutable when paid); requires all shifts closed (`open_shifts_exist`). Month close per business requires every branch-day closed;
    reopen needs `finance.reopen` + reason, audited.

New permissions (PermissionCatalog, seeded to Owner/Manager as noted in each slice): `loyalty.manage`, `loyalty.redeem`,
`customers.feedback`, `customers.campaigns`, `staff.manage`, `staff.pay.view`, `rota.manage`, `attendance.clock`, `attendance.manage`,
`finance.view`, `finance.reconcile`, `expenses.manage`, `expenses.approve`, `finance.close`, `finance.reopen`, `finance.export`.

## a. Customers & loyalty
Migration `2026_12_25_000001_m12a_customers_loyalty.php`: consent columns, `customer_notes`/preferences (allergies, favourite items,
seating, free-text tags), `loyalty_programs`, `loyalty_tiers`, `loyalty_transactions`, `customers.points_balance`, `customer_feedback`,
`customer_segments`. Endpoints under `module:customers`; POS redemption endpoint on the order (adds discount line via existing order
totals path). Tests `tests/Feature/M12/`: earn on paid, reverse on refund, tier multiplier, redeem cap/min, opt-out excluded from export,
anonymise clears, scope/permissions. UI: customer profile tabs (Consent, Notes, Points, Feedback), loyalty settings, POS redeem dialog,
feedback list, segments + export.

### a. API (Forge, 2026-12-25) — all under `/api/v1`, `X-Tenant`, Sanctum; `module:customers` unless noted
Consent keeps the M8 column name `marketing_consent` (= decision 1's `marketing_opt_in`); `opt_in_at`, `opt_out_at`, `consent_source` added.
- `POST /customers` + `marketing_consent`, `consent_source?` (default pos) · `PUT /customers/{id}/consent` `{marketing_consent, consent_source?}` (default admin).
  Customer JSON adds `points_balance`, `loyalty_tier_id`; detail adds `opt_in_at`, `opt_out_at`, `consent_source`. Anonymise clears consent + notes.
- `GET|POST /customers/{id}/notes` `{kind: note|allergy|favourite|seating|tag, body ≤500}` · `DELETE /customers/{id}/notes/{note}` (view / manage).
- `GET /customers/{id}/loyalty?page` → `{points_balance, tier, rolling_spend, transactions[]}` (customers.view).
- `POST /customers/{id}/loyalty/adjust` `{points ±int, reason}` (loyalty.manage, business-level grant) → 201 `{points_balance}`.
- `GET /loyalty/program?business_id` (customers.view) · `PUT /loyalty/program` `{is_enabled, earn_per_lkr, point_value_lkr, max_redeem_percent,
  min_redeem_points, tiers:[{name, min_spend, multiplier 1–10}]}` (loyalty.manage, business-level; tiers replaced).
- POS (`module:pos`, permission `loyalty.redeem`, branch scope): `PUT /branches/{b}/orders/{o}/loyalty-redemption` `{version, points}` (open order,
  replaces any earlier redemption) · `DELETE …/loyalty-redemption` `{version}`. Order JSON adds `loyalty: {points, amount} | null`; the amount is
  inside `discount_total`. Codes: `customer_required`, `loyalty_disabled`, `loyalty_insufficient_points` (details points_balance,
  min_redeem_points), `loyalty_redeem_cap` (details max_value, max_points); changing the customer while points are held → 409 `loyalty_redeemed`.
  Cancel/merge gives held points back.
- Earn on paid: floor((subtotal − discount_total) ÷ earn_per_lkr) × tier multiplier, floored, once per order. Refund reverses pro rata;
  full refund also returns redeemed points.
- `GET /customer-feedback?branch_id&status&customer_id&rating_max&page` · `POST /customer-feedback` `{branch_id, customer_id?, order_id?, rating 1–5,
  channel pos|qr|phone|online|other, comment?}` · `POST /customer-feedback/{id}/resolve` `{recovery_action, goodwill_points?, voucher_code?}`
  (customers.feedback, branch scope; 409 `feedback_resolved`).
- `GET /customer-segments` (view, each with `customer_count`) · `POST` / `PUT /customer-segments/{id}` `{name, promotion_id?, rules:{tier_ids[],
  last_visit_before, last_visit_after, spend_min, spend_max, visits_min, visits_max, opt_in}}` · `DELETE` (customers.campaigns) ·
  `GET /customer-segments/{id}/customers?page` (view) · `GET /customer-segments/{id}/export` CSV, opted-in only (customers.campaigns).
- Permissions: Manager gets all four new codes; Cashier gets `loyalty.redeem`, `customers.feedback`.

## b–c
Detailed at slice start (keep this file short). Decisions above bind them.
