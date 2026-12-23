# M10c: Professional pack, part 2

Source: `docs/m10-spec.md` "Out of scope" (line 17), `docs/feature-roadmap.md`. First release only (spec §17.1): Sri Lanka, LKR, English UI.

Status: **draft by Atlas 2026-12-23**, approved in scope by Sanka ("do it and start next").

Process: one slice at a time. Each slice ends with Pint + lint + build + full `php artisan test` green, Vera tests, Aegis reviews the diff only, then commit. **No push without Sanka.**

## Slices

| Slice | Content | Owners | Aegis focus |
|---|---|---|---|
| **c1** | Pickup/delivery order types, waiter assignment, QR "Your orders" after reload | Forge (schema+API), Pixel (UI) | delivery PII, assignment authz |
| **c2** | Split bill by item / by seat | Forge, Pixel | money totals, refunds, offline |
| **c3** | Promotions (item + time based) | Forge, Pixel | price tampering, stacking |
| **c4** | KDS hold, timers, KOT print | Forge, Pixel | none special |
| **c5** | Floor plan editor, scheduled menus | Pixel, Forge | none special |
| **c6** | Menu import/export (CSV) | Forge, Pixel | CSV injection, upload limits |

## c1. Order types, waiter assignment, QR reload

**Decisions (Atlas)**
1. `order_type` gains `pickup` and `delivery` (keep `dine_in`, `takeaway`). `pickup` and `delivery` have no table, same rule as `takeaway`.
2. `pickup` needs `customer_name` + `customer_phone`; optional `pickup_at`. `delivery` needs name, phone and `delivery_address` (text, max 500); optional `delivery_fee` (decimal ≥ 0, `BigDecimal`), added to the bill as its own line, not taxed in this release.
3. No rider/driver tracking, no aggregator integration (out of scope).
4. Orders get nullable `assigned_user_id` (waiter). Set on open (default: the opener if they have `pos.order`), changed via `PATCH /branches/{b}/orders/{id}/assign` with body `{version, assigned_user_id: uuid|null}` (`version` is the order's current version; a stale one is 409) and `pos.order.assign` (Manager; there is no Supervisor role, Owner holds everything). The assignee must be active and hold `orders.manage` in the order's branch (else 422 on `assigned_user_id`). Allowed on open or billed orders. Audited as `order_assigned`. Candidates: `GET /branches/{b}/waiters` (`orders.view`, branch scope) returns `[{id, name}]` of those users.
5. Tables get nullable `assigned_user_id` (section waiter). A new dine-in order on that table defaults its assignee to it.
6. Order list filter `assigned_user_id`; `mine=1` shortcut.
7. Phone and address appear only to users with `orders.view` on that branch; never in broadcasts or logs.
8. QR reload: `GET /api/public/qr/{token}` returns the session's existing orders (ids, status, line count) when the cookie session is still open, so the customer page shows "Your orders" after a reload. No prices beyond what the page already shows.

**Schema (tenant migration)**: `orders.order_type` check widened; `orders.pickup_at`, `orders.delivery_address`, `orders.delivery_fee`, `orders.assigned_user_id` (FK users); `dining_tables.assigned_user_id`. Index `(branch_id, assigned_user_id, status)`.

**Offline**: offline-queued orders accept the new types; validation is re-run on sync and a refusal follows the existing M6 conflict path.

**Tests (Vera)** under `tests/Feature/M10c/`: each type's required fields, takeaway-style no-table rule, delivery fee on bill, assignment authz + branch scope + audit, filter, PII absent from broadcast payload, QR reload returns orders only for the same open session.

## c2. Split bill by item and by seat (decisions, Forge)

1. A split is made on an **issued bill with no payments**. The bill stays the order's one live bill (refunds, receipts, reports unchanged); its parts are child bills in `bill_splits` (+ `bill_split_lines`). 2 to 20 parts. One live split per bill.
2. **By item**: the client sends parts, each a list of `{bill_line_id, quantity}`. Quantities may be fractional (3 dp) to share an item; every bill line must be shared out exactly in full (`split_lines_mismatch`, 422).
3. **By seat**: `order_lines.seat_no` (1..99, optional, set on add-lines or `PATCH .../lines/{line}/seat` while open). One part per seat, labelled "Seat n"; lines without a seat are shared evenly between the seats (3 dp, remainder on the last). Fewer than two seats: `split_needs_seats` (422).
4. **Money**: each bill column (subtotal, discount, service charge, tax, delivery fee, grand total) is shared in proportion to the matching bill-line amounts in each part, `BigDecimal`, cents rounded down with the remainder on the last part, so every column of the parts sums **exactly** to the bill. Delivery fee follows the line totals.
5. **Payments**: on a split bill each payment names `split_id`; missing → `split_required` (422); more than the part's balance → `payment_exceeds_balance`. A part is paid at zero balance; the bill and order are paid when all parts are. Voiding a payment reopens its part. Offline payments without a part go to the conflict queue.
6. **Undo**: `DELETE .../split` while no part has a payment (`split_has_payments`, 409); parts are voided, kept for audit, and the bill can be split again. Reopening the bill voids its parts.
7. Every split write takes the order `version` (stale → 409) and bumps it. Permission `orders.manage` with branch scope. Audited (`bill_split`, `bill_unsplit`).

## c3. Promotions, item and time based (decisions, Atlas)

1. Table `promotions` (tenant): name, `type` `percent|fixed` (fixed = LKR off per unit), `value` (`BigDecimal`; percent 0.01–100, fixed > 0 and never above the unit price: the line can't go below zero), target = menu items and/or categories (`promotion_targets`), optional branch scope (null = all branches), `starts_at`/`ends_at` (nullable dates), optional weekday set + daily `time_from`/`time_to` (happy hour; Asia/Colombo, a window past midnight allowed), `active`.
2. **Server-side only.** When lines are added (online, QR and offline sync) the server picks the promotion and writes `promotion_id`, `promotion_name` and `promotion_discount` onto the order line. Any client price or discount field is ignored. The bill recomputes from the lines, so tax applies to the price after the promotion.
3. **No stacking:** best single promotion per line (largest discount; tie → lowest id). A line promotion and a manual bill discount may both apply; the manual one works on the post-promotion subtotal.
4. Evaluated at the time the line is added (offline: the line's client timestamp, capped at sync time; a timestamp in the future is treated as now). A promotion edited or ended later does not change existing lines.
5. Permission `menu.manage` (CRUD at `/api/v1/promotions`, `whereUuid`), audited `promotion_created|updated|deleted`. Deleting an in-use promotion soft-deletes it.
6. Bill, receipt and reports show the promotion discount per line; the sales report gets a "Promotions" total. Splits (c2) share it through the line amounts.

**Tests (Vera)**: percent and fixed, item vs category target, best-of with no stacking, date window, weekday + time window (incl. past midnight), branch scope, inactive ignored, client-sent price ignored, tax on post-promotion price, offline sync timestamp rule, split bill sums still exact, CRUD authz + audit.

**Built (Forge)**: `Modules/Promotions` (engine + CRUD), tenant migration 000006. The promotion counts as a line discount in the tax calculation; D8 discount approval leaves promotions out. A fixed value above the unit price is capped at apply time. Deleting an unused promotion removes it; one used on lines is soft-deleted. The QR menu shows a variant's `promotion {name, price}` running now (preview only). The sales summary adds `promotions` (also included in `discounts`).

## M10c backlog (not blocking)

- Mixed-tax split: one part's breakdown can be a cent off its own grand total (columns still sum exactly across parts).
- Composite FK `payments(bill_split_id, bill_id)` → `bill_splits(id, bill_id)` (app already checks in `splitFor`).
- Split UI: partial-quantity sharing of one line (API supports it).

## c2–c6

Detailed decisions are written at the start of each slice (same format), so they reflect what c1 teaches. Fixed now:
- **c2**: a split creates child bills from one order; sum of child bills must equal the order total exactly (`BigDecimal`, rounding remainder on the last bill). Seat = optional `seat_no` on order lines.
- **c3**: promotions computed server-side only; client price is never trusted. No stacking in this release: best single promotion per line.
- **c4**: KOT is a browser print of an 80 mm ticket; no ESC/POS driver.
- **c6**: CSV only (no Excel); formula-leading cells escaped on export.

## c6. Menu CSV import/export (decisions, Atlas)

Scope: business-level menu items + variants (one row per item, or per variant). Not modifiers, branch prices or tax profiles (backlog).
- **Columns (fixed, header required):** `item_id` (blank = new), `category`, `name`, `description`, `variant` (blank = item row), `base_price`, `sort_order`, `is_active` (`yes`/`no`).
- **Export:** `GET /menu-items/export` (`menu.view`), UTF-8 with BOM, CRLF. Any cell starting with `= + - @ \t \r` is prefixed with `'`; import strips one leading `'` before those chars.
- **Import:** `POST /menu-items/import` (`menu.manage`), multipart `file` + `mode=preview|apply`. Limits: `.csv`/`text/csv`, ≤ 1 MB, ≤ 2,000 data rows; else 422 `csv_too_large`.
  - Preview validates every row and returns per-row `create|update|unchanged|error` with messages; nothing written.
  - Apply re-validates; any error row → 422 with the row list, nothing written (all-or-nothing, one transaction).
  - `item_id` must belong to this business (else row error, never a cross-tenant lookup). Unknown `category` name → row error (no auto-create). Duplicate `name` within a category → error.
  - Prices via `BigDecimal`, ≥ 0, max 2 dp. Rows never delete; missing items are left as is.
  - One audit row `menu.import` with counts (created/updated).
- **UI (Pixel):** admin menu page: "Export CSV" button; "Import CSV" → upload → preview table (errors highlighted, counts) → "Apply". Uses `shared/api.ts`.

## c5. Floor plan editor (decisions, Atlas; done before c4 at Sanka's request)

Spec §6.5 (`restaurant_tables`: pos_x, pos_y, width, height, shape). Scope: per-floor layout editor in admin, read-only live floor view in POS.

**Schema (Forge)** — new tenant migration, nullable so existing tables keep working:
- `restaurant_tables`: `pos_x`, `pos_y`, `width`, `height` (smallint, grid units, canvas 0–100 x 0–100, w/h 2–30), `shape` (`rect|round`, default `rect`), `rotation` (smallint, 0/90/180/270, default 0).
- Tables with null `pos_x` = "unplaced"; the editor lists them in a side tray.

**API (Forge)**
- `GET /branches/{branch}/tables` and floors: add layout fields to the presenter.
- `PUT /branches/{branch}/floors/{floor}/layout` — `permission:tables.manage`, `whereUuid`, branch scope check. Body `{ tables: [{id, pos_x, pos_y, width, height, shape, rotation}] }`, max 200. One DB transaction, all-or-nothing.
- Rules (`RuleViolation`, 422): every id belongs to this branch + floor and is not archived (`table_not_on_floor`); in-bounds (`layout_out_of_bounds`); no two rectangles overlap (`layout_overlap`, bounding boxes, rotation 90/270 swaps w/h). Ids not sent are left unchanged.
- One audit entry per save (`floor.layout_updated`, count of tables moved).
- Tests in `tests/Feature/M10/`: happy path, foreign table, other branch, overlap, out of bounds, no permission, unplaced stays null.

**UI (Pixel)**
- Admin `features/tables`: "Layout" tab per floor. Grid canvas (snap to 1 unit), drag to move, handle to resize, buttons for shape/rotate, tray of unplaced tables, Save (one PUT) / Discard. Show server rule errors inline. Pointer events, works with touch (tablets).
- POS: floor view renders the saved layout with live table status colours (existing status data); tap table = same action as today's table list. Falls back to the current list when a floor has no placed tables.
- Through `shared/api.ts`; types in `shared/types.ts`. Works at 768 px wide.

**Out of scope:** walls/decor objects, table combinations drawn on plan, multi-select drag.

## c4. KDS hold, timers, KOT (decisions, Atlas)

Builds on M5 (`docs/m5-spec.md` §5). Existing ticket-level warn/late timers (branch `warn_minutes` / `late_minutes`) stay.

**Hold / fire (course control)**
- `kitchen_tickets.status` gains `held` (not in `ACTIVE`). Add `held_at`, `fired_at` (nullable timestamps).
- `POST /branches/{b}/orders/{o}/send` accepts optional `hold: bool` (default false). Held tickets are created but not shown on the active board.
- `POST /branches/{b}/kitchen/tickets/{t}/fire` (`kds.send`): `held` → `new`, sets `fired_at`, resets `received_at` to now (timers count from fire), broadcasts as a new ticket. Fire on a non-held ticket: 409 `ticket_not_held`.
- `POST /branches/{b}/kitchen/tickets/{t}/hold` (`kds.update`): only from `new` (nothing started); else 409 `ticket_not_holdable`.
- Permissions are intentional: hold is a kitchen action (`kds.update`), fire is a front-of-house send (`kds.send`).
- `GET …/kitchen/tickets?status=held` lists them. Kitchen events: `held`, `fired`. Audit both.

**Timers**
- `menu_items.prep_minutes` (smallint nullable, 1–240). Ticket payload adds `target_minutes` = max `prep_minutes` of its live items, else branch `late_minutes`.
- KDS card: late when elapsed ≥ `target_minutes`; warn at 75 % of target. Held tickets show "Held" and no timer.

**KOT print**
- Browser print of an 80 mm ticket (no ESC/POS). One KOT per station ticket: branch, station, ticket no., order no., table/order type, waiter, time, lines with qty, modifiers, notes, seat; "HELD" or "REPRINT" banner when applicable.
- `POST …/kitchen/tickets/{t}/kot-printed` (`kds.view`) increments `kot_print_count`, returns the ticket; count > 1 prints "REPRINT". Payload adds `kot_print_count`.
- POS: after Send, optional auto-print (per-device setting in localStorage) plus "Print KOT" on the order; KDS: "Print KOT" in the card's ⋯ menu.

**Out of scope:** auto-fire by timer, per-course numbering, printer drivers.

**Tests (Forge):** send with hold, fire/hold transitions + 409s, held hidden from active list, target_minutes calc, kot-printed count, permissions, branch scope.

## c7. Scheduled menus (decisions, Atlas)

1. Table `menu_availability_schedules` (spec data model): `id`, `menu_item_id`, nullable `branch_id` (null = all branches), `day_of_week` (0=Sun..6), `start_time`, `end_time` (HH:MM, end > start; a window cannot cross midnight this release: enter it as two rows, e.g. 22:00–23:59 on the first day and 00:00–02:00 on the next day; note the end time is exclusive, so 23:59 leaves the last minute out). Tenant migration.
2. Rule: an item with **no** schedule rows is always available. An item with rows is available only when the current local time (Asia/Colombo, branch timezone if set) falls inside a row matching the weekday and (branch or null). Branch-specific rows override null rows for that branch.
3. Server is the source of truth: one `MenuScheduleService::isAvailable(item, branch, at)` used by POS order add, QR public menu + QR order, and offline sync. Sync uses the event's `occurred_at` (clamped like promotions/business date), not server now. An `order.item_added` whose `occurred_at` is earlier than the later of the user's open shift start and the device's last successful sync is not applied: it goes to the conflict queue as `occurred_at_backdated` (Aegis review).
4. Refusal: `RuleViolation('item_not_scheduled', '<name> is not available at this time.', 422)`. Public QR menu hides unscheduled items; POS menu returns them with `available_now:false`.
5. API: `GET /menu-items/{item}/schedules` (`menu.view`), `PUT /menu-items/{item}/schedules` (`menu.manage`) replaces the full list `{schedules:[{branch_id|null, day_of_week, start_time, end_time}]}`, max 50 rows, branch must belong to the item's business, overlapping rows on same day+branch = 422. Audited `menu_schedule_updated`.
6. UI: schedule editor on the item edit screen (weekday chips + time range rows); POS greys out items with `available_now:false`.
7. Out of scope: whole-menu sets (breakfast/lunch menus), holiday calendars, price-by-time (that is promotions/happy hour).
