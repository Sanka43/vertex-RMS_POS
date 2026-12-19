# Universal RMS: Handoff (2026-12-19)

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

Last checks (2026-12-19): backend 135/135 pass, Pint clean, oxlint clean, `npm run build` clean.

## Next
- **M7:** basic inventory + stock deduction on sale (spec §6.9, limited by §17.1). Spec: `docs/m7-spec.md` (to write), UI: `docs/m7-ui.md`.
- Carried into M7: "Dismiss" button for rejected offline events in the POS review list.
- Later: M8 customers/reports/dashboard/platform admin UI; M9 backup/restore, Docker/Nginx, security review.

## Gotchas
- Offline sync rules (device ownership, `user_mismatch`, `occurred_at` window, dependency blocking) are in `docs/decisions.md` "Offline sync".
- Only one test run at a time: all runs share `rms_control_test` / `rms_test_*`. Full suite takes ~6 min.
- Demo tenant has leftover test rejections from 2026-12-18/19 in the POS review list.
- More gotchas: `CLAUDE.md` → Gotchas.
