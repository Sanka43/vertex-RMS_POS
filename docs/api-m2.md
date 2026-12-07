# M2 API contract (auth, business, branches, tax, users, roles, audit)

Base: `/api/v1`. Every tenant route needs header `X-Tenant: <slug>` (or a verified tenant domain).
Authenticated routes also need `Authorization: Bearer <token>` and `Accept: application/json`.

## Envelope

```json
{ "success": true,  "message": "OK", "data": ..., "meta": { "request_id": "..." } }
{ "success": false, "message": "...", "error": { "code": "validation_failed", "details": { "field": ["msg"] } }, "meta": { "request_id": "..." } }
```

| Status | `error.code` | When |
|---|---|---|
| 401 | `unauthenticated` | no/expired/other-tenant token |
| 401 | `invalid_credentials` | login failed (wrong password, unknown email, or disabled user — same answer) |
| 403 | `forbidden` | missing permission, or permission exists but not for that business/branch |
| 403 | `tenant_unavailable` | tenant suspended etc. |
| 404 | `tenant_not_found` / `not_found` | unknown tenant / record |
| 422 | `validation_failed` | see `details` |
| 429 | `too_many_requests` | login: 5/min per tenant+email+IP and 20/min per tenant+IP; all tenant routes: 120/min |

## Scope rules

A user holds roles with a scope: whole tenant, one business, or one branch.
Route middleware checks the permission is held *anywhere*; controllers then check the specific business/branch.
List endpoints return only what is in the caller's scope (branch managers see only their branches/users/audit rows).
`Owner` holds every permission tenant-wide. Built-in roles (`is_system`) cannot be edited.

## Routes

| Method | Path | Permission | Body / query |
|---|---|---|---|
| GET | `/tenant` | public | → `{name, slug, modules}` |
| POST | `/auth/login` | public, `throttle:login` (5/min per tenant+email+IP, 20/min per tenant+IP) | `{email, password, device_name?}` → `{token, expires_at}` (12 h) |
| GET | `/auth/me` | signed in | → `{user{id,name,email}, tenant{name,slug}, modules, permissions[], branches[{id,business_id,name,branch_code,currency}]}` |
| POST | `/auth/logout` | signed in | revokes current token |
| GET | `/businesses` | `business.view` | |
| POST | `/businesses` | `business.manage` (tenant-wide) | `{name, business_code (alpha_dash ≤20, unique), legal_name?, registration_number?}` → 201 |
| PATCH | `/businesses/{uuid}` | `business.manage` | any of the above + `status: active\|inactive` |
| GET | `/branches` | `branches.view` | |
| POST | `/branches` | `branches.manage` (for that business) | `{business_id, name, branch_code (unique per business), address?, phone?, email?}`; currency/timezone copied from business → 201 |
| GET | `/branches/{uuid}` | `branches.view` | |
| PATCH | `/branches/{uuid}` | `branches.manage` | any of the above (not `business_id`) + `status: active\|inactive` |
| GET | `/branches/{uuid}/tax-profiles` | `branches.view` | |
| POST | `/branches/{uuid}/tax-profiles` | `tax.manage` | `{tax_name, rate (0–100, ≤4 dp), tax_type?: tax\|service_charge, is_inclusive?, is_active?}` → 201 |
| PATCH | `/branches/{uuid}/tax-profiles/{uuid}` | `tax.manage` | any of the above |
| GET | `/users` | `users.view` | → users with `assignments[{role_id,business_id,branch_id,role{id,name}}]` |
| POST | `/users` | `users.manage` | `{name, email, phone?, password (≥10), roles:[{role_id, business_id?, branch_id?}]}` → 201 |
| PATCH | `/users/{uuid}` | `users.manage` | any of the above + `status: active\|disabled`; `roles` replaces all assignments. Changing **your own** `password` also needs `current_password` (422 `current_password` if missing or wrong); all your tokens are revoked after |
| GET | `/roles` | `roles.view` | → roles with `permissions[{id,permission_code}]` |
| POST | `/roles` | `roles.manage` (tenant-wide) | `{name, description?, permissions:[code]}` → 201 |
| PUT | `/roles/{uuid}` | `roles.manage` (tenant-wide) | same; 422 on built-in roles |
| GET | `/permissions` | `roles.view` | → `[{id, module_code, permission_code, description}]` |
| GET | `/audit-logs` | `audit.view` | `?branch_id=&entity_type=&page=` → 50/page, `meta{total,page,per_page}`; rows `{id, action, entity_type, entity_id, branch_id, old_values, new_values, created_at, user_name}` |

Privilege escalation guard: a user can only grant roles / permissions they themselves hold for that scope, and can only edit users inside their own scope (otherwise 403).

## Permission keys (`PermissionCatalog`)

`business.view`, `business.manage`, `branches.view`, `branches.manage`, `tax.manage`, `users.view`, `users.manage`, `roles.view`, `roles.manage`, `audit.view`.

Built-in roles: **Owner** (all), **Manager** (all except `business.manage`, `roles.manage`), **Cashier** / **Kitchen** (`branches.view`).

## Setup commands

- `php artisan rms:tenant:owner {slug} {email} [--name=]` — prompts for password; creates first business + `MAIN` branch if missing and a tenant-wide Owner.
- `php artisan rms:demo [--slug=demo] [--name=]` — local/testing only; needs `DEMO_PASSWORD` (≥10) in `.env`. Idempotent.
  Creates/provisions the tenant, two branches (Colombo 03 `MAIN`, Kandy `KANDY`), sample VAT 18 % + service charge 10 % per branch (**sample rates, not confirmed**), and users
  `owner@ / manager@ / cashier@ / kitchen@ / kandy.manager@<slug>.test` (manager/cashier/kitchen scoped to Colombo, kandy.manager to Kandy).
