// M9 scenario E (docs/m9-spec.md §4): 20 cashiers on 2 branches sell for DURATION (default 10m):
// create (with lines) → send to kitchen → bill → pay, about 2 sales a minute each, with KDS polling on.
// WITH_REPORTS=1 also runs the scenario F report pass during the sales ("reports during E").
import { check, sleep } from 'k6';
import { Counter, Trend } from 'k6/metrics';
import { TOKENS, BRANCHES, ADMIN, sellables, line, base, req, json, payBody, cashiersOf } from './lib.js';
import { reportRound } from './reports.js';

export { tReport30, tReport366, tDashboard, tCsv } from './reports.js';

const DURATION = __ENV.DURATION || '10m';
const tCreate = new Trend('create_order', true);
const tSend = new Trend('send_kitchen', true);
const tBill = new Trend('issue_bill', true);
const tPay = new Trend('payment', true);
const tKds = new Trend('kds_poll', true);
const sales = new Counter('sales_paid');
const created = new Counter('orders_created');
const s5xx = new Counter('responses_5xx');
const s429 = new Counter('responses_429');

const scenarios = {
  cashiers: { executor: 'constant-vus', vus: TOKENS.cashiers.length, duration: DURATION, exec: 'sell', gracefulStop: '60s' },
  kds: { executor: 'constant-vus', vus: BRANCHES.length, duration: DURATION, exec: 'kds' },
};
if (__ENV.WITH_REPORTS) scenarios.reports = { executor: 'constant-vus', vus: 1, duration: DURATION, exec: 'reports', startTime: '30s' };

export const options = {
  scenarios,
  setupTimeout: '120s',
  summaryTrendStats: ['avg', 'min', 'med', 'p(90)', 'p(95)', 'max', 'count'],
  thresholds: {
    create_order: ['p(95)<1500'], issue_bill: ['p(95)<1500'], payment: ['p(95)<2000'],
    responses_5xx: ['count==0'],
  },
};

export function setup() {
  const out = { start: new Date().toISOString(), items: {} };
  for (const b of BRANCHES) out.items[b] = sellables(b, cashiersOf(b)[0].token).slice(0, 12);
  return out;
}

function track(r, trend) {
  trend.add(r.timings.duration);
  if (r.status >= 500) { s5xx.add(1); console.error(`5xx ${r.status} ${String(r.body).slice(0, 200)}`); }
  if (r.status === 429) s429.add(1);
  return r;
}

export function sell(data) {
  if (__ITER === 0) sleep(Math.random() * 30); // cashiers don't all start in the same second
  const me = TOKENS.cashiers[(__VU - 1) % TOKENS.cashiers.length];
  const items = data.items[me.branch_id];
  const started = Date.now();
  const b = `${base(__VU + __ITER)}/branches/${me.branch_id}`;
  const n = 1 + Math.floor(Math.random() * 3);
  const lines = [];
  for (let i = 0; i < n; i++) lines.push(line(items[Math.floor(Math.random() * items.length)], 1 + Math.floor(Math.random() * 2)));

  const o = track(req('POST', `${b}/orders`, me.token, { order_type: 'takeaway', lines }, { idem: true, name: 'create order' }), tCreate);
  if (check(o, { 'create 201': (r) => r.status === 201 })) {
    created.add(1);
    const order = json(o).data;
    const s = track(req('POST', `${b}/orders/${order.id}/send`, me.token, { version: order.version }, { name: 'send to kitchen' }), tSend);
    if (check(s, { 'send 201': (r) => r.status === 201 })) {
      const v = json(s).data.order_version;
      sleep(2); // cashier waits for the guest
      const bl = track(req('POST', `${b}/orders/${order.id}/bill`, me.token, { version: v }, { name: 'issue bill' }), tBill);
      if (check(bl, { 'bill 201': (r) => r.status === 201 })) {
        const p = track(req('POST', `${b}/bills/${json(bl).data.id}/payments`, me.token, payBody({ bill: json(bl).data, version: v + 1 }), { idem: true, name: 'payment' }), tPay);
        if (check(p, { 'payment 201': (r) => r.status === 201 })) sales.add(1);
      }
    }
  }
  // About 2 sales a minute per cashier, with jitter.
  sleep(Math.max(1, 30 - (Date.now() - started) / 1000 + (Math.random() * 6 - 3)));
}

export function kds() {
  const branch = BRANCHES[(__VU - 1) % BRANCHES.length];
  const r = track(req('GET', `${base(__ITER)}/branches/${branch}/kitchen/tickets`, ADMIN.token, undefined, { name: 'kds poll' }), tKds);
  check(r, { 'kds 200': (x) => x.status === 200 });
  sleep(5);
}

export function reports() {
  reportRound(1.5, false);
}

export function teardown(data) {
  console.log(JSON.stringify({ e_window: { start: data.start, end: new Date().toISOString() } }));
}
