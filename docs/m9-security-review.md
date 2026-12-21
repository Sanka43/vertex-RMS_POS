# M9 security review (docs/m9-spec.md §3, step 7)

Reviewer: Aegis · 2026-12-21 · Scope: the M9 diff (`git diff` + untracked files), §18 confirmed against existing tests.

## Result
- **Secret scan: clean.** Full history (`git log -p --all`), tracked tree, diff and every untracked file to be committed were searched for
  `.env` files, `APP_KEY` values, DB/Reverb/AWS passwords, backup keys, bearer tokens, private keys. Nothing found. Only `*.env.example`
  files with empty values are tracked. `.gitignore` covers `.env`/`.env.*`, `*.pem`, `storage/*.key`; `load/.gitignore` covers
  `.tokens.json`, `.admin-token.json`, `logs/`, `results/` (checked with `git check-ignore`). `rms:backup:keygen` refuses to write the
  private key without `--private-out` in an existing folder outside the project. `.dockerignore` is an allowlist and drops `.env*`, `*.key`, `*.pem`, `*.rmsb`, `.git`.
- **No open critical or high finding.**
- Tests: `tests/Security/M9` 30/30 pass. Full suite 289/289 pass after the fixes below (2026-12-21).

## Findings
| # | Severity | Finding | Status |
|---|---|---|---|
| F1 | **High** | `composer audit`: 32 advisories in laravel/framework 13.45 (X-Forwarded-Prefix URL injection, open-redirect bypass, `whereRelation` operator injection, validation memory exhaustion), symfony/http-foundation 8.2.0 (trusted `Forwarded` header IP spoofing, FileBag path, UriSigner), http-kernel, routing, mime, mailer, guzzle 8.6.4. | **Fixed**: patch updates in `composer.lock` (framework 13.48.0, symfony 8.2.2, guzzle 8.8.1). `composer audit` clean. Full suite green. |
| F2 | Medium | `filesystems.disks.local.serve = true` registered `GET/PUT storage/{path}` routes although nothing is served from storage. | **Fixed**: `serve => false`. Test `Security/M9/StorageServeTest`. |
| F3 | Medium | Platform console IP allowlist uses Nginx `$remote_addr`. Correct for the shipped layout (Nginx is the edge). If a load balancer/CDN is put in front, every request arrives from the LB address and the allowlist (and login limits, audit IP) see only that. | **Accepted by Sanka in writing, 2026-12-21** ("accept F3–F5"). Documented constraint; do not put a proxy in front without `set_real_ip_from` + `TRUSTED_PROXIES`. |
| F4 | Medium | Docker hardening (non-root `www-data` / `nginx-unprivileged`, `cap_drop: ALL`, `no-new-privileges`, header and CSP set, client X-Forwarded-* overwritten in `fastcgi_param`) verified by reading only, not on a running Docker host. | **Accepted by Sanka in writing, 2026-12-21**. Verify in Bolt's real-host run (step 4 / [H] 1). |
| F5 | Medium | Tenant and platform tokens in `localStorage` (XSS would read them). | **Accepted by spec**; control is the CSP `script-src 'self'`, no `unsafe-inline`/`unsafe-eval`, `object-src 'none'`, `frame-ancestors 'none'`. **Accepted by Sanka in writing, 2026-12-21.** |
| F6 | Low | Nginx pins `HTTP_HOST` to `PUBLIC_HOST`, so verified-domain tenant resolution cannot work behind `deploy/`; tenants use `X-Tenant`. Safe (blocks Host injection) but a functional limit. | Note |
| F7 | Low | HSTS has no `includeSubDomains`; `sanctum/csrf-cookie` route exists but is unused (bearer tokens, `supports_credentials=false`). | Note |

### Reviewed and found sound
- **Proxy / X-Forwarded-For**: `config/trustedproxy.php` trusts nobody by default; `EnvList::proxies` drops `*`, `REMOTE_ADDR`, `0.0.0.0/0`. Nginx overwrites every `X-Forwarded-*`, `Forwarded`, `Proxy`. Tests: `ProxyOriginTest` (forged XFF ignored, cannot escape login limit or reach audit IP).
- **CORS**: `config/cors.php` only listed origins (none outside local), no credentials, `*` dropped. **Reverb**: `allowed_origins` from `REVERB_ALLOWED_ORIGINS`, empty outside local. Tested in `ProxyOriginTest`.
- **Platform 2FA** (`TwoFactor`, `Totp`, `PlatformTwoFactorController`): login returns only a challenge (sha256-hashed, 5/15 min); tokens need `two_factor_at`, old tokens refused; per-challenge 5 failures, per-operator 10/15 min and 50/day, per-IP 30/15 min, counted before compare; row lock prevents double use; TOTP step replay blocked via `last_used_step`; secret encrypted, recovery codes 80-bit hashed; `hash_equals`. Tests: `PlatformTwoFactorTest`, `TotpTest`.
- **Failed-login audit**: reason class, keyed hash for unknown emails, one row per throttle window. `PlatformLoginAuditTest`.
- **Backups**: libsodium sealed box + secretstream, header bound as AD; private key never on server; files `0600`, `fopen x`; `proc_open` with an argv array (no shell) and a minimal env (APP_KEY not passed); tool output redacted. Backup API returns no paths/hosts/DB names (`PlatformBackupsApiTest`).
- **CSV**: formula-injection prefix kept; branch names instead of ids.
- **npm audit**: 0 vulnerabilities.

## §18 coverage
| §18 item | Release | Evidence |
|---|---|---|
| Tenant isolation | Applies | `Security/*/TenantIsolationTest`; after restore: `Feature/M9/RestoreTenantTest` (other tenant untouched, grants same) |
| Provisioning idempotent, recoverable | Applies | `ProvisioningTest`, `Feature/M8/ProvisioningFailureTest` |
| Migration tracking per tenant | Applies | `ProvisioningFailureTest` (failed at `migrate`, retry completes steps), `PlatformSecurityTest` "audits a plan change even when the migration after it fails" |
| Auth, RBAC, branch scope server-side | Applies | Route table below; `AccessControlTest`, `ScopeTest`, `PosSecurityTest`, `KitchenSecurityTest`, `ReportScopeDashboardTest` |
| Module entitlements | Applies | Route table below (`module:*` on every tenant route except the explained ones) |
| Order/payment/refund/stock concurrency | Applies | `PosRulesTest`, `InventoryDeductionTest`; load scenarios A–D (`docs/m9-load-results.md`) |
| Financial journals | Not in release | No accounting module |
| Stock history append-only | Applies | `InventorySchemaTest` (grants, trigger); after restore: `RestoreTenantTest` |
| Idempotency, offline sync | Applies | `SyncTest`, `SyncGapTest`, `DismissTest`, `PosRulesTest`; load scenario C |
| Online payment confirmation | Not in release | Payments recorded only |
| Audit coverage | Applies | `PlatformLoginAuditTest`, `PlatformTwoFactorTest`, `BackupCommandsTest`, `RestoreTenantTest` |
| Backups encrypted, restore documented | Applies | `BackupCommandsTest`, `RestoreTenantTest`, `RestoreNewServerTest`; `docs/backup-restore.md` |
| Monitoring and alerting | Partly | `/up`, logs, `rms:backup:status`, `ScheduleTest`. External alerting manual (deferred) |
| API docs published | Deferred | No outside integrations; `docs/m*-spec.md` stay internal |
| Load, security, recovery tests | Applies | This review, `tests/Security/*`, M9 restore tests, load results |
| Self-hosted install/upgrade/restore | Applies | `deploy/` scripts; real-host run is Bolt's step 4 (see F4) |
| Privacy, tax, payment obligations | **Human** | Accountant (VAT/SSCL/service charge) and privacy text review, Sanka |

## Route table
Generated from the live router (`gatherMiddleware`). Columns: methods, URI, auth/tenant/module/permission/throttle middleware.

Routes without a permission, and why:
- `GET /`, `GET up`, `GET api/v1/health`: public liveness, no data.
- `GET sanctum/csrf-cookie`: package route, unused (F7).
- `GET api/v1/tenant`: tenant branding before login; `tenant` + throttle.
- `POST api/v1/auth/login`, `POST api/v1/platform/auth/login`: login, throttled.
- `POST api/v1/platform/auth/2fa/{enroll,confirm,verify}`: need a live challenge; own limits in `TwoFactor`.
- `api/v1/auth/{me,logout}`, `api/v1/platform/auth/{me,logout,2fa/recovery-codes}`: any signed-in user, own account only.
- `api/v1/broadcasting/auth`: `auth:sanctum`; channel rules in `routes/channels.php` check branch and permission.
- Platform routes have no `module:*` by design (control plane). `api/v1/tenant` and `auth/login` precede entitlements.

| Methods | URI | Middleware |
|---|---|---|
| GET | `sanctum/csrf-cookie` |  |
| GET | `api/v1/health` |  |
| POST | `api/v1/platform/auth/login` | throttle:platform-login |
| POST | `api/v1/platform/auth/2fa/enroll` | throttle:30 1,platform-2fa-enroll |
| POST | `api/v1/platform/auth/2fa/confirm` |  |
| POST | `api/v1/platform/auth/2fa/verify` |  |
| GET | `api/v1/platform/auth/me` | auth:platform throttle:120 1 |
| POST | `api/v1/platform/auth/logout` | auth:platform throttle:120 1 |
| POST | `api/v1/platform/auth/2fa/recovery-codes` | auth:platform throttle:120 1 |
| GET | `api/v1/platform/tenants` | auth:platform throttle:120 1 platform.permission:platform.tenants.view |
| POST | `api/v1/platform/tenants` | auth:platform throttle:120 1 platform.permission:platform.tenants.manage |
| GET | `api/v1/platform/tenants/{tenant}` | auth:platform throttle:120 1 platform.permission:platform.tenants.view |
| POST | `api/v1/platform/tenants/{tenant}/status` | auth:platform throttle:120 1 platform.permission:platform.tenants.manage |
| PUT | `api/v1/platform/tenants/{tenant}/plan` | auth:platform throttle:120 1 platform.permission:platform.tenants.manage |
| PUT | `api/v1/platform/tenants/{tenant}/modules` | auth:platform throttle:120 1 platform.permission:platform.tenants.manage |
| GET | `api/v1/platform/plans` | auth:platform throttle:120 1 platform.permission:platform.plans.view |
| GET | `api/v1/platform/modules` | auth:platform throttle:120 1 platform.permission:platform.plans.view |
| GET | `api/v1/platform/audit` | auth:platform throttle:120 1 platform.permission:platform.audit.view |
| GET | `api/v1/platform/backups` | auth:platform throttle:120 1 platform.permission:platform.backups.view |
| GET | `api/v1/tenant` | tenant throttle:120 1 |
| POST | `api/v1/auth/login` | tenant throttle:120 1 throttle:login |
| GET | `api/v1/auth/me` | tenant throttle:120 1 auth:sanctum module:foundation |
| POST | `api/v1/auth/logout` | tenant throttle:120 1 auth:sanctum module:foundation |
| GET | `api/v1/businesses` | tenant throttle:120 1 auth:sanctum module:foundation permission:business.view |
| POST | `api/v1/businesses` | tenant throttle:120 1 auth:sanctum module:foundation permission:business.manage |
| PATCH | `api/v1/businesses/{business}` | tenant throttle:120 1 auth:sanctum module:foundation permission:business.manage |
| GET | `api/v1/branches` | tenant throttle:120 1 auth:sanctum module:foundation permission:branches.view |
| POST | `api/v1/branches` | tenant throttle:120 1 auth:sanctum module:foundation permission:branches.manage |
| GET | `api/v1/branches/{branch}` | tenant throttle:120 1 auth:sanctum module:foundation permission:branches.view |
| PATCH | `api/v1/branches/{branch}` | tenant throttle:120 1 auth:sanctum module:foundation permission:branches.manage |
| GET | `api/v1/branches/{branch}/tax-profiles` | tenant throttle:120 1 auth:sanctum module:foundation permission:branches.view |
| POST | `api/v1/branches/{branch}/tax-profiles` | tenant throttle:120 1 auth:sanctum module:foundation permission:tax.manage |
| PATCH | `api/v1/branches/{branch}/tax-profiles/{taxProfile}` | tenant throttle:120 1 auth:sanctum module:foundation permission:tax.manage |
| GET | `api/v1/users` | tenant throttle:120 1 auth:sanctum module:foundation permission:users.view |
| POST | `api/v1/users` | tenant throttle:120 1 auth:sanctum module:foundation permission:users.manage |
| PATCH | `api/v1/users/{user}` | tenant throttle:120 1 auth:sanctum module:foundation permission:users.manage |
| GET | `api/v1/roles` | tenant throttle:120 1 auth:sanctum module:foundation permission:roles.view |
| POST | `api/v1/roles` | tenant throttle:120 1 auth:sanctum module:foundation permission:roles.manage |
| PUT | `api/v1/roles/{role}` | tenant throttle:120 1 auth:sanctum module:foundation permission:roles.manage |
| GET | `api/v1/permissions` | tenant throttle:120 1 auth:sanctum module:foundation permission:roles.view |
| GET | `api/v1/audit-logs` | tenant throttle:120 1 auth:sanctum module:foundation permission:audit.view |
| GET | `api/v1/menu-categories` | tenant throttle:120 1 auth:sanctum module:foundation permission:menu.view |
| GET | `api/v1/menu-items` | tenant throttle:120 1 auth:sanctum module:foundation permission:menu.view |
| GET | `api/v1/menu-items/{item}` | tenant throttle:120 1 auth:sanctum module:foundation permission:menu.view |
| GET | `api/v1/modifier-groups` | tenant throttle:120 1 auth:sanctum module:foundation permission:menu.view |
| GET | `api/v1/modifier-groups/{group}` | tenant throttle:120 1 auth:sanctum module:foundation permission:menu.view |
| GET | `api/v1/branches/{branch}/menu` | tenant throttle:120 1 auth:sanctum module:foundation permission:menu.view |
| POST | `api/v1/menu-categories` | tenant throttle:120 1 auth:sanctum module:foundation permission:menu.manage |
| PATCH | `api/v1/menu-categories/{category}` | tenant throttle:120 1 auth:sanctum module:foundation permission:menu.manage |
| POST | `api/v1/menu-categories/{category}/archive` | tenant throttle:120 1 auth:sanctum module:foundation permission:menu.manage |
| POST | `api/v1/menu-categories/{category}/restore` | tenant throttle:120 1 auth:sanctum module:foundation permission:menu.manage |
| POST | `api/v1/menu-items` | tenant throttle:120 1 auth:sanctum module:foundation permission:menu.manage |
| PATCH | `api/v1/menu-items/{item}` | tenant throttle:120 1 auth:sanctum module:foundation permission:menu.manage |
| POST | `api/v1/menu-items/{item}/archive` | tenant throttle:120 1 auth:sanctum module:foundation permission:menu.manage |
| POST | `api/v1/menu-items/{item}/restore` | tenant throttle:120 1 auth:sanctum module:foundation permission:menu.manage |
| PUT | `api/v1/menu-items/{item}/modifier-groups` | tenant throttle:120 1 auth:sanctum module:foundation permission:menu.manage |
| POST | `api/v1/menu-items/{item}/variants` | tenant throttle:120 1 auth:sanctum module:foundation permission:menu.manage |
| PATCH | `api/v1/menu-items/{item}/variants/{variant}` | tenant throttle:120 1 auth:sanctum module:foundation permission:menu.manage |
| POST | `api/v1/modifier-groups` | tenant throttle:120 1 auth:sanctum module:foundation permission:menu.manage |
| PATCH | `api/v1/modifier-groups/{group}` | tenant throttle:120 1 auth:sanctum module:foundation permission:menu.manage |
| POST | `api/v1/modifier-groups/{group}/archive` | tenant throttle:120 1 auth:sanctum module:foundation permission:menu.manage |
| POST | `api/v1/modifier-groups/{group}/restore` | tenant throttle:120 1 auth:sanctum module:foundation permission:menu.manage |
| POST | `api/v1/modifier-groups/{group}/options` | tenant throttle:120 1 auth:sanctum module:foundation permission:menu.manage |
| PATCH | `api/v1/modifier-groups/{group}/options/{option}` | tenant throttle:120 1 auth:sanctum module:foundation permission:menu.manage |
| PUT | `api/v1/branches/{branch}/menu-prices` | tenant throttle:120 1 auth:sanctum module:foundation permission:menu.manage |
| PUT | `api/v1/branches/{branch}/menu-items/{item}/tax-profiles` | tenant throttle:120 1 auth:sanctum module:foundation permission:menu.manage |
| GET | `api/v1/branches/{branch}/floors` | tenant throttle:120 1 auth:sanctum module:foundation permission:tables.view |
| GET | `api/v1/branches/{branch}/tables` | tenant throttle:120 1 auth:sanctum module:foundation permission:tables.view |
| POST | `api/v1/branches/{branch}/floors` | tenant throttle:120 1 auth:sanctum module:foundation permission:tables.manage |
| PATCH | `api/v1/branches/{branch}/floors/{floor}` | tenant throttle:120 1 auth:sanctum module:foundation permission:tables.manage |
| POST | `api/v1/branches/{branch}/floors/{floor}/archive` | tenant throttle:120 1 auth:sanctum module:foundation permission:tables.manage |
| POST | `api/v1/branches/{branch}/floors/{floor}/restore` | tenant throttle:120 1 auth:sanctum module:foundation permission:tables.manage |
| POST | `api/v1/branches/{branch}/tables` | tenant throttle:120 1 auth:sanctum module:foundation permission:tables.manage |
| PATCH | `api/v1/branches/{branch}/tables/{table}` | tenant throttle:120 1 auth:sanctum module:foundation permission:tables.manage |
| PATCH | `api/v1/branches/{branch}/tables/{table}/status` | tenant throttle:120 1 auth:sanctum module:foundation permission:tables.manage |
| POST | `api/v1/branches/{branch}/tables/{table}/archive` | tenant throttle:120 1 auth:sanctum module:foundation permission:tables.manage |
| POST | `api/v1/branches/{branch}/tables/{table}/restore` | tenant throttle:120 1 auth:sanctum module:foundation permission:tables.manage |
| GET | `api/v1/branches/{branch}/pos/tables` | tenant throttle:120 1 auth:sanctum module:foundation permission:orders.view |
| GET | `api/v1/branches/{branch}/orders` | tenant throttle:120 1 auth:sanctum module:foundation permission:orders.view |
| POST | `api/v1/branches/{branch}/orders` | tenant throttle:120 1 auth:sanctum module:foundation permission:orders.manage |
| GET | `api/v1/branches/{branch}/orders/{order}` | tenant throttle:120 1 auth:sanctum module:foundation permission:orders.view |
| PATCH | `api/v1/branches/{branch}/orders/{order}` | tenant throttle:120 1 auth:sanctum module:foundation permission:orders.manage |
| POST | `api/v1/branches/{branch}/orders/{order}/lines` | tenant throttle:120 1 auth:sanctum module:foundation permission:orders.manage |
| POST | `api/v1/branches/{branch}/orders/{order}/lines/{line}/void` | tenant throttle:120 1 auth:sanctum module:foundation permission:orders.manage |
| PUT | `api/v1/branches/{branch}/orders/{order}/discount` | tenant throttle:120 1 auth:sanctum module:foundation permission:pos.discount |
| PUT | `api/v1/branches/{branch}/orders/{order}/lines/{line}/discount` | tenant throttle:120 1 auth:sanctum module:foundation permission:pos.discount |
| POST | `api/v1/branches/{branch}/orders/{order}/cancel` | tenant throttle:120 1 auth:sanctum module:foundation permission:orders.cancel |
| POST | `api/v1/branches/{branch}/orders/{order}/bill` | tenant throttle:120 1 auth:sanctum module:foundation permission:orders.manage |
| POST | `api/v1/branches/{branch}/orders/{order}/reopen` | tenant throttle:120 1 auth:sanctum module:foundation permission:orders.cancel |
| GET | `api/v1/branches/{branch}/bills/{bill}` | tenant throttle:120 1 auth:sanctum module:foundation permission:orders.view |
| POST | `api/v1/branches/{branch}/bills/{bill}/payments` | tenant throttle:120 1 auth:sanctum module:foundation permission:payments.take |
| POST | `api/v1/branches/{branch}/payments/{payment}/void` | tenant throttle:120 1 auth:sanctum module:foundation permission:pos.payment.void |
| GET | `api/v1/branches/{branch}/orders/{order}/refunds` | tenant throttle:120 1 auth:sanctum module:foundation permission:orders.view |
| POST | `api/v1/branches/{branch}/orders/{order}/refunds` | tenant throttle:120 1 auth:sanctum module:foundation permission:pos.refund |
| GET | `api/v1/branches/{branch}/bills/{bill}/receipt` | tenant throttle:120 1 auth:sanctum module:foundation permission:orders.view |
| POST | `api/v1/branches/{branch}/bills/{bill}/receipt/printed` | tenant throttle:120 1 auth:sanctum module:foundation permission:orders.view |
| POST | `api/v1/sync/devices` | tenant throttle:120 1 auth:sanctum module:foundation permission:pos.offline |
| DELETE | `api/v1/sync/devices/{device}` | tenant throttle:120 1 auth:sanctum module:foundation permission:pos.offline |
| GET | `api/v1/sync/pull` | tenant throttle:120 1 auth:sanctum module:foundation permission:pos.offline |
| POST | `api/v1/sync/push` | tenant throttle:120 1 auth:sanctum module:foundation permission:pos.offline throttle:sync-push |
| GET | `api/v1/sync/conflicts` | tenant throttle:120 1 auth:sanctum module:foundation permission:sync.conflicts.manage |
| POST | `api/v1/sync/events/{event_uuid}/dismiss` | tenant throttle:120 1 auth:sanctum module:foundation permission:pos.offline |
| POST | `api/v1/sync/conflicts/{conflict}/resolve` | tenant throttle:120 1 auth:sanctum module:foundation permission:sync.conflicts.manage |
| POST | `api/v1/branches/{branch}/orders/{order}/send` | tenant throttle:120 1 auth:sanctum module:foundation permission:kds.send |
| GET | `api/v1/branches/{branch}/kitchen/stations` | tenant throttle:120 1 auth:sanctum module:foundation permission:kds.view |
| POST | `api/v1/branches/{branch}/kitchen/stations` | tenant throttle:120 1 auth:sanctum module:foundation permission:kds.stations.manage |
| PATCH | `api/v1/branches/{branch}/kitchen/stations/{station}` | tenant throttle:120 1 auth:sanctum module:foundation permission:kds.stations.manage |
| POST | `api/v1/branches/{branch}/kitchen/stations/{station}/archive` | tenant throttle:120 1 auth:sanctum module:foundation permission:kds.stations.manage |
| POST | `api/v1/branches/{branch}/kitchen/stations/{station}/restore` | tenant throttle:120 1 auth:sanctum module:foundation permission:kds.stations.manage |
| PUT | `api/v1/branches/{branch}/kitchen/stations/{station}/items` | tenant throttle:120 1 auth:sanctum module:foundation permission:kds.stations.manage |
| GET | `api/v1/branches/{branch}/kitchen/routes` | tenant throttle:120 1 auth:sanctum module:foundation permission:kds.view |
| GET | `api/v1/branches/{branch}/kitchen/tickets` | tenant throttle:120 1 auth:sanctum module:foundation permission:kds.view |
| GET | `api/v1/branches/{branch}/kitchen/tickets/{ticket}` | tenant throttle:120 1 auth:sanctum module:foundation permission:kds.view |
| POST | `api/v1/branches/{branch}/kitchen/tickets/{ticket}/bump` | tenant throttle:120 1 auth:sanctum module:foundation permission:kds.update |
| POST | `api/v1/branches/{branch}/kitchen/tickets/{ticket}/recall` | tenant throttle:120 1 auth:sanctum module:foundation permission:kds.update |
| PATCH | `api/v1/branches/{branch}/kitchen/tickets/{ticket}/priority` | tenant throttle:120 1 auth:sanctum module:foundation permission:kds.update |
| POST | `api/v1/branches/{branch}/kitchen/ticket-items/{item}/bump` | tenant throttle:120 1 auth:sanctum module:foundation permission:kds.update |
| POST | `api/v1/branches/{branch}/kitchen/ticket-items/{item}/recall` | tenant throttle:120 1 auth:sanctum module:foundation permission:kds.update |
| GET | `api/v1/inventory/units` | tenant throttle:120 1 auth:sanctum module:foundation module:inventory permission:inventory.view |
| POST | `api/v1/inventory/units` | tenant throttle:120 1 auth:sanctum module:foundation module:inventory permission:inventory.manage |
| GET | `api/v1/inventory/categories` | tenant throttle:120 1 auth:sanctum module:foundation module:inventory permission:inventory.view |
| POST | `api/v1/inventory/categories` | tenant throttle:120 1 auth:sanctum module:foundation module:inventory permission:inventory.manage |
| GET | `api/v1/inventory/items` | tenant throttle:120 1 auth:sanctum module:foundation module:inventory permission:inventory.view |
| POST | `api/v1/inventory/items` | tenant throttle:120 1 auth:sanctum module:foundation module:inventory permission:inventory.manage |
| PUT | `api/v1/inventory/items/{item}` | tenant throttle:120 1 auth:sanctum module:foundation module:inventory permission:inventory.manage |
| PUT | `api/v1/inventory/items/{item}/branches/{branch}` | tenant throttle:120 1 auth:sanctum module:foundation module:inventory permission:inventory.manage |
| GET | `api/v1/menu-items/{item}/stock-links` | tenant throttle:120 1 auth:sanctum module:foundation module:inventory permission:inventory.view |
| PUT | `api/v1/menu-items/{item}/stock-links` | tenant throttle:120 1 auth:sanctum module:foundation module:inventory permission:inventory.manage |
| POST | `api/v1/branches/{branch}/stock/adjustments` | tenant throttle:120 1 auth:sanctum module:foundation module:inventory permission:inventory.adjust |
| POST | `api/v1/branches/{branch}/stock/opening` | tenant throttle:120 1 auth:sanctum module:foundation module:inventory permission:inventory.adjust |
| GET | `api/v1/branches/{branch}/stock/movements` | tenant throttle:120 1 auth:sanctum module:foundation module:inventory permission:inventory.view |
| GET | `api/v1/branches/{branch}/stock/low` | tenant throttle:120 1 auth:sanctum module:foundation module:inventory permission:inventory.view |
| GET | `api/v1/branches/{branch}/stock/summary` | tenant throttle:120 1 auth:sanctum module:foundation module:inventory permission:inventory.view |
| GET | `api/v1/customers` | tenant throttle:120 1 auth:sanctum module:foundation module:customers permission:customers.view |
| POST | `api/v1/customers` | tenant throttle:120 1 auth:sanctum module:foundation module:customers permission:customers.manage |
| GET | `api/v1/customers/{customer}` | tenant throttle:120 1 auth:sanctum module:foundation module:customers permission:customers.view |
| PATCH | `api/v1/customers/{customer}` | tenant throttle:120 1 auth:sanctum module:foundation module:customers permission:customers.manage |
| PUT | `api/v1/customers/{customer}/consent` | tenant throttle:120 1 auth:sanctum module:foundation module:customers permission:customers.manage |
| POST | `api/v1/customers/{customer}/anonymise` | tenant throttle:120 1 auth:sanctum module:foundation module:customers permission:customers.erase |
| GET | `api/v1/reports/sales-summary` | tenant throttle:120 1 auth:sanctum module:foundation module:reports permission:reports.view |
| GET | `api/v1/reports/sales-by-item` | tenant throttle:120 1 auth:sanctum module:foundation module:reports permission:reports.view |
| GET | `api/v1/reports/sales-by-category` | tenant throttle:120 1 auth:sanctum module:foundation module:reports permission:reports.view |
| GET | `api/v1/reports/sales-by-hour` | tenant throttle:120 1 auth:sanctum module:foundation module:reports permission:reports.view |
| GET | `api/v1/reports/payments` | tenant throttle:120 1 auth:sanctum module:foundation module:reports permission:reports.view |
| GET | `api/v1/reports/tax` | tenant throttle:120 1 auth:sanctum module:foundation module:reports permission:reports.view |
| GET | `api/v1/reports/voids-refunds` | tenant throttle:120 1 auth:sanctum module:foundation module:reports permission:reports.view |
| GET | `api/v1/reports/cashiers` | tenant throttle:120 1 auth:sanctum module:foundation module:reports permission:reports.view |
| GET | `api/v1/reports/stock` | tenant throttle:120 1 auth:sanctum module:foundation module:reports permission:reports.view |
| GET | `api/v1/dashboard` | tenant throttle:120 1 auth:sanctum module:foundation module:reports permission:dashboard.view |
| GET | `api/v1/dashboard/branches` | tenant throttle:120 1 auth:sanctum module:foundation module:reports permission:dashboard.view |
| GET | `up` |  |
| GET POST | `api/v1/broadcasting/auth` | tenant auth:sanctum |
| GET | `/` | |
