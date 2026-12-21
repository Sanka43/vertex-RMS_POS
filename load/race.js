// M9 race scenarios A–D (docs/m9-spec.md §4). One VU drives rounds; each round fires its racing requests with
// http.batch on different PHP processes. Every round prints one JSON line (k6 --console-output) that
// load/verify.mjs checks against the database. Run through load/run.ps1, e.g. `-Scenario A`.
import { check } from 'k6';
import { BRANCHES, ADMIN, cashiersOf, sellables, line, orderAndBill, payBody, batch, base, req, json } from './lib.js';

const SCN = __ENV.SCN || 'A';
const ROUNDS = Number(__ENV.ROUNDS || { A: 200, B: 25, BNEG: 25, C1: 100, C2: 100, D1: 100, D2: 100 }[SCN]);

export const options = {
  scenarios: { race: { executor: 'shared-iterations', vus: 1, iterations: ROUNDS, maxDuration: '30m' } },
  setupTimeout: '120s',
};

function links(menuItemId, branch) {
  const r = req('GET', `${base()}/menu-items/${menuItemId}/stock-links?branch_id=${branch}`, ADMIN.token, undefined, { name: 'stock links' });
  const d = json(r).data;
  return (d.links || d).map((l) => ({ inventory_item_id: l.inventory_item_id, per: Number(l.quantity_per_sale) }));
}

export function setup() {
  const out = {};
  for (const b of BRANCHES) {
    const cs = cashiersOf(b);
    const seen = new Set();
    // One variant per dish, so X and Y are different stock items.
    const items = sellables(b, cs[0].token).filter((s) => !seen.has(s.menu_item_id) && seen.add(s.menu_item_id)).filter((s) => links(s.menu_item_id, b).length > 0);
    out[b] = { items: items.slice(0, 6) };
  }
  if (SCN === 'BNEG') {
    // Push the two raced items to 3 units so the rounds drive stock below zero.
    for (const b of BRANCHES) {
      const inv = [...new Set(out[b].items.slice(0, 2).flatMap((s) => links(s.menu_item_id, b).map((l) => l.inventory_item_id)))];
      const r = req('POST', `${base()}/branches/${b}/stock/adjustments`, ADMIN.token,
        { reason: 'Load test B: stock near zero', items: inv.map((id) => ({ inventory_item_id: id, quantity_after: '3' })) }, { idem: true, name: 'adjust' });
      check(r, { 'adjust 2xx': (x) => x.status < 300 });
    }
  }
  return out;
}

function log(o) {
  console.log(JSON.stringify({ scn: SCN, ...o }));
}

export default function (data) {
  const round = __ITER;
  const branch = BRANCHES[round % BRANCHES.length];
  const cs = cashiersOf(branch);
  const items = data[branch].items;
  const c = (k) => cs[(round * 8 + k) % cs.length];
  const url = (p) => `${base(round)}/branches/${branch}${p}`;

  if (SCN === 'A') {
    const x = items[round % items.length];
    const r = [0, 1].map((k) => orderAndBill(branch, c(k).token, [line(x)], k));
    if (r.some((v) => !v)) return log({ round, setup_failed: true });
    const b = batch(r.map((v, k) => ({ method: 'POST', url: `${base(k)}/branches/${branch}/bills/${v.bill.id}/payments`, token: c(k).token, body: payBody(v), idem: true, name: 'payment (race)' })));
    check(b.res, { 'every payment 201': (rs) => rs.every((q) => q.status === 201) });
    return log({ round, branch, overlapped: b.overlapped, spans: b.spans, status: b.res.map((q) => q.status), orders: r.map((v) => v.order.id), sold: [{ menu_item_id: x.menu_item_id, qty: 2 }] });
  }

  if (SCN === 'B' || SCN === 'BNEG') {
    const [x, y] = items;
    const r = [];
    for (let k = 0; k < 8; k++) r.push(orderAndBill(branch, c(k).token, k % 2 ? [line(y), line(x)] : [line(x), line(y)], k));
    if (r.some((v) => !v)) return log({ round, setup_failed: true });
    const b = batch(r.map((v, k) => ({ method: 'POST', url: `${base(k)}/branches/${branch}/bills/${v.bill.id}/payments`, token: c(k).token, body: payBody(v), idem: true, name: 'payment (race)' })));
    check(b.res, { 'every payment 201': (rs) => rs.every((q) => q.status === 201) });
    return log({ round, branch, overlapped: b.overlapped, spans: b.spans, status: b.res.map((q) => q.status), orders: r.map((v) => v.order.id),
      sold: [{ menu_item_id: x.menu_item_id, qty: 8 }, { menu_item_id: y.menu_item_id, qty: 8 }] });
  }

  if (SCN === 'C1' || SCN === 'C2') {
    const x = items[round % items.length];
    const v = orderAndBill(branch, c(0).token, [line(x)], 0);
    if (!v) return log({ round, setup_failed: true });
    const key = crypto.randomUUID();
    const pay = (k, idem) => ({ method: 'POST', url: `${base(k)}/branches/${branch}/bills/${v.bill.id}/payments`, token: c(0).token, body: payBody(v), idem, name: 'payment (same bill)' });
    const keys = [key, SCN === 'C1' ? key : crypto.randomUUID()];
    const b = batch([pay(0, keys[0]), pay(1, keys[1])]);
    const replayed = b.res.map((q) => q.headers['Idempotent-Replayed'] === 'true');
    const fresh = b.res.filter((q, i) => q.status === 201 && !replayed[i]).length;
    const no5xx = b.res.every((q) => q.status < 500);
    const okOther = b.res.every((q, i) => (q.status === 201) || q.status === 409 || q.status === 422);
    // Retry the winning key later: must replay the stored 201.
    const win = b.res.findIndex((q) => q.status === 201);
    const later = req('POST', `${base(2)}/branches/${branch}/bills/${v.bill.id}/payments`, c(0).token, payBody(v), { idem: keys[win < 0 ? 0 : win], name: 'payment (retry later)' });
    const laterReplay = later.headers['Idempotent-Replayed'] === 'true';
    check(null, { 'exactly one fresh payment': () => fresh === 1, 'no 5xx': () => no5xx, 'retry same key replays': () => laterReplay });
    return log({ round, branch, overlapped: b.overlapped, spans: b.spans, status: b.res.map((q) => q.status), codes: b.res.map((q) => (json(q)?.error || {}).code || null),
      replayed, fresh, ok_other: okOther, later: later.status, later_replay: laterReplay, orders: [v.order.id], sold: [{ menu_item_id: x.menu_item_id, qty: 1 }] });
  }

  if (SCN === 'D1') {
    const x = items[round % items.length];
    const v = orderAndBill(branch, c(0).token, [line(x, 2)], 0);
    if (!v) return log({ round, setup_failed: true });
    const p = req('POST', url(`/bills/${v.bill.id}/payments`), c(0).token, payBody(v), { idem: true, name: 'payment' });
    if (p.status !== 201) return log({ round, setup_failed: true, pay: p.status });
    const amt = v.bill.grand_total;
    const ref = (k) => ({ method: 'POST', url: `${base(k)}/branches/${branch}/orders/${v.order.id}/refunds`, token: ADMIN.token, body: { reason: 'Load test D double refund', method: 'cash', amount: amt }, idem: true, name: 'refund (race)' });
    const b = batch([ref(0), ref(1)]);
    const ok = b.res.filter((q) => q.status === 201).length;
    check(null, { 'at most one full refund': () => ok <= 1, 'refund no 5xx': () => b.res.every((q) => q.status < 500) });
    return log({ round, branch, overlapped: b.overlapped, spans: b.spans, status: b.res.map((q) => q.status), codes: b.res.map((q) => (json(q)?.error || {}).code || null), refunded_ok: ok, paid: amt, orders: [v.order.id], sold: [{ menu_item_id: x.menu_item_id, qty: 2 }] });
  }

  if (SCN === 'D2') {
    // Link a customer to an order while the customer is being anonymised. Even rounds: link on order create
    // (stored Idempotency response); odd rounds: link by PATCH on an existing order.
    const marker = `DQAMARK${round}x${Math.floor(Math.random() * 1e6)}`;
    const phone = `077${String(1000000 + round * 37 + Math.floor(Math.random() * 1000)).slice(-7)}`;
    const cu = req('POST', `${base(round)}/customers`, c(0).token, { first_name: marker, last_name: 'Loadtest', phone }, { name: 'create customer' });
    if (cu.status !== 201) return log({ round, setup_failed: true, customer: cu.status, body: String(cu.body).slice(0, 200) });
    const cust = json(cu).data;
    const x = items[round % items.length];
    let link;
    let order0 = null;
    if (round % 2 === 0) {
      link = { method: 'POST', url: `${base(0)}/branches/${branch}/orders`, token: c(0).token, body: { order_type: 'takeaway', customer_id: cust.id, lines: [line(x)] }, idem: true, name: 'create order with customer (race)' };
    } else {
      const o = req('POST', url('/orders'), c(0).token, { order_type: 'takeaway', lines: [line(x)] }, { idem: true, name: 'create order' });
      order0 = json(o).data;
      link = { method: 'PATCH', url: `${base(0)}/branches/${branch}/orders/${order0.id}`, token: c(0).token, body: { version: order0.version, customer_id: cust.id }, name: 'link customer (race)' };
    }
    const anon = { method: 'POST', url: `${base(1)}/customers/${cust.id}/anonymise`, token: ADMIN.token, body: { reason: 'Load test D anonymise race' }, name: 'anonymise (race)' };
    const b = batch([link, anon]);
    check(null, { 'link/anonymise no 5xx': () => b.res.every((q) => q.status < 500) });
    const ord = b.res[0].status < 300 ? json(b.res[0]).data : null;
    return log({ round, branch, overlapped: b.overlapped, spans: b.spans, status: b.res.map((q) => q.status), codes: b.res.map((q) => (json(q)?.error || {}).code || null),
      marker, phone: cust.phone, customer_id: cust.id, order_id: ord ? ord.id : order0 && order0.id });
  }
}
