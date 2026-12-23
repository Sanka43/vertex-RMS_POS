# M10c UI (slice c1)

Spec: `docs/m10c-spec.md` §c1. Reuse `shared/ui.tsx` components; API via `shared/api.ts`.

## New order dialog (POS)
- Type selector: Dine-in · Takeaway · Pickup · Delivery.
- Pickup: Customer name*, Phone*, Pickup time (optional, today, 15-min steps).
- Delivery: Customer name*, Phone*, Address* (textarea, 500 max), Delivery fee (LKR, optional).
- Waiter: dropdown, defaults to the table's waiter or me; shown only with `pos.order.assign`, otherwise read-only text.

## Order screen
- Header chip with type; pickup shows time, delivery shows address (one line, expand on tap).
- Order menu: "Assign waiter…" (needs `pos.order.assign`).
- Bill preview shows "Delivery fee" as its own line.

## Orders list
- Filter: type, waiter; "My orders" toggle.

## Tables admin
- Per-table "Section waiter" select.

## QR customer page
- After reload, if the session has orders, show the "Your orders" link and statuses as before.
