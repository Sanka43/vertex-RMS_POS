# M10b: QR table ordering, security design

Status: **Signed off 2026-12-22 by Aegis (H1/M1/M2 applied) and Sanka. Build may start.**
Expands `docs/m10-spec.md` §4. Decisions H4 (LKR 50,000 cap) and H5 (approval on by default) apply.

## 1. What is new
The first **unauthenticated tenant route**. Anyone holding a printed table QR can read the menu, submit orders and call staff. Everything below limits what that person can do to: one table, one branch, menu-priced items, at a rate a real table would use.

## 2. Assets and threats
| # | Threat | Control (section) |
|---|---|---|
| T1 | Guessing / enumerating table tokens | 256-bit random tokens, hash-only storage, uniform 404 (§3) |
| T2 | Photo of QR reused from home / after leaving | Session idle expiry, session closes on bill paid, staff approval, token rotation (§3, §4, §7) |
| T3 | Price / tax tampering in request | Server ignores client prices, recomputes from menu (§6) |
| T4 | Order flooding / fake large orders | Rate limits, line/qty/value caps, approval inbox (§5, §6, §7) |
| T5 | Cross-tenant or cross-table access | Tenant from domain, token bound to one table, session bound to token's table (§3, §4) |
| T6 | Data leak (cost, stock, staff, ids) | Public presenter allow-list + snapshot test (§8) |
| T7 | CSRF / cross-site submit | SameSite=Lax cookie + Origin check + JSON-only (§9) |
| T8 | XSS via notes / item names on staff screens | Notes stripped and length-capped; React escaping; no HTML rendering (§6) |
| T9 | Service-request spam (waiter/bill) | Own limiter, dedupe open requests (§5) |
| T10 | Reaching staff/auth code from public bundle | Separate route group and lightweight bundle, no Sanctum (§4, §10) |

## 3. Table token
- 32 bytes from `random_bytes`, base64url (43 chars). Stored as **SHA-256 hash** in `qr_tokens.token_hash` (unique). Plain token shown once, on the print sheet; reprint = rotate.
- Lookup by hash with constant-time behaviour: unknown, wrong-tenant and malformed tokens all return the **same 404** (no timing or message difference).
- Inactive or rotated token → **410** "This code is no longer valid, please ask staff". Rotated tokens are kept (inactive) so the 410 works; they are never reactivated.
- Token holds **no table, branch or tenant ids**. Tenant comes from the verified domain. Dev only (`X-Tenant` setups): token prefix `slug.`; the prefix is **ignored when a verified domain resolved the tenant** and disabled when `APP_ENV=production`.
- One active token per table. Rotate/deactivate needs `qr.manage`; both audited.

## 4. Table session
- **Seated-table gate (Aegis H1):** a session opens only if staff have marked the table occupied/seated (open order or seated status). Otherwise 423 `qr_table_not_seated` "Please ask staff to seat you". Applies whether approval is on or off.
- **Session caps (Aegis M1):** at most 20 open sessions per table; extra scans reuse nothing and get 429.
- First successful scan creates `qr_sessions` row; client gets cookie `rms_qr` = 32 random bytes, stored as SHA-256 hash. `HttpOnly`, `Secure` (prod), `SameSite=Lax`, `Path=/api/public/qr`, no `Domain` attribute.
- Session is bound to `(tenant, table_id, token_id)`. A session cookie presented with a different token → 403 and a new session is **not** silently created on a non-matching table.
- **Idle expiry 4 h**, absolute expiry 12 h. Closed when: bill paid, staff closes it, token rotated/deactivated, table transferred or merged (M10a operations close QR sessions of the source table).
- Several phones at one table share the table's open order (each phone has its own session, same order). Closed session → submits refused 409 `qr_session_closed`; reading status still allowed until expiry.
- Session never grants anything outside its table: no other orders, no bill amounts of other tables, no payments.

## 5. Rate limits (Laravel `RateLimiter`, keys carry tenant id)
| Limiter | Key | Limit |
|---|---|---|
| `qr-browse` | tenant + token hash + IP | 30 / min |
| `qr-submit` | tenant + session | 6 / 10 min |
| `qr-submit-table` | tenant + table | 15 / 10 min (all phones together) |
| `qr-request` | tenant + session | 3 / 5 min; one open request per type per table (dupes return the existing one) |
| `qr-session-create` | tenant + token hash + IP | 5 / 10 min (Aegis M1) |
| `qr-tenant` | tenant | 600 / min across all QR routes |
| `qr-404` | IP | 20 invalid-token hits / 10 min → 429 (anti-enumeration; log hits, no per-hit alert: shared carrier IPs) |
- 429 returns `ApiResponse::error` with friendly message and `Retry-After`. Other tables are unaffected (per-key, not global, except `qr-tenant`).
- IP from trusted proxies config (M9); never raw `X-Forwarded-For`.

## 6. Order submit rules
- JSON body only: `lines[{menu_item_id, variant_id?, modifier_ids[], qty, note?}]`, optional `note`. **Any price, total, tax or discount field is ignored** (not even validated against).
- Caps: ≤ 30 lines, qty 1–20 per line, notes ≤ 200 chars after `strip_tags` + control-char removal; order note same.
- Server reloads items/variants/modifiers for **this branch**, checks each is available and QR-visible, computes prices and tax with existing `Money`/tax code. Any unknown/unavailable id → 422 listing the bad lines; nothing partial is saved.
- Per-submit value cap = branch `qr_max_order_value` (default LKR 50,000, H4) → 422 `qr_order_too_large`.
- Idempotency: client sends `submit_id` (UUID); same session + `submit_id` returns the first result (double-tap safe). **Enforced by a unique index on `(qr_session_id, submit_id)`** (Aegis M2), not cache.
- 30-min auto-expire job loops tenants explicitly and carries the tenant id.
- CSP `img-src` = real storage origin; photos must load under the strict policy.
- All in one DB transaction with row lock on the table's open order.

## 7. Staff approval (H5)
- Branch setting `qr_requires_approval`, default **true**.
- On: lines saved with `approved_at = null`, **not sent to KDS, not on bill total** until a user with `qr.approve` (branch-scoped) approves; reject removes the lines with a reason. Both audited.
- Off: lines approved immediately, go to stations like POS lines.
- Unapproved lines older than 30 min auto-expire (shown as rejected "timed out").

## 8. Public data (presenter allow-list)
- Branch: display name, currency, open/closed. Table: display name only.
- Menu: item id, name, description, photo URL, price incl. display tax, variants, modifiers, availability flag.
- **Never**: cost price, stock levels, recipe, internal codes, user names/ids, other tables, order ids of other sessions, tenant id, branch id, payment data.
- Order status: own lines with name, qty, status (pending/approved/preparing/served/rejected) and running total of approved lines.
- Snapshot test locks the exact key set; any new key fails the test.

## 9. Request hardening
- Routes under `/api/public/qr/*`, middleware: `tenant`, `qr.token` / `qr.session`, limiters. **No Sanctum, no `permission:*`**; `module:qr` licence check.
- POST: require `Content-Type: application/json` and `Origin` equal to the tenant's own origin (missing Origin → 403). CORS: none (same origin).
- Table must be `available` or `occupied`, branch open, module `qr` licensed; else **423** friendly page.
- Errors never echo stack traces or SQL; `APP_DEBUG=false` already enforced in prod (M9).
- Security headers from M9 Nginx apply; public page adds a strict CSP (`default-src 'self'`; images from storage origin).

## 10. Frontend
- `/q/:token` is a **separate Vite entry** with no auth, admin or POS code; token kept in memory/URL only, never localStorage. Cookie handles session.
- All user text rendered as text (no `dangerouslySetInnerHTML`).
- Staff side (QR inbox, token admin, service-request toasts) uses existing authenticated API + Reverb branch staff channel. Customer status **polls every 10 s**; no public websocket.

## 11. Audit and monitoring
- Audited: token create/rotate/deactivate, session close by staff, approve/reject, setting changes.
- Public submits logged (not audit table): session id, table id, IP, line count, value, result.
- Alert-worthy: `qr-404` limiter hits, `qr-tenant` cap hits (log warning).

## 12. Acceptance checks (Vera tests, Aegis reviews diff)
1. Unknown / wrong-tenant / malformed token → identical 404; rotated/inactive → 410.
2. Tampered prices/tax/discount in body → saved order uses server prices.
3. Each limiter → 429 with `Retry-After`; another table still works.
4. Approval on → lines not on KDS or bill until approved; off → straight to stations.
5. Second phone joins same open order; closed/expired session cannot submit; session from table A cannot submit to table B.
6. Value cap, line cap, qty cap, note strip enforced.
7. Same `submit_id` twice → one set of lines.
8. POST without matching `Origin` → 403.
9. Public response snapshot: no forbidden fields.
10. Transfer/merge/bill paid closes QR sessions.
11. Public bundle contains no auth/admin code (build output check).
12. Scan on a table that is not seated/occupied → 423, no session row; approval-off branch included (H1).
13. 6th session create in 10 min from same token+IP → 429; 21st open session on a table → 429 (M1).
14. Duplicate `submit_id` inserted concurrently → one set of lines, guaranteed by the DB index (M2).

## Resolved questions (Aegis: yes to all; Sanka: yes)
- Q1: Absolute session expiry 12 h.
- Q2: Unapproved QR lines auto-expire after 30 min.
- Q3: Per-table submit cap 15 / 10 min on top of per-session 6.

## Aegis review (2026-12-22)
Reviewed against m10-spec §4–§5 and the M9 baseline. Threats T1–T10 are covered. Nothing blocking is left; every required change below is applied inline.

| Sev | Finding | Required change | Status |
|---|---|---|---|
| High | H1: an old QR photo can open a session and order for an empty table when approval is off, and can see the current diner's running total | Only open a session on a seated/occupied table, otherwise 423 | Applied §4, check #12 |
| Medium | M1: no limit on session creation (row flooding) | `qr-session-create` 5/10 min per token+IP; max 20 open sessions per table | Applied §4, §5, check #13 |
| Medium | M2: idempotency that relies on the cache fails after a cache flush or with several workers | Unique index `(qr_session_id, submit_id)` | Applied §6, check #14 |
| Low | Expiry job must carry the tenant id | Loop over tenants explicitly | Applied |
| Low | CSP `img-src` | Set to the real storage origin; test that photos load | Applied |
| Low | `qr-404` per IP; Sri Lankan carriers share IPs (CGNAT) | Log, don't alert per hit | Applied |

Q1 12 h absolute expiry: yes. Q2 30 min auto-expire: yes. Q3 15 orders / 10 min per table: yes.
Code review of the M10b diff happens at milestone end against checks #1–#14.

## Sign-off
- Aegis: 2026-12-22, approved with H1/M1/M2
- Sanka: 2026-12-22, approved (Q1–Q3 yes)
