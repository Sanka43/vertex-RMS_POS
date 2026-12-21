// CI only: real business steps through Nginx, over HTTPS and WebSocket. Node 24, no packages.
//   node e2e.mjs sale  <tenant> <label>                      sign in, order, kitchen event, bill, payment
//   node e2e.mjs check <tenant> <label> present|absent       the sale is unchanged, or gone
//   node e2e.mjs session <tenant> valid|ended                the first session of this tenant
// Environment: E2E_BASE, E2E_REVERB_KEY, E2E_PASSWORD, E2E_STATE (private file), NODE_EXTRA_CA_CERTS.
import assert from 'node:assert/strict'
import { randomUUID } from 'node:crypto'
import { existsSync, readFileSync, writeFileSync } from 'node:fs'

const env = (name) => process.env[name] || assert.fail(`${name} is not set`)
const base = env('E2E_BASE')
const stateFile = env('E2E_STATE')
const state = existsSync(stateFile) ? JSON.parse(readFileSync(stateFile, 'utf8')) : { sessions: {}, sales: {} }
const save = () => writeFileSync(stateFile, JSON.stringify(state), { mode: 0o600 })

async function call(tenant, token, method, path, { body, key, expect = [200, 201] } = {}) {
  const res = await fetch(`${base}/api/v1${path}`, {
    method,
    signal: AbortSignal.timeout(30_000),
    headers: {
      Accept: 'application/json', 'Content-Type': 'application/json', 'X-Tenant': tenant,
      ...(token && { Authorization: `Bearer ${token}` }), ...(key && { 'Idempotency-Key': key }),
    },
    body: body && JSON.stringify(body),
  })
  const text = await res.text()
  assert.ok(expect.includes(res.status), `${method} ${path}: got ${res.status}, expected ${expect}: ${text.slice(0, 300)}`)
  // The socket auth answer is not in the usual { data } shape.
  const json = JSON.parse(text)
  return { status: res.status, data: json.data ?? json }
}

/** Reuses one session per tenant, so a later step can prove whether it survived, and the login limit is not reached. */
async function signIn(tenant) {
  if (state.sessions[tenant]) return state.sessions[tenant]
  const { data } = await call(tenant, null, 'POST', '/auth/login', { body: { email: `owner@${tenant}.test`, password: env('E2E_PASSWORD') } })
  state.sessions[tenant] = data.token
  save()
  return data.token
}

/** Joins the private kitchen channel. Resolves once subscribed; `next(event)` waits for one event. */
async function joinKitchen(tenant, token, channel) {
  const ws = new WebSocket(`${base.replace('https:', 'wss:')}/app/${env('E2E_REVERB_KEY')}?protocol=7&client=ci&version=1`, { headers: { Origin: base } })
  const seen = []
  let wake = () => {}
  ws.addEventListener('message', (m) => {
    const msg = JSON.parse(m.data)
    if (msg.event === 'pusher:ping') return ws.send('{"event":"pusher:pong"}')
    seen.push({ ...msg, data: typeof msg.data === 'string' ? JSON.parse(msg.data) : msg.data })
    wake()
  })
  ws.addEventListener('error', (e) => { seen.push({ event: 'socket-error', data: e.message }); wake() })
  ws.addEventListener('close', (e) => { seen.push({ event: 'socket-closed', data: e.code }); wake() })
  const next = async (event, ms = 15_000) => {
    const until = Date.now() + ms
    for (;;) {
      const hit = seen.find((m) => m.event === event)
      if (hit) return hit
      const bad = seen.find((m) => /error|closed/.test(m.event))
      assert.ok(!bad, `WebSocket: ${JSON.stringify(bad)}`)
      const left = until - Date.now()
      assert.ok(left > 0, `WebSocket: no ${event} within ${ms} ms; got ${seen.map((m) => m.event).join(', ') || 'nothing'}`)
      await new Promise((resolve) => { const t = setTimeout(resolve, left); wake = () => { clearTimeout(t); resolve() } })
    }
  }
  const hello = await next('pusher:connection_established')
  const { data: auth } = await call(tenant, token, 'POST', '/broadcasting/auth', { body: { socket_id: hello.data.socket_id, channel_name: channel } })
  ws.send(JSON.stringify({ event: 'pusher:subscribe', data: { channel, auth: auth.auth } }))
  await next('pusher_internal:subscription_succeeded')
  return { next, close: () => ws.close() }
}

const readSale = async (tenant, token, sale, expect) =>
  call(tenant, token, 'GET', `/branches/${sale.branch}/orders/${sale.id}`, { expect })

const facts = (order) => ({
  number: order.order_number, status: order.status, grand_total: order.grand_total, paid_total: order.paid_total,
  lines: order.lines.map((l) => [l.item_name, l.quantity, l.line_subtotal]),
  payments: order.payments.map((p) => [p.id, p.method, p.amount, p.status]),
})

const steps = {
  async sale(tenant, label) {
    const token = await signIn(tenant)
    const { data: me } = await call(tenant, token, 'GET', '/auth/me')
    const branch = (me.branches.find((b) => b.branch_code === 'MAIN') ?? assert.fail('No MAIN branch')).id
    const at = `/branches/${branch}`

    const { data: menu } = await call(tenant, token, 'GET', `${at}/menu?available_only=1`)
    const items = menu.categories.flatMap((c) => c.items)
    const item = items.find((i) => i.is_kitchen_item && i.variants.length) ?? assert.fail('No kitchen item on the menu')
    const modifiers = item.modifier_groups.flatMap((g) => g.options.slice(0, g.min_select).map((o) => o.id))

    const kitchen = await joinKitchen(tenant, token, `private-tenant.${me.tenant.id}.branch.${branch}.kitchen`)
    const { data: order } = await call(tenant, token, 'POST', `${at}/orders`, {
      key: randomUUID(),
      body: { order_type: 'takeaway', note: `CI ${label}`, lines: [{ item_variant_id: item.variants[0].id, quantity: 2, modifier_option_ids: modifiers }] },
    })
    await call(tenant, token, 'POST', `${at}/orders/${order.id}/send`, { body: { version: order.version } })
    await kitchen.next('kitchen.ticket.created')
    kitchen.close()

    const version = async () => (await readSale(tenant, token, { branch, id: order.id })).data.version
    const { data: bill } = await call(tenant, token, 'POST', `${at}/orders/${order.id}/bill`, { body: { version: await version() } })
    assert.ok(Number(bill.grand_total) > 0, 'The bill total is zero')
    const pay = { key: randomUUID(), body: { version: await version(), payments: [{ method: 'cash', amount: bill.grand_total, tendered: bill.grand_total }] } }
    const first = await call(tenant, token, 'POST', `${at}/bills/${bill.id}/payments`, pay)
    const again = await call(tenant, token, 'POST', `${at}/bills/${bill.id}/payments`, pay)
    assert.deepEqual(again.data.payments, first.data.payments, 'The same payment sent twice was not replayed')

    const done = facts((await readSale(tenant, token, { branch, id: order.id })).data)
    assert.equal(done.paid_total, bill.grand_total)
    assert.equal(done.payments.length, 1)
    state.sales[`${tenant}/${label}`] = { branch, id: order.id, facts: done }
    save()
    return `${done.number}, total ${done.grand_total}, ${done.status}, kitchen event received`
  },

  async check(tenant, label, expected) {
    assert.ok(['present', 'absent'].includes(expected), 'Use present or absent')
    const sale = state.sales[`${tenant}/${label}`] ?? assert.fail(`No sale ${tenant}/${label}`)
    const token = await signIn(tenant)
    const { data } = await readSale(tenant, token, sale, expected === 'present' ? [200] : [404])
    if (expected === 'present') assert.deepEqual(facts(data), sale.facts)
    return `${sale.facts.number} is ${expected === 'present' ? 'unchanged' : 'gone, as expected'}`
  },

  async session(tenant, expected) {
    assert.ok(['valid', 'ended'].includes(expected), 'Use valid or ended')
    const token = state.sessions[tenant] ?? assert.fail(`No session for ${tenant}`)
    await call(tenant, token, 'GET', '/auth/me', { expect: expected === 'valid' ? [200] : [401] })
    if (expected === 'ended') { delete state.sessions[tenant]; save() }
    return `first session is ${expected}`
  },
}

const [step, tenant, ...rest] = process.argv.slice(2)
try {
  assert.ok(Object.hasOwn(steps, step) && tenant, 'Usage: e2e.mjs sale|check|session <tenant> ...')
  console.log(`  ok    ${step} ${tenant} ${rest.join(' ')}: ${await steps[step](tenant, ...rest)}`)
} catch (e) {
  console.error(`  FAIL  ${step} ${tenant} ${rest.join(' ')}: ${e.message}${e.cause ? ` (${e.cause.message})` : ''}`)
  process.exitCode = 1
}
