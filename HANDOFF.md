# Universal RMS: Handoff (2026-12-21)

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

Last checks (2026-12-21): backend 289/289 pass, Pint clean, oxlint clean, `npm run build` clean, `composer audit` / `npm audit` clean, runbook restore passed on scratch tenant `qarestore`.

## Next
- Plan the next milestone. First items: reports page shows "Narrow the dates or download the CSV" + CSV button on `range_too_large` (Pixel); the "Open from M8" list below.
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
- More gotchas: `CLAUDE.md` → Gotchas.
