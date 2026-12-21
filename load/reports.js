// M9 scenario F (docs/m9-spec.md §4): all 9 reports at 30 and 366 days, both dashboard calls, and CSV,
// on the 100k-order `load` tenant. Alone: `k6 run reports.js`. During E: pos.js imports reportRound().
// The Owner token is limited to 120 requests/min like everyone else, so calls are paced.
import { check, sleep } from 'k6';
import { Trend } from 'k6/metrics';
import { ADMIN, base, req, json } from './lib.js';

export const REPORTS = ['sales-summary', 'sales-by-item', 'sales-by-category', 'sales-by-hour', 'payments', 'tax', 'voids-refunds', 'cashiers', 'stock'];
const TODAY = __ENV.TODAY || '2026-12-21';
function minus(days) {
  const d = new Date(`${TODAY}T00:00:00Z`);
  d.setUTCDate(d.getUTCDate() - days);
  return d.toISOString().slice(0, 10);
}
export const RANGES = { d30: minus(29), d366: minus(365) };

export const tReport30 = new Trend('report_30d', true);
export const tReport366 = new Trend('report_366d', true);
export const tDashboard = new Trend('dashboard', true);
export const tCsv = new Trend('report_csv', true);

const ITER = Number(__ENV.ITER || 5);
export const options = {
  scenarios: { reports: { executor: 'per-vu-iterations', vus: 1, iterations: ITER, maxDuration: '30m' } },
  thresholds: { 'report_366d': ['p(95)<2000'], 'dashboard': ['p(95)<1000'] },
  summaryTrendStats: ['avg', 'min', 'med', 'p(90)', 'p(95)', 'max', 'count'],
};

function call(path, name, trend, okCodes = [200]) {
  const r = req('GET', `${base()}${path}`, ADMIN.token, undefined, { name });
  trend.add(r.timings.duration);
  const code = (json(r)?.error || {}).code;
  check(r, { [`${name} ok`]: (x) => okCodes.includes(x.status) && (x.status === 200 || code === 'range_too_large') });
  if (r.status >= 500 || !okCodes.includes(r.status)) console.error(`${name} -> ${r.status} ${String(r.body).slice(0, 200)}`);
  return r;
}

/** One pass over every report call. `pace` seconds between calls keeps under the per-user limit. */
export function reportRound(pace = 0.6, csv = true) {
  for (const rep of REPORTS) {
    call(`/reports/${rep}?from=${RANGES.d30}&to=${TODAY}`, `report ${rep} 30d`, tReport30); sleep(pace);
    // Row-listing JSON (voids-refunds) over 5,000 rows is refused with range_too_large (valid result).
    call(`/reports/${rep}?from=${RANGES.d366}&to=${TODAY}`, `report ${rep} 366d`, tReport366, [200, 422]); sleep(pace);
    if (csv) {
      // CSV above 5,000 rows is refused with range_too_large (valid result).
      call(`/reports/${rep}?from=${RANGES.d366}&to=${TODAY}&format=csv`, `csv ${rep} 366d`, tCsv, [200, 422]); sleep(pace);
    }
  }
  call('/dashboard', 'dashboard', tDashboard); sleep(pace);
  call('/dashboard/branches', 'dashboard branches', tDashboard); sleep(pace);
}

export default function () {
  reportRound();
}

export function teardown() {
  // Totals for the SQL comparison (load/verify-reports.mjs reads results/F-totals.json).
  const s = json(req('GET', `${base()}/reports/sales-summary?from=${RANGES.d366}&to=${TODAY}`, ADMIN.token, undefined, { name: 'totals' }));
  const p = json(req('GET', `${base()}/reports/payments?from=${RANGES.d366}&to=${TODAY}`, ADMIN.token, undefined, { name: 'totals' }));
  console.log(JSON.stringify({ totals: { from: RANGES.d366, to: TODAY, sales: s.data.totals, payments: p.data.rows.reduce((a, r) => a + Number(r.amount), 0), payment_count: p.data.rows.reduce((a, r) => a + r.payment_count, 0), meta: s.meta } }));
}
