# M10: Professional pack (shift/cash-up, transfer/merge, hold, QR ordering)

Source: `docs/feature-roadmap.md` M10 (sections B, C, D), brief sections B and D. Sri Lanka, LKR, English UI.

Status: **final, approved by Sanka 2026-12-22.** M10a in progress. M10b code waits for the security design sign-off (Aegis + Sanka).

M10 is split in two. **M10a ships and is committed before M10b starts.** Each half ends with lint + typecheck + tests green, then Aegis and Vera review the diff only.

## Findings that shape this spec (read-only, at `480c73c`)
- Orders: `open, billed, paid, partially_refunded, refunded, cancelled` (`Pos/Order.php`). Payments: `cash`, `card` only.
- Tables: `available, occupied, reserved, out_of_service` (`Tables/DiningTable.php`). An order has one `table_id`.
- Every tenant route sits behind `tenant` + `throttle:120,1` + `auth:sanctum`. **There is no public (no login) tenant route yet.** QR ordering is the first.
- Rate limiters live in `AppServiceProvider` (`login`, `sync-push`, `platform-login`).
- Offline POS (M6) queues orders and payments. Anything new that touches cash must state its offline behaviour.

## Out of scope for M10
Rest of roadmap M10 (split bill by item/seat, pickup/delivery types, promotions, floor plan editor, waiter assignment, KDS hold/timers/KOT, scheduled menus, import/export) moves to **M10c**, planned after M10b. Online payment on QR (needs R. Integrations). Customer accounts/login on QR. Multi-language.

---

# M10a: POS gaps

## 1. Shifts and cash-up (owner: Dax schema, Forge API, Pixel UI)

**Decisions (Atlas)**
1. A shift belongs to **one user on one branch-level cash drawer**. One open shift per drawer; one open shift per user.
2. Taking a **cash** payment or cash refund needs an open shift for that user. Card payments do not. [H1]
3. Cash movements are append-only. Corrections are a new opposite movement, never an edit.
4. Expected cash = opening float + cash sales − cash refunds + cash in − cash out. Computed with `BigDecimal`, stored on close.
5. Closing records counted cash and the variance. Variance above the branch threshold needs `pos.shift.approve` and a reason. [H2]
6. A closed shift is never reopened. Late offline cash payments synced after close attach to the shift that was open at `paid_at` on that device; if it is closed, they are recorded as a **post-close adjustment** shown on the cash-up report.

**Schema (tenant migration, Dax)**
- `cash_drawers` (id, branch_id, name, active).
- `shifts` (id, branch_id, cash_drawer_id, user_id, opened_at, opening_float, closed_at, expected_cash, counted_cash, variance, variance_reason, approved_by, status `open|closed`). Partial unique indexes: one open per drawer, one open per user.
- `cash_movements` (id, shift_id, type `in|out`, amount, reason, user_id, created_at).
- `payments.shift_id`, `refunds.shift_id` nullable FK.

**API (Forge)**: `GET/POST /shifts`, `POST /shifts/{id}/close`, `POST /shifts/{id}/movements`, `GET /shifts/{id}/report`, `GET/POST/PATCH /cash-drawers`. Permissions: `pos.shift` (Cashier, Manager), `pos.shift.approve` (Manager), `pos.shift.view_all` (Manager). Audit: open, close, movement, approval.

**UI (Pixel)**: open-shift prompt before the first cash payment; cash in/out dialog; close-shift screen (count by denomination optional, totals required); printable cash-up report (per method, per cashier, variance). Admin: drawers list.

**Acceptance (Vera)**
- Cash payment without open shift → 422 `shift_required`; card payment works.
- Second open shift on the same drawer or for the same user → 409.
- Expected-cash test with float, two cash sales, one refund, one cash-in, one cash-out matches to the cent.
- Variance above threshold without approver → 422; with Manager → closed, audited.
- Offline cash payment synced after close appears as post-close adjustment.
- Cashier cannot see another cashier's shift report.

## 2. Table transfer and merge (owner: Forge API, Pixel UI)

**Decisions**
1. **Transfer** moves an open order (not billed) to an available table. Old table becomes `available` if no other open order; new table `occupied`.
2. **Merge** moves all lines of source orders into one target order on the same branch, then cancels the sources with reason `merged_into:<id>`. Lines keep KDS status; no re-send to kitchen.
3. Merge needs all orders `open`, same branch, no payments, no applied bill. Discounts on sources are dropped and must be re-applied (shown as a warning). [H3]
4. **Unmerge is not offered.** Lines can be transferred individually instead: `POST /orders/{id}/lines/move` to another open order. This covers "split table" with one simple rule.
5. Both use the existing order lock and `version` check; conflicts → 409 `order_version_conflict`.
6. Online only. Offline POS shows the buttons disabled.

**API**: `POST /orders/{id}/transfer {table_id}`, `POST /orders/{id}/merge {source_order_ids[]}`, `POST /orders/{id}/lines/move {line_ids[], target_order_id}`. Permission `orders.manage`; merge also `orders.cancel`. Audited. KDS event so stations show the new table number.

**Acceptance**: table statuses correct after each; merge totals equal sum of sources; billed/paid source → 422; cross-branch → 403/422; KDS ticket shows new table; concurrent transfer of same order → one 409.

## 3. Hold / resume (owner: Forge, Pixel)

**Decisions**: hold is a flag on an open order (`held_at`, `held_by`, `hold_label`), not a new status, so reports and offline stay unchanged. Held orders are not sent to KDS until resumed (unsent lines only). Held takeaway orders list in a "Parked" drawer on the POS.

**Acceptance**: hold → resume round trip; held order not in KDS; held order cannot be billed until resumed (422 `order_held`); works offline (flag synced).

## M10a done when
All tests above pass in `tests/Feature/M10/`, Pint, oxlint, `npm run build` green, `docs/m10-ui.md` updated by Iris before Pixel starts, HANDOFF.md updated, one commit.

---

# M10b: QR table ordering

## 4. Security design (owner: Atlas + Aegis, signed off before any code)

The first public tenant route. Design:
1. **Table token**: 32 random bytes, base64url, stored as SHA-256 hash only. URL: `https://<tenant-domain>/q/<token>`. Tenant comes from the domain; for `X-Tenant` dev setups the token carries `slug.` prefix. Token never contains table or branch ids.
2. Tokens can be rotated (replace) and deactivated; old token → 410 page "ask staff for a new code".
3. **Table session**: first scan creates a `qr_session` (opaque cookie, HttpOnly, SameSite=Lax, 4 h idle expiry). Orders from the session attach to the table's open order (or create one). Staff can close the session; paying the bill closes it.
4. **Public routes** in a separate group: `tenant` + `qr.token` + dedicated limiters, **no Sanctum, no permission middleware**. Read-only menu/branch data via a public presenter (no cost price, no stock, no internal ids beyond item ids).
5. **Rate limits**: per token+IP 30 req/min browsing, 6 order submits per 10 min per session, 3 waiter/bill requests per 5 min. Per tenant global cap 600 req/min on QR routes. Cache keys carry tenant id.
6. **Abuse controls**: max 30 lines and 20 qty per line per submit; max order value per submit configurable [H4]; server recomputes all prices and tax (client prices ignored); notes 200 chars, stripped.
7. **Staff approval**: branch setting `qr_requires_approval` (default **on**) [H5]. Unapproved QR orders do not reach KDS; POS shows them in a "QR inbox".
8. Table must be `available` or `occupied`, branch open, module `qr` licensed; else 423 with a friendly page.
9. CSRF: session cookie + `Origin` check on POST. CORS: same origin only.
10. Audit: token create/rotate/deactivate, approve/reject. Public submits logged with session id and IP (trusted proxies from M9).

## 5. Backend (owner: Dax schema, Forge API)
- `qr_tokens` (id, table_id, token_hash, active, created_by, rotated_at), `qr_sessions` (id, table_id, order_id, cookie_hash, last_seen_at, closed_at), `service_requests` (id, table_id, session_id, type `waiter|bill`, status, handled_by).
- `orders.source` (`pos|qr|offline`) and `order_lines.approved_at`.
- Staff API: tokens CRUD + print sheet (PDF/HTML with QR images), QR inbox approve/reject, service requests list/ack. Permissions `qr.manage` (Manager), `qr.approve` (Cashier, Manager).
- Public API: `GET /public/qr/{token}` (branch, table name, menu), `POST /public/qr/{token}/orders`, `GET /public/qr/session/orders` (status), `POST /public/qr/session/requests`.
- Reverb: QR inbox and service requests broadcast on the branch staff channel; customer status page **polls** every 10 s (no public websocket in M10b).

## 6. Frontend (owner: Iris design first, Pixel)
- Public mobile page (`/q/:token`, separate lightweight bundle, no auth code): menu with photos, variants, modifiers, cart, notes, submit, order status, "Call waiter", "Request bill". Pay at counter / table only. Works at 360 px.
- Staff: tokens admin with print sheet, QR inbox on POS, service-request toasts.

## Acceptance (Vera, Aegis)
- Inactive/rotated token → 410; token from tenant A on tenant B domain → 404.
- Submitted prices tampered → server prices used.
- Rate limits hit → 429 with friendly message; other tables unaffected.
- With approval on, order not in KDS until approved; with off, goes straight to stations.
- Second phone at same table joins the same open order; closed session cannot submit.
- Public responses contain no cost price, stock, user or internal fields (snapshot test).
- Aegis signs `docs/m10-security-review.md` on the diff before commit.

## M10b done when
Same gates as M10a, plus Aegis sign-off, one commit.

---

## Owners summary
| Step | Owner | Reviewer |
|---|---|---|
| 1 schema, 5 schema | Dax | Forge |
| 1–3 API, 5 API | Forge | Aegis (diff, milestone end) |
| UI specs `m10-ui.md` | Iris | Atlas |
| 1–3 UI, 6 | Pixel | Iris |
| 4 security design | Atlas + Aegis | Sanka |
| Tests and test plan | Vera | Atlas |
| Docs, HANDOFF, roadmap ticks | Quill | Atlas |

## Decisions (approved by Sanka 2026-12-22)
1. **H1** Cash payments are blocked when no shift is open at the branch.
2. **H2** Cash variance above LKR 500 (per branch, editable) needs manager approval.
3. **H3** Merging orders drops the source orders' discounts; staff re-apply on the target.
4. **H4** Max QR order value per submit: LKR 50,000 (per branch, editable).
5. **H5** QR orders need staff approval by default (per branch setting, on).
