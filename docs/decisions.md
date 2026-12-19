# Design decisions

Defaults chosen for the open items in spec §19. Change here first, then in code.

| Topic | Decision for the first release |
|---|---|
| Market | Sri Lanka, LKR, English UI |
| Legal entities | A tenant may own several businesses |
| Customers | Separate per business |
| Currency | One per branch |
| Payments | Recorded only (cash, card machine, bank/QR); no online gateway |
| Tax | VAT, SSCL, service charge rates and inclusive/exclusive are configurable. Have an accountant confirm rates and calculation order |
| Inventory | By location; batch and expiry later |
| Offline | Cash sales only; low stock is flagged, not blocked |
| Payroll | Out of scope |

## Tenancy

- `rms_control` holds platform records only. Each tenant has its own database and login role.
- Tenant databases are **owned by the admin role**. The tenant role gets CONNECT and row read/write, so it cannot change the schema.
- Credentials are encrypted with `APP_KEY`. Losing `APP_KEY` loses access to them, so back it up separately.
- Requests choose a tenant with the `X-Tenant` header or a verified domain.
- Cache keys and queued jobs that touch tenant data must carry the tenant id.

## Environment

Local development is native Windows: database queue and cache, no Redis. Production uses Redis.

## Offline sync

- A sync device belongs to the user who registered it. Pull and push from any other user get 403 `device_not_owned`. A shared till re-registers on each login (one device row per user session).
- Each pushed event carries the `user_id` of the cashier who made it; an event whose `user_id` is missing or differs from the signed-in user is rejected (`user_mismatch`).
- `occurred_at` may be at most 5 minutes in the future and at most 7 days old; otherwise the event is rejected (`occurred_at_invalid`).
- `/sync/push` is limited to 30 requests a minute per user and tenant.
- `dependency_failed` blocks a later event for an order only when that order was never created (its `order.created` was rejected or missing) or the order has an open conflict whose change was not applied (`version_conflict`, held cash `total_mismatch`). Rejections that leave the order intact (e.g. a duplicate `line_already_voided`) do not block, and a conflict a manager has accepted or voided stops blocking; its stored version becomes the new baseline for the version check.
