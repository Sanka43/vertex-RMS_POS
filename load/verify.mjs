// Checks one race scenario's k6 log against the `load` tenant DB (docs/m9-spec.md §4).
//   node load/verify.mjs before <SCN>   -> saves stock balances to load/results/<SCN>-before.json
//   node load/verify.mjs check  <SCN>   -> reads load/results/<SCN>.log, prints PASS/FAIL lines, writes <SCN>-verdict.json
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const dir = path.dirname(fileURLToPath(import.meta.url));
const res = path.join(dir, 'results');
const [mode, scn] = process.argv.slice(2);

function sql(q) {
  const out = execFileSync('php', [path.join(dir, 'sql.php'), '-e', q], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'ignore'] });
  const [head, ...rows] = out.trim().split(/\r?\n/);
  if (!head) return [];
  const cols = head.split('\t');
  return rows.map((r) => Object.fromEntries(r.split('\t').map((v, i) => [cols[i], v])));
}
const balances = () => Object.fromEntries(sql('select branch_id, inventory_item_id, quantity_on_hand q from stock_balances').map((r) => [`${r.branch_id}|${r.inventory_item_id}`, Number(r.q)]));
const inList = (ids) => ids.map((i) => `'${i.replace(/[^0-9a-f-]/g, '')}'`).join(',');

if (mode === 'before') {
  fs.writeFileSync(path.join(res, `${scn}-before.json`), JSON.stringify({ at: new Date().toISOString(), balances: balances() }));
  process.exit(0);
}

const lines = fs.readFileSync(path.join(res, `${scn}.log`), 'utf8').split(/\r?\n/).filter((l) => l.includes('{'))
  .map((l) => { const m = l.match(/msg="(.*)"( |$)/); return JSON.parse(m ? m[1].replace(/\\"/g, '"').replace(/\\\\/g, '\\') : l); })
  .filter((o) => o.scn === scn);
const results = [];
const verdict = (name, ok, detail) => { results.push({ name, ok, detail }); console.log(`${ok ? 'PASS' : 'FAIL'}  ${name}${detail ? `  (${detail})` : ''}`); };

const rounds = lines.filter((o) => !o.setup_failed);
const failedSetup = lines.length - rounds.length;
const overlap = rounds.filter((o) => o.overlapped).length;
verdict('rounds completed', failedSetup === 0 && rounds.length > 0, `${rounds.length} rounds, ${failedSetup} setup failures`);
verdict('at least 90% of rounds overlapped', overlap >= 0.9 * rounds.length, `${overlap}/${rounds.length} = ${(100 * overlap / Math.max(1, rounds.length)).toFixed(1)}%`);
const s5 = rounds.flatMap((o) => o.status).filter((s) => s >= 500).length;
verdict('no 5xx', s5 === 0, `${s5} responses >= 500`);

if (['A', 'B', 'BNEG', 'C1', 'C2', 'D1'].includes(scn)) {
  if (['A', 'B', 'BNEG'].includes(scn)) {
    const non201 = rounds.flatMap((o) => o.status).filter((s) => s !== 201).length;
    verdict('every payment 201', non201 === 0, `${non201} non-201`);
  }
  // Stock: final = start − sold × quantity_per_sale, exactly.
  const snap = JSON.parse(fs.readFileSync(path.join(res, `${scn}-before.json`), 'utf8'));
  const before = snap.balances;
  const after = balances();
  const linkRows = sql('select menu_item_id, inventory_item_id, quantity_per_sale p from menu_item_stock_links');
  const expect = {};
  for (const o of rounds) {
    for (const s of o.sold || []) {
      for (const l of linkRows.filter((k) => k.menu_item_id === s.menu_item_id)) {
        const k = `${o.branch}|${l.inventory_item_id}`;
        expect[k] = (expect[k] || 0) - s.qty * Number(l.p);
      }
    }
  }
  // Non-sale movements made during the run (the BNEG "set to 3" adjustment) are part of the expected change.
  const t0 = snap.at;
  for (const m of sql(`select branch_id, inventory_item_id, sum(quantity) q from stock_movements where movement_type <> 'sale' and created_at >= '${t0}' group by 1,2`)) {
    const k = `${m.branch_id}|${m.inventory_item_id}`;
    expect[k] = (expect[k] || 0) + Number(m.q);
  }
  const keys = new Set([...Object.keys(before), ...Object.keys(after)]);
  const bad = [];
  let negatives = 0;
  for (const k of keys) {
    const d = +((after[k] ?? 0) - (before[k] ?? 0)).toFixed(3);
    const e = +(expect[k] || 0).toFixed(3);
    if (d !== e) bad.push(`${k}: moved ${d}, expected ${e}`);
    if ((after[k] ?? 0) < 0 && expect[k]) negatives++;
  }
  verdict('final stock = start − sold, exactly', bad.length === 0, bad.length ? bad.slice(0, 3).join('; ') : `${Object.keys(expect).length} stock rows moved as expected`);
  if (scn === 'BNEG') verdict('stock went below zero and was kept (not lost)', negatives > 0 && bad.length === 0, `${negatives} raced stock rows negative`);

  const orders = rounds.flatMap((o) => o.orders);
  for (let i = 0; i < orders.length; i += 500) {
    const ids = inList(orders.slice(i, i + 500));
    const dup = sql(`select count(*) n from (select reference_id, inventory_item_id from stock_movements where movement_type='sale' and reference_id in (${ids}) group by 1,2 having count(*)>1) x`)[0].n;
    const pays = sql(`select count(*) n from (select order_id from payments where status='completed' and order_id in (${ids}) group by 1 having count(*)<>1) x`)[0].n;
    if (i === 0) results._dup = 0, results._pay = 0;
    results._dup += Number(dup); results._pay += Number(pays);
  }
  verdict('one sale movement per order and item', results._dup === 0, `${results._dup} duplicates over ${orders.length} orders`);
  verdict('exactly one completed payment per order', results._pay === 0, `${results._pay} orders with != 1 payment`);
  const since = new Date(Math.min(...rounds.flatMap((o) => o.spans.map((s) => s[0]))) - 600000).toISOString();
  const fails = sql(`select count(*) n from audit_logs where action like 'inventory.deduct_failed%' and created_at >= '${since}'`)[0].n;
  verdict('no inventory.deduct_failed', Number(fails) === 0, `${fails} audit rows`);
}

if (scn === 'C1' || scn === 'C2') {
  const notOne = rounds.filter((o) => o.fresh !== 1).length;
  verdict('exactly one fresh payment per bill', notOne === 0, `${notOne} rounds not exactly one`);
  const other = rounds.filter((o) => !o.ok_other).length;
  verdict('the other request got a replay or 409/422, never 5xx', other === 0, `codes seen: ${[...new Set(rounds.flatMap((o) => o.status.map((s, i) => `${s}${o.replayed[i] ? '(replay)' : ''}${o.codes[i] ? ':' + o.codes[i] : ''}`)))].join(', ')}`);
  const noReplay = rounds.filter((o) => !o.later_replay).length;
  verdict('retrying the same key later returns the replay', noReplay === 0, `${noReplay} rounds without replay; later statuses ${[...new Set(rounds.map((o) => o.later))].join(',')}`);
}

if (scn === 'D1') {
  const over = rounds.filter((o) => o.refunded_ok > 1).length;
  verdict('never two full refunds of one order', over === 0, `${over} rounds; loser codes ${[...new Set(rounds.flatMap((o) => o.codes.filter(Boolean)))].join(',')}`);
  const ids = inList(rounds.flatMap((o) => o.orders));
  const above = sql(`select count(*) n from orders where id in (${ids}) and refunded_total > paid_total`)[0].n;
  verdict('refunded never above paid (DB)', Number(above) === 0, `${above} orders`);
}

if (scn === 'D2') {
  const markers = rounds.map((o) => o.marker);
  const phones = rounds.map((o) => o.phone).filter(Boolean);
  const q = (col) => markers.map((m) => `${col} like '%${m}%'`).join(' or ');
  const ph = (col) => phones.map((p) => `${col} like '%${p.replace(/[^0-9+]/g, '')}%'`).join(' or ');
  const ordersLeft = sql(`select count(*) n from orders where (${q('customer_name')}) or (${ph('customer_phone')})`)[0].n;
  const replays = sql(`select count(*) n from idempotency_keys where (${q('response_body::text')}) or (${ph('response_body::text')})`)[0].n;
  const custLeft = sql(`select count(*) n from customers where (${q('first_name')}) or (${ph('phone')})`)[0].n;
  const anonOk = rounds.filter((o) => o.status[1] === 200 || o.status[1] === 201).length;
  verdict('anonymise succeeded every round', anonOk === rounds.length, `${anonOk}/${rounds.length}; link statuses ${[...new Set(rounds.map((o) => `${o.status[0]}${o.codes[0] ? ':' + o.codes[0] : ''}`))].join(', ')}`);
  verdict('no name or phone left on orders', Number(ordersLeft) === 0, `${ordersLeft} orders`);
  verdict('no name or phone left in stored responses', Number(replays) === 0, `${replays} idempotency rows`);
  verdict('customers anonymised', Number(custLeft) === 0, `${custLeft} customers still named`);
}

const pass = results.every((r) => r.ok);
fs.writeFileSync(path.join(res, `${scn}-verdict.json`), JSON.stringify({ scn, pass, results }, null, 2));
console.log(pass ? `${scn}: PASS` : `${scn}: FAIL`);
process.exit(pass ? 0 : 1);
