# M10d: Professional pack, part 3 (closes M10)

Source: `docs/feature-roadmap.md` M10 leftovers, M10c follow-ups. First release only (spec §17.1): Sri Lanka, LKR, English UI.

Status: **draft by Atlas 2026-12-23**, scope set by Sanka (KDS ready notification, combos, item images, three small fixes).

Process: one slice at a time. Each slice ends with Pint + lint + build + its filtered tests green, then commit. At milestone end: full `php artisan test` (Vera), browser checks (Vera), Aegis reviews the M10d diff only. **No push without Sanka.**

## Slices

| Slice | Content | Owners | Aegis focus |
|---|---|---|---|
| **d1** | Small fixes: editor banner, cashier `/businesses` 403, Vite IPv6 | Pixel | none |
| **d2** | KDS "Order ready" notification to front of house | Forge (API+event), Pixel (POS UI) | channel authz, no PII/prices in payload |
| **d3** | Item images + channel visibility (POS / QR) | Forge, Pixel | upload parsing, path traversal, tenant isolation of files |
| **d4** | Combos | Forge, Pixel | price tampering, offline sync, KOT/tax totals |

Meal-period menus are covered by c7 schedules (per-item weekday/time windows). Channel menus are d3 item 6. Separate "menu" objects are **not** built.

## d1. Small fixes

1. `ScheduleEditor.tsx`: on a 422 with `error.details`, the top banner says "Fix the highlighted rows." instead of the server's generic message. A `schedules` key error still shows its own text.
2. Item page as a user without `business.view`: do not call `GET /businesses`. Get the branch list from what the user may see (`branches.view`) or skip the call. No 403 in the console for Cashier.
3. `frontend/vite.config.ts`: `server.host = '127.0.0.1'` so `127.0.0.1:5173` and `localhost:5173` both work; update `docs/setup.md` if it names a URL.

## d2. KDS "Order ready" notification

**Decisions (Atlas)**
1. When a kitchen ticket moves to `ready` (all its items ready/served, `KitchenService` line ~148), broadcast `order.ready` once per ticket transition (not again on re-render or if it goes back and forth only after a real change).
2. Channel: private `branch.{branchId}.foh`. Authorised for users with `orders.view` in that branch (same branch-scope check as the KDS channel). Tenant id in the channel name if the KDS channel carries it; follow the existing pattern in `KitchenEvent`.
3. Payload: `order_id`, `order_number`, `ticket_id`, `station_name`, `order_type`, `table_label|null`, `assigned_user_id|null`, `ready_at`. **No prices, no customer name/phone/address.**
4. Sent after commit; a Reverb outage is logged and never fails the request (same as `KitchenEvent`).
5. POS UI: a toast "Order #0003 ready (T4, Hot kitchen)" plus a "Ready" badge count in the POS header; clicking opens the order. Users who are the order's `assigned_user_id` get the toast; others see it only with the "All ready orders" toggle on (default on for Cashier/Manager when no waiter is assigned). Optional short sound, off by default, setting kept in localStorage.
6. `GET /branches/{b}/orders?kitchen_status=ready` (`orders.view`) lists orders with a ready ticket not yet served, so the badge survives a reload.
7. No push/SMS. No audit row (status changes are already recorded by the KDS).

## d3. Item images + channel visibility

**Decisions (Atlas)**
1. One image per menu item (nullable `image_path` on `menu_items`). Variants share it.
2. `POST /menu-items/{item}/image` (`menu.manage`, `whereUuid`) multipart `image`: `required|file|max:2048|mimes:jpg,jpeg,png,webp`. `DELETE` same path removes it. Both audited (`menu_item_image_updated` / `_removed`).
3. Server re-encodes with GD (verify `php -m` lists gd; no new Composer package unless GD is missing; ask Atlas first): decode, reject if not a real image or >4000 px a side, resize to max 1200 px, write WebP (quality 80) plus a 400 px thumbnail. Re-encoding strips EXIF and any polyglot payload.
4. Storage: `public` disk, `tenants/{tenantId}/menu/{random uuid}.webp` and `..._thumb.webp`. Filenames never come from the client. Old files deleted on replace/remove. Tenant id in the path (CLAUDE.md cache/file rule).
5. API returns `image_url` and `thumb_url` (null when none) on menu item, branch menu and QR menu payloads. CSV export/import ignores images.
6. Channel visibility: `menu_items.channels` jsonb, default `["pos","qr"]`, must be a non-empty subset. QR menu (`QrPresenter`) hides items without `qr`; QR order with such an item → 422 `item_not_on_channel`. POS hides items without `pos` and refuses them with the same code. Sync follows POS.
7. UI: image upload/preview/remove on the item page (read-only without `menu.manage`); thumbnails on POS tiles (optional, keep tiles compact) and QR menu cards; channel checkboxes "POS" / "QR menu".

## d4. Combos

**Decisions (Atlas)**
1. A combo is a menu item with `kind = 'combo'` (existing items are `kind = 'item'`). It has its own variants/price like any item; the combo price is what the customer pays.
2. Combo groups (new `combo_groups`: `menu_item_id`, `name`, `min`, `max`, `sort`) each list choices (`combo_group_choices`: `item_variant_id`, `price_delta` decimal ≥ 0, `is_default`). A choice cannot be another combo; no nesting.
3. Order line for a combo stores the chosen components (`order_line_components`: `order_line_id`, `item_variant_id`, `name` snapshot, `price_delta`). Line price = combo variant price + sum of deltas (+ modifiers on the combo line if any). Prices are always computed server-side from ids; client-sent prices are ignored.
4. Validation: each group's choice count within `min..max`, choices must belong to that group, component items must be active, not archived and pass the c7 schedule check at the line's priced time. Errors 422 `combo_selection_invalid` with details per group.
5. Kitchen: the KOT/KDS shows the combo name with its components indented; each component routes to its own item's station (one ticket item per component). Cancel/served flows treat components with their parent line.
6. Tax: on the combo line total (same tax rules as other lines). Promotions apply to the combo item itself, never to components.
7. Offline sync: `order.item_added` carries `components: [{group_id, item_variant_id}]`; same validation, same floor rules as M10c.
8. CSV import/export: combos are exported with `kind=combo` and are **not** editable through import (rows with `kind=combo` are skipped with a note in preview). Combo groups are edited in the UI only.
9. Inventory/recipes (M11) will deduct components, not the combo; keep the component table ready for that.
10. UI: on the item page, "Combo" toggle and a combo group editor (like modifier groups). POS: tapping a combo opens a picker with defaults pre-selected; the order line shows components. QR menu: same picker.
