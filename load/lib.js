// M9 load test helpers (docs/m9-spec.md §4). k6 only; no secrets are printed.
// Requests are spread over the 8 `php artisan serve` processes started by load/run.ps1.
import http from 'k6/http';
import { check } from 'k6';

export const PORTS = (__ENV.PORTS || '8010,8011,8012,8013,8014,8015,8016,8017').split(',');
export const TOKENS = JSON.parse(open('./.tokens.json'));
export const ADMIN = JSON.parse(open('./.admin-token.json'));
export const BRANCHES = [...new Set(TOKENS.cashiers.map((c) => c.branch_id))];

let rr = 0;
export function base(i) {
  const port = PORTS[(i === undefined ? rr++ : i) % PORTS.length];
  return `http://127.0.0.1:${port}/api/v1`;
}

export function headers(token, idem) {
  const h = { Authorization: `Bearer ${token}`, 'X-Tenant': 'load', Accept: 'application/json', 'Content-Type': 'application/json' };
  if (idem) h['Idempotency-Key'] = idem === true ? crypto.randomUUID() : idem;
  return h;
}

export function cashiersOf(branch) {
  return TOKENS.cashiers.filter((c) => c.branch_id === branch);
}

export function req(method, url, token, body, opts = {}) {
  const params = { headers: headers(token, opts.idem), tags: { name: opts.name || url }, timeout: '60s' };
  const res = http.request(method, url, body === undefined ? null : JSON.stringify(body), params);
  return res;
}

export function json(res) {
  try {
    return res.json();
  } catch (e) {
    return null;
  }
}

/** Sellable variants of a branch: required modifier groups get their first options. */
export function sellables(branch, token) {
  const res = req('GET', `${base()}/branches/${branch}/menu`, token, undefined, { name: 'menu' });
  const out = [];
  for (const c of json(res).data.categories) {
    for (const it of c.items) {
      const mods = it.modifier_groups.flatMap((g) => g.options.slice(0, g.min_select).map((o) => o.id));
      for (const v of it.variants) {
        if (v.is_available) out.push({ menu_item_id: it.id, name: `${it.name} ${v.name}`, item_variant_id: v.id, modifier_option_ids: mods });
      }
    }
  }
  return out;
}

export function line(s, qty = 1) {
  const l = { item_variant_id: s.item_variant_id, quantity: qty };
  if (s.modifier_option_ids.length) l.modifier_option_ids = s.modifier_option_ids;
  return l;
}

/** Create a takeaway order and issue its bill. Returns { order, bill, version } ready to pay, or null. */
export function orderAndBill(branch, token, lines, port, send = false) {
  const b = `${base(port)}/branches/${branch}`;
  const o = req('POST', `${b}/orders`, token, { order_type: 'takeaway', lines }, { idem: true, name: 'create order' });
  if (!check(o, { 'create order 201': (r) => r.status === 201 })) return null;
  const order = json(o).data;
  let version = order.version;
  if (send) {
    const s = req('POST', `${b}/orders/${order.id}/send`, token, { version }, { name: 'send to kitchen' });
    if (!check(s, { 'send 201': (r) => r.status === 201 })) return null;
    version = json(s).data.order_version;
  }
  const bl = req('POST', `${b}/orders/${order.id}/bill`, token, { version }, { name: 'issue bill' });
  if (!check(bl, { 'bill 201': (r) => r.status === 201 })) return null;
  const bill = json(bl).data;
  return { order, bill, version: version + 1 };
}

export function payBody(ready) {
  const amt = ready.bill.balance_due;
  return { version: ready.version, payments: [{ method: 'cash', amount: amt, tendered: amt }] };
}

/** Parallel requests on different PHP processes, with start/end times to prove they overlapped. */
export function batch(list) {
  const t0 = Date.now();
  const res = http.batch(list.map((x) => ({
    method: x.method, url: x.url, body: x.body === undefined ? null : JSON.stringify(x.body),
    params: { headers: headers(x.token, x.idem), tags: { name: x.name }, timeout: '60s' },
  })));
  const spans = res.map((r) => {
    const start = t0 + r.timings.blocked + r.timings.connecting;
    return [start, start + r.timings.sending + r.timings.waiting + r.timings.receiving];
  });
  const overlapped = Math.max(...spans.map((s) => s[0])) < Math.min(...spans.map((s) => s[1]));
  return { res, spans, overlapped };
}
