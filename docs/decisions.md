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
