# M4 UI brief: POS, bills, payments, orders, refunds, receipts

For: Pixel. Data and errors: `docs/m4-spec.md` (§ numbers below point there). Style: same as M3 (`features/menu`, `features/tables`): reuse everything in `shared/ui.tsx` (`PageHeader`, `Button`, `Field`, `Input`, `Select`, `Textarea`, `Status`, `Badge`, `Modal` (`wide`), `ConfirmModal`, `FormError`, `MoneyInput`, `Toggle`, `Pagination`, `Card`, `Notice`), `useLoad`, `useSubmit`, `formatRs`, `formatDateTime`, `useAuth().branchesFor`. No new libraries, no new design system.

Target device: **10–11" tablet landscape (1280×800)** first, works on desktop, usable on a phone. Touch targets ≥ 44 px on POS screens (use `py-3` buttons there, `text-base`).

## 0. Shared additions

| Where | Add |
|---|---|
| `features/pos/` (new) | `PosLayout.tsx`, `PosHome.tsx` (table picker), `OrderScreen.tsx`, `PayModal.tsx`, `OrdersPage.tsx`, `OrderDetailPage.tsx`, `ReceiptPage.tsx`, `posShared.ts` (status labels, totals helpers) |
| `shared/types.ts` | `Order`, `OrderLine`, `OrderLineModifier`, `Bill`, `BillLine`, `BillTax`, `Payment`, `Refund`, `Receipt`, `PosFloor` exactly as §5.1–5.6. Money = `string`. |
| `shared/rules.ts` | Add the M4 codes and texts from §7 below. |
| `shared/ui.tsx` | `Button` size prop `size="lg"` (`px-4 py-3 text-base`) for POS. Nothing else. |
| `shared/api.ts` | Nothing: pass `headers: { 'Idempotency-Key': key }` through `init`. |
| `App.tsx` | Replace the `/pos/*` `NotBuilt` with `PosLayout` routes (§1). Add `Orders` link to `AdminLayout` (`/admin/orders`, `orders.view`) pointing to the same `OrdersPage`. |

**Money rule:** never add money with JS floats for anything sent to the server. The client only shows server totals. The only client maths: cash change preview and "remaining" in the pay modal; do it in integer cents (`Math.round(Number(x) * 100)`), display with `formatRs`.

**Idempotency:** create one `crypto.randomUUID()` when a create-order / pay / refund form opens; reuse it on retry of that same submit; make a new one after success or when the form is reopened.

**Version:** keep `order.version` from the last response; send it on every order write. Every write response that returns the order replaces local state.

## 1. Routes and navigation

| Route | Screen | Guard |
|---|---|---|
| `/pos` | Table picker + "New takeaway" (§2) | `orders.view` |
| `/pos/orders/:orderId` | Order screen (§3) incl. bill + pay (§4) | `orders.view` |
| `/pos/orders` and `/admin/orders` | Orders list (§5) | `orders.view` |
| `/pos/history/:orderId` and `/admin/orders/:orderId` | Order detail + refunds (§6) | `orders.view` |
| `/pos/receipt/:billId` | Receipt print view (§8), no layout chrome | `orders.view` |

All POS routes carry the branch as `?branch=<id>` (from `branchesFor('orders.view')`); default = first branch, stored in `localStorage` `rms.pos.branch`.

**PosLayout:** a top bar (not the admin sidebar, to save width): left = tenant name + branch `Select` (hidden if only one branch; changing it with an order open goes to `/pos`), centre nav pills `Tables` · `Orders`, right = user name, `Admin` link (if any admin link is visible), `Sign out`. `h-14 bg-white border-b`. Content below fills the viewport.

## 2. Screen 1a: Table picker `/pos`

Reads `GET /branches/{b}/pos/tables` (§5.6). Refresh every 30 s while visible and on window focus (no Reverb in M4); show "Updated 19:42" `text-xs text-slate-500` with a `Refresh` button.

- Header row: floor pills (same style as TablesPage), then on the right `New takeaway` (primary, `lg`, needs `orders.manage`).
- Grid `grid-cols-3 sm:grid-cols-4 lg:grid-cols-6 gap-3`; each table a big button card (min-h 96 px), left border by status (reuse TablesPage `STATUSES`):
  - **Available**: code, "4 seats". Tap → "New dine-in order" modal: Guests (number stepper 1–99, optional), Note (optional) → `Start order` POSTs `{ order_type: 'dine_in', table_id, guest_count }` → go to `/pos/orders/:id`.
  - **Occupied** with `open_order`: code, order number short (`#0042`), `formatRs(grand_total)`, time open ("38 min"). Tap → `/pos/orders/:id`.
  - **Reserved / Out of service**: greyed, not tappable, badge only.
- Takeaway: `New takeaway` opens a modal: Customer name (optional, 60), Phone (optional, 20) → POST `{ order_type: 'takeaway', … }`. Open takeaways are listed in a strip under the grid ("Open takeaways": chips with number, name, total) from `GET orders?order_type=takeaway&status=open,billed`.
- Users without `orders.manage` (kitchen): cards are read-only; tapping an occupied table opens the order read-only; no `New takeaway`.
- Empty: no floors → "No tables set up for this branch. Takeaway orders still work." (+ link to Floors & tables if `tables.manage`).

## 3. Screen 1b: Order screen `/pos/orders/:orderId`

Two panes on tablet/desktop (`lg:grid lg:grid-cols-[1fr_24rem]`), on phone a tab switch "Menu | Order (3)".

### 3.1 Left: menu (from `GET /branches/{b}/menu?available_only=1`, cached per branch for the session, `Refresh menu` in the overflow)

- Category pills across the top (scroll horizontally) + Search input (client filter on item name/SKU).
- Item grid `grid-cols-2 md:grid-cols-3 xl:grid-cols-4`, each a button card: name (2 lines max), price (`formatRs` of the lowest available variant; "from Rs …" if several sizes).
- Tap item:
  - One available size, no modifier groups → add qty 1 immediately (see 3.3 batching).
  - Otherwise → **Add item modal** (`wide`): size buttons (segmented, show price each), one section per modifier group with its rule text (M3 §1.5: "Required, pick 1", "Optional, up to 3"); options as toggle buttons showing "+ Rs 200.00" / "Free"; radios behaviour when max = 1. Qty stepper (− / number / +, 1–999). Note (`Textarea`, 255, placeholder "e.g. no onion"). Footer: running unit total (client display only) and `Add to order` — disabled until every required group is satisfied, with the unmet group's title turning red and "Pick 1" under it.
- Unavailable variants don't appear (server filter). If the add fails with `item_unavailable`, show the message and reload the menu.

### 3.2 Right: order panel

Top: order number (`#20261207-0042`, number in `font-mono`), type badge (`Dine-in · T4 · 2 guests` or `Takeaway · Kamal`), status badge (§5 colours). Overflow `⋯` menu: `Edit details` (table move / guests / customer / note → PATCH), `Cancel order` (`orders.cancel`), `Refresh`.

Lines list (scrolls): each line = `2 × Chicken Kottu (Regular)`, modifiers under it in `text-xs text-slate-500` ("+ Egg"), note in italics, right side line amount `formatRs(line_subtotal)`; if discounted, strike nothing — show `− Rs 290.00 (10%)` in amber under. Tap a line → **Line sheet** (Modal): `Void line` (danger), `Discount` (if `pos.discount`), `Add again` (re-adds same variant/modifiers via POST lines — the way to change quantity, D4). Voided lines stay in the list, `line-through text-slate-400`, with "Voided: {reason}"; hide behind a "Show voided (2)" toggle, default hidden.

Totals block (sticky bottom of panel):
```
Subtotal              Rs 2,900.00
Discount (Regular guest)  − Rs 290.00   [edit]
Service charge          Rs 261.00
Tax                     Rs 516.78
Total                 Rs 3,387.78   (text-xl font-semibold)
```
While `totals_are_estimate` show `text-xs text-slate-500` "Tax and service charge are estimates until the bill is issued." Rows with 0.00 are hidden except Subtotal/Total.

Action buttons (full width, `lg`): `Order discount` (secondary, `pos.discount`), `Issue bill` (primary, `orders.manage`, disabled with 0 live lines). On a `billed` order these become `Pay` (primary, `payments.take`), `Print bill` (secondary → receipt view), `Reopen` (secondary, `orders.cancel`).

### 3.3 Adding lines

Simple taps add to a **pending tray** at the top of the panel ("3 new items · Send" bar, amber) instead of one request per tap; `Send` (or 2 s after the last tap, or before Issue bill/leaving the page) POSTs `lines` in one call with `version`. Pending lines show with a dashed border and a `×` to drop them locally. Modal adds go straight to the tray too. On success the tray clears and the order reloads from the response.

### 3.4 Reason modals (void line, cancel, reopen, discount)

- **Void line**: shows the line; Reason `Textarea` (3–255, required) with quick chips "Customer changed mind", "Wrong item", "Kitchen issue" that fill it. Button `Void line` (danger). If the line was added by someone else > 5 min ago and the user lacks `orders.cancel`, still allow submit; 403 shows "Only a manager can void this line now." (spec §3 grace rule; the client can't know the grace exactly).
- **Discount** (order or line): segmented `%` / `Rs`, Value (`MoneyInput` or 0–100), Reason (required, chips "Regular guest", "Staff meal", "Complaint"), live preview "Discount: − Rs 290.00" (client cents, display only). `Remove discount` (secondary) when one exists (sends `type: null`). If the user lacks `pos.discount.approve` and the preview is above 10% of subtotal, show amber note under it "Above 10% needs a manager" and keep Save enabled (server decides; 403 text below).
- **Cancel order**: Reason required. Body: "Cancel order #0042? The table will be freed. This can't be undone." Button `Cancel order` (danger). After success → `/pos`.
- **Reopen bill**: Reason required. "Reopen the bill? It will be voided and the order can be changed again." After success the screen returns to the open state.

### 3.5 Issue bill

`Issue bill` → ConfirmModal "Issue bill for Rs 3,387.78 (estimate)? Items can't be changed after this unless a manager reopens it." → POST bill. On success: show the real totals, and open the Pay modal straight away if the user has `payments.take`. Also offer `Print bill` (pre-payment bill print, same receipt view; first print counts as print 1).

## 4. Screen 2: Pay modal (bill + split cash/card)

`Modal wide`, title "Pay bill B20261207-0031". Tablet: two columns — left the bill summary (lines condensed, taxes from `bill.taxes` each row e.g. "VAT 18% Rs 516.78", total, already paid, **Balance due** large), right the tender panel.

Tender panel:
- Method segmented: `Cash` | `Card`.
- **Amount** (`MoneyInput`, default = remaining balance). Quick buttons: `Full balance`, and for cash `Rs 500`, `Rs 1,000`, `Rs 2,000`, `Rs 5,000` which set **Tendered**.
- Cash: **Tendered** (`MoneyInput`, optional, defaults to amount). Show "Change: Rs 112.22" big and green when tendered > amount.
- Card: **Card reference** (`Input`, required, 1–40, placeholder "Last 4 digits or slip no.", `inputMode="numeric"` not forced). No tendered field.
- `Add payment` puts a row in the **Payments list** below (method, amount, tendered/change or ref, `×` remove). Remaining balance updates (cents maths). Card amount above remaining is blocked locally ("Card amount can't be more than the balance").
- Footer: `Cancel`, `Take payment Rs 3,387.78` (primary, `lg`) — sends all rows in one POST with `version` and the idempotency key. Enabled when ≥ 1 row. If the rows don't cover the full balance, the button label is `Take part payment Rs 2,000.00` and a note says "Rs 1,387.78 will still be due".
- Success, `order_status: "paid"`: replace the modal body with a done panel: big ✓ "Paid", "Change due Rs 112.22" (if any, `text-3xl`), buttons `Print receipt` (primary → `/pos/receipt/:billId` in a new tab/window) and `Done` (→ `/pos`). Table freed is implied; no extra text.
- Success but balance left: stay open, list taken payments as completed rows (green tick), reset entry to remaining balance.
- Completed payments on an unpaid bill show a `Void` link if `pos.payment.void` (reason required) → POST payment void → reload.

## 5. Screen 3: Orders list `/pos/orders` (+ `/admin/orders`)

`PageHeader "Orders"`. Filters row: Branch (admin route only; POS uses the bar), Date (`Input type="date"`, default today), Status pills multi-select: `Open` `Billed` `Paid` `Refunded` (= `refunded,partially_refunded`) `Cancelled`, "All" default; Type `Select` (All / Dine-in / Takeaway); Search (order number or customer, 300 ms debounce). Filters live in the URL query so Back works.

Table (cards on phone): Order no. (`font-mono`), Time (`HH:mm` opened), Type + table/customer, Status badge, Total (right, `tabular-nums`), Paid by (from list if present, else blank). Row tap → open orders go to the order screen; others go to order detail. `Pagination` (50).

Status badges: Open `blue`, Billed `amber`, Paid `green`, Partially refunded `amber` "Part refunded", Refunded `grey`, Cancelled `grey` with `line-through` order number.

Footer line under the table: "{n} orders · Paid total Rs …" summed from the current page only, labelled "this page" (no report endpoint in M4).

Empty: "No orders for this day." Error/loading: `Status`.

## 6. Screen 4: Order detail + refunds `/pos/history/:orderId`

Back link "← Orders". `PageHeader` "Order #20261207-0042" + status badge. Right buttons: `Print receipt` / `Reprint` (§8), `Refund` (only `pos.refund` and status `paid` or `partially_refunded`), `Open in POS` (if `open`/`billed` and `orders.manage`).

Cards:
1. **Summary**: type/table/guests/customer, opened by + time, closed time, bill number, note, cancel reason if cancelled.
2. **Items**: bill lines if billed (description, qty, unit, discount, total), else order lines; voided lines shown greyed with reason and who voided.
3. **Totals**: subtotal, discount (reason), service charge, each tax row, total, paid, refunded, **Net received** = paid − refunded.
4. **Payments**: method, amount, tendered/change or ref (masked `****4821`), time, by, status (`Void` badge + reason for voided).
5. **Refunds**: each refund: time, by, method/ref, amount, reason, lines ("1 × Chicken Kottu").
6. **History** (collapsed `<details>`): status changes from the order (if returned) — optional, skip if not in payload.

**Refund modal** (`wide`):
- Mode segmented: `By item` | `By amount`.
- By item: bill lines with "Billed 2 · Refunded 1" and a qty stepper (0..remaining). Line refund preview = `total_amount / qty × n` (cents, display only; server is final).
- By amount: `MoneyInput`, helper "Up to Rs 1,693.89" (= paid − refunded).
- Method `Cash` / `Card` (+ reference required for card), Reason (required, 3–255, chips "Cold food", "Wrong item", "Overcharged").
- Button `Refund Rs 500.00` (danger). Confirm step inside the modal: "Give back Rs 500.00 by cash? This can't be undone." On success close, reload, `Notice success` "Refund recorded".

## 7. Roles: what each one sees

| | Owner | Manager (branch) | Cashier | Kitchen |
|---|---|---|---|---|
| Branch picker | all branches | own branch(es) only (`branchesFor('orders.view')`) | own | own |
| Table picker, open orders | ✓ start/open | ✓ | ✓ | view only, no start |
| Add lines, issue bill, move table | ✓ | ✓ | ✓ | hidden |
| Void own line < 5 min | ✓ | ✓ | ✓ | – |
| Void others' line > 5 min | ✓ | ✓ | button shown, server 403 → message | – |
| Discount ≤ 10% | ✓ | ✓ | ✓ | – |
| Discount > 10% | ✓ | ✓ | amber hint, server 403 | – |
| Cancel order / Reopen bill | ✓ | ✓ | hidden | – |
| Take payment | ✓ | ✓ | ✓ | hidden |
| Void payment | ✓ | ✓ | hidden | – |
| Refund | ✓ | ✓ | hidden | – |
| First print | ✓ | ✓ | ✓ | ✓ |
| Reprint | ✓ | ✓ | hidden after first print | hidden |
| Orders list / detail | ✓ | ✓ | ✓ | ✓ read only |

Rule: **hide** buttons the user's permissions at this branch can never allow (`branchesFor(code).some(b => b.id === branchId)`); **show** buttons where only the server can decide (grace void, >10% discount) and translate the 403. Kitchen sees no action buttons at all; a `Notice` on the order screen: "View only."

## 8. Screen 5: Receipt print view `/pos/receipt/:billId?branch=`

Loads `GET …/bills/{bill}/receipt`. Page has no app chrome. On screen: the receipt centred on grey, with a toolbar above it (`no-print`): `Print` (primary), `Close`. `Print` → `POST …/receipt/printed` **first**, then `window.print()`. If that POST 403s (reprint without `receipts.reprint`) show "Only a manager can reprint a receipt." and don't print. If `bill_void`: "This bill was voided and can't be printed." Auto-print is off (avoid double counts); user taps Print.

Layout (`width: 72mm` content inside 80 mm paper; `@page { size: 80mm auto; margin: 4mm }`; `@media print` hide everything but `.receipt`; font `ui-monospace, monospace` 12 px, line-height 1.3, black on white, no colours/shadows):

```
        Lanka Bites (Pvt) Ltd           (bold, centred)
            Colombo 03
        12 Galle Rd, Colombo 03
          Tel 011 234 5678
   Reg. No PV 12345 · Tax No 1234567   (only lines that exist)
             ** COPY **                (only when is_copy)
--------------------------------------
Bill   B20261207-0031
Order  20261207-0042
Dine-in · Table T4        (Takeaway)
07 Dec 2026, 19:42     Cashier: Nimal
--------------------------------------
Chicken Kottu (Regular) + Egg
  2 x 1,450.00             2,900.00
--------------------------------------
Subtotal                   2,900.00
Discount                    -290.00
Service charge 10%           261.00
VAT 18%                      516.78
VAT 18% (incl.)              (in price, shown as "incl. Rs x" line when present)
TOTAL               Rs 3,387.78     (bold, larger)
--------------------------------------
Card ****4821              2,000.00
Cash                       1,387.78
  Tendered                 1,500.00
  Change                     112.22
Refund (cash)               -500.00  (if any)
--------------------------------------
            Thank you!
```
- Amounts in the body without "Rs" (narrow paper); only TOTAL carries "Rs". Two-column rows use flex `justify-between`; long descriptions wrap on their own line above the qty row.
- Header title: none, or "Receipt" — **never "Tax Invoice"** (spec Q5). Unpaid bill (printed before payment): print "BILL" under the header and "Balance due Rs …" instead of payments.
- Date formatting: `formatDateTime` (Asia/Colombo).

## 9. States

| State | Show |
|---|---|
| Loading | `Status loading`; order screen shows a skeleton of the panel (grey blocks) only on first load; later reloads keep data and disable action buttons. |
| Load error | `Status error` + Try again. Order 404: "This order was not found at this branch." + back to Tables. |
| Network down on a write | `FormError` "The server could not be reached…" — keep the form, the tray and the idempotency key; `Try again` resends the same key. |
| Empty | Table picker / orders list texts above. Menu empty: "No items are available at this branch. Check the Branch menu." |
| Saving | Buttons "Saving…" disabled; pay button "Taking payment…". Never let a double tap send twice (disable on first tap). |
| Success | Close the modal + reload; payment done panel; refund `Notice`. |
| Order not open anymore (someone billed/paid it) | Banner from 409/422 (below), then auto-reload. |

## 10. Error messages (422 / 409 / 403)

Show in `FormError` inside the modal that sent the request, or as a red banner at the top of the order panel for tray sends and direct taps.

| Code | Message |
|---|---|
| `order_version_conflict` (409) | "This order was changed on another device. We've loaded the latest version — check it and try again." (reload the order automatically; keep the tray) |
| `idempotency_key_reused` (409) | "This request was already sent with different details. Close the form and start again." (new key on reopen) |
| `order_not_open` | "This order is no longer open, so items can't be changed. Reopen the bill first." |
| `order_not_billable` | "Add at least one item before issuing the bill." |
| `order_not_cancellable` | "This order can't be cancelled: it has payments or is already closed." |
| `bill_not_reopenable` | "This bill has payments, so it can't be reopened. Void the payments first." |
| `table_unavailable` | "This table is not free (occupied, reserved or out of service). Pick another table." + reload tables |
| `item_unavailable` | "{item} is not available at this branch right now." (name from the request) + reload menu |
| `modifier_selection_invalid` | "Check the choices for {item}: some required options are missing or too many are picked." |
| `discount_exceeds_limit` | "The discount is more than the order total (or over 100%)." |
| `line_already_voided` | "This line was already voided." (reload) |
| `bill_not_payable` | "This bill is already paid or voided." (reload) |
| `payment_exceeds_balance` | "The payments add up to more than the balance due. Lower an amount." |
| `tendered_too_low` | "Cash given is less than the amount. Enter the cash received." |
| `payment_already_void` | "This payment was already voided." |
| `bill_already_paid` | "The bill is fully paid, so payments can't be voided. Use a refund instead." |
| `order_not_refundable` | "Only paid orders can be refunded." |
| `refund_exceeds_paid` | "The refund is more than what's left to refund (Rs {max})." |
| `refund_quantity_exceeded` | "You're refunding more of an item than was billed or is left." |
| `bill_void` | "This bill was voided and can't be printed." |
| 403 on discount | "Discounts above 10% need a manager." |
| 403 on line void | "Only a manager can void this line now." |
| 403 other | "You do not have permission to do this." (existing) |
| `validation_failed` | Field errors under fields; for `lines.N.*` or `payments.N.*` keys, mark that row and show its first message. |

## 11. Out of scope (UI)

KDS, sending to kitchen, live updates (polling only), offline, split bills, table merge, tips, shift cash-up, PDF/email/ESC-POS, customer lookup, barcode scanning, manager PIN pop-up.
