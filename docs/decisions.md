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

## Customers, reports and platform admin (M8)

Report definitions and the full list of decisions are in `docs/m8-spec.md`. Added while building:

- The sales summary also returns `net_after_refunds`. Voids and refunds are one row list with a `section` column.
- Dashboard `vs_yesterday` and `vs_last_week` are change ratios, `(now - base) / base`, and null when the base is zero.
- Customer endpoints take `business_id`; without it, the user's first allowed business is used.
- Customer audit rows record which fields changed, never their values. Customer names and phones are stored as `[redacted]`, because audit rows cannot be edited later.
- Only roles given for the whole business (or tenant) can anonymise a customer. `customers.erase` held for one branch is not enough, because the customer is shared by every branch.
- Removing a customer from an order also clears the name and phone copied onto that order.
- Platform tokens last 8 hours. Resetting an operator's password ends their sessions and keeps their role unless `--role` is given.
- Platform API responses never include raw provisioning errors; they show the failed step and the retry command.
- A slug stays reserved when provisioning fails, so the setup can be retried.

## Backup, deployment and security (M9)

Full definitions in `docs/m9-spec.md`; review in `docs/m9-security-review.md`. Added while building:

- Storage serving is off (`filesystems.disks.local.serve = false`); nothing is served from `storage/`.
- Dependencies patched to clear `composer audit` (Laravel 13.48, Symfony 8.2.2, Guzzle 8.8.1).
- Accepted by Sanka 2026-12-21: F3 (allowlist, login limits and audit IP rely on Nginx being the edge; a LB/CDN needs `set_real_ip_from` + `TRUSTED_PROXIES` first), F4 (Docker hardening proven only by reading until a real-host run), F5 (tokens in `localStorage`, protected by CSP).
- JSON reports over the range limit refuse with `range_too_large` (422); the UI message for it is next-milestone work.
- M10 (Sanka, 2026-12-22): cash payments need an open shift; cash variance > LKR 500 (branch-editable) needs manager approval; merge drops source discounts; QR order cap LKR 50,000 per submit (branch-editable); QR orders need staff approval by default. QR code waits for Aegis + Sanka security sign-off.
