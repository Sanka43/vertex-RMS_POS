# M14b security review (Aegis)

Scope: `git diff` on main 407b6a9 plus untracked `backend/app/Modules/Integrations/`, tenant migration `2026_12_30_000001_m14b_integrations.php` and `frontend/src/features/integrations/`. Code was read only. No tests were run, because Vera runs the full suite.

**Verdict: no Critical or High findings. One Medium and four Low.** M14b can ship once M1 is fixed. The Low items can wait.

## Medium

### M1. Anyone can set off the owner's "Integration failing" alert and fill the integration log without an API key
`PublicApiGuard.php:336`: every unknown or revoked key calls `IntegrationLog::record('public_api', 'unknown', 'auth', false, …)`. Three bad requests in a row send owners an alert (`IntegrationLog.php:486-497`), mark `public_api/unknown` as **failing** on the health screen, and add one log row each time. The only limit is 20 requests per IP every 10 minutes, so many IPs can keep adding rows. Pixel set off the alert this way during the browser run.
**Fix:** keep anonymous 401s out of the health and alert path. For example, give `IntegrationLog::record` a `$countsForHealth = false` flag or log them under a separate `public_api_auth` integration that never alerts. Also cap the inserts, for example one summary row per IP per window. A failure on a known key (`quota`) can still count against that key's prefix.

## Low

- **L1. The SSRF blocklist misses addresses that carry an IPv4 inside an IPv6 address.** (`UrlGuard.php:15-18`): `2002::/16` (6to4), `2001::/32` (Teredo) and the old IPv4-compatible `::/96` (for example `::7f00:1`) are not blocked. This is hard to exploit on most hosts, but adding the three ranges costs nothing. `::ffff:` mapped addresses are already handled.
- **L2. A pinned IPv6 address breaks `CURLOPT_RESOLVE`.** (`DeliverWebhook.php:129`, `UrlGuard.php:56`): the pin is written as `host:port:ip` without brackets, and `$ips[0]` may be IPv6. The send then fails to connect, which fails safe. Either prefer an A record or wrap the IPv6 address in `[…]`. This is a functional issue, not a security one.
- **L3. The daily quota counts per key, not per tenant.** (`PublicApiGuard.php:345`): a tenant can create N keys and get N × 1,000 requests a day on Starter, which gets around the plan limit. Key the daily counter on the tenant id only. Leave the per-minute limit per key.
- **L4. `notifications.manage` is in the default Manager role.** (`PermissionCatalog.php` ROLES): a Manager with a tenant-wide grant can turn off an Owner's notification preferences, including `integration_failure`. Branch-scoped Managers already get a 403, because `Access::allows` with no scope needs a tenant-wide grant. Either drop it from Manager, as was done for the integration codes, or refuse edits to Owner users in `NotificationController::target`.

## Fix status (Forge, 2026-12-26)

- **M1: Fixed.** `PublicApiGuard` no longer writes anonymous 401s (no key, unknown or revoked key) to `integration_logs`, so they never touch `integration_health`, `consecutive_failures` or owner alerts; the per-IP limiter (20 per 10 min) still caps them. Failures by a valid key (daily quota) still count and alert after 3 in a row. Tests: `IntegrationsReviewFixesTest` (5 anonymous 401s → 0 rows, no alert; 3 valid-key failures → 1 alert).
- **L1: Fixed.** Blocklist adds `::/96`, `::ffff:0:0/96`, `2001::/32`, `2002::/16` (mapped/compat/Teredo/6to4 are blocked outright, not unwrapped). Tested.
- **L2: Fixed.** IPv6 pins are written `host:port:[ip]` in `CURLOPT_RESOLVE`. Tested.
- **L3: Fixed.** Daily counter key is `pubapi-day:{tenant}:{Ymd}`; per-minute stays per key. Tested with two keys sharing one quota.
- **L4: Open**, carried in `docs/m14-spec.md`.

## Checked and OK
- **SSRF:** https only, no user:pass in the URL, 500-character limit. Every A and AAAA record must be public, and IP literals are checked too. The URL is checked on create and update, and again on every send. Each send is pinned to the checked IP with `CURLOPT_RESOLVE`, so DNS rebinding can't change the target. `allow_redirects => false`, and the `'protocols' => ['https']` option is valid Guzzle. Connect and request timeouts are set. The response body is never stored.
- **HMAC:** `t=<unix>,v1=hmac_sha256("t.body", secret)`, with the timestamp signed so replays can be detected. The secret is `whsec_` + 40 random characters.
- **Secrets:** webhook secrets are encrypted with `Crypt` (APP_KEY), `$hidden` on the model, and returned only on create and rotate. Audit and integration logs never include the secret, the payload or the body. Errors are logged as `class_basename` only.
- **API keys:** `rms_<8>_<40>`, matched to a strict regex before any lookup. Only an HMAC (APP_KEY) is stored, `present()` never returns the hash, and the key is shown once. Rotate revokes the old key in the same transaction. Scopes are validated against a fixed list and checked for each route. The 60/min limit and the 401 brute-force throttle are in place. Limiter keys include the tenant id, and responses send `Cache-Control: no-store`.
- **Tenant isolation:** `/api/public/v1` runs `tenant` (ResolveTenant, inactive tenants get a 403) before the guard, and the key is looked up in the tenant's own database. Queued jobs (`DeliverWebhook`, `SendNotification`) carry the tenant id and run inside `TenantManager::run`.
- **Public data:** no customer names, phones or addresses. The menu goes through the existing QR presenter. Ranges are at most 366 days, and all values are bound parameters.
- **Permissions:** every admin route has `permission:*` plus a tenant-wide check in the controller. `REVOKED` sync removes the three integration codes from existing system Manager roles. Replay checks that the delivery belongs to the endpoint.
- **Notifications:** inbox, read and read-all are all filtered by `user_id = me`, so a user can't touch another user's notifications (a 404 for them). Another user's preferences need `notifications.manage`, tenant-wide.
- **Fixes for M14a L1–L3:** confirmed. The estimates read is capped at 366 days, the consolidated dashboard has a 30 s cache keyed by tenant, user and branch set, and CSV estimates get a 422.
- **Migration:** `api_keys.prefix` and `key_hash` are unique, and `integration_health` has the primary key `(integration, target)` that `insertOrIgnore` and `lockForUpdate` rely on.
- **Frontend:** no `localStorage`/`sessionStorage` and no `dangerouslySetInnerHTML` in `features/integrations`. Secrets are shown only in `SecretOnce`.

## Not verified
- A real outside https delivery and a real DNS lookup (the tests fake the lookup).
- The M14b tests themselves.
