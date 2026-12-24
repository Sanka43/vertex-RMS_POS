# M11: Business pack (recipes, purchasing, inventory+)

Source: `docs/feature-roadmap.md` §M11 (K, J gaps, L); spec §6.9–6.11. Builds on M7 (`docs/m7-spec.md` + its amendments: ledger
`stock_movements` append-only, `stock_balances` projection, deduction at `OrderActions::applyTotals` → paid, savepoint isolation).
Atlas, 2026-12-24. One slice at a time: backend (Forge) → UI (Pixel) → checks → commit. Aegis + Vera review the diff at M11 end.

## Slices
| Slice | Content | Owner |
|---|---|---|
| a | Bill combo parts; item types; stores per branch; unit conversions; wastage; stock counts; reorder suggestions | Forge, then Pixel |
| b | Recipes (BOM per item/variant, sub-recipes, yield/loss, versions), recipe deduction, food cost + margin | Forge, then Pixel |
| c | Suppliers, purchase requests/orders, approval, GRN → stock in, supplier invoices, returns, cost history | Forge, then Pixel |
| d | Average-cost valuation, transfers (store↔store, branch↔branch), batch/expiry, prep/production records, theoretical vs actual, movement reports | Forge, then Pixel |

## Decisions
1. **Combo parts on the printed bill (HANDOFF carry):** yes. Under a combo line print each component indented, `  - 1 x Chicken Kottu (Large)`,
   no price (the combo price stays on the combo line). Same on the on-screen bill preview and the receipt. No API change beyond what
   order lines already carry.
2. **Stores:** `inventory_locations (branch_id, name, is_default)`. Each branch gets one default store (migration backfills it); existing
   `stock_balances` / `stock_movements` move to the default store (`location_id` NOT NULL after backfill). Sale deduction uses the branch's
   default store in M11 (per-station stores are out).
3. **Item types:** `inventory_items.item_type` ingredient | raw_material | packaging | finished_product (default ingredient). Informational
   plus filters; no type-specific rules.
4. **Unit conversion:** per item, `inventory_item_units (item_id, unit_id, factor_to_base > 0)`. Purchase/count/wastage entries may use any
   listed unit; stored quantities are always base unit, BigDecimal scale 3 HALF_UP. Global g↔kg, ml↔l conversions are seeded per business.
5. **Valuation:** weighted average cost per item per branch (`stock_balances.avg_unit_cost decimal(14,4)`), updated on stock-in (GRN,
   transfer in). FIFO is out. Costs come only from GRNs (slice c); before c, cost = item `standard_cost` (new nullable column).
6. **Negative stock stays allowed** (M7 decision 3).
7. **Recipes replace stock links:** an item with an active recipe deducts by recipe; without one, the M7 link still applies (no data migration
   of links; UI offers "convert links to recipe").
8. **Approval:** a PO above the branch's `po_approval_threshold` needs `purchasing.approve`; below it, `purchasing.manage` can place it.

## a. Inventory foundation
Schema (one tenant migration `2026_12_24_000001_m11a_inventory_foundation.php`, M7 conventions: uuid, timestampTz, decimal(14,3),
string + CHECK, composite FKs, history triggers):
- `inventory_items`: `item_type`, `standard_cost decimal(14,4) null`.
- `inventory_locations` (id, business_id, branch_id, name, is_default, status); partial unique one default per branch; backfill.
- `stock_balances` PK → (item, location); `stock_movements.location_id`; keep `branch_id` on both for scope queries.
- `inventory_item_units` (item_id, unit_id, factor_to_base); `unit_conversions` seed (g/kg, ml/l).
- Movement types add `wastage`, `count_variance` (and reserve `transfer_out`, `transfer_in`, `purchase`, `purchase_return`, `production` for later slices in the CHECK now).
- `wastage_records` (id, branch_id, location_id, number, reason code expired|spoiled|prep_loss|dropped|other, note, created_by) + items (item, quantity, unit_id, base_quantity).
- `stock_counts` (id, branch_id, location_id, number, status draft|submitted|posted|cancelled, counted_by, posted_by) + lines (item, system_qty snapshot at start, counted_qty, unit_id, variance). Posting writes one `count_variance` movement per non-zero variance against the balance **at post time** (`variance = counted − (on_hand_now − movements since snapshot)`; keep it simple: snapshot at start, adjust by movements between start and post).
Endpoints (`module:inventory`, branch scope as M7):
- `GET/POST/PATCH /branches/{b}/inventory/locations` (`inventory.manage`).
- `PUT /inventory/items/{id}/units` (`inventory.manage`).
- `POST /branches/{b}/stock/wastage`, `GET .../wastage` (new `inventory.wastage`: Manager, Kitchen).
- `POST /branches/{b}/stock/counts` (start, optional item filter/category), `PUT .../counts/{id}/lines`, `POST .../counts/{id}/submit`,
  `POST .../counts/{id}/post` (`inventory.adjust`; post needs `inventory.count.approve` when |variance value| > branch threshold), `.../cancel`.
- `GET /branches/{b}/stock/reorder-suggestions`: items at/below reorder level, suggested qty = `reorder_quantity` or `reorder_level × 2 − on_hand`, in base unit.
- Existing endpoints take optional `location_id` (default store when absent); M7 responses unchanged in shape.
Codes: `location_has_stock` (deactivate), `unit_not_allowed`, `count_not_editable`, `count_approval_required`, `reason_required`.
Tests `tests/Feature/M11/`: backfill keeps balances = sum(movements); unit conversion rounding; wastage movement + audit; count variance with
sales between start and post; approval threshold; reorder math; scope/permissions; M7 suite still green.

UI (Pixel, after backend): bill combo parts; Admin → Inventory: Stores tab, item units + type, Wastage form (kitchen-friendly), Stock count
(start → enter on tablet → submit → post with variance table), Reorder suggestions list.

## b–d
Detailed at each slice start (keep this file short). Decisions above bind them.
