# M14a security review (analytics)

Reviewer: Aegis · 2026-12-26 · Scope: uncommitted `git diff` plus the untracked files `AnalyticsController.php`, `Estimates.php`,
the tenant migration `2026_12_29_000001_m14a_first_line_index.php` and `AnalyticsViews.tsx`. No tests run (Vera holds the suite).

## Verdict
No Critical, High or Medium findings. Three Low items. No code changed.

## Findings

### L1: The estimates endpoint reads up to about 394 days
`AnalyticsController::estimates` (backend/app/Modules/Reports/AnalyticsController.php, `$start = …->subDays(28)`) adds a 28-day lookback
before `from`. With a 366-day scope, `daily()` and the per-order `CHANNEL` subquery run over about 394 days. That is bounded and needs
`reports.view`, so it is not a real DoS risk, but it goes past the stated 366-day guard.
Fix (optional): clamp the lookback, or document the guard as "366 days + 28 days of lookback".

### L2: `/dashboard/consolidated` cost grows with the number of branches
`consolidated()` runs 3 `orders()` queries per branch, plus a low-stock count per branch. The branch count is limited only by what the
user is allowed to see (no `max:100` as in `ReportScope`). That is acceptable at current tenant sizes. If dashboards poll it, watch the
cost or cache it per tenant + user for about 30 s (the cache key must carry the tenant id).

### L3: `format=csv` on estimates returns a header-only file
`estimates()` passes `[]` as the CSV rows, so an export permission check runs and then an empty file comes back. This is not a security
issue, just a confusing result. Reject `format=csv` there with a 422, or export the trend, anomalies and forecast rows.

## Checked and OK
- **Permission gates (routes/api.php):**
  - sales-by-channel, peak-hours, aov-trend and estimates use `permission:reports.view`.
  - branch-comparison uses `permission:reports.compare`, and `ReportScope` is called with `reports.compare` too.
  - consolidated needs both `reports.compare` and `dashboard.view` on the route. The controller then intersects the branch lists for the
    two permissions, and an empty intersection is a 403.
  - All of them sit inside the existing tenant + auth:sanctum + module group.
  - `reports.compare` is added to the catalog and to Manager only. Cashier and Kitchen don't get it.
- **Branch scope:**
  - `branch_id` is turned into `branch_ids[]` and then goes through `ReportScope`. That checks each id is a UUID, allows at most 100,
    and returns a 403 for any id outside the permitted set.
  - CSV export needs `reports.export` on every requested branch.
  - Low stock in consolidated is counted only for branches where the user holds `inventory.view`, and only when the inventory licence
    allows it.
- **Tenant isolation:** every query runs on the tenant connection through `ReportQueries::select` or `DB::connection('tenant')`.
  No query uses the control DB or a cache.
- **SQL injection:**
  - `orders()` binds the branch ids (`in()` placeholders), the dates and the channel as `?`.
  - `channel` is checked against `CHANNELS`, `granularity` is checked with `in:day` / `in:day,week,month`, and `metric` is checked
    against a whitelist.
  - The timezone is the `br.timezone` column, not a request value.
  - The `{$ot}` interpolation is a fixed server-built subquery.
- **CSV formula injection:** every cell, including the branch names in the filter header and the `name` column in branch-comparison, goes
  through `Csv::cell`. That prefixes `= + - @ \t \r` and doubles quotes. The filename uses only the fixed report name and validated
  dates.
- **366-day guard:** `ReportScope` enforces it for every new endpoint (see L1 for estimates). `from` > `to` is rejected.
- **Migration:** creates a covering index only, with `IF NOT EXISTS`. No data or permission change.
- **Frontend (AnalyticsViews.tsx and the diff):** no direct `fetch` and no `dangerouslySetInnerHTML`. Values are rendered as React text.

## Unverified
- Existing tenants: whether the Manager role rows pick up `reports.compare` without a role-sync step. That's a feature gap, not a leak:
  without it the default is deny.
- Query plans and timings at 366 days with real data volume.
- I didn't read the existing test changes (`CombosTest`, `InventoryFoundationTest`) or the M14 tests, and I ran no tests.
