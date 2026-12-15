# M5 Spec: Kitchen Display (KDS)

Status: ready to build. Scope: first release (spec §17.1): Sri Lanka, LKR, English UI. Source: spec §6.8, HANDOFF row M5, M4 schema (`order_lines.kitchen_status`: `pending, sent, preparing, ready, served, cancelled`).
Builds on M2–M4 patterns: `ApiResponse` envelope, `Access::authorizeBranch` / `branchIds`, `Audit`, `permission:` middleware, `whereUuid`, UUIDv7 ids, `timestampsTz`, `version` + 409 (M4 D15), `Idempotency-Key` (M4 D16), branch timezone business date (M4 D5).

## 1. Decisions

| # | Decision |
|---|---|
| D1 | **Stations** belong to a branch (`kitchen_stations`). Every branch has exactly one **default** station (`is_default = true`), created on first use of KDS or by the stations endpoint; it cannot be archived. Archived, never deleted (`archived_at`). |
| D2 | **Routing:** `kitchen_station_menu_items(station_id, menu_item_id)` maps a business menu item to **one** station per branch (unique `(branch_id, menu_item_id)`). Items with no route, or routed to an archived station, go to the branch's default station. Items with `is_kitchen_item = false` (M3) are never sent; their line goes straight to `served` at send time. |
| D3 | **Send to kitchen** is an explicit POS action (`POST …/orders/{order}/send`), allowed on `open` and `billed` orders. It takes all non-voided lines with `kitchen_status = pending` and makes **one ticket per station per send batch**. Lines added later are sent in a new batch (new tickets). Auto-send on bill issue: yes, if pending kitchen lines remain when a bill is issued, M4's bill endpoint calls the same send service. |
| D4 | **Ticket number:** per branch per business day (branch timezone), plain integer `1, 2, 3…` shown as `#42`, from a new column `branch_order_sequences.last_ticket_number`. All tickets of one send batch share the same number (one number per batch, displayed on each station). |
| D5 | **Ticket item status:** `pending → preparing → ready → served`; `cancelled` from any non-`served` state when the POS line is voided. **Bump** moves one step forward; **recall** moves one step back (`served → ready`, `ready → preparing`, `preparing → pending`), allowed for 30 minutes after the last change (config `rms.kds.recall_minutes`). Bumping a whole ticket bumps every non-cancelled item that is at the ticket's lowest status. |
| D6 | **Ticket status is derived**, stored for querying: `new` (all items pending), `in_progress` (any preparing, or mix), `ready` (all live items ready or served, at least one ready), `completed` (all live items served), `cancelled` (all items cancelled). `completed_at` set when it reaches `completed`. |
| D7 | **Mapping to `order_lines.kitchen_status`** (one line = one ticket item; quantity is not split): send → line `sent`, ticket item `pending`. Item `pending` → line `sent`; `preparing` → `preparing`; `ready` → `ready`; `served` → `served`; `cancelled` → `cancelled`. Updated in the same transaction as the ticket item. Non-kitchen items: line `served` at send (D2). |
| D8 | **Void after send:** M4 line void on a sent line sets the ticket item `cancelled` and broadcasts it; the KDS shows it struck through until bumped off. Order cancel cancels all its live ticket items. A `served` item cannot be cancelled by void (food already out): the line void still works for billing, the ticket item stays `served`. |
| D9 | **Priority:** `normal` or `rush` per ticket. POS can mark rush at send; KDS users with `kds.update` can toggle it. Sort order on screen: rush first, then `received_at` ascending. No per-item priority, no course firing. |
| D10 | **Devices:** no device registration in M5. A logged-in user with `kds.view` opens `/kds`, picks a branch and station (remembered in the browser's localStorage). The `kitchen_devices` table from spec §6.8 is deferred: device tokens add pairing UI and a second auth path for little gain when a kitchen login works. |
| D11 | **Realtime:** Laravel Reverb. One private channel per branch: `tenant.{tenantId}.branch.{branchId}.kitchen`. Channel auth (`routes/channels.php`) resolves the tenant like the API (`X-Tenant` header on `/broadcasting/auth`) and checks `Access::allows(user, 'kds.view', null, branchId)` **or** `orders.view`. Events are broadcast **after commit** (`ShouldBroadcastAfterCommit`), queued on the tenant-tagged queue. Payloads carry ids and statuses only (no prices). |
| D12 | **Polling fallback:** if the socket is not connected for 10 s, KDS and POS poll `GET …/kitchen/tickets?updated_since=` every 5 s. Every list response includes `meta.server_time` to use as the next `updated_since`. On reconnect, the client does one full refetch. |
| D13 | **POS view:** order reads (M4 §5.1) already return `lines[].kitchen_status`; M5 adds `lines[].station_name` and `lines[].kitchen_updated_at`. POS subscribes to the same branch channel for `kitchen.item.updated`. |
| D14 | **Audit:** station create/update/archive/restore and routing changes go to `audit_logs`. Send, bump, recall, rush toggle and cancel go to `kitchen_ticket_events` (append-only, same trigger as `audit_logs`), not `audit_logs`, because they are high-volume. The send action also writes one `audit_logs` row per send batch (order id, ticket ids). |
| D15 | **Concurrency:** bump/recall lock the ticket row (`lockForUpdate`); clients send the item's current `status` as `from_status`; mismatch → 409 `kitchen_status_conflict` (simpler than a version per item; two cooks bumping the same item is the common race). |
| D16 | Active tickets only: KDS lists `new`, `in_progress`, `ready` by default. `completed` tickets drop off and are visible via `?status=completed` for today (recall screen). No archiving of tickets; they are history. |
| D17 | Timing shown on KDS (elapsed since `received_at`) is computed by the client from server timestamps; warning colour after 10 min, late after 20 min (config `rms.kds.warn_minutes`, `rms.kds.late_minutes`, returned in station settings). No `kitchen_station_settings` table in M5; settings are per tenant config. |
| D18 | **Default station is created by the database** (schema step, Dax): an `AFTER INSERT ON branches` trigger (`kds_default_station`) inserts `Kitchen` / `MAIN` / `is_default = true`, and the M5 migration backfilled one for every existing branch. So OwnerSetup, BranchController and `rms:demo` need no app code, and "GET stations creates the default if missing" (§5.1) becomes a no-op safety net. The trigger uses `gen_random_uuid()` (v4): PostgreSQL 17 has no built-in UUIDv7, and ids are opaque, so app-created stations still use UUIDv7. |
| D19 | **Station integrity in DB:** partial unique `kitchen_stations(branch_id) WHERE is_default` (one default per branch); CHECK `NOT (is_default AND archived_at IS NOT NULL)` (default can't be archived); CHECK `station_code ~ '^[A-Z0-9_-]+$'` (the app must upper-case before saving); name unique on `(branch_id, lower(name)) WHERE archived_at IS NULL`. Moving the default (§5.1 `is_default: true`) must clear the old default **before** setting the new one in the same transaction, or the partial unique index rejects it. |
| D20 | **Ticket integrity:** `kitchen_tickets` has composite FKs `(order_id, branch_id)` → orders and `(station_id, branch_id)` → kitchen_stations, so a ticket's order and station are in its branch. `kitchen_ticket_items` stores `order_id` (not in §2 before) with FKs `(ticket_id, order_id)` → kitchen_tickets and `(order_line_id, order_id)` → order_lines, so an item's line belongs to the ticket's order. `kitchen_ticket_events.ticket_item_id` has FK `(ticket_item_id, ticket_id)` → items. Routing has FKs `(station_id, branch_id)` and `(menu_item_id, business_id)`. |
| D21 | **Immutability:** `kitchen_ticket_events` is append-only (statement trigger `forbid_history_change` on UPDATE/DELETE/TRUNCATE + runtime role's UPDATE/DELETE revoked via `TenantProvisioner::APPEND_ONLY`). `kitchen_tickets` and `kitchen_ticket_items` reject DELETE/TRUNCATE (they are history, D16) but allow UPDATE. CHECKs: `(status = 'completed') = (completed_at IS NOT NULL)` on tickets, `(status = 'cancelled') = (cancelled_at IS NOT NULL)` on items, `quantity > 0`, `ticket_number > 0`. |
| D22 | **M4 trigger unchanged:** `pos_freeze_order_line` only freezes snapshot columns, so `kitchen_status` and the new `kitchen_updated_at` stay updatable; no extension needed (verified on demo). |

## 2. Schema (tenant database)

All tables: `id uuid pk` (UUIDv7), `created_at`, `updated_at` timestamptz unless noted. `business_id` + `branch_id` filled by server, composite FKs as M3 D18.

### Change to existing
- `branch_order_sequences`: add `last_ticket_number int default 0`.
- `order_lines`: add `kitchen_updated_at timestamptz null`. (`kitchen_status` CHECK unchanged.)

### kitchen_stations
| Field | Type | Rules |
|---|---|---|
| business_id, branch_id | uuid fk | |
| name | varchar(60) | required, unique per branch on `lower(name)` among non-archived |
| station_code | varchar(20) | `alpha_dash`, uppercase, unique per branch |
| is_default | boolean | default false; partial unique: one `true` per branch |
| sort_order | int | default 0 |
| archived_at | timestamptz | nullable; CHECK not archived when default |

### kitchen_station_menu_items
`business_id`, `branch_id`, `station_id fk`, `menu_item_id fk`, `created_at`. PK `(branch_id, menu_item_id)`. Station must belong to that branch; item to that business.

### kitchen_tickets
| Field | Type | Rules |
|---|---|---|
| business_id, branch_id, order_id, station_id | uuid fk | |
| send_batch_id | uuid | same for all tickets of one send |
| ticket_number | int | per branch per business_date (D4) |
| business_date | date | branch timezone |
| status | varchar(15) | CHECK `new`,`in_progress`,`ready`,`completed`,`cancelled` |
| priority | varchar(10) | CHECK `normal`,`rush`, default `normal` |
| order_number, order_type, table_code | | snapshots for display |
| note | varchar(255) | nullable (order note at send) |
| sent_by | uuid fk users | |
| received_at, completed_at | timestamptz | |

Index `(branch_id, station_id, status, received_at)`, `(branch_id, updated_at)`. Unique `(send_batch_id, station_id)`.

### kitchen_ticket_items
| Field | Type | Rules |
|---|---|---|
| ticket_id, order_id, order_line_id | uuid fk | unique `order_line_id` (a line is sent once); `order_id` added for same-order FKs (D20) |
| item_name, variant_name | varchar | snapshots |
| quantity | numeric(8,3) | from line |
| modifiers | jsonb | `[{group_name, option_name}]` snapshot |
| line_note | varchar(255) | nullable |
| status | varchar(15) | CHECK `pending`,`preparing`,`ready`,`served`,`cancelled` |
| started_at, ready_at, served_at, cancelled_at | timestamptz | nullable |

### kitchen_ticket_events
`id`, `ticket_id`, `ticket_item_id` (nullable for ticket-level), `event_type` (`sent`,`bumped`,`recalled`,`rush_on`,`rush_off`,`cancelled`), `from_status`, `to_status`, `user_id`, `created_at`. Append-only (trigger rejects UPDATE/DELETE).

## 3. Permissions

New module `kds` in `PermissionCatalog::PERMISSIONS`:

| Code | Description |
|---|---|
| `kds.view` | See kitchen tickets and stations |
| `kds.update` | Bump, recall and rush tickets |
| `kds.stations.manage` | Create and edit stations and routing |
| `kds.send` | Send order lines to the kitchen (POS) |

| Role | kds.view | kds.update | kds.stations.manage | kds.send |
|---|---|---|---|---|
| Owner | ✓ | ✓ | ✓ | ✓ |
| Manager | ✓ | ✓ | ✓ | ✓ |
| Cashier | ✓ | | | ✓ |
| Kitchen | ✓ | ✓ | | |

Cashier gets `kds.view` so the POS can show ticket state and a read-only kitchen screen; marking items served from POS is **not** in M5 (kitchen/expo bumps). All checks are branch-scoped with `authorizeBranch`.

## 4. Scoping rules

- Every route is under `/branches/{branch}/…`; `authorizeBranch` first, then load through the branch; mismatch → 404.
- Body ids (`station_id`, `menu_item_id`) from another branch/business → 422 `validation_failed`.
- Broadcast channel auth uses the same branch scope (D11); a user scoped to branch A gets 403 on branch B's channel.

## 5. API contract

Base `/api/v1`, inside `tenant` + `auth:sanctum` + `module:foundation`. Envelope as M2–M4. Lists add `meta.total`, `meta.page`, `meta.per_page` (50), and KDS lists add `meta.server_time`.

### 5.1 Stations and routing

| Method | Path | Permission |
|---|---|---|
| GET | `/branches/{branch}/kitchen/stations?include_archived=0` | kds.view |
| POST | `/branches/{branch}/kitchen/stations` | kds.stations.manage |
| PATCH | `/branches/{branch}/kitchen/stations/{station}` | kds.stations.manage |
| POST | `/branches/{branch}/kitchen/stations/{station}/archive` | kds.stations.manage |
| POST | `/branches/{branch}/kitchen/stations/{station}/restore` | kds.stations.manage |
| GET | `/branches/{branch}/kitchen/routes` | kds.view |
| PUT | `/branches/{branch}/kitchen/stations/{station}/items` | kds.stations.manage |

GET stations creates the default station (`Kitchen`, code `MAIN`) if the branch has none.

Station body: `{ "name": "Grill", "station_code": "GRILL", "is_default": false, "sort_order": 1 }`. Validation: `name required|max:60|unique`; `station_code required|alpha_dash|max:20|unique`; `is_default boolean` (setting `true` moves default from the old station in one transaction); `sort_order integer|between:0,9999`.

Station object:
```json
{ "id": "uuid", "branch_id": "uuid", "name": "Grill", "station_code": "GRILL", "is_default": false,
  "sort_order": 1, "item_count": 12, "active_ticket_count": 3, "archived_at": null,
  "settings": { "warn_minutes": 10, "late_minutes": 20, "recall_minutes": 30 },
  "created_at": "…", "updated_at": "…" }
```

PUT station items (replaces this station's routed items; items routed elsewhere move here):
```json
{ "menu_item_ids": ["uuid", "uuid"] }
```
`array|max:500`, each `uuid|distinct`, item of this business, not archived. Response: `{ "station_id", "menu_item_ids": [...] }`.

GET routes: `{ "default_station_id": "uuid", "routes": [ { "menu_item_id": "uuid", "item_name": "Chicken Kottu", "station_id": "uuid", "station_name": "Grill" } ] }` (not paginated).

### 5.2 Send to kitchen (POS)

| Method | Path | Permission |
|---|---|---|
| POST | `/branches/{branch}/orders/{order}/send` | kds.send |

Body: `{ "version": 5, "priority": "normal" }` (`priority in:normal,rush`). Header `Idempotency-Key` accepted. Increments order `version`.
Response 201:
```json
{ "send_batch_id": "uuid", "ticket_number": 42, "order_version": 6,
  "tickets": [ { "id": "uuid", "station_id": "uuid", "station_name": "Grill", "item_count": 2 } ],
  "lines": [ { "id": "uuid", "kitchen_status": "sent", "station_name": "Grill" } ] }
```
No pending kitchen lines → 422 `nothing_to_send`.

### 5.3 Tickets (KDS)

| Method | Path | Permission |
|---|---|---|
| GET | `/branches/{branch}/kitchen/tickets?station_id=&status=&updated_since=&page=` | kds.view |
| GET | `/branches/{branch}/kitchen/tickets/{ticket}` | kds.view |
| POST | `/branches/{branch}/kitchen/tickets/{ticket}/bump` | kds.update |
| POST | `/branches/{branch}/kitchen/tickets/{ticket}/recall` | kds.update |
| PATCH | `/branches/{branch}/kitchen/tickets/{ticket}/priority` | kds.update |
| POST | `/branches/{branch}/kitchen/ticket-items/{item}/bump` | kds.update |
| POST | `/branches/{branch}/kitchen/ticket-items/{item}/recall` | kds.update |

List defaults: `status=new,in_progress,ready` (comma list), today's business date, all stations if `station_id` absent. `updated_since` (ISO 8601) returns tickets whose ticket or items changed after that time, any status (so clients see completions). Sort: rush first, then `received_at`.

Ticket object (lists include `items`):
```json
{
  "id": "uuid", "branch_id": "uuid", "station_id": "uuid", "station_name": "Grill",
  "ticket_number": 42, "send_batch_id": "uuid", "order_id": "uuid", "order_number": "20261208-0042",
  "order_type": "dine_in", "table_code": "T4", "note": null,
  "status": "in_progress", "priority": "rush",
  "received_at": "2026-12-08T19:02:11+05:30", "completed_at": null,
  "sent_by": { "id": "uuid", "name": "Nimal" },
  "items": [
    { "id": "uuid", "order_line_id": "uuid", "item_name": "Chicken Kottu", "variant_name": "Large",
      "quantity": "2.000", "modifiers": [ { "group_name": "Extras", "option_name": "Egg" } ],
      "line_note": "no onion", "status": "preparing",
      "started_at": "…", "ready_at": null, "served_at": null, "cancelled_at": null }
  ],
  "updated_at": "…"
}
```

Item bump / recall body: `{ "from_status": "preparing" }` (`required|in:pending,preparing,ready,served`). Response: the updated ticket. Ticket bump / recall body: `{}`; ticket bump moves items at the lowest live status (D5). Priority body: `{ "priority": "rush" }`.

### 5.4 Realtime events (Reverb)

Channel `private-tenant.{tenantId}.branch.{branchId}.kitchen`. Auth: `POST /broadcasting/auth` with bearer token and `X-Tenant` header.

| Event | When | Payload |
|---|---|---|
| `kitchen.ticket.created` | Send batch | the full ticket object (5.3) |
| `kitchen.ticket.updated` | Ticket status or priority change | `{ "id", "station_id", "status", "priority", "completed_at", "updated_at" }` |
| `kitchen.item.updated` | Item bump, recall, cancel | `{ "id", "ticket_id", "station_id", "order_id", "order_line_id", "status", "line_kitchen_status", "updated_at" }` |
| `kitchen.station.updated` | Station or routing change | `{ "station_id" }` (clients refetch) |

Clients treat events as hints and apply them only if `updated_at` is newer than what they hold.

### 5.5 Error codes

| Status | Code | When |
|---|---|---|
| 422 | `validation_failed` | Field validation (with `details`) |
| 422 | `nothing_to_send` | No pending kitchen lines |
| 422 | `order_not_sendable` | Order not `open`/`billed` |
| 422 | `invalid_kitchen_transition` | Bump past `served`, recall before `pending`, or action on `cancelled` |
| 422 | `recall_window_expired` | Recall later than `recall_minutes` after the last change |
| 422 | `default_station_required` | Archive the default station, or unset `is_default` without another default |
| 422 | `station_archived` | Route items to, or set default on, an archived station |
| 409 | `kitchen_status_conflict` | `from_status` differs from current status |
| 409 | `order_version_conflict` | Send with a stale order `version` (M4) |
| 409 | `idempotency_key_reused` | Same key, different body (M4) |
| 403 | `forbidden` | Missing permission or branch scope (API and channel auth) |

## 6. Tests required (minimum)

1. Routing: item routed to Grill, unrouted item and item routed to an archived station go to default; `is_kitchen_item = false` line becomes `served`, no ticket item.
2. Send: one ticket per station per batch, shared ticket number; second send only takes new lines; sequential per branch per day, new day restarts at 1; two parallel sends never duplicate.
3. Status mapping: each bump/recall sets `order_lines.kitchen_status` per D7 in the same transaction; ticket status derives per D6.
4. Void a sent line → item `cancelled`; void a served line → item stays `served`; order cancel cancels live items.
5. `from_status` mismatch → 409; recall after 30 min → 422.
6. Permissions: Kitchen can bump but 403 on stations and send; Cashier can send and view, 403 on bump; branch-A manager 403/404 on branch B (API and channel auth).
7. Broadcast: events dispatched after commit only (rolled-back send dispatches nothing), payload has no prices (`Event::fake` / `Broadcast` fake).
8. Polling: `updated_since` returns changed tickets including completed; `meta.server_time` present.
9. Audit: station/routing writes create `audit_logs`; bumps create `kitchen_ticket_events` and no `audit_logs`; events table rejects UPDATE/DELETE.

## 7. Out of scope (deferred)

KDS device registration and device tokens (`kitchen_devices`), per-station settings table (`kitchen_station_settings`), course firing / hold-and-fire, per-item priority, splitting one line's quantity across stations or cooks, expo screen as a separate role, printing kitchen tickets (thermal), sound/chime config beyond a browser beep, prep-time analytics and reports (M8), recipe/stock deduction on ready (M7), offline KDS (M6 is POS only), customer-facing order-ready screen.

## 8. Defaults chosen (no open questions)

| # | Question | Default |
|---|---|---|
| Q1 | Device registration? | None; kitchen login + station picker (D10). |
| Q2 | Cashier access? | `kds.view` + `kds.send`, no bump. |
| Q3 | Auto-send on bill issue? | Yes, pending kitchen lines are sent. |
| Q4 | Ticket numbering? | Per branch per business day, one number per send batch. |
| Q5 | Where do bumps get logged? | `kitchen_ticket_events`, not `audit_logs`. |
| Q6 | Recall window? | 30 min, config. |
| Q7 | Reverb unavailable? | Poll every 5 s after 10 s disconnected. |

## 9. Implementation notes (Forge, M5 step 3)

- **Broadcast auth path** is `POST /api/v1/broadcasting/auth` (not `/broadcasting/auth`). It runs under the same `api`, `tenant` and `auth:sanctum` middleware as the API, so send the bearer token and `X-Tenant`. The channel passes when the tenant in the name is the current tenant and the user has `kds.view` or `orders.view` on that branch. Anything else gets 403.
- **Broadcasting** uses `ShouldBroadcastNow`, fired from the tenant connection's `afterCommit`, so no queue worker is needed. Rolled-back work broadcasts nothing. If Reverb is down, the error is logged and the request still succeeds; clients catch up through polling.
- **Send with only non-kitchen lines pending** returns 201 with `tickets: []`, `send_batch_id: null` and `ticket_number: null`, and those lines become `served`. `nothing_to_send` (422) is returned only when no line is pending.
- **Ticket `business_date`** is the business date of the send, in the branch timezone. That is also the day the ticket number belongs to.
- **Ticket bump and recall** act on the items at the ticket's most advanced live status. Item-level calls must send `from_status`, and a stale value returns 409 `kitchen_status_conflict`.
- **The recall window** (`rms.kds.recall_minutes`, 30) runs from the item's last status change (`updated_at`).
- **`updated_since`** is inclusive (`>=`) and ignores the date and active-only defaults, so completed and cancelled tickets come back to pollers. `meta.server_time` (microsecond ISO) is the value to send next.
- **Audit**: one `sent_to_kitchen` row per batch, also written when issuing a bill sends lines automatically. Bumps, recalls and rush changes go to `kitchen_ticket_events` only.
- **Station names** are unique among active stations, ignoring case. `station_code` is uppercased and unique per branch.
- **Not tested**: truly parallel sends. Ticket numbers depend on the atomic upsert on `last_ticket_number`.
