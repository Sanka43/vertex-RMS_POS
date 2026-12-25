import { useCallback, useEffect, useMemo, useRef, useState } from 'react'
import MenuScreen, { Stepper } from '../qr-public/MenuScreen'
import { cartCount, cartTotal, toSubmit, type CartLine } from '../qr-public/cart'
import { money, newSubmitId, QrError, toCents, type QrCategory, type QrMenu, type QrSubmitLine } from '../qr-public/publicApi'

/**
 * M13c kiosk (m13-spec §c decisions 1–3, 7). Own fetch, like the QR and online pages: nothing from shared/.
 * Pairing: `/k/#pair=<tenant>.<token>` or a typed setup code, kept in localStorage on this device only.
 * Flow: welcome → dining choice → menu/cart → quote → place → order number ("pay at counter") → welcome.
 */
type Pairing = { tenant: string; token: string }
type Dining = 'takeaway' | 'eat_in'
type KMenu = { kiosk: { name: string; kiosk_code: string }; branch: { name: string; currency: string }; categories: QrCategory[] }
type Totals = { subtotal: string; tax_total?: string; service_charge_total?: string; discount_total?: string; grand_total: string }
type Body = { dining: Dining; name?: string; lines: QrSubmitLine[] }
type Placed = { order_number: string; dining: Dining; status: string; totals: Totals; placed_at: string }

const KEY = 'rms.kiosk.pairing'
const IDLE_MS = 90_000
const WARN_MS = 10_000

function readPairing(): Pairing | null {
  const m = /[#&]pair=([^&]+)/.exec(window.location.hash)
  if (m) {
    const p = parseCode(decodeURIComponent(m[1]))
    window.history.replaceState(null, '', window.location.pathname)
    if (p) { savePairing(p); return p }
  }
  try { return JSON.parse(localStorage.getItem(KEY) ?? 'null') as Pairing | null } catch { return null }
}
function parseCode(code: string): Pairing | null {
  const c = code.trim(); const dot = c.lastIndexOf('.')
  return dot > 0 && c.length - dot - 1 >= 20 ? { tenant: c.slice(0, dot), token: c.slice(dot + 1) } : null
}
function savePairing(p: Pairing | null) {
  try { if (p) localStorage.setItem(KEY, JSON.stringify(p)); else localStorage.removeItem(KEY) } catch { /* storage off */ }
}

function client(p: Pairing) {
  async function call<T>(path: string, method: 'GET' | 'POST', body?: unknown): Promise<T> {
    const headers: Record<string, string> = { Accept: 'application/json', 'X-Tenant': p.tenant, 'X-Kiosk-Token': p.token }
    if (body !== undefined) headers['Content-Type'] = 'application/json'
    let r: Response
    try { r = await fetch(`/api/public/kiosk${path}`, { method, headers, credentials: 'omit', cache: 'no-store', body: body === undefined ? undefined : JSON.stringify(body) }) } catch { throw new QrError('network_error', 'No connection.', 0) }
    const json = await r.json().catch(() => null) as { success?: boolean; message?: string; data?: T; error?: { code?: string; details?: Record<string, unknown> } } | null
    if (!r.ok || !json?.success) throw new QrError(json?.error?.code ?? (r.status === 401 ? 'unauthenticated' : r.status >= 500 ? 'server_error' : 'network_error'), json?.message ?? 'Something went wrong.', r.status, json?.error?.details ?? {}, Number(r.headers.get('Retry-After')) || 0)
    return json.data as T
  }
  return {
    menu: () => call<KMenu>('/menu', 'GET'),
    quote: (b: Body) => call<{ totals: Totals }>('/quote', 'POST', b),
    place: (b: Body & { idempotency_key: string }) => call<Placed>('/orders', 'POST', b),
  }
}

function message(e: unknown): string {
  if (!(e instanceof QrError)) return 'Something went wrong. Please try again.'
  switch (e.code) {
    case 'kiosk_item_unavailable': return 'Some items just sold out. Remove them and try again.'
    case 'item_not_on_channel': return "Some items can't be ordered here. Remove them and try again."
    case 'kiosk_order_too_large': return 'This order is too large for the kiosk. Please order at the counter.'
    case 'kiosk_not_licensed': return 'This kiosk is not available. Please order at the counter.'
    case 'rate_limited': return `Busy just now. Wait ${e.retryAfter || 30} seconds and try again.`
    case 'network_error': return 'No connection. Please order at the counter.'
    default: return 'Something went wrong. Please try again or order at the counter.'
  }
}

const big = 'min-h-14 rounded-2xl px-6 text-xl font-semibold'

export default function KioskApp() {
  const [pairing, setPairing] = useState<Pairing | null>(readPairing)
  if (!pairing) return <PairScreen onPaired={(p) => { savePairing(p); setPairing(p) }} />
  return <Kiosk key={pairing.token} pairing={pairing} onUnpaired={() => { savePairing(null); setPairing(null) }} />
}

function PairScreen({ onPaired }: { onPaired: (p: Pairing) => void }) {
  const [code, setCode] = useState('')
  const p = parseCode(code)
  return (
    <main className="mx-auto flex min-h-screen max-w-lg flex-col justify-center gap-4 p-8">
      <h1 className="text-2xl font-semibold">Set up this kiosk</h1>
      <p className="text-slate-600">Enter the setup code from Admin → Kiosks → Pair.</p>
      <input value={code} onChange={(e) => setCode(e.target.value)} aria-label="Setup code" autoComplete="off" spellCheck={false} className="h-14 rounded-2xl border border-slate-300 px-4 font-mono text-base" />
      <button type="button" disabled={!p} onClick={() => p && onPaired(p)} className={`${big} bg-slate-900 text-white disabled:opacity-50`}>Save</button>
    </main>
  )
}

function Kiosk({ pairing, onUnpaired }: { pairing: Pairing; onUnpaired: () => void }) {
  const api = useMemo(() => client(pairing), [pairing])
  const [menu, setMenu] = useState<KMenu | null>(null)
  const [loadError, setLoadError] = useState<unknown>(null)
  const [attempt, setAttempt] = useState(0)
  const [step, setStep] = useState<'welcome' | 'menu' | 'cart' | 'done'>('welcome')
  const [dining, setDining] = useState<Dining>('takeaway')
  const [cart, setCart] = useState<CartLine[]>([])
  const [name, setName] = useState('')
  const [placed, setPlaced] = useState<Placed | null>(null)

  useEffect(() => {
    let live = true
    api.menu().then((m) => { if (live) { setMenu(m); setLoadError(null) } }, (e: unknown) => { if (live) setLoadError(e) })
    return () => { live = false }
  }, [api, attempt])

  const reset = useCallback(() => { setStep('welcome'); setCart([]); setName(''); setPlaced(null); setAttempt((n) => n + 1) }, [])

  // Idle reset (decision 7): after 80 s without touch, warn for 10 s, then back to welcome. The done screen resets too.
  const [lastTouch, setLastTouch] = useState(() => Date.now())
  const [now, setNow] = useState(() => Date.now())
  const touchRef = useRef(lastTouch)
  const activeRef = useRef(false)
  const active = step !== 'welcome'
  useEffect(() => { activeRef.current = active; touchRef.current = lastTouch })
  useEffect(() => {
    const touch = () => setLastTouch(Date.now())
    const evs = ['pointerdown', 'keydown', 'touchstart'] as const
    evs.forEach((e) => window.addEventListener(e, touch, { passive: true }))
    const id = window.setInterval(() => {
      const t = Date.now()
      setNow(t)
      if (activeRef.current && t - touchRef.current >= IDLE_MS) reset()
    }, 1000)
    return () => { evs.forEach((e) => window.removeEventListener(e, touch)); window.clearInterval(id) }
  }, [reset])
  const idle = now - lastTouch
  const warning = active && idle >= IDLE_MS - WARN_MS && idle < IDLE_MS

  if (loadError && !menu) {
    const unpaired = loadError instanceof QrError && loadError.status === 401
    return (
      <main className="flex min-h-screen flex-col items-center justify-center gap-4 p-8 text-center">
        <h1 className="text-2xl font-semibold">{unpaired ? 'This kiosk needs setting up' : 'Kiosk not available'}</h1>
        <p className="text-lg text-slate-600">{unpaired ? 'Please order at the counter. Staff: pair this kiosk again in Admin → Kiosks.' : message(loadError)}</p>
        <button type="button" onClick={() => setAttempt((n) => n + 1)} className={`${big} bg-slate-900 text-white`}>Try again</button>
        {unpaired && <button type="button" onClick={onUnpaired} className={`${big} border border-slate-300`}>Enter a new setup code</button>}
      </main>
    )
  }
  if (!menu) return <p className="p-8 text-center text-xl text-slate-600" role="status">Loading…</p>

  const qrMenu: QrMenu = { branch: { name: menu.branch.name, currency: menu.branch.currency, open: true }, table: { name: '' }, categories: menu.categories }
  const count = cartCount(cart)

  return (
    <div className="min-h-screen bg-white text-lg">
      {step === 'welcome' && (
        <main className="flex min-h-screen flex-col items-center justify-center gap-6 p-8 text-center">
          <p className="text-slate-600">{menu.branch.name}</p>
          <h1 className="text-4xl font-bold">Order here</h1>
          <p className="text-slate-600">Pay at the counter when you're done.</p>
          <div className="flex w-full max-w-xl flex-col gap-4 sm:flex-row">
            <button type="button" onClick={() => { setDining('eat_in'); setStep('menu') }} className={`${big} min-h-24 flex-1 bg-slate-900 text-white`}>Eat here</button>
            <button type="button" onClick={() => { setDining('takeaway'); setStep('menu') }} className={`${big} min-h-24 flex-1 bg-slate-900 text-white`}>Take away</button>
          </div>
        </main>
      )}
      {step === 'menu' && (
        <div className="pb-32">
          <MenuScreen menu={qrMenu} subtitle={dining === 'eat_in' ? 'Eat here' : 'Take away'} hasOrders={false} onOrders={() => {}} onAdd={(l) => setCart((c) => [...c, l])}
            header={<div className="px-4 pb-2"><button type="button" onClick={reset} className="min-h-14 text-base underline">Start over</button></div>} />
          {count > 0 && (
            <div className="fixed inset-x-0 bottom-0 z-30 border-t border-slate-200 bg-white p-4">
              <button type="button" onClick={() => setStep('cart')} className={`${big} flex w-full items-center justify-between bg-emerald-700 text-white`}>
                <span>Review order · {count}</span><span className="tabular-nums">{money(cartTotal(cart))}</span>
              </button>
            </div>
          )}
        </div>
      )}
      {step === 'cart' && <Cart api={api} dining={dining} cart={cart} setCart={setCart} name={name} setName={setName} onBack={() => setStep('menu')} onPlaced={(p) => { setPlaced(p); setCart([]); setStep('done') }} />}
      {step === 'done' && placed && <Done placed={placed} onFinish={reset} />}
      {warning && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-6" role="alertdialog" aria-label="Are you still there?">
          <div className="w-full max-w-md rounded-2xl bg-white p-6 text-center">
            <p className="text-2xl font-semibold">Are you still there?</p>
            <p className="mt-2 text-slate-600">Starting over in {Math.ceil((IDLE_MS - idle) / 1000)} s.</p>
            <button type="button" onClick={() => setLastTouch(Date.now())} className={`${big} mt-4 w-full bg-slate-900 text-white`}>I'm still here</button>
          </div>
        </div>
      )}
    </div>
  )
}

function Cart({ api, dining, cart, setCart, name, setName, onBack, onPlaced }: {
  api: ReturnType<typeof client>; dining: Dining; cart: CartLine[]; setCart: (f: (c: CartLine[]) => CartLine[]) => void
  name: string; setName: (s: string) => void; onBack: () => void; onPlaced: (p: Placed) => void
}) {
  const body: Body = useMemo(() => ({ dining, ...(name.trim() ? { name: name.trim() } : {}), lines: toSubmit(cart) }), [dining, name, cart])
  const sig = JSON.stringify(body)
  const [quote, setQuote] = useState<{ sig: string; totals: Totals } | null>(null)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [bad, setBad] = useState<string[]>([])
  const keyRef = useRef<{ sig: string; key: string } | null>(null)
  const totals = quote?.sig === sig ? quote.totals : null

  const fail = (e: unknown) => {
    setError(message(e))
    if (e instanceof QrError && Array.isArray(e.details.menu_item_ids)) setBad(e.details.menu_item_ids as string[])
  }
  const getQuote = async () => {
    setBusy(true); setError(null); setBad([])
    try { setQuote({ sig, totals: (await api.quote(body)).totals }) } catch (e) { fail(e) } finally { setBusy(false) }
  }
  const place = async () => {
    // One key per cart (≥16 chars): a retry after a lost answer returns the same order.
    if (keyRef.current?.sig !== sig) keyRef.current = { sig, key: newSubmitId() }
    setBusy(true); setError(null); setBad([])
    try { onPlaced(await api.place({ ...body, idempotency_key: keyRef.current.key })) } catch (e) { fail(e) } finally { setBusy(false) }
  }
  const row = (label: string, v?: string) => v && toCents(v) !== 0 ? <div className="flex justify-between"><dt>{label}</dt><dd className="tabular-nums">{money(toCents(v))}</dd></div> : null

  return (
    <main className="mx-auto max-w-2xl p-6">
      <div className="mb-4 flex items-center justify-between">
        <h1 className="text-2xl font-semibold">Your order · {dining === 'eat_in' ? 'Eat here' : 'Take away'}</h1>
        <button type="button" onClick={onBack} className={`${big} border border-slate-300`}>Add more</button>
      </div>
      <ul className="divide-y divide-slate-100">
        {cart.map((l) => (
          <li key={l.key} className={`flex items-center gap-3 py-3 ${bad.includes(l.itemId) ? 'bg-red-50' : ''}`}>
            <div className="min-w-0 flex-1">
              <p className="font-medium">{l.name}{l.variantName ? ` (${l.variantName})` : ''}</p>
              {(l.options.length > 0 || (l.components?.length ?? 0) > 0) && <p className="text-sm text-slate-600">{[...l.options.map((o) => o.name), ...(l.components ?? []).map((c) => c.name)].join(', ')}</p>}
              {bad.includes(l.itemId) && <p className="text-sm text-red-700">Sold out</p>}
            </div>
            <Stepper value={l.qty} min={0} label={l.name} onChange={(n) => setCart((c) => (n <= 0 ? c.filter((x) => x.key !== l.key) : c.map((x) => (x.key === l.key ? { ...x, qty: n } : x))))} />
          </li>
        ))}
      </ul>
      {!cart.length && <p className="py-6 text-center text-slate-600">Your order is empty.</p>}
      <label className="mt-4 block">
        <span className="mb-1 block font-medium">Your first name (optional, so we can call you)</span>
        <input value={name} maxLength={40} onChange={(e) => setName(e.target.value)} autoComplete="off" className="h-14 w-full rounded-2xl border border-slate-300 px-4 text-lg" />
      </label>
      {totals && (
        <dl className="mt-4 space-y-1">
          {row('Subtotal', totals.subtotal)}
          {row('Service charge', totals.service_charge_total)}
          {row('Tax', totals.tax_total)}
          <div className="flex justify-between text-2xl font-bold"><dt>Total</dt><dd className="tabular-nums">{money(toCents(totals.grand_total))}</dd></div>
        </dl>
      )}
      {error && <p className="mt-4 rounded-2xl bg-red-50 p-4 text-red-800" role="alert">{error}</p>}
      <div className="mt-6">
        {!totals
          ? <button type="button" disabled={busy || !cart.length} onClick={() => void getQuote()} className={`${big} w-full bg-slate-900 text-white disabled:opacity-50`}>{busy ? 'Checking…' : 'See total'}</button>
          : <button type="button" disabled={busy || !cart.length} onClick={() => void place()} className={`${big} w-full bg-emerald-700 text-white disabled:opacity-50`}>{busy ? 'Placing…' : `Place order · ${money(toCents(totals.grand_total))}`}</button>}
        <p className="mt-2 text-center text-sm text-slate-600">You pay at the counter.</p>
      </div>
    </main>
  )
}

function Done({ placed, onFinish }: { placed: Placed; onFinish: () => void }) {
  useEffect(() => {
    const id = window.setTimeout(onFinish, 30_000)
    return () => window.clearTimeout(id)
  }, [onFinish])
  return (
    <main className="flex min-h-screen flex-col items-center justify-center gap-4 p-8 text-center" role="status" aria-live="polite">
      <p className="text-2xl">Your order number</p>
      <p className="font-mono text-8xl font-bold tracking-wider">{placed.order_number}</p>
      <p className="text-3xl font-semibold tabular-nums">{money(toCents(placed.totals.grand_total))}</p>
      <p className="max-w-md text-xl text-slate-700">Please pay at the counter. Show this number to staff.</p>
      <button type="button" onClick={onFinish} className={`${big} mt-4 bg-slate-900 text-white`}>Done</button>
    </main>
  )
}
