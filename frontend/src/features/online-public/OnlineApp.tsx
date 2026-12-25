import { useCallback, useEffect, useMemo, useRef, useState } from 'react'
import MenuScreen, { Stepper } from '../qr-public/MenuScreen'
import Sheet from '../qr-public/Sheet'
import { cartCount, cartTotal, toSubmit, type CartLine } from '../qr-public/cart'
import { money, newSubmitId, QrError, toCents, type QrMenu } from '../qr-public/publicApi'
import { createOnlineClient, onlineMessage, type Fulfilment, type Placed, type Quote, type Store, type Tracking } from './onlineApi'

/**
 * M13b public pages (m13-spec §b decisions 3, 4, 6):
 *   /o/{tenant}/{slug}  or  /o/{slug} (verified domain)      store
 *   /o/{tenant}/t/{token}  or  /o/t/{token}                    tracking
 * The tenant segment becomes X-Tenant. Payment is at the counter or on delivery only.
 */
type Route = { tenant: string | null; slug: string | null; token: string | null }

function parse(): Route {
  const segs = window.location.pathname.replace(/^\/o\/?/, '').split('/').filter(Boolean).map(decodeURIComponent)
  if (segs[0] === 't' && segs[1]) return { tenant: null, slug: null, token: segs[1] }
  if (segs[1] === 't' && segs[2]) return { tenant: segs[0], slug: null, token: segs[2] }
  if (segs.length >= 2) return { tenant: segs[0], slug: segs[1], token: null }
  return { tenant: null, slug: segs[0] ?? null, token: null }
}

export default function OnlineApp() {
  const [route, setRoute] = useState(parse)
  const client = useMemo(() => createOnlineClient(route.tenant), [route.tenant])
  const onPlaced = (p: Placed) => {
    const path = `/o/${route.tenant ? `${encodeURIComponent(route.tenant)}/` : ''}t/${encodeURIComponent(p.tracking_token)}`
    window.history.pushState(null, '', path)
    setRoute({ ...route, slug: null, token: p.tracking_token })
  }
  useEffect(() => {
    const back = () => setRoute(parse())
    window.addEventListener('popstate', back)
    return () => window.removeEventListener('popstate', back)
  }, [])
  if (route.token) return <TrackScreen key={route.token} client={client} token={route.token} />
  if (route.slug) return <StoreScreen key={route.slug} client={client} slug={route.slug} onPlaced={onPlaced} />
  return <Message title="We couldn't find this store" body="Check the link." />
}

type Client = ReturnType<typeof createOnlineClient>

function Message({ title, body, onRetry }: { title: string; body: string; onRetry?: () => void }) {
  return (
    <main className="mx-auto flex min-h-screen max-w-md flex-col items-center justify-center gap-3 p-6 text-center">
      <h1 className="text-xl font-semibold">{title}</h1>
      <p className="text-slate-600">{body}</p>
      {onRetry && <button type="button" onClick={onRetry} className="h-12 rounded-xl bg-slate-900 px-6 font-semibold text-white">Try again</button>}
    </main>
  )
}

const cartKey = (slug: string) => `rms.online.cart.${slug}`
function loadCart(slug: string): CartLine[] {
  try { return JSON.parse(sessionStorage.getItem(cartKey(slug)) ?? '[]') as CartLine[] } catch { return [] }
}
function saveCart(slug: string, lines: CartLine[]) {
  try { if (lines.length) sessionStorage.setItem(cartKey(slug), JSON.stringify(lines)); else sessionStorage.removeItem(cartKey(slug)) } catch { /* private mode */ }
}

function StoreScreen({ client, slug, onPlaced }: { client: Client; slug: string; onPlaced: (p: Placed) => void }) {
  const [store, setStore] = useState<Store | null>(null)
  const [loadError, setLoadError] = useState<unknown>(null)
  const [attempt, setAttempt] = useState(0)
  const [cart, setCart] = useState<CartLine[]>(() => loadCart(slug))
  const [fulfilment, setFulfilment] = useState<Fulfilment | null>(null)
  const [zoneId, setZoneId] = useState('')
  const [checkout, setCheckout] = useState(false)

  useEffect(() => {
    let live = true
    client.store(slug).then((s) => { if (live) { setStore(s); setLoadError(null) } }, (e: unknown) => { if (live) setLoadError(e) })
    return () => { live = false }
  }, [client, slug, attempt])
  useEffect(() => { saveCart(slug, cart) }, [slug, cart])

  if (loadError && !store) {
    const notFound = loadError instanceof QrError && (loadError.code === 'online_store_not_found' || loadError.code === 'online_not_licensed')
    return <Message title={notFound ? "This store isn't available" : "Couldn't load the menu"} body={onlineMessage(loadError)} onRetry={notFound ? undefined : () => setAttempt((n) => n + 1)} />
  }
  if (!store) return <p className="p-6 text-center text-slate-600" role="status">Loading menu…</p>

  const modes: Fulfilment[] = [...(store.pickup_enabled ? ['pickup' as const] : []), ...(store.delivery_enabled ? ['delivery' as const] : [])]
  const mode = fulfilment && modes.includes(fulfilment) ? fulfilment : modes[0] ?? null
  const zone = store.zones.find((z) => z.id === zoneId) ?? null
  const menu: QrMenu = { branch: { name: store.branch.name, currency: store.branch.currency, open: store.open }, table: { name: '' }, categories: store.categories }
  const count = cartCount(cart)

  const header = (
    <div className="space-y-2 px-4 pb-3">
      {!store.open && <p className="rounded-xl bg-amber-50 p-3 text-sm text-amber-900" role="status">We're not taking online orders right now. You can still look at the menu.</p>}
      {store.open && !modes.length && <p className="rounded-xl bg-amber-50 p-3 text-sm text-amber-900">Online orders are paused right now.</p>}
      {modes.length > 1 && (
        <div role="radiogroup" aria-label="Pickup or delivery" className="flex gap-2">
          {modes.map((m) => (
            <button key={m} type="button" role="radio" aria-checked={mode === m} onClick={() => setFulfilment(m)}
              className={`h-10 flex-1 rounded-full border text-sm font-medium ${mode === m ? 'border-slate-900 bg-slate-900 text-white' : 'border-slate-300'}`}>
              {m === 'pickup' ? `Pickup · ~${store.pickup_prep_minutes} min` : `Delivery · ~${store.delivery_minutes} min`}
            </button>
          ))}
        </div>
      )}
      {modes.length === 1 && <p className="text-sm text-slate-600">{mode === 'pickup' ? `Pickup only · ready in about ${store.pickup_prep_minutes} min` : `Delivery only · about ${store.delivery_minutes} min`}</p>}
      {mode === 'delivery' && (
        <label className="block text-sm">
          <span className="mb-1 block font-medium">Deliver to</span>
          <select value={zoneId} onChange={(e) => setZoneId(e.target.value)} className="h-12 w-full rounded-xl border border-slate-300 bg-white px-3 text-base">
            <option value="">Pick your area</option>
            {store.zones.map((z) => <option key={z.id} value={z.id}>{z.name} · fee {money(toCents(z.delivery_fee))}</option>)}
          </select>
          {zone?.boundary_description && <span className="mt-1 block text-xs text-slate-500">{zone.boundary_description}</span>}
        </label>
      )}
    </div>
  )

  return (
    <div className="mx-auto min-h-screen max-w-2xl bg-white pb-28">
      <MenuScreen menu={menu} subtitle={store.open ? 'Order online · pay when you collect or on delivery' : 'Menu'} header={header} hasOrders={false} onOrders={() => {}}
        onAdd={(l) => setCart((c) => [...c, l])} />
      {count > 0 && (
        <div className="fixed inset-x-0 bottom-0 z-30 border-t border-slate-200 bg-white p-3">
          <button type="button" onClick={() => setCheckout(true)} className="mx-auto flex h-14 w-full max-w-2xl items-center justify-between rounded-xl bg-slate-900 px-4 font-semibold text-white">
            <span>View order · {count}</span><span className="tabular-nums">{money(cartTotal(cart))}</span>
          </button>
        </div>
      )}
      {checkout && (
        <Checkout client={client} slug={slug} store={store} mode={mode} zoneId={mode === 'delivery' ? zoneId : ''} cart={cart} setCart={setCart}
          onClose={() => setCheckout(false)} onPlaced={(p) => { setCart([]); saveCart(slug, []); onPlaced(p) }} />
      )}
    </div>
  )
}

const PHONE_RE = /^(?:\+94|0094|94|0)?7\d{8}$/

function Checkout({ client, slug, store, mode, zoneId, cart, setCart, onClose, onPlaced }: {
  client: Client; slug: string; store: Store; mode: Fulfilment | null; zoneId: string; cart: CartLine[]
  setCart: (f: (c: CartLine[]) => CartLine[]) => void; onClose: () => void; onPlaced: (p: Placed) => void
}) {
  const [f, setF] = useState({ name: '', phone: '', address: '', notes: '', website: '' })
  const [quote, setQuote] = useState<{ sig: string; q: Quote } | null>(null)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [fields, setFields] = useState<Record<string, string[]>>({})
  const [bad, setBad] = useState<string[]>([])
  const keyRef = useRef<{ sig: string; key: string } | null>(null)
  const body = useMemo(() => ({ fulfilment: mode ?? 'pickup', ...(mode === 'delivery' ? { zone_id: zoneId } : {}), lines: toSubmit(cart) }), [mode, zoneId, cart])
  const sig = JSON.stringify(body)
  const current = quote?.sig === sig ? quote.q : null
  const set = (k: keyof typeof f) => (e: { target: { value: string } }) => setF((p) => ({ ...p, [k]: e.target.value }))

  const fail = useCallback((e: unknown) => {
    setError(onlineMessage(e))
    if (e instanceof QrError) {
      if (e.code === 'validation_failed') setFields(e.details as Record<string, string[]>)
      if (e.code === 'online_item_unavailable' && Array.isArray(e.details.menu_item_ids)) setBad(e.details.menu_item_ids as string[])
    }
  }, [])

  const getQuote = async () => {
    setBusy(true); setError(null); setFields({}); setBad([])
    try { setQuote({ sig, q: await client.quote(slug, body) }) } catch (e) { fail(e) } finally { setBusy(false) }
  }

  const place = async () => {
    const phone = f.phone.replace(/[\s-]/g, '')
    const local: Record<string, string[]> = {}
    if (f.name.trim().length < 2) local.name = ['Enter your name.']
    if (!PHONE_RE.test(phone)) local.phone = ['Enter a Sri Lankan mobile number, like 077 123 4567.']
    if (mode === 'delivery' && f.address.trim().length < 5) local.address = ['Enter the delivery address.']
    setFields(local)
    if (Object.keys(local).length) return
    // One key per cart + details: a retry after a lost answer reuses it, so the order is never placed twice.
    const placeSig = `${sig}|${f.name}|${phone}|${f.address}|${f.notes}`
    if (keyRef.current?.sig !== placeSig) keyRef.current = { sig: placeSig, key: newSubmitId() }
    setBusy(true); setError(null); setBad([])
    try {
      onPlaced(await client.place(slug, { ...body, idempotency_key: keyRef.current.key, name: f.name.trim(), phone, address: mode === 'delivery' ? f.address.trim() : undefined, notes: f.notes.trim() || undefined, website: f.website }))
    } catch (e) { fail(e) } finally { setBusy(false) }
  }

  const zoneMissing = mode === 'delivery' && !zoneId
  const blocked = !store.open || !mode || zoneMissing || !cart.length
  const t = current?.totals
  const row = (label: string, v: string | undefined, neg = false) => v && toCents(v) !== 0 ? <div className="flex justify-between"><dt>{label}</dt><dd className="tabular-nums">{neg ? '−' : ''}{money(toCents(v))}</dd></div> : null

  return (
    <Sheet title="Your order" onClose={onClose} locked={busy}>
      <ul className="divide-y divide-slate-100">
        {cart.map((l) => (
          <li key={l.key} className={`flex items-center gap-3 py-2 ${bad.includes(l.itemId) ? 'rounded bg-red-50' : ''}`}>
            <div className="min-w-0 flex-1">
              <p className="font-medium">{l.name}{l.variantName ? ` (${l.variantName})` : ''}</p>
              {[...l.options.map((o) => o.name), ...(l.components ?? []).map((c) => c.name)].length > 0 && <p className="text-xs text-slate-600">{[...l.options.map((o) => o.name), ...(l.components ?? []).map((c) => c.name)].join(', ')}</p>}
              {bad.includes(l.itemId) && <p className="text-xs text-red-700">Sold out</p>}
            </div>
            <Stepper value={l.qty} min={0} label={l.name} onChange={(n) => setCart((c) => (n <= 0 ? c.filter((x) => x.key !== l.key) : c.map((x) => (x.key === l.key ? { ...x, qty: n } : x))))} />
          </li>
        ))}
      </ul>
      {!cart.length && <p className="py-4 text-center text-slate-600">Your order is empty.</p>}

      <div className="mt-3 space-y-3">
        <TextField label="Your name" value={f.name} onChange={set('name')} error={fields.name} autoComplete="name" />
        <TextField label="Mobile number" value={f.phone} onChange={set('phone')} error={fields.phone} type="tel" autoComplete="tel" placeholder="077 123 4567" />
        {mode === 'delivery' && <TextField label="Delivery address" value={f.address} onChange={set('address')} error={fields.address} autoComplete="street-address" multiline />}
        <TextField label="Notes (optional)" value={f.notes} onChange={set('notes')} error={fields.notes} multiline />
        {/* Honeypot (§b): hidden from people and screen readers; bots that fill it are refused. */}
        <div aria-hidden="true" className="absolute -left-[9999px] h-px w-px overflow-hidden">
          <label>Website<input tabIndex={-1} autoComplete="off" value={f.website} onChange={set('website')} name="website" /></label>
        </div>
      </div>

      {t && (
        <dl className="mt-4 space-y-1 text-sm">
          {row('Subtotal', t.subtotal)}
          {row('Discount', t.discount_total, true)}
          {row('Service charge', t.service_charge_total)}
          {row('Tax', t.tax_total)}
          {row('Delivery fee', t.delivery_fee)}
          <div className="flex justify-between text-base font-semibold"><dt>Total</dt><dd className="tabular-nums">{money(toCents(t.grand_total))}</dd></div>
        </dl>
      )}
      <p className="mt-2 text-xs text-slate-600">{mode === 'delivery' ? 'Pay cash on delivery.' : 'Pay at the counter when you collect.'}</p>
      {error && <p className="mt-3 rounded-xl bg-red-50 p-3 text-sm text-red-800" role="alert">{error}</p>}
      {zoneMissing && <p className="mt-3 text-sm text-amber-800">Pick your delivery area first.</p>}
      {!store.open && <p className="mt-3 text-sm text-amber-800">We're not taking online orders right now.</p>}

      <div className="mt-4">
        {!current
          ? <button type="button" disabled={busy || blocked} onClick={() => void getQuote()} className="h-12 w-full rounded-xl bg-slate-900 font-semibold text-white disabled:opacity-50">{busy ? 'Checking…' : 'See total'}</button>
          : <button type="button" disabled={busy || blocked} onClick={() => void place()} className="h-12 w-full rounded-xl bg-emerald-700 font-semibold text-white disabled:opacity-50">{busy ? 'Placing order…' : `Place order · ${money(toCents(current.totals.grand_total))}`}</button>}
      </div>
    </Sheet>
  )
}

function TextField({ label, error, multiline, ...props }: { label: string; error?: string[]; multiline?: boolean; value: string; onChange: (e: { target: { value: string } }) => void; type?: string; autoComplete?: string; placeholder?: string }) {
  const id = `f-${label.replace(/\W+/g, '-').toLowerCase()}`
  const cls = `w-full rounded-xl border px-3 text-base ${error?.length ? 'border-red-500' : 'border-slate-300'}`
  return (
    <div>
      <label htmlFor={id} className="mb-1 block text-sm font-medium">{label}</label>
      {multiline
        ? <textarea id={id} rows={2} maxLength={500} className={`${cls} py-2`} aria-invalid={!!error?.length} {...props} />
        : <input id={id} maxLength={120} className={`${cls} h-12`} aria-invalid={!!error?.length} {...props} />}
      {error?.[0] && <p className="mt-1 text-xs text-red-700">{error[0]}</p>}
    </div>
  )
}

const TRACK_LABEL: Record<string, string> = {
  pending: 'Waiting for the restaurant to accept', accepted: 'Accepted', preparing: 'Being prepared', ready: 'Ready',
  out_for_delivery: 'On the way', completed: 'Collected', delivered: 'Delivered', rejected: 'Not accepted', cancelled: 'Cancelled',
}
const DONE = ['completed', 'delivered', 'rejected', 'cancelled']

function TrackScreen({ client, token }: { client: Client; token: string }) {
  const [t, setT] = useState<Tracking | null>(null)
  const [error, setError] = useState<unknown>(null)
  const [attempt, setAttempt] = useState(0)
  useEffect(() => {
    let live = true
    const load = () => client.track(token).then((x) => { if (live) { setT(x); setError(null) } }, (e: unknown) => { if (live) setError(e) })
    void load()
    return () => { live = false }
  }, [client, token, attempt])
  const finished = t ? DONE.includes(t.status) : false
  useEffect(() => {
    if (finished) return
    const id = window.setInterval(() => setAttempt((n) => n + 1), 30_000)
    return () => window.clearInterval(id)
  }, [finished])

  if (!t) {
    if (!error) return <p className="p-6 text-center text-slate-600" role="status">Loading your order…</p>
    const gone = error instanceof QrError && error.code === 'online_order_not_found'
    return <Message title={gone ? "We couldn't find this order" : "Couldn't load your order"} body={onlineMessage(error)} onRetry={gone ? undefined : () => setAttempt((n) => n + 1)} />
  }
  const time = (iso: string) => new Date(iso).toLocaleTimeString('en-LK', { hour: 'numeric', minute: '2-digit' })
  return (
    <main className="mx-auto max-w-md space-y-4 p-6">
      <p className="text-sm text-slate-600">{t.branch_name}</p>
      <h1 className="text-2xl font-semibold">Thanks, {t.first_name}!</h1>
      <p>Order <strong>{t.order_number}</strong> · {t.fulfilment === 'pickup' ? 'Pickup' : 'Delivery'}</p>
      <p className={`rounded-xl p-4 text-lg font-semibold ${t.status === 'rejected' || t.status === 'cancelled' ? 'bg-red-50 text-red-900' : 'bg-emerald-50 text-emerald-900'}`} role="status" aria-live="polite">
        {TRACK_LABEL[t.status] ?? t.status}
      </p>
      {t.eta_at && !finished && <p>{t.fulfilment === 'pickup' ? 'Ready at about' : 'Arriving at about'} <strong>{time(t.eta_at)}</strong></p>}
      <p className="text-sm text-slate-600">{t.fulfilment === 'pickup' ? 'Pay at the counter when you collect.' : 'Pay cash on delivery.'} Keep this page to check your order. Last updated {time(t.updated_at)}.</p>
      {!finished && <button type="button" onClick={() => setAttempt((n) => n + 1)} className="h-12 w-full rounded-xl border border-slate-300 font-medium">Refresh</button>}
      {error != null && <p className="text-sm text-amber-800">{onlineMessage(error)}</p>}
    </main>
  )
}
