# M6 — Offline POS (spec §8, §6.17, §11 `/sync/*`)

Scope (first release): web PWA only, IndexedDB. Offline actions allowed: **create dine-in/takeaway order, add/void items before send, settle with CASH only**. Card/online, refunds, discounts above cashier limit, shift open/close = online only. No offline stock (M7 adds inventory; the sync handler must leave a hook).

## Backend (Forge) — `app/Modules/Sync/`
Tenant migrations (§6.17): `offline_sync_devices` (id uuid, branch_id, user_id, name, status active|revoked, last_sync_at, sync_version), `offline_sync_events` (device_id, event_uuid UNIQUE, event_type, entity_type, entity_id, payload jsonb, request_hash, status accepted|duplicate|conflict|rejected, result jsonb, error_code), `offline_sync_conflicts` (device_id, event_id, conflict_type, server_version, client_version, resolution_status open|accepted|voided, resolved_by).
Permission codes: `pos.offline` (use offline mode), `sync.conflicts.manage` (manager).

Endpoints (tenant + auth:sanctum + module:pos):
- `POST /sync/devices` register device for a branch → `{device_id}`. `DELETE /sync/devices/{id}` revoke.
- `GET /sync/pull?device_id&cursor` → branch snapshot: menu items + branch prices, modifiers, tables, tax settings, payment methods, cashier limits, `cursor` (opaque, server max updated_at/version). Full snapshot when cursor empty/stale; delta otherwise.
- `POST /sync/push` `{device_id, events:[{event_uuid, event_type, occurred_at, payload}]}` max 100, processed **in order**. Types: `order.created`, `order.item_added`, `order.item_voided`, `order.sent`, `payment.cash`. Each reuses `PosService` (no duplicated business logic).
  Per-event result `{event_uuid, status, server_id?, error_code?, conflict?}`.
- Rules: same `event_uuid` + same hash → `duplicate` with original result; same uuid different hash → `rejected` `idempotency_mismatch`. Revoked device/user without permission → whole push 403. Price differs from current branch price → accept order at **server** price, create conflict `price_changed` (never charge an unapproved amount silently). Order version mismatch (edited online meanwhile) → conflict `version_conflict`, not applied. Cash payment stores device_id + shift_id + `offline=true`. Later events depending on a rejected/conflicted one → `rejected` `dependency_failed`.
- `GET /sync/conflicts`, `POST /sync/conflicts/{id}/resolve {action: accept|void}` (manager), audited.
- Tests `tests/Feature/M6/`: duplicate push, hash mismatch, ordering/dependency, price change, version conflict, revoked device, cash with shift ref, branch-scope, permission, partial failure in batch.

## Frontend (Pixel)
0. Lazy-load routes in `App.tsx` (bundle < 500 KB warning gone).
1. PWA: manifest + service worker (vite-plugin-pwa), app shell + POS route cached.
2. `src/features/pos/offline/`: IndexedDB store (idb), snapshot from `/sync/pull`, event queue with `crypto.randomUUID()`, sync engine (online event + backoff retry, push in order, mark accepted, keep rejected/conflict).
3. POS UI: online/offline badge, "N pending" count, offline blocks card/refund buttons, conflicted events list. Manager conflicts page under admin.
All API calls through `shared/api.ts`.

## Tech debt (carry)
- Tests travel to fixed 2027 dates; set plan start date inside tests (`PosGapTest`, `KitchenGapTest`).

## Done when
`php artisan test` (full, one run at a time), Pint, `npm run lint`, `npm run build` pass; Aegis + Vera review the M6 diff; HANDOFF updated; commit "M6: offline POS sync".
