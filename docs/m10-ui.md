# M10a UI brief: Shifts and cash-up, table transfer/merge/move lines, hold/resume

For: Pixel. Data, rules and errors: `docs/m10-spec.md` §1–§3 (§ numbers below point there). M10b (QR) gets its own section later, after the security sign-off.
Style: same as M4/M5 (`features/pos`, `features/admin`). Reuse `shared/ui.tsx` (`PageHeader`, `Button` incl. `size="lg"`, `Field`, `Input`, `Select`, `Status`, `Badge`, `Modal`, `ConfirmModal`, `FormError`, `Toggle`, `Card`, `Notice`), `useLoad`, `useSubmit`, `formatMoney`/`formatDateTime` (`shared/format.ts`), `useAuth().can / branchesFor`, `ruleMessage`, `ReasonField`. No new libraries, no new design system. Money is shown and typed as LKR strings; never parse to float for maths in the UI (totals come from the API).

## 0. Shared additions

| Where | Add |
|---|---|
| `features/pos/shift/` | `ShiftPill.tsx`, `OpenShiftModal.tsx`, `CashMovementModal.tsx`, `CloseShiftPage.tsx`, `CashUpReport.tsx` (screen + print), `ApproveVarianceModal.tsx` |
| `features/pos/` | `TransferModal.tsx`, `MergeModal.tsx`, `MoveLinesModal.tsx`, `HoldModal.tsx`, `ParkedDrawer.tsx` |
| `features/admin/` | `CashDrawersPage.tsx`; `AdminLayout` nav item `Cash drawers` (guard `pos.shift.approve` or branch-manage permission for any branch) |
| `shared/hooks.ts` | `useCurrentShift(branchId)` → `{ shift \| null, loading, error, refresh }`; cached in memory + `localStorage` `rms.pos.shift.<tenant>.<branch>` so offline POS knows whether a shift is open |
| `shared/types.ts` | `CashDrawer`, `Shift`, `CashMovement`, `ShiftReport` as §1 schema; `Order` gains `held_at`, `held_by`, `hold_label`; `Payment`/`Refund` gain `shift_id` |
| `shared/rules.ts` | M10a codes from §7 |
| `App.tsx` | `/pos/shift/close?branch=`, `/pos/shift/:id/report`, `/admin/cash-drawers?branch=` |

## 1. Routes

| Route | Screen | Guard |
|---|---|---|
| `/pos/shift/close?branch=` | Close shift / cash-up (§2.4) | `pos.shift` |
| `/pos/shift/:id/report` | Cash-up report, printable (§2.5) | own shift: `pos.shift`; others: `pos.shift.view_all` |
| `/admin/cash-drawers?branch=` | Drawers list (§5) | manager (see §0) |
| `/admin/shifts?branch=` | Shift history list → report | `pos.shift.view_all` |

## 2. Shifts and cash-up (§1)

### 2.1 Shift pill (PosLayout top bar)

Right of the branch name, always visible on POS:

| State | Pill | Click |
|---|---|---|
| Loading | grey `Shift …` spinner | — |
| No open shift | amber `No shift` | Opens `OpenShiftModal` |
| Open (mine) | green `Shift · Till 1 · since 08:02` | Menu: `Cash in`, `Cash out`, `Close shift`, `View report` |
| Error loading | red `Shift ?` | Retry; tooltip "Could not check your shift." |
| Offline | pill keeps the cached state + small cloud-off icon; menu items disabled with tooltip "Needs a connection" | — |

### 2.2 Open-shift prompt (before first cash payment)

Trigger: in `PayModal`, the cashier picks **Cash** (or a cash refund is started) and `useCurrentShift` says none is open. Do not wait for the 422: check first, then also handle `shift_required` from the API (stale cache) by opening the same modal.
Also reachable from the shift pill at any time (good habit at start of day). Card stays usable: the prompt never blocks card.

`OpenShiftModal`:
- Title "Open your shift". Sub-text: "Cash payments need an open shift. Card payments work without one."
- `Cash drawer` `Select`: active drawers of this branch without an open shift. Drawers with an open shift are listed disabled: "Till 2 — in use by Nimal".
- `Opening float (LKR)` money `Input`, required, ≥ 0, default last closing count for that drawer if the API gives it, else empty.
- Buttons: `Open shift` (primary, `size="lg"`), `Cancel`. After success: toast "Shift opened", return to `PayModal` with Cash still selected.

States:
- Loading drawers: skeleton select, button disabled.
- Empty (no active drawers): `Notice` "No cash drawer is set up for this branch. Ask a manager to add one in Admin → Cash drawers." Only `Cancel` (managers also get a link).
- All drawers in use: `Notice` "All drawers are in use. Ask the other cashier to close their shift, or pay by card."
- 409 (drawer just taken / user already has a shift): inline `FormError` with §7 text, refresh the drawer list.
- Offline: modal shows `Notice` "Opening a shift needs a connection." and disables `Open shift`.

### 2.3 Cash in / cash out dialog

`CashMovementModal`, from the shift pill menu. One modal, `type` switch at top as two big segmented buttons `Cash in` / `Cash out`.
- `Amount (LKR)` required, > 0.
- `Reason` (`ReasonField`, required, 3–200 chars). Quick chips: Cash out: `Petty cash`, `Supplier payment`, `Bank deposit`; Cash in: `Float top-up`, `Change from bank`.
- Footer note: "Movements cannot be edited. To correct one, add an opposite movement." (§1 decision 3)
- Confirm button text echoes the action: `Record cash out LKR 2,000.00`.
- States: submitting (button spinner, inputs locked); error → `FormError`; offline → disabled with "Needs a connection"; no open shift → modal not reachable (pill shows `No shift`).
- After success: toast, the pill menu's `View report` reflects it (refresh shift).

### 2.4 Close-shift / cash-up screen `/pos/shift/close`

Full POS page, two columns on ≥1024 px, stacked below.

Left — **Count**:
- Toggle `Count by notes and coins` (off by default; optional per §1 UI).
  - On: rows for LKR 5000, 1000, 500, 100, 50, 20 notes and 10, 5, 2, 1 coins: `qty` input × value = line total; total fills `Counted cash` (read-only while toggle on).
  - Off: single `Counted cash (LKR)` input, required.
- Left column must be filled before the right column shows the variance (prevents counting "to the number").

Right — **Summary** (from `GET /shifts/{id}/report`):
```
Drawer           Till 1 · Kamal · 08:02 – now
Opening float           5,000.00
+ Cash sales           42,350.00
− Cash refunds          1,200.00
+ Cash in               2,000.00
− Cash out              3,500.00
= Expected cash        44,650.00
Counted cash           44,100.00
Variance                 −550.00   [red badge "Over threshold"]
Card sales (info)      18,900.00
```
- Variance colour: 0 → green "Balanced"; within threshold → amber "Short"/"Over"; above threshold → red + approval block (§2.6).
- `Variance reason` (`ReasonField`): required only above threshold (spec); shown but optional otherwise.
- Open orders warning: if the user has open/billed orders with cash due, `Notice` "3 orders are still open. You can close the shift; they stay open for the next shift." (informational, does not block.)
- Buttons: `Close shift` (primary), `Cancel`. Confirm with `ConfirmModal`: "Close shift? A closed shift cannot be reopened." (§1 decision 6)
- After close: go to the report (§2.5) with `Print` focused.

States: loading summary (skeleton rows, button disabled); error loading (`Notice` + Retry); offline (page shows "Closing a shift needs a connection. Your count is kept on this screen." Count inputs stay usable, `Close shift` disabled; count kept in component state only); 409/422 per §7.

### 2.5 Cash-up report `/pos/shift/:id/report` (screen + print)

Header: business + branch name, drawer, cashier, opened/closed times, status badge.
Sections:
1. Totals block (as §2.4 summary, final numbers).
2. **Per payment method**: Cash, Card — count + amount.
3. **Per cashier** (rows only when other users took payments on this shift's drawer, else hidden).
4. Cash movements list: time, in/out, amount, reason, user.
5. Variance: amount, reason, approved by + time (or "No approval needed").
6. **Post-close adjustments** (§1 decision 6): list of offline cash payments synced after close, with order number, device time, amount; subtotal; label "Synced after close — not in counted cash". Hidden when empty.

Print: `Print` button → `window.print()` with a print stylesheet: 80 mm thermal width (same as `ReceiptPage`), black only, no nav, sections 1, 2, 5, 6 + signature lines "Cashier ______ Manager ______". A4 falls back to the same single column.

States: loading skeleton; 403 → "You can only view your own shift reports." with Back; 404 → "Shift not found."; open shift → banner "Shift still open — numbers are live."

### 2.6 Variance approval flow (§1 decision 5, H2: LKR 500 default per branch)

- Under threshold: cashier closes alone.
- Above threshold, cashier has `pos.shift.approve`: approval block shows "You are approving this variance as Manager", reason required, then `Close shift`.
- Above threshold, cashier lacks it: block shows "Variance over LKR 500 needs a manager." Reason required. Button `Ask manager to approve` opens `ApproveVarianceModal` on the same device: manager enters their email + PIN/password (same re-auth pattern as the existing refund/void manager override, if present; else full email + password) → `approved_by` sent with the close request.
  - Wrong credentials → "Those details did not work." Manager without permission → "This user cannot approve cash variances."
  - No remote approval queue in M10a (keeps it simple; manager walks to the till).
- Closed with approval → report section 5 shows approver; audited server-side.

### 2.7 Shift states in PayModal / refunds

| Situation | Behaviour |
|---|---|
| Cash selected, no shift | Open-shift prompt (§2.2) |
| Card selected, no shift | Normal |
| API returns `shift_required` | Same prompt; payment form keeps amounts |
| Cash refund, no shift | Prompt; text "Cash refunds need an open shift." |
| Offline sale (M6), cached shift open | Allowed; payment is tagged to that shift on sync |
| Offline sale, no cached open shift | Cash button disabled: "Open a shift before going offline to take cash." (Default chosen — see open questions) |

## 3. Transfer, merge, move lines (§2)

Entry: order screen header `⋯` menu (and `OrderDetailPage`): `Transfer table`, `Merge orders`, `Move items`. Visible with `orders.manage`; `Merge orders` also needs `orders.cancel`. Only for `open` orders; for billed/paid the items are hidden (not disabled).
**Offline**: all three shown disabled with tooltip "Needs a connection" (§2 decision 6).

### 3.1 Transfer dialog
- Title "Move order #42 to another table". Grid of tables (same tile look as table picker), only `available` enabled; occupied/reserved/out of service greyed with their status.
- Select tile → `Move to T7`. Success toast "Order moved to T7. Kitchen updated."
- Empty: "No free tables. Free a table first, or merge into its order instead." with link to `Merge orders`.
- Loading tables skeleton; errors §7.

### 3.2 Merge dialog
- Title "Merge into order #42 (T4)" — the current order is the **target**.
- List of other `open` orders on this branch (table, number, items count, total) with checkboxes. Ineligible rows disabled with reason: "Billed", "Has payment", "Other branch".
- **Discount warning** (H3), shown when any selected source has a discount: amber `Notice` with icon: "Discounts on #43 (LKR 300.00) and #45 (10%) will be removed. Re-apply them on #42 after merging." Confirm checkbox "I understand" required to enable the button.
- Preview line: "New total before discounts: LKR 12,450.00" (sum of source subtotals; display only).
- Button `Merge 2 orders`. Then `ConfirmModal`: "Merged orders are cancelled and cannot be unmerged. Use Move items to split later." Success toast "Merged. Kitchen tickets now show T4."
- Empty: "No other open orders to merge."

### 3.3 Move lines dialog
- Step 1: list this order's lines with checkboxes (qty, name, modifiers, KDS status badge). Lines keep kitchen status — say so: "Items keep their kitchen status."
- Step 2: target `Select`: open orders on this branch (number + table/“Takeaway · name”).
- Button `Move 3 items to #45`. If all lines are moved, `Notice`: "This order will be empty. You can cancel it afterwards."
- Empty (no other open orders): "No other open order. Open one on the target table first."

### 3.4 Conflict handling (all three)
`order_version_conflict` (409): close dialog, reload order, toast-level `Notice` on the order screen with §7 text and a `Reload` already done. Never auto-retry.

## 4. Hold / resume + Parked drawer (§3)

- Order screen: `Hold` button next to `Send` (secondary). Opens `HoldModal`: optional `Label` (e.g. "Blue shirt", max 40), quick chips `Phone order`, `Waiting for friend`. Button `Park order`.
- Held order on screen: amber banner "Parked by Kamal at 12:10 — kitchen not sent." + `Resume` button. `Send`, `Bill`, `Pay` disabled with tooltip "Resume the order first." Adding items is allowed.
- Resume sends unsent lines to kitchen (as normal Send). Toast "Resumed. 3 items sent to kitchen."
- **Parked drawer**: PosLayout top bar `Parked (3)` button (badge count; hidden at 0). Right-side drawer listing held **takeaway** orders: label, number, age (“12 min”), items, total, held by. Tap → opens order. Held dine-in orders stay visible on their table tile with a small `Parked` badge instead.
  - Loading skeleton; empty "Nothing parked."; error Retry.
- **Offline**: Hold/Resume work (flag synced, §3). Drawer reads local queue; offline-held orders show a "Not synced" chip.
- `order_held` (422) from Bill/Pay → banner text §7 with `Resume` button.

## 5. Admin: cash drawers `/admin/cash-drawers`

- `PageHeader` "Cash drawers" + branch `Select` + `Add drawer`.
- Table: Name, Status (`Active`/`Inactive` `Status`), Current shift ("Kamal since 08:02" or "—"), actions `Edit`.
- Add/Edit `Modal`: `Name` (required, unique per branch, max 40), `Active` `Toggle`. Deactivating a drawer with an open shift → disabled toggle, hint "Close the open shift first."
- Branch setting on the same page (card at top): `Variance needing approval (LKR)` default 500 (H2). Save with `useSubmit`.
- Link `Shift history` → `/admin/shifts`.
- States: loading skeleton rows; empty "No drawers yet. Add one so cashiers can take cash." + `Add drawer`; error `Notice` + Retry; offline admin is not supported (existing behaviour).

## 6. Accessibility & layout
- All money inputs `inputMode="decimal"`, right-aligned, tabular numbers, 2 dp on blur.
- Dialog buttons ≥ 44 px (POS ≥ 56 px with `size="lg"`); focus to first field; Esc cancels except while submitting.
- Variance and offline states use text + icon, not colour alone.
- Tablet 1024×768 is the target for close-shift and dialogs; 360 px must not break (stack).

## 7. Error codes → messages (`shared/rules.ts`)

| Code (HTTP) | Message | UI action |
|---|---|---|
| `shift_required` (422) | "Open your shift to take cash. Card payments work without a shift." | Open `OpenShiftModal` |
| `order_version_conflict` (409) | "Someone else changed this order. We reloaded it — check and try again." | Reload order, close dialog |
| `order_held` (422) | "This order is parked. Resume it before billing or payment." | Show `Resume` |
| 409 shift already open (drawer) | "This drawer already has an open shift." | Refresh drawers |
| 409 shift already open (user) | "You already have an open shift on another drawer." | Show its drawer; link to close |
| variance approval missing (422) | "This variance needs a manager's approval and a reason." | Show approval block |
| order not eligible for merge/transfer (422) | "Only open orders with no payments or bill can be moved or merged." | Refresh list |
| cross-branch (403/422) | "That order is in another branch." | — |
| table not available (422) | "That table is no longer free." | Refresh tables |
| offline (client) | "Needs a connection." | Disabled control |
| any other | existing `ruleMessage` fallback | — |

Forge: please confirm the exact snake codes for the un-named rows; Pixel maps them once confirmed.

## Open questions (defaults used above)
1. Spec §1 decision 2 says "open shift for **that user**"; H1 says "no shift open at the **branch**". This brief follows decision 2 (per user). Default: per user.
2. Offline cash sale with no cached open shift: blocked (§2.7). Alternative: allow and record as post-close/unassigned adjustment.
3. Manager approval re-auth: same-device credential entry (§2.6); no remote queue.
