# Universal RMS: Handoff (2026-12-24)

Read first: `CLAUDE.md`, `docs/spec.md` (§17.1 = first release), `docs/decisions.md`, `docs/setup.md`.
Scope: first release only. Sri Lanka, LKR, English UI, Windows native dev. One milestone at a time: finish, tests pass, commit.

## Done
| # | Milestone | Commit |
|---|---|---|
| M0–M1 | Skeleton, control plane, provisioning, licensing | `00d158c` |
| M2 | Auth, users, roles, business, branches, tax, audit | `0abf5ab`, `6b09f6c` |
| M3 | Menu, branch prices, floors/tables | `a1aa8fd` |
| M4 | POS, bills, split payments, refunds, receipts | `c1fd9e6` |
| M5 | Kitchen display, stations, Reverb | `86221f6` |
| M6 | Offline POS (PWA, IndexedDB queue, sync, conflicts) + security hardening | `64e90a8`, `eb726f2` |
| M7 | Inventory, stock deduction on pay, refund restock, adjustments, low stock, offline Dismiss | `956dda7` |
| M8 | Customers, reports, dashboard, platform admin API + UI | `04682af`, `b69582a` |
| M9 | Backup/restore, platform 2FA, Docker/Nginx, load seed + load test, security review | see `git log` |
| M10a–M10c | Shifts/cash-up, transfer/merge/move, hold/resume; QR ordering; pickup, promotions | see `git log` (pushed to `e030543`) |
| M10d | FOH ready list + order.ready, item images (WebP), POS/QR channels, combos; review fixes | `d697c17`..HEAD |

Last checks (2026-12-24, M10d end): backend 418/418 pass, Pint clean, oxlint clean, `npm run build` clean; Aegis review fixes in (image dims checked before decode, JPEG/PNG/WebP only; combo parts checked per channel; nested QR snapshot keys; Ready list ignores default date).
Earlier checks (2026-12-21): backend 289/289 pass, Pint clean, oxlint clean, `npm run build` clean, `composer audit` / `npm audit` clean, runbook restore passed on scratch tenant `qarestore`.

## M10a §1 shifts API (Forge, 2026-12-22)
All under `/api/v1/branches/{branch}/`: `GET|POST cash-drawers`, `PATCH cash-drawers/{id}` (write = `branches.manage`),
`GET shifts` (own; all with `pos.shift.view_all`), `GET shifts/current`, `POST shifts {cash_drawer_id, opening_float}`,
`POST shifts/{id}/movements {type in|out, amount, reason}`, `POST shifts/{id}/close {counted_cash, variance_reason?}`, `GET shifts/{id}/report`.
Aegis fixes: movements on another user's shift → 403 `shift_not_owned` unless `pos.shift.approve` (audited `shift_movement_override`). Offline `payment.cash` older than device last sync or 24h → recorded on the user's current open shift + sync conflict `occurred_at_stale`; offline cash with no shift → conflict `offline_cash_no_shift`; stale `order.held` → rejected `occurred_at_stale`.
Codes: `shift_required` 422 (cash pay/refund with no open shift), `shift_already_open` 409, `shift_closed` 409,
`variance_approval_required` 422 (needs `pos.shift.approve`), `variance_reason_required` 422. Other users' shifts are 404 to a cashier.
New permissions `pos.shift` (Cashier, Manager), `pos.shift.approve`, `pos.shift.view_all` (Manager). Branch PATCH takes `cash_variance_threshold`.
Offline cash ignores the device's `shift_id` and joins the user's shift open at `occurred_at`; if that shift is closed it shows as a post-close adjustment.
Code: `Pos/ShiftService.php`, `ShiftController.php`, `CashDrawerController.php`; tests `tests/Feature/M10/ShiftTest.php`.

## M10a §2 / §3 orders API (Forge, 2026-12-22)
All `POST /api/v1/branches/{branch}/orders/{order}/...`, body always has `version` (stale = 409 `order_version_conflict`). Online only except hold/resume.
- `hold {version, label?≤60}` / `resume {version}` (`orders.manage`). Order JSON now has `held_at`, `held_by {id,name}`, `hold_label`.
  `GET orders?held=1` lists parked orders (`held=0` excludes them). Codes: `order_not_holdable` (not open), `order_held`, `order_not_held`.
  A held order: send to kitchen and bill (incl. pay-from-open) give 422 `order_held`. Resume does not auto-send.
- `transfer {version, table_id}` (`orders.manage`): open dine-in only. Codes: `order_not_transferable`, `order_not_dine_in`, `table_unavailable`;
  other-branch/same table = `validation_failed`. Old table goes available if nothing else is on it; KDS tickets get the new `table_code`.
- `merge {version, source_order_ids[]≤20}` (`orders.manage` + `orders.cancel`): lines move into this order, sources cancelled `merged_into:<id>`.
  Kitchen status kept, nothing re-sent. Source order and line discounts are dropped: `meta.warnings[] {code: discount_dropped, order_id, order_number, message}`.
  Codes: `order_not_mergeable` (billed/closed/paid), `order_held`, `validation_failed` (other branch).
- `lines/move {version, line_ids[], target_order_id}` (`orders.manage`): returns `{source, target}` orders. Line discounts stay.
  `ticket_split` 422 if a sent line shares a kitchen ticket with lines not being moved (move them together); `move_all_lines` 422 (use merge).
- KDS: `kitchen.ticket.updated` now also carries `order_id`, `order_number`, `table_code` after transfer/merge/move.
- Offline sync: new event types `order.held {label?}` and `order.resumed`; `order.sent` on a held order is rejected `order_held`.
- Schema (in the M10 tenant migration): kitchen ticket/item order FKs made DEFERRABLE, and the `order_lines` freeze trigger now lets `order_id`
  change only between two open orders of one branch. Code: `Pos/OrderMoveController.php`; tests `tests/Feature/M10/TransferMergeTest.php`, `M6/SyncTest.php` (hold).

## M10a §1–3 UI (Pixel, 2026-12-22)
- POS header: `ShiftPill` (pos.shift; open shift, cash in/out, close, report) and `Parked (n)` drawer (orders.manage). Code: `features/pos/shift/`, `ParkedDrawer.tsx`.
- Close shift `/pos/shift/close` (count by notes or a single total, variance badge, reason, confirm) and cash-up report `/pos/shift/:id/report` (80mm print).
- Cash pay / cash refund with no shift opens the open-shift dialog; `shift_required` handled. Offline: cash only with a cached shift.
- Order `⋯` menu: Park/Resume, Transfer table, Merge (discount warning + confirm), Move items (`OrderMoves.tsx`). 409 version conflict reloads the order.
- Admin `/admin/cash-drawers`: drawers CRUD + `cash_variance_threshold`.
- Not built vs `docs/m10-ui.md`: other-user variance approval (backend has none: an approver closes on the till), `/admin/shifts` history, per-cashier report section, Parked badge on table tiles (no held flag on tables), offline "Not synced" chip. Resume does not auto-send.
- Not verified: browser run against the real API (dev tenants not migrated), phone widths, real 80mm print.

## Next
- M11 (plan at start; combo components are already recorded for it).
- Printed bill does not list combo parts (spec only requires KOT/KDS): decide in M11.
- Demo: T3 QR code was rotated in QA, reprint it. Dev setups need `http://127.0.0.1:5173` in `QR_ALLOWED_ORIGINS`.
- Not verified on screen: `item_not_on_channel` / `combo_selection_invalid` messages (API-verified), FOH header Ready count for a previous-day order (API test), multi-station combo split (backend test), offline sync with combos.
- Before launch (Sanka): off-site backup location and key holders; server and domain; accountant review of VAT/SSCL/service charge; privacy text review.

## Not verified in M9
- Docker stack has not run on a real host (install/upgrade/rollback/restore); only the GitHub Actions build (F4).
- Platform sign-in with a recovery code; full "server lost" recovery and drill; last order/stock compare after restore (scratch tenant had no orders); Reverb.
- `load` tenant never backed up, so backup status shows "needs attention".

## Open from M8
- Audit rows written before the M8 redaction fix still hold customer names and phones (dev tenants only).
- Names typed on orders (including offline) are not linked to a customer, so anonymise misses them; notes and reasons can also hold personal data.
- Voids/refunds CSV shows UTC times, and the CSV filter row lists branch IDs instead of names.
- After sign-out on a page the next user cannot open, they land on "You do not have access". The dashboard shows the oldest open order in minutes only.
- Not checked: voided payments table in the browser, dashboard 60 s refresh, link/anonymise race.
- Time the reports again at 100k orders (50k: at most 238 ms for 366 days).

## Gotchas
- Platform admin: create an operator with `rms:platform:user {email} --role=`. Existing setups must run the control `migrate` first (see `docs/setup.md`).
- Dev leftovers from M9 QA: tenant `qarestore` and its kept pre-restore database, operator `qa-step8@example.test`. Load results stay in `load/results/` (git-ignored, incl. `RESUME.md`).
- Dev leftovers from M8 QA: cancelled tenant `vera-qa-throwaway-m8` (database still exists), operator `vera.qa@platform.test` (no password), QA customers and one paid order in `demo`.
- Offline sync rules (device ownership, `user_mismatch`, `occurred_at` window, dependency blocking) are in `docs/decisions.md` "Offline sync".
- Only one test run at a time: all runs share `rms_control_test` / `rms_test_*`. Full suite takes ~9 min.
- Demo tenant has leftover test rejections from 2026-12-18/19 in the POS review list.
- M10 H1: tests that take cash need an open shift. `m3Setup`/`m4Setup` open one per demo user by default; pass `openShifts: false` to start without.
- Shift timestamps are stored to the second: a post-close adjustment is `received_at > closed_at`.
- More gotchas: `CLAUDE.md` → Gotchas.
