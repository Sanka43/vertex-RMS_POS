# M7 — Basic inventory + stock deduction on sale (spec §6.9, limited by §17.1; §6.10–6.11 out of scope)

Scope (first release): per-branch stock items with a base unit, a simple "quantity per sale" link from menu items, automatic deduction when an order is paid, reversal on refund/cancel, manual adjustments with reason, low-stock alerts. Ledger + balance projection as in §6.9 (`stock_movements` is append-only, `stock_balances` is the projection, both updated in one transaction).

**Out of scope (later):** recipes, sub-recipes, food costing, wastage percentages (§6.10); suppliers, purchase orders, goods receipts (§6.11); batches/expiry, serial tracking; stock transfers between branches; stock counts; unit conversions; multiple locations per branch (one implicit location per branch); stock reservation; offline stock allowance (the offline POS never blocks a sale on stock).

## Decisions (Quill, to confirm in `docs/decisions.md`)
1. **Tracking level:** per branch, one location per branch. `inventory_locations` is not built; `stock_balances` is keyed by `(inventory_item_id, branch_id)`.
2. **Deduction point:** when the order becomes `paid` (all bills settled), not when billed. A bill can still be voided/reopened, so billing is not a final sale. Offline-synced cash orders deduct when the sync handler pays them.
3. **Negative stock is allowed.** A sale is never refused for lack of stock (restaurants sell before they count). The balance may go below zero and shows as low stock.
4. **Link model:** `menu_item_stock_links (menu_item_id, inventory_item_id, quantity_per_sale)` — a flat list per menu item (e.g. Cola 500ml → 1 bottle; Fried Rice → 0.25 kg rice). Same link applies in every branch. Modifiers do not deduct in M7.
5. **Reversal:** a refund restocks only if the refunder ticks `restock` per line (default off, since cooked food cannot go back on the shelf). A whole-order cancel of a paid order restocks all lines automatically. Voiding a line before payment never touches stock (nothing was deducted yet).
6. **Units:** each item has one base unit from `units_of_measure` (seeded: pcs, kg, g, l, ml, bottle, pack). Quantities are decimal (`Brick\BigDecimal`, scale 3), never float.

## Backend (Forge, Dax for migrations) — `app/Modules/Inventory/`
Module code `inventory` (add to licensing/module entitlement; route group `module:inventory`).

Tenant migrations (§6.9, reduced):
- `units_of_measure` (id uuid, business_id, name, abbreviation, unit_type weight|volume|count; unique abbreviation per business).
- `inventory_categories` (id, business_id, name, parent_id nullable).
- `inventory_items` (id, business_id, item_code unique, name, category_id nullable, base_unit_id, minimum_stock decimal(14,3) default 0, status active|inactive).
- `inventory_item_branch_settings` (inventory_item_id, branch_id, reorder_level decimal, reorder_quantity decimal nullable; PK both). `reorder_level` is the low-stock threshold for that branch; when absent, fall back to `minimum_stock`.
- `stock_balances` (inventory_item_id, branch_id, quantity_on_hand decimal(14,3), updated_at; PK both).
- `stock_movements` (id, inventory_item_id, branch_id, movement_type, quantity signed decimal(14,3), reference_type, reference_id, reason nullable, created_by, created_at). Types: `sale`, `sale_reversal`, `adjustment`, `opening`. Append-only: no update/delete route, model blocks `update`/`delete`.
- `stock_adjustments` (id, branch_id, adjustment_number, reason, status posted, created_by, created_at) and `stock_adjustment_items` (adjustment_id, inventory_item_id, quantity_before, quantity_after).
- `menu_item_stock_links` (menu_item_id, inventory_item_id, quantity_per_sale decimal(14,3) > 0; PK both).
- `inventory_sale_applications` (order_id PK, branch_id, applied_at, reversed_at nullable): idempotency guard so an order deducts once.

Permission codes (add to `PermissionCatalog`, new module group `inventory`):
| Code | Meaning | Manager | Cashier | Kitchen |
|---|---|---|---|---|
| `inventory.view` | See stock items, balances, movements, low-stock list | yes | no | no |
| `inventory.manage` | Create/edit items, units, categories, thresholds, menu links | yes | no | no |
| `inventory.adjust` | Post manual adjustments and opening stock | yes | no | no |
Owner holds all. `stock.restock` on refunds reuses `pos.refund` (no new code).

Endpoints (tenant + `auth:sanctum` + `module:inventory`, `permission:<code>`, `whereUuid`; branch scope enforced like `PosService::authorize`):
- `GET/POST /inventory/units`, `GET/POST /inventory/categories` — `inventory.view` / `inventory.manage`.
- `GET /inventory/items?branch_id&q&low=1&category_id` — items with `on_hand`, `reorder_level`, `is_low` for the branch (`inventory.view`).
- `POST /inventory/items`, `PUT /inventory/items/{id}` — `inventory.manage`. Deactivating an item keeps its history; a linked inactive item is skipped at sale time.
- `PUT /inventory/items/{id}/branches/{branch}` `{reorder_level, reorder_quantity?}` — `inventory.manage`.
- `GET /menu/items/{id}/stock-links`, `PUT /menu/items/{id}/stock-links` `{links:[{inventory_item_id, quantity_per_sale}]}` (replaces the list; audited) — `inventory.manage`.
- `POST /branches/{branch}/stock/adjustments` `{reason, items:[{inventory_item_id, quantity_after | delta}]}`, `reason` required (min 3 chars), max 100 items; writes one adjustment + one `adjustment` movement per changed item, atomically; audited (`inventory.adjust`). Idempotency via the existing `Idempotency` key header.
- `POST /branches/{branch}/stock/opening` same shape, allowed only while an item has no movements (movement type `opening`) — `inventory.adjust`.
- `GET /branches/{branch}/stock/movements?item_id&type&from&to` paged, read-only (`inventory.view`).
- `GET /branches/{branch}/stock/low` items at or below `reorder_level` (`inventory.view`). Also returned as a `low_stock_count` in `GET /branches/{branch}/stock/summary` for the dashboard badge.
- Response shape: `ApiResponse::ok()`; refusals via `RuleViolation` (`item_code_taken`, `item_inactive`, `quantity_invalid`, `reason_required`, `opening_not_allowed`, `link_unit_invalid`).

**Hook into POS (no duplicated business logic):** `InventoryService::deductForOrder(Order)` and `::reverse(Order, ?lines)` are called from the existing pay-completion path in `PosService`/`PaymentController` and from `SyncService` after the offline cash payment is applied (the M6 hook). Inside the same DB transaction as the status change to `paid`: per order line (non-voided), per link, quantity = `line.quantity × quantity_per_sale`; lock the balance row (`SELECT … FOR UPDATE`, or atomic `UPDATE … SET quantity_on_hand = quantity_on_hand - ?`), write movement `sale` with `reference_type=order`, `reference_id=order.id`, upsert the balance, insert `inventory_sale_applications`. If an item has no balance row, create it at 0 first. Order-level failure must roll back nothing in POS: if the inventory step throws, log + audit `inventory.deduct_failed` and let the payment commit (a sale is never lost to a stock error); a nightly/on-demand `rms:inventory:reconcile {slug}` re-applies orders with no `inventory_sale_applications` row.
- Refund path: if the refund request carries `restock: true` per line, write `sale_reversal` movements for those lines' links (quantity = refunded qty × link qty). Order cancel of a paid order: reverse everything not yet reversed. `reversed_at` guards against double reversal; partial refunds reverse proportionally per line.
- Offline sync: events replay in order; deduction happens at the payment event, with the order's server prices/lines. A rejected or conflicted payment (`total_mismatch` held) deducts nothing until a manager accepts it; a manager *void* deducts nothing. Branch stock is whatever the server has; no client-side stock.
- Dismiss support (see below): `POST /sync/events/{event_uuid}/dismiss`.

Tests `tests/Feature/M7/` (Pest, one file per area):
- **Ledger:** movement + balance update atomic; movement rows cannot be updated or deleted (model + no route); balance equals sum of movements after random operations.
- **Deduction:** paying an order deducts `qty × link` for each non-voided line; two items sharing one stock item sum correctly; menu item with no links deducts nothing; inactive stock item skipped; negative balance allowed and shows `is_low`; paying twice / repeated sync push does not deduct twice (`inventory_sale_applications`).
- **Concurrency:** two simultaneous paid orders on the same item produce the correct total (no lost update).
- **Reversal:** refund with `restock=true` writes `sale_reversal`; `restock=false` leaves stock; cancel of a paid order restocks once; second reversal is a no-op.
- **Offline:** synced cash order deducts at the payment event; `total_mismatch` held → no deduction, after manager accept → deduction; manager void → none; `price_changed` order deducts normally.
- **Adjustments:** requires reason; `quantity_after` and `delta` both produce a correct signed movement; adjustment audited; opening stock refused once movements exist; 100-item cap.
- **Low stock:** `reorder_level` per branch overrides `minimum_stock`; `/stock/low` lists exactly items at or below threshold; threshold change reflected immediately.
- **Permissions & scope:** cashier gets 403 on all `/inventory/*`; manager of branch A cannot read or adjust branch B; module disabled → 403; each code checked on its endpoint; tenant isolation (security test).
- **Failure isolation:** forced inventory exception does not roll back the payment; `deduct_failed` audited; `rms:inventory:reconcile` repairs it.

## Frontend (Pixel; UI in `docs/m7-ui.md`, Iris)
1. `features/inventory/`, routes lazy-loaded in `App.tsx`, nav entry shown only with `inventory.view`.
2. Stock list (per branch picker): on-hand, unit, threshold, low badge, search/filter "low only"; item form (code, name, unit, category, threshold); movements drawer per item.
3. Adjustment screen: pick items, enter new quantity or ± delta, mandatory reason, confirm summary.
4. Menu item screen: "Stock usage" panel to edit links (item + qty per sale).
5. Low-stock badge on the admin nav and a list on the dashboard/home.
6. POS refund dialog: per-line "Return to stock" checkbox (default off).
7. All calls through `shared/api.ts`; no stock logic on the client; offline POS shows nothing stock-related.

## Carried over: POS "Dismiss" button for rejected offline events
Context (`docs/decisions.md` "Offline sync"): rejected events stay in the cashier's review list (the "need review" tooltip) forever; many are noise (e.g. a double-tapped `line_already_voided`, `order_not_billable` leftovers).
- **Who:** the cashier whose `user_id` is on the event, or a manager with `sync.conflicts.manage`.
- **Which events:** only `rejected` events (not `conflict`; conflicts are resolved by a manager). Dismissing never changes orders, payments or stock; it only hides the event.
- **API:** `POST /sync/events/{event_uuid}/dismiss` → sets `dismissed_at`, `dismissed_by` on `offline_sync_events` (new tenant migration), audited as `sync.event_dismissed`. 404 if not found/not owned, 409 `event_not_dismissable` if status is not `rejected`, idempotent for an already dismissed event. `GET` of the review list excludes dismissed events; `?include_dismissed=1` for managers.
- **UI (Pixel):** a "Dismiss" button per row in the review list and a "Dismiss all" with a confirm that shows the count and warns that a rejected cash payment means money was not recorded. For rejected `payment.cash` the button is labelled "Dismiss (cash not recorded)" and requires a typed reason, stored with the dismissal.
- **Tests:** owner can dismiss own rejected event; other cashier 404; manager can dismiss any; conflict status → 409; dismissed hidden from list; double dismiss OK; audit row written; dismiss does not affect balances or order status.

## Acceptance (Quill + Vera)
- Create stock item "Cola 500ml" (bottle), link menu item "Cola" at 1 per sale, adjust opening stock to 24, sell 3 and pay: on-hand 21, three-line movement history with the order reference.
- Refund 1 Cola with Return to stock ticked: on-hand 22; without: unchanged.
- Offline: sell 2 Cola offline with cash, sync: on-hand drops by 2 once, even if the push is repeated.
- Threshold 10, on-hand 9 → item in the low-stock list and badge count increments.
- Dismiss a rejected offline event: it leaves the review list; orders and stock are unchanged.

## Tech debt (carry)
- Tests travel to fixed 2027 dates; set plan start date inside tests (`PosGapTest`, `KitchenGapTest`).

## Open questions (for Atlas / Sanka)
1. **Deduct on paid vs billed?** Spec says "completed sale"; I chose paid. Confirm.
2. **Allow negative stock?** I chose yes (never block a sale). Confirm or require a per-item "block when out" flag.
3. **Refund restock default:** off (cooked food). Confirm; alternative is a per-menu-item flag "returnable".
4. **Do modifiers deduct?** (e.g. extra cheese). Left out of M7; add `modifier_stock_links` later?
5. **Low-stock alert delivery:** M7 is in-app badge + list only. Is email/WhatsApp needed in the first release?
6. **Stock-link scope:** one link set for all branches (chosen) vs per-branch overrides.
7. **Opening stock / seed units:** which units should be seeded for Sri Lanka demos (pcs, kg, g, l, ml, bottle, pack proposed)?
8. **Module entitlement:** new `inventory` module code or fold into an existing licence module?

## Done when
`php artisan test` (full, one run at a time), Pint, `npm run lint`, `npm run build` pass; Aegis + Vera review the M7 diff; HANDOFF updated; commit "M7: basic inventory".

## Amendments after code review (Atlas, 2026-12-19; Forge + Dax) — these override the sections above

**Hook point and isolation**
- Deduction is called from `OrderActions::applyTotals` when the order changes to `paid`. This single point covers online payment, offline `payment.cash`, and a manager accepting a `total_mismatch` conflict.
- Run the inventory step in a nested transaction (savepoint) inside try/catch. On failure, roll back to the savepoint, then write the `inventory.deduct_failed` audit row. The payment still commits.

**Reversal**
- Paid orders cannot be cancelled (`OrderController::cancel` allows only open/billed orders with no payments). Drop every "cancel of a paid order restocks" rule and test. Reversal happens only through refunds.
- Refund lines take `lines[].restock: bool` (default false) next to `bill_line_id` and `quantity`. Map bill line → order line → stock links, and write one partial `sale_reversal` row per line. A refund by `amount` with no lines never restocks.
- Voiding a payment is only possible before the bill is paid, so it never touches stock.

**Routes and permissions**
- Add a `Route::middleware('module:inventory')` group nested in the existing `module:foundation` group in `routes/api.php`.
- Add `inventory.view`, `inventory.manage` and `inventory.adjust` to `PermissionCatalog` and grant them to Manager. Owner keeps all codes.

**Schema conventions** (Dax)
- Migrations: `2026_12_20_000001_create_inventory_tables.php` and `2026_12_20_000002_add_dismissal_to_offline_sync_events.php`; run `rms:tenant:migrate` after adding them.
- Ids are uuid, timestamps are timestampTz, every quantity is `decimal(14,3)`. Status and type columns are string + CHECK. FKs are composite with business_id/branch_id where the codebase already does this.
- Units: `UNIQUE (business_id, lower(abbreviation))`. They are seeded by the business provision/create service, not by the migration.
- Items: `UNIQUE (business_id, item_code)`. `minimum_stock >= 0`. Branch settings: `reorder_level >= 0`, `reorder_quantity > 0` and nullable.
- Balances: `quantity_on_hand NOT NULL DEFAULT 0`, negatives allowed. Lock the row `FOR UPDATE` before changing it.
- `stock_movements`: CHECK on `movement_type` (sale, sale_reversal, adjustment, opening) and `quantity <> 0`. Indexes `(inventory_item_id, branch_id, created_at)` and `(reference_type, reference_id)`. Partial unique index `(reference_id, inventory_item_id, movement_type)` for sale and sale_reversal. `forbid_history_change()` triggers go on `stock_movements` and `stock_adjustment_items`; `stock_adjustments` gets the no-delete trigger.
- Adjustments: `UNIQUE (branch_id, adjustment_number)`, numbered from `branch_adjustment_sequences`. `UNIQUE (adjustment_id, inventory_item_id)`.
- Links are at menu-item level, so every variant deducts the same amount. Deduct `order_lines.quantity × quantity_per_sale`, rounded to scale 3 HALF_UP with BigDecimal.

**Dismiss**
- `POST /sync/events/{event_uuid}/dismiss`: `pos.offline` holders may dismiss only their own events (404 otherwise). Holders of `sync.conflicts.manage` may dismiss any event in their branch.
- There is no GET list endpoint. The list stays on the device, and dismissed events are filtered there.
- New columns `dismissed_at` and `dismissed_by` (FK users), with CHECK that both are set or both are null.
