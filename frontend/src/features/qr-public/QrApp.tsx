import { useCallback, useEffect, useMemo, useRef, useState } from 'react'
import CartSheet from './CartSheet'
import ErrorScreen, { LoadingScreen } from './ErrorScreen'
import MenuScreen from './MenuScreen'
import StatusScreen from './StatusScreen'
import { cartCount, cartTotal, loadCart, saveCart, toSubmit, type CartLine } from './cart'
import { createClient, money, newSubmitId, QrError, type QrMenu, type QrStatus } from './publicApi'
import { isScreenCode, SUBMIT_LIMITED, TOO_LARGE } from './qrMessages'

/** docs/m10b-ui.md §2: loading → (error | menu) → cart → submitting → status; status ↔ menu. */
type View = { kind: 'loading' } | { kind: 'error'; code: string } | { kind: 'menu' } | { kind: 'status' }

function tokenFromUrl(): string {
  const m = /^\/q\/([^/?#]+)/.exec(window.location.pathname)
  return m ? decodeURIComponent(m[1]) : ''
}

export default function QrApp() {
  // The token lives in memory only (§10), never in storage.
  const [token] = useState(tokenFromUrl)
  const client = useMemo(() => createClient(token), [token])
  const [view, setView] = useState<View>(() => (token ? { kind: 'loading' } : { kind: 'error', code: 'qr_token_invalid' }))
  const [menu, setMenu] = useState<QrMenu | null>(null)
  const [cart, setCart] = useState<CartLine[]>([])
  const [note, setNote] = useState('')
  const [cartOpen, setCartOpen] = useState(false)
  const [sending, setSending] = useState(false)
  const [submitError, setSubmitError] = useState<string | null>(null)
  const [badItems, setBadItems] = useState<string[]>([])
  const submitId = useRef<string | null>(null)
  const [toast, setToast] = useState<string | null>(null)
  const [waitUntil, setWaitUntil] = useState(0)
  const [now, setNow] = useState(() => Date.now())
  const [online, setOnline] = useState(() => navigator.onLine)
  const [status, setStatus] = useState<QrStatus | null>(null)
  const [updatedAt, setUpdatedAt] = useState<Date | null>(null)
  const [fails, setFails] = useState(0)
  const [closed, setClosed] = useState(false)
  const [attempt, setAttempt] = useState(0)

  // ---- scan ----
  useEffect(() => {
    if (!token) return
    let live = true
    client.scan().then((m) => {
      if (!live) return
      setMenu(m)
      setCart(loadCart(m.table.name))
      setView({ kind: 'menu' })
      // c1: after a reload the cookie session may already have orders; show "Your orders" at once.
      client.status().then((s) => { if (live) { setStatus(s); setUpdatedAt(new Date()); if (!s.session.open) setClosed(true) } }, () => {})
    }).catch((e: unknown) => {
      if (!live) return
      if (e instanceof QrError && e.code === 'rate_limited') {
        setWaitUntil(Date.now() + (e.retryAfter || 30) * 1000)
        setView((v) => (v.kind === 'loading' ? { kind: 'error', code: 'server_error' } : v))
        return
      }
      const code = e instanceof QrError && isScreenCode(e.code) ? e.code : 'server_error'
      setView({ kind: 'error', code })
    })
    return () => { live = false }
  }, [client, token, attempt])

  const retry = useCallback(() => { setView({ kind: 'loading' }); setAttempt((n) => n + 1) }, [])

  useEffect(() => { if (menu) saveCart(menu.table.name, cart) }, [menu, cart])

  // ---- online / countdown / toast ----
  useEffect(() => {
    const on = () => setOnline(true)
    const off = () => setOnline(false)
    window.addEventListener('online', on)
    window.addEventListener('offline', off)
    return () => { window.removeEventListener('online', on); window.removeEventListener('offline', off) }
  }, [])
  useEffect(() => {
    if (waitUntil <= now) return
    const t = setTimeout(() => setNow(Date.now()), 1000)
    return () => clearTimeout(t)
  }, [waitUntil, now])
  useEffect(() => {
    if (!toast) return
    const t = setTimeout(() => setToast(null), 4000)
    return () => clearTimeout(t)
  }, [toast])
  const waitSecs = Math.max(0, Math.ceil((waitUntil - now) / 1000))

  // ---- status polling (§2.6): every 10 s while visible, paused offline/hidden ----
  const hasOrders = (status?.lines.length ?? 0) > 0
  const pollOn = view.kind === 'status' || hasOrders
  const poll = useCallback(async () => {
    try {
      const s = await client.status()
      setStatus(s)
      setUpdatedAt(new Date())
      setFails(0)
      if (!s.session.open) setClosed(true)
    } catch (e) {
      if (e instanceof QrError && (e.code === 'qr_session_expired' || e.code === 'qr_session_wrong_table')) setView({ kind: 'error', code: e.code })
      else if (e instanceof QrError && e.code === 'qr_session_closed') setClosed(true)
      else setFails((n) => n + 1)
    }
  }, [client])
  useEffect(() => {
    if (!pollOn || !online) return
    let timer: ReturnType<typeof setInterval> | null = null
    const start = () => { if (!timer && document.visibilityState === 'visible') { void poll(); timer = setInterval(() => void poll(), 10_000) } }
    const stop = () => { if (timer) clearInterval(timer); timer = null }
    const onVis = () => (document.visibilityState === 'visible' ? start() : stop())
    start()
    document.addEventListener('visibilitychange', onVis)
    return () => { stop(); document.removeEventListener('visibilitychange', onVis) }
  }, [pollOn, online, poll])

  // ---- cart ----
  const changeCart = (lines: CartLine[]) => {
    setCart(lines)
    setBadItems((b) => b.filter((id) => lines.some((l) => l.itemId === id)))
  }

  const send = async () => {
    if (sending || !cart.length) return
    submitId.current ??= newSubmitId() // one per cart; retries and double taps reuse it (§6)
    setSending(true)
    setSubmitError(null)
    try {
      const r = await client.submit({ submit_id: submitId.current, note: note.trim() || null, lines: toSubmit(cart) })
      submitId.current = null
      setCart([])
      setNote('')
      setCartOpen(false)
      setToast(r.status === 'approved' ? 'Sent to the kitchen.' : 'Sent! Staff will confirm your order shortly.')
      setView({ kind: 'status' })
      void poll()
    } catch (e) {
      if (!(e instanceof QrError)) { setSubmitError('Something went wrong. Please try again or ask staff.'); return }
      if (e.code === 'qr_item_unavailable' || e.code === 'item_not_on_channel') {
        submitId.current = null
        setBadItems(Array.isArray(e.details.menu_item_ids) ? (e.details.menu_item_ids as string[]) : [])
        setSubmitError('Some items are no longer available. Remove them to send the rest.')
      } else if (e.code === 'combo_selection_invalid') { submitId.current = null; setSubmitError('A combo choice is no longer available. Remove that combo and add it again.') }
      else if (e.code === 'qr_order_too_large') { submitId.current = null; setSubmitError(TOO_LARGE) }
      else if (e.code === 'validation_failed') { submitId.current = null; setSubmitError('Please check your order and try again.') }
      else if (e.status === 429) { setWaitUntil(Date.now() + (e.retryAfter || 30) * 1000); setNow(Date.now()); setSubmitError(SUBMIT_LIMITED) }
      else if (e.code === 'qr_session_closed') { setCartOpen(false); setView({ kind: 'error', code: e.code }) }
      else if (isScreenCode(e.code) && e.code !== 'server_error') { setCartOpen(false); setView({ kind: 'error', code: e.code }) }
      else if (e.status === 0) setSubmitError("You're offline. Your order is kept here; send it when you're back online.")
      else setSubmitError('Something went wrong. Please try again or ask staff.')
    } finally { setSending(false) }
  }

  const banners = (
    <>
      {!online && <p className="bg-amber-100 px-4 py-2 text-sm text-amber-900" role="status">You're offline. We'll keep your order here.</p>}
      {waitSecs > 0 && <p className="bg-amber-50 px-4 py-2 text-sm text-amber-900" role="status">Too many tries. Please wait {waitSecs} seconds.</p>}
    </>
  )

  if (view.kind === 'loading') return <LoadingScreen onRetry={retry} />
  if (view.kind === 'error') {
    if (view.code === 'server_error' && waitSecs > 0) return <>{banners}<ErrorScreen code="server_error" onRetry={retry} /></>
    return <ErrorScreen code={view.code} onRetry={retry} onOrders={() => { setClosed(true); setView({ kind: 'status' }) }} />
  }
  if (!menu) return null

  return (
    <div className="mx-auto min-h-screen max-w-lg bg-white text-base text-slate-900">
      {view.kind === 'status' ? (
        <>
          {banners}
          <StatusScreen status={status} updatedAt={updatedAt} reconnecting={fails >= 2 || !online} onMore={() => setView({ kind: 'menu' })} client={client} tableName={menu.table.name} closed={closed} />
        </>
      ) : (
        <div className="pb-28">
          <MenuScreen menu={menu} hasOrders={hasOrders} onOrders={() => setView({ kind: 'status' })} header={banners}
            onAdd={(l) => { setCart((c) => [...c, l]); setToast(`Added ${l.name}`) }} />
        </div>
      )}
      {view.kind === 'menu' && cart.length > 0 && (
        <div className="fixed inset-x-0 bottom-0 z-30 mx-auto max-w-lg border-t border-slate-200 bg-white p-3">
          <button type="button" onClick={() => setCartOpen(true)} className="flex h-14 w-full items-center justify-between rounded-xl bg-slate-900 px-4 font-semibold text-white">
            <span>{cartCount(cart)} item{cartCount(cart) === 1 ? '' : 's'} · <span className="tabular-nums">{money(cartTotal(cart))}</span></span>
            <span>View order</span>
          </button>
        </div>
      )}
      {cartOpen && (
        <CartSheet lines={cart} note={note} onNote={setNote} onChange={changeCart} onClose={() => setCartOpen(false)} onSend={() => void send()}
          sending={sending} error={submitError} badItems={badItems} online={online && waitSecs === 0} />
      )}
      {toast && <p className="fixed inset-x-4 top-4 z-50 mx-auto max-w-sm rounded-xl bg-slate-900 px-4 py-3 text-center text-white shadow-lg" role="status" aria-live="polite">{toast}</p>}
    </div>
  )
}
