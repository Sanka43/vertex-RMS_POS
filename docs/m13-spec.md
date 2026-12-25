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
