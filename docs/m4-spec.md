# M4 Spec: POS, Orders, Bills, Payments, Refunds, Receipts

Status: ready to build. Scope: first release (spec §17.1): Sri Lanka, LKR, English UI. Dine-in and takeaway only; cash and card (card machine, manual reference) only.
Builds on M2/M3 patterns: `ApiResponse` envelope, `Access::authorizeBranch` / `branchIds`, `Audit::created` / `saveWithTrail`, `permission:` middleware, `whereUuid`, UUIDv7 ids, `timestampsTz`, money as M3 D2 (`numeric(12,2)`, JSON string `"1250.00"`).

## 1. Decisions

| # | Decision |
|---|---|
| D1 | Money follows M3 D2: `numeric(12,2)` in the DB, 2-decimal strings in JSON, computed in PHP with `brick/math` `BigDecimal` (or bcmath), **never floats**. Rounding: HALF_UP to 2 decimals, per line, per tax row. Currency is the branch currency (`LKR`). |
| D2 | One order = one bill. No split bills in M4. **Split payments** (several payments, mixed cash/card, on one bill) are supported. |
| D3 | Order lifecycle: `open` → `billed` → `paid` → (`refunded` or `partially_refunded`). `open` or `billed` → `cancelled` (reason required). Only `open` orders accept line changes. `billed` → `open` again with **reopen** (reason required, only while no payment exists); it voids the bill. |
| D4 | Order lines are **immutable snapshots**: name, SKU, variant name, unit price (effective branch price, M3 "Effective price"), modifier names/prices, tax profile ids. A line is never edited or deleted; quantity changes = void the line (reason) and add a new one. Voided lines stay with `voided_at`, `void_reason`, `voided_by`. |
| D5 | Order number: per branch per business day, `YYYYMMDD-NNNN` (e.g. `20261207-0042`), from a `branch_order_sequences(branch_id, business_date, last_number)` row locked with `SELECT … FOR UPDATE`. Business date = the date in the branch timezone at creation (no day-close in M4). Bill number: same scheme with prefix `B`, separate sequence column. Payment and refund numbers are not shown to users; their UUID is the reference. |
| D6 | Tax is calculated when the bill is issued, from the branch's **active** `branch_tax_profiles` linked to each item (M3 D10), and snapshotted into `bill_taxes` / `bill_lines`. Calculation order (configurable, see D7): (1) line net = unit price × qty + modifiers, minus line share of order discount; (2) **service charge** profiles (`tax_type = service_charge`) on the discounted subtotal, dine-in only; (3) **tax** profiles on (discounted subtotal + service charge), each tax on the same base (not compounding). Inclusive profiles: the tax is extracted from the price (`price × rate / (100 + rate)`) and not added to the total. |
| D7 | The service-charge-before-tax order is a **default, not a law**: an accountant must confirm (decisions.md "Tax"). It sits behind `config('rms.tax.service_charge_taxable', true)`; one tax calculator class (`App\Modules\Pos\TaxCalculator`) owns all of D6 so the rule changes in one place. Not blocking M4. |
| D8 | Discounts: one order-level discount (percent 0–100 or fixed amount ≤ subtotal) and optional line discounts (same two types). Reason required. Discount amount is spread over lines pro rata (rounding remainder on the largest line) before tax. Above **10%** of subtotal (config `rms.pos.discount_approval_percent`) the user needs `pos.discount.approve`; otherwise `pos.discount`. No manager PIN override in M4 (the acting user must hold it). |
| D9 | Issuing a bill freezes the order: totals, taxes, lines. The bill is `issued` → `paid` (balance 0) or `void` (on reopen/cancel). Bills are never edited. |
| D10 | Payments: method `cash` or `card`. Card needs `reference` (last 4 digits or slip no., 1–40 chars), no gateway. Cash may exceed the balance; the server records `tendered` and `change_due`, and the payment `amount` is the amount applied (≤ balance). Card amount must be ≤ balance. Payment allowed only on an `issued` bill. When balance reaches 0 the bill becomes `paid`, the order `paid`, and the table is freed. |
| D11 | A payment is never deleted or edited. A wrong payment before the bill is paid can be **voided** (reason, `pos.payment.void`), restoring the balance. After the bill is paid, money goes back only through a refund. |
| D12 | Refunds: on a `paid` order, partial or full, with a reason (required, 3–255 chars). Refund lines name bill lines and quantities (line refund) or just an amount (amount refund). Total refunds can never exceed the amount paid. Method: `cash` or `card` (card needs a reference). Refunds need `pos.refund`. Order becomes `partially_refunded` or `refunded` (refunded total = paid total). No stock return in M4 (M7). |
| D13 | Tables: creating a dine-in order requires a table that is `available` (or `occupied` by that order's own merge — not in M4; so: `available` only) and sets it `occupied`. Paid or cancelled → `available`. `reserved` and `out_of_service` → 422. One open order per table in M4 (no merge/split/move-table; move-table is in: `PATCH order` with `table_id` while `open`). |
| D14 | Takeaway orders have no table; optional `customer_name` (60) and `customer_phone` (20) as free text (customer records are M8). |
| D15 | Concurrency: every state change locks the order row (`lockForUpdate`) inside one tenant transaction. Clients send `version` (int, incremented on every change) on writes to an order; mismatch → 409 `order_version_conflict`. |
| D16 | Idempotency: `POST` order, payment and refund accept header `Idempotency-Key` (uuid). Same key + same user within 24h returns the first response. Stored in `idempotency_keys`. (Needed later by M6 offline sync; cheap now.) |
| D17 | Receipts: `GET` returns structured JSON (business, branch, bill, lines, taxes, payments, refunds). The frontend renders an 80 mm print layout and calls `window.print()`. No PDF, no ESC/POS, no email. Reprints are counted (`print_count`) and audited. |
| D18 | Audit: every create, line add/void, discount, bill issue, reopen, cancel, payment, payment void, refund, table change and reprint writes `Audit` with `branch_id`. Status changes also go to `order_status_history`. |
| D19 | No `DELETE` endpoints. Everything is cancelled or voided with a reason. |
| D20 | Kitchen: lines get `kitchen_status` (`pending` default) now so M5 needs no migration, but M4 has no KDS endpoints, no sending to kitchen and no Reverb. Kitchen role only reads orders. |
| D21 | Out for M6: offline orders, sync. Out for M8: customers, reports (only a simple day list here). |
| D22 | (Dax, schema) Integrity is in the DB: composite FKs `(branch_id, business_id)`→branches, `(table_id, branch_id)`→dining_tables (new unique `(id, branch_id)` on `dining_tables`), `(order_id, branch_id)`→orders, `(bill_id, order_id)`→bills, so a bill/payment/refund can never point at another branch's or another order's rows. Partial uniques: one `open`/`billed` order per table, one non-`void` bill per order. No cascading deletes. |
| D23 | (Dax) Immutability: `order_line_modifiers`, `order_status_history`, `bill_lines`, `bill_taxes`, `refunds`, `refund_lines` are append-only (statement trigger `forbid_history_change` + runtime role has UPDATE/DELETE revoked). `orders`, `order_lines`, `bills`, `payments` reject DELETE/TRUNCATE; row triggers freeze snapshot columns: order line snapshot (item/variant/price/qty/modifiers_total/line_subtotal/tax_profile_ids/added_by) — only line discount, note, `kitchen_status` and void columns may change, and a void cannot be undone; bill totals/number/issuer frozen (only status, paid_total, balance_due, print_count, void columns change; a `void` bill is fully frozen); payments: only `completed`→`void` fields change. CHECKs: `paid_total + balance_due = grand_total`, `refunded_total ≤ paid_total`, card needs reference and no tendered, cash `change_due = tendered − amount`, cancel/void need reason. |
| D24 | (Dax) `refund_lines` carries `bill_id` (server-filled) so the DB enforces that the bill line is on the refund's bill. Order lines use `line_discount_amount numeric(12,2) default 0` for the computed line discount. Payments/refunds/history/bill lines get a UUIDv7 `id`; immutable rows have `created_at` only. `kitchen_status` CHECK: `pending, sent, preparing, ready, served, cancelled` (M5 may widen it). |
| D25 | (Dax) `idempotency_keys` adds `request_hash char(64)` (sha256 of the canonical body) to detect 409 `idempotency_key_reused`; indexed on `created_at` for the 24h purge. |
| D26 | (Dax) `businesses` already had `registration_number`; M4 adds nullable `tax_number varchar(30)`. Receipt maps them to `registration_no` / `tax_no` (supersedes "no M4 migration for them" in §5.5). |

## 2. Schema (tenant database)

All tables: `id uuid pk` (UUIDv7), `created_at`, `updated_at` timestamptz unless noted. Money `numeric(12,2)` with CHECK `>= 0`. FK columns indexed. Every table with `branch_id` also has `business_id` (filled by the server) for scoping, following M3 D18 composite-FK style.

### branch_order_sequences
`branch_id fk`, `business_date date`, `last_order_number int default 0`, `last_bill_number int default 0`. PK `(branch_id, business_date)`. No id/timestamps.

### orders
| Field | Type | Rules |
|---|---|---|
| business_id, branch_id | uuid fk | required |
| order_number | varchar(20) | unique `(branch_id, order_number)` |
| business_date | date | |
| order_type | varchar(10) | CHECK `dine_in`/`takeaway` |
| table_id | uuid fk dining_tables | nullable; required iff dine_in (CHECK) |
| customer_name / customer_phone | varchar(60)/(20) | nullable |
| guest_count | smallint | nullable, 1–99 |
| status | varchar(20) | CHECK `open`,`billed`,`paid`,`partially_refunded`,`refunded`,`cancelled` |
| subtotal, discount_total, service_charge_total, tax_total, grand_total, paid_total, refunded_total | numeric(12,2) | default 0; recalculated server-side, never sent by clients |
| discount_type | varchar(10) | nullable, `percent`/`fixed` |
| discount_value | numeric(12,2) | nullable |
| discount_reason | varchar(255) | nullable |
| note | varchar(255) | nullable |
| currency_code | char(3) | from branch |
| version | int | default 1 |
| opened_by, closed_by, cancelled_by | uuid fk users | nullable except opened_by |
| cancel_reason | varchar(255) | nullable |
| opened_at, closed_at, cancelled_at | timestamptz | |

Partial unique index: one `open` or `billed` order per `table_id`.

### order_lines
| Field | Type | Rules |
|---|---|---|
| order_id | uuid fk | |
| menu_item_id, item_variant_id | uuid fk | kept for reporting |
| item_name, variant_name | varchar(150)/(60) | snapshot |
| sku | varchar(40) | snapshot, nullable |
| quantity | numeric(8,3) | > 0, ≤ 999 (decimal for future weighed items; POS sends integers) |
| unit_price | numeric(12,2) | snapshot of effective branch price |
| modifiers_total | numeric(12,2) | sum of modifier price × qty per unit |
| line_discount_type/value/amount | | nullable / numeric |
| discount_reason | varchar(255) | nullable |
| line_subtotal | numeric(12,2) | `(unit_price + modifiers_total) × quantity` |
| tax_profile_ids | jsonb | snapshot at add time; tax amounts are computed at bill issue |
| note | varchar(255) | e.g. "no onion" |
| kitchen_status | varchar(20) | default `pending` (M5) |
| voided_at, voided_by, void_reason | | nullable |
| added_by | uuid fk users | |

### order_line_modifiers
`order_line_id fk`, `modifier_option_id fk`, `group_name`, `option_name` (snapshots), `price_delta numeric(12,2)`, `quantity smallint default 1`. `created_at` only.

### order_status_history
`order_id`, `from_status` (nullable), `to_status`, `reason` (nullable), `changed_by`, `changed_at`. Append-only (same DB trigger as `audit_logs`).

### bills
| Field | Type | Rules |
|---|---|---|
| business_id, branch_id, order_id | uuid fk | |
| bill_number | varchar(20) | `B` + date + seq, unique per branch |
| status | varchar(10) | `issued`,`paid`,`void` |
| subtotal, discount_total, service_charge_total, tax_total, grand_total, paid_total, balance_due | numeric(12,2) | frozen at issue (paid_total/balance_due update) |
| tax_inclusive_total | numeric(12,2) | tax already inside prices, shown on receipt |
| print_count | int | default 0 |
| issued_by, issued_at, voided_by, voided_at, void_reason | | |

Partial unique: one non-void bill per order.

### bill_lines
Snapshot copy at issue: `bill_id`, `order_line_id`, `description` (item + variant + modifiers text), `quantity`, `unit_price`, `discount_amount`, `net_amount`, `service_charge_amount`, `tax_amount`, `total_amount`. Immutable (no updates; trigger).

### bill_taxes
`bill_id`, `tax_profile_id`, `tax_name`, `tax_type` (`tax`/`service_charge`), `rate numeric(9,4)`, `is_inclusive`, `taxable_amount`, `tax_amount`. Immutable.

### payments
| Field | Type | Rules |
|---|---|---|
| business_id, branch_id, order_id, bill_id | uuid fk | |
| method | varchar(10) | `cash`/`card` |
| amount | numeric(12,2) | > 0, applied to bill |
| tendered, change_due | numeric(12,2) | cash only; tendered ≥ amount |
| reference | varchar(40) | required for card |
| status | varchar(10) | `completed`/`void` |
| received_by, received_at, voided_by, voided_at, void_reason | | |

### refunds
`business_id`, `branch_id`, `order_id`, `bill_id`, `amount numeric(12,2) > 0`, `method`, `reference` (card), `reason varchar(255)`, `refunded_by`, `refunded_at`. Immutable.

### refund_lines
`refund_id`, `bill_id` (D24), `bill_line_id`, `quantity`, `amount`. Sum of refunded qty per bill line ≤ billed qty.

### idempotency_keys
`key uuid`, `user_id`, `route varchar(100)`, `request_hash char(64)` (D25), `response_status smallint`, `response_body jsonb`, `created_at`. PK `(user_id, key)`. Purge rows older than 24h with a scheduled command.

## 3. Permissions

New module `pos` in `PermissionCatalog::PERMISSIONS`:

| Code | Description |
|---|---|
| `orders.view` | See orders and bills of the branch |
| `orders.manage` | Create orders, add/void lines, issue bills, move table |
| `orders.cancel` | Cancel orders and reopen bills |
| `pos.discount` | Discounts up to the approval limit |
| `pos.discount.approve` | Discounts above the limit |
| `payments.take` | Take payments |
| `pos.payment.void` | Void a payment before the bill is paid |
| `pos.refund` | Refund paid orders |
| `receipts.reprint` | Reprint a receipt after the first print |

| Role | orders.view | orders.manage | orders.cancel | pos.discount | pos.discount.approve | payments.take | pos.payment.void | pos.refund | receipts.reprint |
|---|---|---|---|---|---|---|---|---|---|
| Owner | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ |
| Manager (branch-scoped) | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ |
| Cashier | ✓ | ✓ | | ✓ | | ✓ | | | |
| Kitchen | ✓ | | | | | | | | |

Voiding a line on an `open` order needs `orders.manage`; voiding a line that another user added more than 5 minutes ago needs `orders.cancel` (config `rms.pos.line_void_grace_minutes`). All checks are branch-scoped with `authorizeBranch`.

## 4. Scoping rules

- Every route is under `/branches/{branch}/…`; `authorizeBranch(user, code, branch)` first, then the order/bill/payment is loaded **through the branch** (`$branch->orders()->findOrFail`); a mismatch is 404.
- Ids in bodies (`table_id`, `item_variant_id`, `modifier_option_ids`, `bill_line_id`) from another branch/business → 422 `validation_failed`, never 403.
- Menu lines use the branch menu (M3 §5.5): unavailable, archived or inactive → 422 `item_unavailable`.

## 5. API contract

Base `/api/v1`, inside `tenant` + `auth:sanctum` + `module:foundation`. Envelope as M2/M3. Lists: 50 per page, `meta.total`, `meta.page`, `meta.per_page`. Rule errors: 422 `{ "error": { "code": "<rule_code>" } }`. Writes that change an order take `version` in the body.

### 5.1 Orders

| Method | Path | Permission |
|---|---|---|
| GET | `/branches/{branch}/orders?status=&order_type=&business_date=&table_id=&search=&page=` | orders.view |
| GET | `/branches/{branch}/orders/{order}` | orders.view |
| POST | `/branches/{branch}/orders` | orders.manage |
| PATCH | `/branches/{branch}/orders/{order}` | orders.manage |
| POST | `/branches/{branch}/orders/{order}/lines` | orders.manage |
| POST | `/branches/{branch}/orders/{order}/lines/{line}/void` | orders.manage (+ §3 grace rule) |
| PUT | `/branches/{branch}/orders/{order}/discount` | pos.discount (+ approve above limit) |
| PUT | `/branches/{branch}/orders/{order}/lines/{line}/discount` | pos.discount (+ approve) |
| POST | `/branches/{branch}/orders/{order}/cancel` | orders.cancel |

`business_date` defaults to today in the branch timezone; `status` accepts a comma list.

POST order:
```json
{ "order_type": "dine_in", "table_id": "uuid", "guest_count": 2, "note": null,
  "customer_name": null, "customer_phone": null,
  "lines": [ { "item_variant_id": "uuid", "quantity": 2, "modifier_option_ids": ["uuid"], "note": "no onion" } ] }
```
Validation: `order_type required|in:dine_in,takeaway`; `table_id required_if:order_type,dine_in|prohibited_if:order_type,takeaway|uuid`; `guest_count nullable|integer|between:1,99`; `lines sometimes|array|max:100`; `lines.*.item_variant_id required|uuid`; `lines.*.quantity required|integer|between:1,999`; `lines.*.modifier_option_ids array|max:20`, each `uuid|distinct`; `lines.*.note nullable|max:255`. Modifier min/max per group (M3 D9) checked → 422 `modifier_selection_invalid`.

PATCH order (only `open`): `{ "version": 3, "table_id": "uuid", "guest_count": 4, "note": "…", "customer_name": "…", "customer_phone": "…" }`. Changing `table_id` frees the old table and occupies the new one.

POST lines: `{ "version": 3, "lines": [ …same as above… ] }`. Line void: `{ "version": 4, "reason": "Customer changed mind" }` (`reason required|string|min:3|max:255`).

Order discount: `{ "version": 4, "type": "percent", "value": "10", "reason": "Regular guest" }`. `type nullable|in:percent,fixed` (null removes the discount); `value required_with:type|numeric|min:0|decimal:0,2` (percent ≤ 100, fixed ≤ subtotal); `reason required_with:type|min:3|max:255`. Line discount: same body.

Cancel: `{ "version": 5, "reason": "Walked out" }`. Allowed on `open`, or `billed` with no completed payment (voids the bill).

Order object (GET one; list rows omit `lines`, `bill`, `payments`, `refunds`):
```json
{
  "id": "uuid", "branch_id": "uuid", "order_number": "20261207-0042", "business_date": "2026-12-07",
  "order_type": "dine_in", "table": { "id": "uuid", "code": "T4" }, "guest_count": 2,
  "customer_name": null, "customer_phone": null, "note": null,
  "status": "open", "version": 3, "currency_code": "LKR",
  "subtotal": "2900.00", "discount_total": "0.00", "service_charge_total": "0.00",
  "tax_total": "0.00", "grand_total": "2900.00", "paid_total": "0.00", "refunded_total": "0.00",
  "discount": null,
  "lines": [
    { "id": "uuid", "item_variant_id": "uuid", "item_name": "Chicken Kottu", "variant_name": "Regular",
      "sku": "KOT-CHK", "quantity": "2.000", "unit_price": "1250.00", "modifiers_total": "200.00",
      "modifiers": [ { "group_name": "Extras", "option_name": "Egg", "price_delta": "200.00", "quantity": 1 } ],
      "line_subtotal": "2900.00", "discount": null, "discount_amount": "0.00",
      "note": "no onion", "kitchen_status": "pending",
      "voided_at": null, "void_reason": null, "added_by": { "id": "uuid", "name": "Nimal" } }
  ],
  "bill": null, "payments": [], "refunds": [],
  "opened_by": { "id": "uuid", "name": "Nimal" }, "opened_at": "2026-12-07T19:02:11+05:30",
  "closed_at": null, "cancelled_at": null, "cancel_reason": null
}
```
While `open`, `tax_total` and `service_charge_total` are an **estimate** from the same calculator (flag `"totals_are_estimate": true`); the bill freezes the real values.

### 5.2 Bills

| Method | Path | Permission |
|---|---|---|
| POST | `/branches/{branch}/orders/{order}/bill` | orders.manage |
| POST | `/branches/{branch}/orders/{order}/reopen` | orders.cancel |
| GET | `/branches/{branch}/bills/{bill}` | orders.view |

Issue bill: `{ "version": 6 }`. Needs ≥ 1 non-voided line. Response 201, the bill object:
```json
{
  "id": "uuid", "order_id": "uuid", "bill_number": "B20261207-0031", "status": "issued",
  "subtotal": "2900.00", "discount_total": "290.00", "service_charge_total": "261.00",
  "tax_total": "516.78", "tax_inclusive_total": "0.00", "grand_total": "3387.78",
  "paid_total": "0.00", "balance_due": "3387.78",
  "lines": [ { "id": "uuid", "order_line_id": "uuid", "description": "Chicken Kottu (Regular) + Egg",
               "quantity": "2.000", "unit_price": "1450.00", "discount_amount": "290.00",
               "net_amount": "2610.00", "service_charge_amount": "261.00", "tax_amount": "516.78",
               "total_amount": "3387.78" } ],
  "taxes": [ { "tax_profile_id": "uuid", "tax_name": "Service charge", "tax_type": "service_charge", "rate": "10.0000", "is_inclusive": false, "taxable_amount": "2610.00", "tax_amount": "261.00" },
             { "tax_profile_id": "uuid", "tax_name": "VAT", "tax_type": "tax", "rate": "18.0000", "is_inclusive": false, "taxable_amount": "2871.00", "tax_amount": "516.78" } ],
  "issued_by": { "id": "uuid", "name": "Nimal" }, "issued_at": "…", "print_count": 0
}
```
(Example numbers use sample rates; real rates come from the branch's tax profiles.)

Reopen: `{ "version": 7, "reason": "Added dessert" }`. Bill → `void`, order → `open`.

### 5.3 Payments

| Method | Path | Permission |
|---|---|---|
| POST | `/branches/{branch}/bills/{bill}/payments` | payments.take |
| POST | `/branches/{branch}/payments/{payment}/void` | pos.payment.void |

Take payment (one call can carry several payments, for split tender; applied in order, one transaction):
```json
{ "version": 7, "payments": [
  { "method": "card", "amount": "2000.00", "reference": "4821" },
  { "method": "cash", "amount": "1387.78", "tendered": "1500.00" }
] }
```
Validation: `payments required|array|min:1|max:10`; `method required|in:cash,card`; `amount required|numeric|gt:0|decimal:0,2`; `reference required_if:method,card|string|between:1,40`; `tendered prohibited_unless:method,cash|nullable|numeric|gte:amount`. Sum of amounts ≤ `balance_due` → else 422 `payment_exceeds_balance`.
Response 201: `{ "bill": {…status, paid_total, balance_due…}, "payments": [ { "id", "method", "amount", "tendered", "change_due", "reference", "status", "received_by", "received_at" } ], "order_status": "paid" }`.

Void payment: `{ "reason": "Wrong amount keyed" }`. Bill must not be `paid` → else 422 `bill_already_paid`.

### 5.4 Refunds

| Method | Path | Permission |
|---|---|---|
| POST | `/branches/{branch}/orders/{order}/refunds` | pos.refund |
| GET | `/branches/{branch}/orders/{order}/refunds` | orders.view |

```json
{ "method": "cash", "reference": null, "reason": "Cold food",
  "lines": [ { "bill_line_id": "uuid", "quantity": 1 } ] }
```
or amount-only: `{ "method": "card", "reference": "4821", "reason": "Overcharged", "amount": "500.00" }`.
Validation: `reason required|min:3|max:255`; `method required|in:cash,card`; `reference required_if:method,card`; exactly one of `lines` (`array|min:1`, `bill_line_id` of this bill, `quantity integer|min:1`) or `amount` (`numeric|gt:0|decimal:0,2`). Line refund amount = line `total_amount` / billed qty × qty, rounded HALF_UP. Response 201: `{ "refund": { "id", "amount", "method", "reference", "reason", "lines": […], "refunded_by", "refunded_at" }, "order_status": "partially_refunded", "refunded_total": "1693.89" }`.

### 5.5 Receipts

| Method | Path | Permission |
|---|---|---|
| GET | `/branches/{branch}/bills/{bill}/receipt` | orders.view |
| POST | `/branches/{branch}/bills/{bill}/receipt/printed` | orders.view for the 1st print; receipts.reprint after |

Receipt data:
```json
{
  "business": { "name": "Lanka Bites (Pvt) Ltd", "registration_no": null, "tax_no": null },
  "branch": { "name": "Colombo 03", "address": "…", "phone": "…" },
  "bill": { "bill_number": "B20261207-0031", "order_number": "20261207-0042", "order_type": "dine_in",
            "table_code": "T4", "issued_at": "…", "cashier": "Nimal", "print_count": 1, "is_copy": true },
  "lines": [ { "description": "…", "quantity": "2", "unit_price": "1450.00", "total": "2900.00" } ],
  "totals": { "subtotal": "2900.00", "discount_total": "290.00", "service_charge_total": "261.00",
              "tax_total": "516.78", "tax_inclusive_total": "0.00", "grand_total": "3387.78" },
  "taxes": [ { "name": "VAT 18%", "amount": "516.78" } ],
  "payments": [ { "method": "card", "amount": "2000.00", "reference": "****4821" },
                { "method": "cash", "amount": "1387.78", "tendered": "1500.00", "change_due": "112.22" } ],
  "refunds": [],
  "currency_code": "LKR", "footer": "Thank you!"
}
```
`is_copy` is true when `print_count ≥ 1` before this print. Card references are masked to the last 4 characters. `printed` returns `{ "print_count": 2 }` and audits reprints. Business `registration_no`/`tax_no` are read if those columns exist on `businesses`, otherwise null (`tax_number` added in M4, see D26).

### 5.6 POS helpers (read-only)

| Method | Path | Permission |
|---|---|---|
| GET | `/branches/{branch}/pos/tables` | orders.view |

Returns floors with tables and, per table, `status` and `open_order: { id, order_number, grand_total, opened_at } | null`. Menu comes from M3 `GET /branches/{branch}/menu`.

### 5.7 422 rule codes

| Code | When |
|---|---|
| `validation_failed` | Field validation (with `details`) |
| `order_not_open` | Line add/void, discount or PATCH on a non-`open` order |
| `order_not_billable` | Bill on an order with no live lines or not `open` |
| `order_not_cancellable` | Cancel on paid/refunded/cancelled, or billed with payments |
| `bill_not_reopenable` | Reopen with completed payments or bill not `issued` |
| `table_unavailable` | Table `reserved`, `out_of_service`, archived, or already has an open order |
| `item_unavailable` | Variant/item unavailable, inactive or archived at this branch |
| `modifier_selection_invalid` | Modifier min/max broken or option not linked to the item |
| `discount_exceeds_limit` | Percent > 100 or fixed > subtotal (and 403 `forbidden` when above approval limit without `pos.discount.approve`) |
| `line_already_voided` | Void on a voided line |
| `bill_not_payable` | Payment on a `paid` or `void` bill |
| `bill_void` | Receipt print on a void bill (N1) |
| `payment_exceeds_balance` | Sum of payments > balance, or card amount > balance |
| `tendered_too_low` | Cash `tendered` < `amount` |
| `payment_already_void` | Void on a voided payment |
| `bill_already_paid` | Payment void after the bill is paid |
| `order_not_refundable` | Refund on an order not `paid`/`partially_refunded` |
| `refund_exceeds_paid` | Refund total > paid − already refunded |
| `refund_quantity_exceeded` | Line qty > billed − already refunded |
| `amount_too_large` | A line subtotal (qty × (price + modifiers)) or an order total would exceed 9,999,999,999.99, the numeric(12,2) limit |
| `no_tax_profiles` | Never raised: missing tax links mean zero tax (logged, not blocked) |

Other statuses: 409 `order_version_conflict`; 409 `idempotency_key_reused` (same key, different body).

## 6. Tests required (minimum)

1. Cashier: create dine-in order → table `occupied`; add lines; bill; split pay card+cash with change → order `paid`, table `available`.
2. Snapshot: change menu price after adding a line; the line and bill keep the old price.
3. Tax: service charge + exclusive VAT, inclusive VAT, item with no tax links, discount before tax; totals match hand-calculated values to the cent.
4. Order numbers: sequential per branch per day; two parallel creates never duplicate; new day restarts at 0001.
5. Cashier: 403 on refund, payment void, cancel, discount above 10%; Kitchen: 403 on every write, 200 on reads.
6. Branch manager: 404/403 on another branch's orders.
7. Refunds: partial line refund, then amount refund, then over-refund → 422 `refund_exceeds_paid`.
8. Reopen billed order without payments; reopen with payment → 422.
9. Version conflict → 409; same `Idempotency-Key` twice → one order.
10. Every write produces an audit row; `bill_lines`, `bill_taxes`, `refunds`, `order_status_history` reject UPDATE/DELETE.

## 7. Out of scope (M4)

KDS screens, sending to kitchen, Reverb (M5). Offline POS and sync (M6). Stock deduction and refund restock (M7). Customer records, loyalty, reports and dashboard beyond the order list (M8). Split bills, merge/split tables, delivery, online/QR/kiosk, payment gateways, card terminals integration, multi-currency, tips, day-close/shift cash-up, manager PIN override, PDF/email/thermal ESC/POS printing, held/parked orders beyond `open`.

## 8. Open questions (defaults chosen)

| # | Question | Default used |
|---|---|---|
| Q1 | Is service charge taxed (VAT on top of SC), and what is the order of VAT and SSCL? | SC first, then each tax on (net + SC), non-compounding; configurable (D6, D7). Accountant to confirm. |
| Q2 | Service charge on takeaway? | Dine-in only. |
| Q3 | Discount approval threshold? | 10% of subtotal, config. |
| Q4 | Business day cut-off after midnight? | Calendar date in branch timezone; day-close is later. |
| Q5 | Does the receipt need the business VAT number / legal wording for a tax invoice? | Show registration/tax no. when present; no "Tax Invoice" wording until confirmed. |
| Q6 | Cashier refunds? | No: managers and owner only. |

## 9. Implementation notes (M4 step 3, backend)

Where the build settles something the sections above leave open, or differs from them:

| # | Note |
|---|---|
| N1 | New rule code `bill_void` (422): `POST …/receipt/printed` on a void bill. The DB freezes void bills, so the print count cannot change. |
| N2 | Cash without `tendered` stores `tendered = amount`, `change_due = 0.00`. Cash `tendered < amount` returns the rule code `tendered_too_low`, not a `gte` validation error. Card rows keep `tendered` and `change_due` null. |
| N3 | `Idempotency-Key` is accepted on `POST orders`, `POST bills/{bill}/payments` and `POST orders/{order}/refunds`. It must be a UUID (otherwise 422). Only successful (2xx) responses are stored, so a request that failed can be retried with the same key. A replay carries the header `Idempotent-Replayed: true`. `rms:idempotency:purge` runs hourly and deletes keys older than 24 h. |
| N4 | Service charge applies only to items linked to an active service-charge profile at the branch (D6). The demo links only VAT, so demo orders show no service charge until one is linked. |
| N5 | Line void grace (§3): voiding a line someone else added more than `rms.pos.line_void_grace_minutes` (5) ago needs `orders.cancel`. |
| N6 | Response shapes not given above: reopen and cancel return the order object. Payment void returns `{ payment, bill }`. The `refunds` list returns refund objects. |
| N7 | The receipt adds `bill.status`. An inclusive tax is named with `(incl.)`, e.g. `VAT 18% (incl.)`. Receipt line `total` = unit price × qty, before discounts. |
| N8 | A refund that works out to 0.00 returns `refund_exceeds_paid`. A request that sends both `lines` and `amount` returns `validation_failed`. |
| N9 | Payments also take the order `version` (as in the §5.3 example) and return 409 on mismatch. Payment void and refunds take no version; they lock the order row instead. |

**N10 — `refunded_quantity` on bill lines.** Every bill line in order and bill responses carries `refunded_quantity` (sum of `refund_lines.quantity` for that line, decimal string scale 3, `"0.000"` when none). It is loaded with one grouped query per bill (no N+1). Amount-only refunds don't change it.
