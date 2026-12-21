# M9 load test results (docs/m9-spec.md §4)

Run by Vera on 2026-12-21, on the dev PC (Windows 11, PHP 8.4, PostgreSQL 17), tenant `load`
(100,000 seeded orders, 2 branches, 20 cashiers). 8 `php artisan serve` processes on ports **8010–8017**
(8001 belongs to another app on this PC), Reverb on 8080, k6 v2.2.0. API limits stayed on (120/min per user).
Nothing else ran during the measurements. **These are "this PC" numbers; the Linux release gate is unverified.**

## Verdict

| # | Scenario | Result |
|---|---|---|
| A | 2 parallel payments, same stock item, 200 rounds | **PASS**: 400/400 payments 201, 200/200 rounds overlapped, stock exact, 1 sale movement per order and item, no `inventory.deduct_failed` |
| B | 8 at once, items X/Y in opposite line order, 25 rounds | **PASS**: 200/200 payments 201, 25/25 overlapped, stock exact, no deadlock or 5xx |
| B− | Same, stock set to 3 first so it goes below zero | **PASS**: stock went to −93 / −101 and was kept exactly (start − sold), nothing lost |
| C | Same bill paid twice at once, same key / different keys, 100 rounds each | **PASS**: exactly 1 payment per bill. Loser got a replay (201 + `Idempotent-Replayed`) or 409 `order_version_conflict`. Retrying the winning key later replays 201 |
| D | Refund twice at once, 100 rounds | **PASS**: never two refunds; loser gets 422 `order_not_refundable`; refunded ≤ paid |
| D | Link a customer while anonymising, 100 rounds | **PASS**: anonymise 100/100; no name or phone on orders or in stored responses. Link got 201/200 or 422 `customer_inactive`. Positive control: 9 linked orders and 3 stored responses exist, all scrubbed |
| E | 20 cashiers, 10 min, create → kitchen → bill → pay, KDS polling | **PASS**: 401 sales (≈2/min each), 0 errors, DB holds 401 paid orders with 401 distinct numbers |
| F | 9 reports × 30/366 days, dashboard ×2, CSV, 5 passes alone | **PASS** on latency and totals. One finding below |
| E+F | E with reports running during it | **Recorded**: 398 sales, 0 errors |

Overlap rule: 100% of race rounds overlapped (≥ 90% needed). Start/end per request come from k6 timings.

## Latency (p95, ms)

| Request | Target (this PC) | E alone | E with reports | Pass |
|---|---|---|---|---|
| Create order | 1,500 | 711 | 838 | yes |
| Issue bill | 1,500 | 623 | 828 | yes |
| Payment | 2,000 | 825 | 899 | yes |
| Send to kitchen | – | 859 | 1,010 | record |
| KDS poll | – | 717 | 910 | record |
| Dashboard, alone | 1,000 | 557 | 866 (during E) | yes |
| Report 366 days, alone | 2,000 | 711 | 1,050 (during E) | yes |
| Report 30 days | – | 477 | 745 | record |
| CSV 366 days | – | 697 | – | record |
| Reports during E | 3,000 (Linux) / record | – | 1,050 | record |

Error rate: 0 5xx and 0 429 in every scenario. The only non-2xx were expected race losers (409/422) and `range_too_large` below.

## Report totals vs direct SQL (366 days)

Sales summary and payments report equal SQL exactly: 100,262 orders, billed 508,430,003.12, payments 508,430,003.12
(100,262), refunds 20,220,195.03 (5,971), discounts 2,003,615.00, service charge 12,430,549.00.

## Findings

1. **Voids & refunds report at 366 days is refused** (`range_too_large`, 422) in JSON as well as CSV, because the 5,000-row cap
   applies to every report and a year has ~6,000 refunds plus voids. The spec allows this for CSV only.
   A manager cannot view a year of voids/refunds. Decision needed (Quill/Forge): accept, paginate, or summarise.
2. **`load/check.sql` "refund lines add up to the refund" is too strict**: it fails for amount-only refunds, which the API
   allows (`amount` prohibits `lines`). Scenario D made 100 such refunds, so this check now shows 100. Limited to refunds
   that have lines it shows 0. Dax to fix the rule.
3. **Windows standby** paused one E+F attempt for 14½ minutes and processes ended twice mid-run (cause not found).
   Those attempts were discarded; the reported run used `load/keepawake.ps1`.

## check.sql after all scenarios

18 of 19 checks 0; the 19th is finding 2. Totals reconcile: payments − refunds = net collected.
Summary: 103,378 orders, 101,356 paid, 5,971 refunds, 200,447 stock movements.

## Rerun

```powershell
cd backend; php ../load/admin-token.php        # once: Owner token -> load/.admin-token.json (git-ignored)
cd ..; .\load\run.ps1 -Start
.\load\run.ps1 -Scenario A                     # also B, BNEG, C1, C2, D1, D2: k6 + load/verify.mjs PASS/FAIL
.\load\run.ps1 -Scenario E                     # -Duration 10m
.\load\run.ps1 -Scenario F
.\load\run.ps1 -Scenario EF
.\load\run.ps1 -Check                          # check.sql
.\load\run.ps1 -Stop
```
Run `load/keepawake.ps1 -Minutes 20` in another window during E/EF. Results go to `load/results/` (git-ignored).
`rms:load:seed --cleanup` also deletes the Owner token (same token name).

Files: `load/lib.js`, `race.js`, `pos.js`, `reports.js`, `verify.mjs`, `sql.php`, `admin-token.php`, `keepawake.ps1`, `run.ps1`.

## Not verified

- Linux 4 vCPU / 8 GB release gate (no staging server).
- `run.ps1` wrappers for E/F/EF: the same k6 commands were run directly from bash.
- Reverb/WebSocket under load: KDS was HTTP polling; Reverb ran but no WebSocket clients were measured.
- Overlap is measured client-side (k6 timings), not by server timestamps.
