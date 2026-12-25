# M13: Channels (reservations, online ordering, kiosk)

Source: `docs/feature-roadmap.md` §M13 (G, H, I). First release scope: Sri Lanka, LKR, English UI. Atlas, 2026-12-25.
Builds on M3 tables (`Modules/Tables`), M8/M12 customers, M10b QR ordering (`Modules/Qr`: public token, rate limits, menu channel),
M10c order types `pickup`/`delivery` + `delivery_fee`, M10d menu channels, M11/M12 conventions (uuid, timestampTz, BigDecimal money,
string + CHECK, composite `(branch_id, business_id)` FKs, `RuleViolation`, branch scope, presenters, audit).
Flow per slice: Forge backend → Dax migration review → Pixel UI → full suite (one at a time) + `pint --test` + `npm run lint` +
`npm run build` → commit. Aegis + Vera review the M13 diff at the end. No push without Sanka's ok.

## Slices
| Slice | Content | Owner |
|---|---|---|
| a | Reservations & waitlist (I) + M12 carry-overs (below) | Forge, then Pixel |
| b | Public online ordering per branch: pickup/delivery, zones, fee, minimum, accept → prepare → dispatch → complete (G) | Forge, then Pixel |
| c | Self-service kiosk: full-screen touch UI, kiosk menu/availability, order number, KDS routing, pay at counter (H) | Forge, then Pixel |

## Out of scope (M13)
- Third-party delivery connectors (PickMe Food, Uber Eats), payment gateways / card terminals, SMS/email confirmations: M14 (R).
  Online and kiosk orders in M13 are **pay at counter / cash on delivery**; payment is taken on the POS as today.
- Deposits / prepaid reservations, table-availability optimisation, public reservation booking page (staff-entered only in M13a).

## a. Reservations & waitlist + carry-overs

### Decisions
1. **Reservations** `reservations` (branch, optional customer_id, guest_name, guest_phone, party_size 1–100, starts_at timestampTz,
   duration_minutes default from branch `reservation_default_minutes` 90, special_requests ≤500, status
   `pending|confirmed|seated|completed|cancelled|no_show`, optional table_id (composite FK to same branch), source `phone|walk_in|admin`,
   cancel_reason). Customer link optional; phone normalised like M8 customers.
2. **Status flow:** pending → confirmed → seated → completed; pending/confirmed → cancelled (reason required) or no_show
   (only after starts_at). Anything else `reservation_invalid_transition` 409. Every change audited with actor.
3. **Table allocation:** a table may hold overlapping reservations only if they don't overlap in time (starts_at .. starts_at+duration,
   pending/confirmed/seated only) → `reservation_table_conflict` 409. `party_size` > table seats → `reservation_capacity` 422.
   Seating sets the table `occupied` (same rule as opening a dine-in order) and may open a dine-in order (optional `open_order`).
   Tables list shows `next_reservation {id, starts_at, guest_name}` within 2h for floor tiles.
4. **Waitlist** `waitlist_entries` (branch, guest_name, guest_phone, party_size, quoted_wait_minutes, status
   `waiting|notified|seated|left`, position by created_at). Estimated wait = quoted, else average (seated_at − created_at) of the
   last 20 seated entries at that branch today, else null. Seating an entry may assign a table.
5. **History / notes:** reservations with a customer appear on the customer detail (last 20); customer notes (M12a) are shown on the
   reservation detail. Date list filters by branch-local day (branch timezone, like `AttendanceController::period`).
6. **Permissions:** `reservations.view` (Cashier, Manager), `reservations.manage` (Manager, Cashier). Module code `reservations`
   (licence), routes `module:reservations`.

### Carry-overs from M12 (Aegis/Vera Low items)
7. **PIN spraying:** clock-in by PIN also limited per device/IP: `config('rms.staff.pin_device_max_attempts')` (default 20) failed
   PINs per 10 minutes per `tenant + branch + IP`, then `pin_locked` 429 for that device regardless of employee code. Tested.
8. **Rota grid timezone:** rota API returns `branch_timezone`; the grid renders times and day columns in that zone, not the browser's.
9. **Approval-limit refresh:** after saving the expense approval limit, the branch list in auth state reloads so the form shows the
   new current value at once.

### a. API (Forge fills in when built)

All under `/api/v1`, `X-Tenant` + Sanctum, `module:reservations`, branch-scoped (other branch → 403; unknown/other-branch id → 404).
Times are ISO 8601; lists filter by **branch-local day**. Errors use `error.code`.

| Method | Path | Permission | Body / query | Returns |
|---|---|---|---|---|
| GET | `/branches/{branch}/reservations` | reservations.view | `?date=YYYY-MM-DD` (branch-local, default today), `?status=` | Reservation[]; `meta.branch_timezone`, `meta.date` |
| POST | `/branches/{branch}/reservations` | reservations.manage | `guest_name` (required without `customer_id`), `guest_phone`, `customer_id`, `party_size` 1–100, `starts_at`, `duration_minutes` 15–720 (default branch `reservation_default_minutes`), `special_requests` ≤500, `table_id`, `source` phone\|walk_in\|admin (default phone), `status` pending\|confirmed (default pending) | 201 Reservation |
| GET | `/branches/{branch}/reservations/{id}` | reservations.view | | Reservation + `customer_notes[] {id, kind, body}` (empty without customers.view) |
| PATCH | `/branches/{branch}/reservations/{id}` | reservations.manage | any create field except source/status; pending/confirmed only | Reservation |
| POST | `/branches/{branch}/reservations/{id}/status` | reservations.manage | `status` confirmed\|seated\|completed\|cancelled\|no_show; `reason` (cancel, 3–255); `table_id`, `open_order` bool (seat; open_order also needs orders.manage) | Reservation |
| GET | `/branches/{branch}/waitlist` | reservations.view | `?include_closed=1` adds today's seated/left | Entry[] in queue order; `meta.average_wait_minutes`, `meta.branch_timezone` |
| POST | `/branches/{branch}/waitlist` | reservations.manage | `guest_name`, `guest_phone`, `party_size` 1–100, `quoted_wait_minutes` 0–600 | 201 Entry |
| POST | `/branches/{branch}/waitlist/{id}/status` | reservations.manage | `status` notified\|seated\|left; `table_id` (seat, optional) | Entry |

**Reservation:** `id, branch_id, customer_id, guest_name, guest_phone, party_size, starts_at, ends_at, duration_minutes, special_requests,
status, source, cancel_reason, table_id, table_code, order_id, seated_at, created_at`.
**Entry:** `id, branch_id, guest_name, guest_phone, party_size, quoted_wait_minutes, status, position (open only), estimated_wait_minutes
(open only: quoted, else today's average, else null), table_id, table_code, notified_at, seated_at, left_at, created_at`.

**Errors:** `reservation_invalid_transition` 409 (details `from`, `to`; also no_show before starts_at), `reservation_not_editable` 409,
`reservation_table_conflict` 409 (details `reservation_id`), `reservation_capacity` 422 (details `seats`), `table_unavailable` 422 (seat on a
non-available table), `waitlist_invalid_transition` 409, `phone_invalid` 422; other-branch `table_id`/`customer_id` → 422 validation.

**Elsewhere:**
- `GET /branches/{branch}/tables`: each table has `next_reservation {id, starts_at, guest_name}` or null (pending/confirmed starting from 30 min ago
  to 2 h ahead; null without reservations.view).
- `GET /customers/{id}`: `recent_reservations[] {id, starts_at, party_size, status, branch_id, branch_name}` (last 20, branches with reservations.view).
- Branch `reservation_default_minutes` (int 15–720, default 90) on GET/PATCH `/branches/{branch}`.
- `GET /branches/{branch}/rota`: `meta.branch_timezone` (decision 8).
- PIN clock (decision 7): after `rms.staff.pin_device_max_attempts` (env `RMS_STAFF_PIN_DEVICE_MAX_ATTEMPTS`, 20) wrong PINs per tenant+branch+IP
  in 10 min → `attendance_pin_locked` 429 with `details.scope = "device"`.

## b. Online ordering (pickup + delivery) + carry-over
Spec §6.13 (online_order_settings, delivery_zones, delivery_orders, delivery_status_history, delivery_assignments).
Reuse M10b `Modules/Qr` public patterns (public token/slug route, rate limits, menu channel `online`, server-side pricing) and
M10c order types `pickup`/`delivery` + `delivery_fee`. New module `Modules/Online`, licence code `online_ordering` (needs `pos`).

### Decisions
1. **Settings per branch** (`online_order_settings`): enabled, pickup_enabled, delivery_enabled, minimum_order (BigDecimal),
   pickup_prep_minutes, delivery_minutes, accepting_orders toggle, opening hours reuse branch hours if present (else always open).
   Manage with `online.manage`; view `online.view`.
2. **Delivery zones**: name, delivery_fee, minimum_order override (nullable), status active/archived. No map polygons in M13:
   customer picks a zone from a list (boundary = text description). Archive, never delete.
3. **Public API** (no auth, `X-Tenant` + branch public slug/token, throttled like QR): GET store (settings, zones, menu for channel
   `online` with availability), POST quote (server prices items, modifiers, tax, fee; nothing trusted from client), POST order
   (name, phone LK-validated, pickup|delivery, zone + address text for delivery, notes, idempotency key). Returns order number +
   public tracking token; GET tracking by token shows status + ETA only (no PII beyond first name).
4. **Refusals**: store closed/not accepting, pickup/delivery disabled, below minimum (`online_below_minimum`, details.minimum),
   zone inactive, item unavailable/not on online channel, honeypot/rate limit. All via `RuleViolation`.
5. **Flow** (`online_status`): pending → accepted → preparing → ready → (pickup: completed | delivery: out_for_delivery → delivered)
   ; pending/accepted → rejected/cancelled with reason. Accept sends items to KDS (existing routing). History rows in
   `delivery_status_history`-style table `online_order_events` (append-only, user, at). Staff perms: `online.orders` view/act.
6. **Payment**: pay at counter / cash on delivery; the order is settled on POS as today. Never marked paid by the public API.
7. **Rider assignment**: optional employee (M12b employees, branch-scoped) on delivery orders; assigned_at stored.
8. **Realtime**: new online order broadcasts to the branch channel (Reverb) so the staff queue updates; polling fallback.
9. **Carry-over (Sanka decision)**: waitlist seat (and reservation seat) at a table with a reservation starting within
   the branch default reservation length returns success plus `meta.warnings[] = {code: reservation_soon, starts_at, guest_name}`;
   never blocks. Frontend shows it.

### b. API (Forge fills in when built)

Licence module `online_ordering` (needs `pos`, in the standard plan). Permissions: `online.view`, `online.manage`
(Manager), `online.orders` (Manager, Cashier). Staff routes sit under `/api/v1/branches/{branch}/online`, with branch scope.
Money is a string with 2 decimals. Times are ISO 8601 UTC.

Staff:
- `GET /settings` (online.view) returns `{branch_id, configured, public_slug, enabled, accepting_orders, pickup_enabled,
  delivery_enabled, minimum_order, pickup_prep_minutes, delivery_minutes, open, updated_at}`. Before the first save,
  `configured=false` and the defaults are returned.
- `PUT /settings` (online.manage) takes any of the fields above.
  - `public_slug` is required on the first save: lowercase `a-z0-9-`, 3–60 characters, unique across the tenant.
  - Minutes are 0–600; `minimum_order` is 0–1,000,000.
- `GET /zones?status=active|archived` (online.view) returns `[{id, name, delivery_fee, minimum_order|null,
  boundary_description, status, sort_order, updated_at}]`.
- `POST /zones` (online.manage) takes `{name, delivery_fee, minimum_order?, boundary_description?, sort_order?}` and returns 201.
- `PATCH /zones/{zone}` (online.manage) takes the same fields plus `status`. Archive with `status: "archived"`; zones
  are never deleted. Active zone names are unique per branch, case-insensitive (422 on `name`).
- `GET /orders?status=a,b&fulfilment=pickup|delivery&date=Y-m-d` (online.orders):
  - Without `status`, it returns the open queue (pending to out_for_delivery), oldest first, at most 300.
  - `meta.poll_seconds=20` is the polling fallback interval.
  - Each card is `{id, order_id, order_number, order_status, online_status, next[], fulfilment, customer_name,
    customer_phone, delivery_address, zone{id,name}|null, note, eta_at, reason, rider{employee_id,name}|null,
    rider_assigned_at, grand_total, line_count, placed_at, updated_at}`.
  - `next[]` lists the statuses the order can move to now; drive the buttons from it.
- `GET /orders/{id}` returns the card plus `lines[{name, variant, qty, modifiers[], components[], note, price,
  promotion}]`, `totals{subtotal, discount_total, service_charge_total, tax_total, delivery_fee, grand_total}` and
  `events[{type: placed|status|rider, from, to, reason, rider_employee_id, user_id, at}]`.
- `POST /orders/{id}/status` takes `{status, reason?}` and returns the detail.
  - `reason` (3–255 characters) is required for `rejected` and `cancelled`.
  - A step that is not allowed returns 409 `online_invalid_transition` with details `{from, to, allowed}`.
  - `accepted` sends the lines to the KDS and sets `eta_at` (pickup prep minutes or delivery minutes).
  - `rejected` and `cancelled` cancel the POS order. If it has been paid, this returns 409 `order_not_cancellable`.
  - `completed` and `delivered` do not settle payment; the order is paid at the POS as usual.
- `PUT /orders/{id}/rider` takes `{employee_id|null}`.
  - The employee must be active and linked to this branch (422 on `employee_id`).
  - Only an open delivery order can take a rider (409 `online_rider_not_allowed`).
- Realtime: the private channel `tenant.{tenantId}.branch.{branchId}.foh` receives the event `online.order.created` with
  `{online_order_id, order_id, order_number, fulfilment}`. On this event, refetch the queue.
- Menu: items opt in with `channels` containing `"online"` (`MenuItem` PATCH `channels`). Existing items are not opted in.

Public (no auth): base `/api/public/online`, header `X-Tenant: <slug>` or a verified domain.
- Writes need an `Origin` of the app URL, `QR_ALLOWED_ORIGINS` or the verified domain (otherwise 403), and a JSON body
  (otherwise 415). This is the QR guard.
- Without the licence: 423 `online_not_licensed`.
- Responses are `Cache-Control: no-store`.
- `GET /{slug}` returns `{branch{name, currency}, open, pickup_enabled, delivery_enabled, minimum_order,
  pickup_prep_minutes, delivery_minutes, zones[{id, name, delivery_fee, minimum_order, boundary_description}],
  categories[]}`. `categories` has the same shape as the QR menu (items, variants with price/available/promotion,
  modifier_groups, combo_groups).
  - An unknown slug, a disabled store and an inactive branch all return 404 `online_store_not_found`.
  - A store that is not accepting orders still loads, with `open=false`.
- `POST /{slug}/quote` takes `{fulfilment: pickup|delivery, zone_id (delivery), lines[{menu_item_id, variant_id?,
  modifier_ids[], components[{group_id, item_variant_id}]?, qty 1–50, note?}]}` and returns `{lines[], totals{}}`.
  Nothing is saved.
- `POST /{slug}/orders` takes the quote body plus `{idempotency_key (8–64, A-Za-z0-9_-), name, phone, address (delivery),
  notes?, website (honeypot, leave empty)}`.
  - Returns 201 `{order_number, tracking_token, status, fulfilment, totals, placed_at}`.
  - Sending the same key again returns the same answer and the same token.
- `GET /track/{token}` returns `{order_number, status, fulfilment, first_name, eta_at, branch_name, placed_at,
  updated_at}`. An unknown token returns 404 `online_order_not_found`.
- Refusals return `error.code` as follows:

  | Code | Status | Meaning |
  |---|---|---|
  | `online_store_closed` | 423 | Store is closed or not accepting orders |
  | `online_pickup_disabled` / `online_delivery_disabled` | 422 | That fulfilment type is off |
  | `online_zone_inactive` | 422 | Zone is missing or archived |
  | `online_below_minimum` | 422 | details `{minimum, subtotal}`; the zone minimum overrides the branch minimum and is compared with the subtotal before the fee |
  | `online_item_unavailable` | 422 | details `{menu_item_ids}` |
  | `item_not_on_channel` | 422 | Item is not on the online channel |
  | `online_order_too_large` | 422 | Over the 100,000 cap |
  | `phone_invalid` | 422 | Phone is not a valid LK number |
  | `online_refused` | 422 | Honeypot was filled |
  | `rate_limited` | 429 | Has a `Retry-After` header |
- Limits:
  - Per IP: 60 store views a minute, 30 quotes a minute, 5 orders per 10 minutes, 60 tracking views a minute.
  - Per branch: 120 orders per 10 minutes.
  - Per tenant: 600 requests a minute.
  - Per IP: 20 not-found answers per 10 minutes.

Decision 9: `POST /branches/{b}/reservations/{id}/status` and `POST /branches/{b}/waitlist/{id}/status` with
`status=seated` return `meta.warnings[]`, empty or containing `{code: reservation_soon, starts_at, guest_name,
reservation_id}`. A warning is added for each other pending or confirmed reservation on that table starting within
`reservation_default_minutes` from now.

## c. Self-service kiosk + carry-over

### Carry-over from M13b (Aegis Low)
- Public `POST .../orders` `idempotency_key`: `min:16` (was 8), still `max:64` + `[A-Za-z0-9_-]`. Same rule for kiosk orders. Test: 15 chars → 422.
- Kept open (later): quote builds and rolls back an order (number gaps); 5 orders / 10 min per IP.

### Decisions (Atlas, 2026-12-25)
1. **Kiosk device.** Staff with `kiosk.manage` create a kiosk per branch (`kiosk_code`, name, status `active|disabled`). Pairing returns a
   one-time device token (shown once; stored hashed, like M10b QR tokens). Kiosk calls use `X-Kiosk-Token`; disabled/unknown → 401, no
   detail. Re-pair rotates the token. `last_seen_at` updated (throttled, ≤1 write/min). No `kiosk_sessions` table in M13c.
2. **Menu.** Menu channel `kiosk` (M10d) + live availability; items off the channel are refused at order time (server-side pricing only).
3. **Order.** `source=kiosk`, type `takeaway` or `dine_in` (eat-in, no table), customer first name optional. Unpaid; customer pays at the
   counter on the POS. Response: order number (big on screen) + total. LKR 100,000 cap. Idempotent on (kiosk, key), key ≥16 chars.
4. **Kitchen routing.** Branch setting `kiosk_send_to_kitchen`: `on_payment` (default) | `on_place`. `on_payment` fires to KDS when the POS
   settles it. Unpaid kiosk orders auto-cancel after `kiosk_unpaid_timeout_min` (default 30) via scheduled command; never if paid.
5. **Staff side.** POS order list shows kiosk orders as "Awaiting payment" with the number; foh broadcast `kiosk.order.created`, no PII.
6. **Limits.** Per kiosk 10 orders/min, 60 menu reads/min; tenant module `kiosk` (licence gated like `online_ordering`).
7. **UI.** Full-screen touch at `/k/`, large targets (≥56px), idle reset to welcome after 90 s with a 10 s warning, English, LKR.

### c. API (Forge, built 2026-12-25)
Staff (`tenant` + `auth:sanctum` + `module:kiosk` + `permission:kiosk.manage`, `whereUuid`, branch scope via `Access::authorizeBranch`):

| Method | Path (`/api/v1`) | Notes |
|---|---|---|
| GET | `/branches/{branch}/kiosks` | list: `id, kiosk_code, name, status, paired, paired_at, last_seen_at` (never the token or hash) |
| POST | `/branches/{branch}/kiosks` | `kiosk_code` (`[A-Za-z0-9-]`, ≤20, unique per branch, case-insensitive), `name` → 201 |
| PATCH | `/branches/{branch}/kiosks/{kiosk}` | `name`, `status` `active\|disabled` (disabled → device gets 401 at once) |
| POST | `/branches/{branch}/kiosks/{kiosk}/pair` | pair or re-pair; returns `device_token` (48 chars) once; old token stops working; 409 `kiosk_disabled` |
| GET/PUT | `/branches/{branch}/kiosk/settings` | `send_to_kitchen` `on_payment\|on_place`, `unpaid_timeout_min` 5–240; GET without a row gives defaults with `configured=false` |

Device (`/api/public/kiosk`, `tenant` + `GuardPublicQr:kiosk`: 423 `kiosk_not_licensed`, writes need Origin + JSON; header `X-Kiosk-Token`):

| Method | Path | Notes |
|---|---|---|
| GET | `/menu` | `kiosk{name,kiosk_code}`, `branch{name,currency}`, `categories` (channel `kiosk`, live availability) |
| POST | `/quote` | `dining` `takeaway\|eat_in`, `name?`, `lines[]` (`menu_item_id, variant_id?, modifier_ids[], components[], qty 1–50, note?`, ≤30) → `lines, totals`; rolled back |
| POST | `/orders` | same + `idempotency_key` (16–64, `[A-Za-z0-9_-]`) → 201 `order_number, dining, status=awaiting_payment, totals, placed_at`; replay on (kiosk, key) returns the first order |

- Errors: unknown/disabled/unpaired token or inactive branch → 401 `unauthenticated` (same message). Off-channel item → 422 `item_not_on_channel`;
  unavailable → 422 `kiosk_item_unavailable`; over LKR 100,000 grand total → 422 `kiosk_order_too_large`.
- Limits (keys carry the tenant id): per kiosk 60 menu/min, 30 quote/min, 10 orders/min; per IP 20 failed tokens / 10 min → 429 + `Retry-After`.
- Orders: POS order `kiosk_id` set, `opened_by` null, eat-in = `dine_in` with no table, lines `source=kiosk`. POS order JSON adds
  `source` (`kiosk`|null) and `awaiting_payment`. A kiosk order on `on_payment` is not sent when billed (M5 D3 exception); it is sent when paid.
- `rms:kiosk:expire` (every minute): cancels open/billed kiosk orders with nothing paid and nothing sent to the kitchen, older than the
  branch timeout; voids an unpaid bill. Orders already in the kitchen (`on_place`) are left for staff.
- Broadcast `kiosk.order.created` on `foh`: `kiosk_order_id, order_id, order_number, kiosk_id` (no name).
- Tables: `kiosks`, `kiosk_settings`, `kiosk_orders`; `orders.kiosk_id`. Channel `kiosk` added to `menu_items.channels`.
