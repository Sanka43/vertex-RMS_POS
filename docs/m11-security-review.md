# M11 security & code review (M11a–d)

Reviewer: Aegis · 2026-12-24 · Diff: `git diff a1b60e9..6d3bcc3` (main `6d3bcc3`), backend + frontend. Review only; no code changed, tests not run.

## Verdict

**Safe to ship after the two Medium items are fixed (M1, M2).** No critical or high findings. Every new route has a `permission:*` gate and a
`whereUuid`, every controller re-checks branch scope with `Access::authorizeBranch`, and every lookup is scoped to the branch or business.
Money is `BigDecimal` server-side throughout. The Medium items are stock and ledger integrity problems, not data exposure.

## Checked and OK

- **Permissions/branch scope:** `routes/api.php:276-345` all gated. Transfer receive checks `to_branch_id`, cancel checks `from_branch_id`
  (`StockFlowService.php:98,117`). The destination branch must belong to the same business and be active (`StockFlowController.php:86`).
  Stores are checked as active stores of that branch (`InventoryService::location`, `InventoryService.php:217`).
- **Tenant isolation:** no new cache keys or queued jobs in `Modules/Inventory`. All queries go through the tenant connection.
- **Money:** `BigDecimal` with explicit scale and rounding in purchasing, transfers, production, average cost and payments. Payments are capped
  at the balance (`PurchasingService.php:298`).
- **Mass assignment:** `$fillable` everywhere except `Recipe` (`$guarded = []`), but `Recipe` is only built from validated, whitelisted arrays.
- **PO approval threshold:** `submit()` compares the server-computed total with `branches.po_approval_threshold` (default 0, CHECK >= 0).
  Only drafts can be edited (`PurchasingService.php:90`), and a reject sends the PO back to draft, so it can't be edited after approval.
  Approve/reject need `purchasing.approve` and a row lock (`lockOrder`).
- **Over-receipt:** GRN lines lock `purchase_order_items` and refuse more than ordered (`PurchasingService.php:195`).
- **Idempotency:** create transfer, production, GRN, payment and return all go through `Idempotency::run`, which wraps the write in a
  transaction. The frontend sends a key on each create.
- **Append-only:** transfers change status only, and production rows can't be updated or deleted (per migration `..._000004`).
- **XSS:** there is no `dangerouslySetInnerHTML`, `innerHTML` or `eval` in `features/inventory` or `shared`. All text is rendered through JSX.

## Findings

### M1 · Medium · Concurrent supplier returns can exceed what was received
`app/Modules/Inventory/PurchasingService.php:339-347`. The "left to return" check reads `goods_receipt_items` and the sum of earlier returns
without a lock. Two returns against the same GRN at the same moment both pass, so more stock goes back (and more credit is booked) than was received.
**Fix:** lock the GRN row first (`GoodsReceipt::query()->whereKey($grn->id)->lockForUpdate()->first()` inside the transaction, or in
`storeReturn` at `PurchasingController.php:403`), then sum. Add a test with two returns that each fit alone but not together.

### M2 · Medium · Transfers, production and returns can push stock negative
`StockFlowService.php:66-71` (transfer_out), `StockFlowService.php:151-160` (production inputs), `PurchasingService.php:363` (return).
`lockBalance()` returns the on-hand quantity, but nothing compares it with the quantity moving out. Users can send stock they don't hold to another branch,
which then holds real-looking stock valued at the source average. They can also "produce" from empty inputs, or return to a supplier more than they hold
(no-GRN returns have no cap at all). POS sales may go negative by design. These are deliberate stock-out documents and shouldn't.
**Fix:** in each of these paths, throw `RuleViolation('insufficient_stock', …, 409)` when `lockBalance(...)` < the base quantity. Or make it a
branch setting, if the business wants negative stock. Add friendly text in `shared/rules.ts`.

### L1 · Low · Possible deadlock on opposite same-branch transfers
`StockFlowService.php:66-71`. For internal transfers, each item locks source then destination inside the loop. Store A→B and B→A at the same
time with a shared item can lock in opposite orders, and Postgres then aborts one transaction (40P01 → 500).
**Fix:** lock all `(location, item)` balance rows for both stores before any move, sorted by `location_id, item_id`. Or catch 40P01 and return a
409 asking the user to retry.

### L2 · Low · Receiving a transfer doesn't recheck the destination store
`StockFlowService.php:105`. If the destination store is deactivated while stock is in transit, stock is still posted into it.
**Fix:** call `InventoryService::location($branch, $t->to_location_id)` before the moves, and refuse with `location_not_found`.

### L3 · Low · Float used on money paths (display/sort only)
`PurchasingController.php:101` (`number_format((float) $owed …)` for the supplier balance) and `StockFlowService.php:293` (sorting by `(float)` variance).
Precision loss is cosmetic today, but it breaks the "never float" rule.
**Fix:** use `BigDecimal::of($owed)->toScale(2, RoundingMode::HalfUp)` and `BigDecimal::compareTo` in the `usort`.

### L4 · Low · Frontend totals computed with `Number`
`frontend/src/features/inventory/PoForm.tsx:26,76`, `AdjustPage.tsx:29-30`, `CountPage.tsx:108`. These are previews only; the server recomputes
everything, so it's not exploitable. Rounding can make the preview differ from the saved total by a cent.
**Fix:** acceptable for now. Optionally round to 2 dp before display, or show the server total after saving.

### L5 · Low · Return without a GRN takes cost from the latest purchase or standard cost
`PurchasingService.php:350-351`. A user with `purchasing.receive` can return items that were never bought from this supplier. The credit is priced
at `standard_cost`, which inflates what the supplier owes back.
**Fix:** require a cost history row for this supplier and item when there is no GRN (refuse with `item_not_from_supplier`). Or make no-GRN returns
need `purchasing.approve`.

## Not verified
- I didn't run tests and didn't check behaviour in the browser. I read the code only.
- I didn't review M11b recipe cycle detection in depth beyond the `recipe_cycle` check in production.
- Concurrency findings M1 and L1 come from reading the code. No race test reproduces them yet.
