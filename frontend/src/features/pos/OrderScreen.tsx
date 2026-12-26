import { useCallback, useEffect, useMemo, useRef, useState, type FormEvent, type ReactNode } from 'react'
import { Link, useBlocker, useNavigate, useParams } from 'react-router-dom'
import { api, ApiError } from '../../shared/api'
import { formatRs } from '../../shared/format'
import { useLoad } from '../../shared/hooks'
import { useKitchenChannel } from '../../shared/realtime'
import type { BillSplit, BranchMenu, BranchMenuItem, ComboGroup, Discount, KitchenTicket, ModifierGroup, Order, OrderLine, PosFloor, SendResult } from '../../shared/types'
import ConnectionPill from '../kds/ConnectionPill'
import { Badge, Button, ConfirmModal, Field, FormError, Input, Modal, MoneyInput, Notice, Select, Status, Textarea } from '../../shared/ui'
import CustomerChip from '../customers/CustomerChip'
import PayModal from './PayModal'
import { SeatModal, SplitBillModal, SplitParts, UndoSplitModal } from './SplitBill'
import { HoldModal, MergeModal, MoveLinesModal, TransferModal } from './OrderMoves'
import { ReasonField } from './ReasonField'
import { QrWaitingGroup } from './qr/QrInbox'
import { useModule } from '../../shared/modules'
import { cents, formatTime, loadWaiters, newKey, orderGoneMessage, fromCents, ORDER_STATUS, orderTypeText, posErrorText, useBranchCan, usePosBranch, usePosSubmit } from './posShared'
import OrderKot from './OrderKot'
import LoyaltyRedeemModal from './LoyaltyRedeem'
import { autoPrintSent } from './orderKotApi'
import { readKotAuto } from '../kds/kot'

type TrayLine = {
  tmp: string; item_variant_id: string; label: string; quantity: number; modifier_option_ids: string[]
  modifierNames: string[]; note: string; unitCents: number
  /** M10d d4: combo picks; the server re-prices from ids. */
  components?: { group_id: string; item_variant_id: string }[]; componentNames?: string[]
}

// Menu cached per branch for the session; "Refresh menu" bypasses it.
const menuCache = new Map<string, BranchMenu>()

const choiceLabel = (c: { name: string; variant_name: string }) => c.variant_name === 'Regular' ? c.name : `${c.name} (${c.variant_name})`

const groupRule = (g: { min_select: number; max_select: number }) =>
  g.min_select > 0 ? (g.min_select === g.max_select ? `Required, pick ${g.min_select}` : `Required, pick ${g.min_select}–${g.max_select}`) : `Optional, up to ${g.max_select}`

const lineIsLive = (l: OrderLine) => !l.voided_at

export default function OrderScreen() {
  const { orderId = '' } = useParams()
  const { branchId, branch, q } = usePosBranch()
  const [kotKey, setKotKey] = useState(0)
  const branchName = branch?.name ?? ''
  const can = useBranchCan(branchId)
  const navigate = useNavigate()
  const canManage = can('orders.manage')
  const qrStaff = useModule('qr') && can('qr.approve')
  const loyaltyOn = useModule('customers')
  const [qrClose, setQrClose] = useState<{ busy: boolean; error: string | null }>({ busy: false, error: null })

  const loaded = useLoad(useCallback(() => api<Order>(`/branches/${branchId}/orders/${orderId}`), [branchId, orderId]))
  // Local copy: every write response that returns the order replaces it.
  const [order, setOrder] = useState<Order | null>(null)
  const [seen, setSeen] = useState(loaded.data)
  if (loaded.data !== seen) { setSeen(loaded.data); setOrder(loaded.data) }
  const reload = loaded.reload
  const canSend = can('kds.send')
  const pendingCount = (order?.lines ?? []).filter((l) => lineIsLive(l) && l.kitchen_status === 'pending').length
  const pendingRef = useRef(pendingCount)
  useEffect(() => { pendingRef.current = pendingCount }, [pendingCount])
  const [kitchenNote, setKitchenNote] = useState<string | null>(null)
  const [kSending, setKSending] = useState(false)
  const [rushMenu, setRushMenu] = useState(false)
  const [leaveAsk, setLeaveAsk] = useState(false)

  // Kitchen status chips follow the branch kitchen channel (or 5 s polling when it is down).
  const kitchen = useKitchenChannel(can('kds.view') ? branchId : '', {
    onEvent: (name, p) => {
      if (p.order_id !== orderId) return
      if (name !== 'kitchen.item.updated') { reload(); return }
      setOrder((o) => o && { ...o, lines: o.lines?.map((l) => l.id === p.order_line_id
        ? { ...l, kitchen_status: String(p.line_kitchen_status), kitchen_updated_at: String(p.updated_at ?? '') } : l) })
    },
    onPoll: (tickets: KitchenTicket[]) => { if (tickets.some((t) => t.order_id === orderId)) reload() },
    onResync: reload,
  })

  const [menuAttempt, setMenuAttempt] = useState(0)
  const menu = useLoad(useCallback(() => {
    const hit = menuAttempt === 0 ? menuCache.get(branchId) : undefined
    if (hit) return Promise.resolve(hit)
    return api<BranchMenu>(`/branches/${branchId}/menu`, { query: { available_only: 1 } }).then((m) => { menuCache.set(branchId, m); return m })
  }, [branchId, menuAttempt]))
  const refreshMenu = () => setMenuAttempt((n) => n + 1)

  const [tray, setTray] = useState<TrayLine[]>([])
  const [banner, setBanner] = useState<string | null>(null)
  const [sending, setSending] = useState(false)
  const [tab, setTab] = useState<'menu' | 'order'>('menu')
  const [picking, setPicking] = useState<BranchMenuItem | null>(null)
  const [lineSheet, setLineSheet] = useState<OrderLine | null>(null)
  const [modal, setModal] = useState<null | 'redeem' | 'discount' | 'cancel' | 'reopen' | 'bill' | 'pay' | 'details' | 'hold' | 'transfer' | 'merge' | 'move' | 'qrClose' | 'assign' | 'split' | 'unsplit' | { seat: OrderLine } | { payPart: BillSplit } | { voidLine: OrderLine } | { lineDiscount: OrderLine }>(null)
  const [menuOpen, setMenuOpen] = useState(false)
  const [showVoided, setShowVoided] = useState(false)
  // After issuing a bill, open Pay once the reloaded order carries the bill.
  const [payNext, setPayNext] = useState(false)
  if (payNext && order?.bill && order.status === 'billed') { setPayNext(false); setModal('pay') }

  const applyOrder = useCallback((res: unknown) => {
    if (res && typeof res === 'object' && 'order_number' in res) setOrder(res as Order)
    else reload()
  }, [reload])

  /** Handles errors from tray sends and direct taps: banner + reload where the brief asks for it. */
  const showError = useCallback((e: unknown, item?: string) => {
    if (!(e instanceof ApiError)) { setBanner('Something went wrong.'); return }
    setBanner(posErrorText(e, { item }))
    if (['order_version_conflict', 'order_not_open', 'line_already_voided', 'order_held'].includes(e.code)) reload()
    if (['item_unavailable', 'item_not_scheduled', 'item_not_on_channel'].includes(e.code)) refreshMenu()
  }, [reload])

  const sendKitchen = useCallback(async (priority: 'normal' | 'rush', hold = false): Promise<boolean> => {
    if (!order) return false
    setKSending(true); setBanner(null); setKitchenNote(null)
    try {
      const res = await api<SendResult>(`/branches/${branchId}/orders/${order.id}/send`, { method: 'POST', body: { version: order.version, priority, ...(hold ? { hold: true } : {}) }, headers: { 'Idempotency-Key': newKey() } })
      setKitchenNote(res.tickets.length
        ? `Ticket #${res.ticket_number ?? ''} ${hold ? 'sent and held' : 'sent'}: ${res.tickets.map((t) => `${t.station_name} (${t.item_count})`).join(', ')}`
        : 'Sent. None of these items go to the kitchen.')
      reload()
      setKotKey((k) => k + 1)
      if (readKotAuto() && res.tickets.length) {
        void autoPrintSent(branchId, branchName, res.tickets.map((t) => t.id)).then((err) => { if (err) setBanner(err); setKotKey((k) => k + 1) })
      }
      return true
    } catch (e) {
      if (e instanceof ApiError && ['order_version_conflict', 'nothing_to_send', 'order_not_sendable', 'order_held'].includes(e.code)) reload()
      setBanner(e instanceof ApiError ? posErrorText(e) : 'Something went wrong.')
      return false
    } finally {
      setKSending(false)
    }
  }, [order, branchId, branchName, reload])

  // Sends the tray in one call. Keeps the tray on failure so nothing typed is lost.
  const trayRef = useRef(tray)
  useEffect(() => { trayRef.current = tray }, [tray])
  const sendTray = useCallback(async (): Promise<boolean> => {
    const lines = trayRef.current
    if (!lines.length || !order) return true
    setSending(true); setBanner(null)
    try {
      const res = await api<Order>(`/branches/${branchId}/orders/${order.id}/lines`, {
        method: 'POST',
        body: { version: order.version, lines: lines.map((l) => ({ item_variant_id: l.item_variant_id, quantity: l.quantity, modifier_option_ids: l.modifier_option_ids, note: l.note.trim() || null, ...(l.components ? { components: l.components } : {}) })) },
      })
      setTray((t) => t.filter((x) => !lines.includes(x)))
      applyOrder(res)
      return true
    } catch (e) {
      showError(e, lines.length === 1 ? lines[0].label : undefined)
      return false
    } finally {
      setSending(false)
    }
  }, [order, branchId, applyOrder, showError])

  // Auto-send 2 s after the last tap.
  useEffect(() => {
    if (!tray.length || sending || banner) return
    const t = setTimeout(() => void sendTray(), 2000)
    return () => clearTimeout(t)
  }, [tray, sending, banner, sendTray])

  // Leaving the page sends the tray first; if that fails, stay.
  // With kds.send, unsent kitchen lines ask "Send now / Leave unsent" after the tray is saved.
  // A parked order (M10a §3) is left unsent on purpose: don't ask to send it.
  const held = !!order?.held_at
  const blocker = useBlocker(({ currentLocation, nextLocation }) =>
    (tray.length > 0 || (canSend && !held && pendingCount > 0)) && currentLocation.pathname !== nextLocation.pathname)
  const blockedRef = useRef(false)
  useEffect(() => {
    if (blocker.state !== 'blocked') { blockedRef.current = false; return }
    if (blockedRef.current) return
    blockedRef.current = true
    const hadTray = trayRef.current.length > 0
    void sendTray().then((ok) => {
      if (!ok) blocker.reset()
      else if (canSend && !held && (hadTray || pendingRef.current > 0)) setLeaveAsk(true)
      else blocker.proceed()
    })
  }, [blocker, sendTray, canSend, held])

  // M10a §3.4: a stale version closes the dialog, reloads, and says why. Never retried.
  const onMoveConflict = useCallback(() => {
    setModal(null)
    setBanner("Someone else changed this order. We reloaded it — check and try again.")
    reload()
  }, [reload])
  const [resuming, setResuming] = useState(false)
  const resume = useCallback(async () => {
    if (!order) return
    setResuming(true); setBanner(null)
    try {
      const res = await api<Order>(`/branches/${branchId}/orders/${order.id}/resume`, { method: 'POST', body: { version: order.version } })
      setOrder(res)
      setKitchenNote(canSend && pendingRef.current > 0 ? 'Resumed. Send the items to the kitchen when ready.' : 'Resumed.')
    } catch (e) {
      if (e instanceof ApiError && e.code === 'order_version_conflict') onMoveConflict()
      else showError(e)
    } finally {
      setResuming(false)
    }
  }, [order, branchId, canSend, onMoveConflict, showError])
  useEffect(() => {
    if (!tray.length) return
    const warn = (e: BeforeUnloadEvent) => e.preventDefault()
    window.addEventListener('beforeunload', warn)
    return () => window.removeEventListener('beforeunload', warn)
  }, [tray.length])

  const addToTray = (l: Omit<TrayLine, 'tmp'>) => { setBanner(null); setTray((t) => [...t, { ...l, tmp: crypto.randomUUID() }]) }

  if (loaded.loading && !order) return <OrderSkeleton />
  if (loaded.error || !order) {
    const gone = orderGoneMessage(loaded.status)
    return (
      <div className="mx-auto max-w-lg py-10">
        <Status loading={false} error={gone ?? loaded.error ?? 'Not found.'} onRetry={gone ? undefined : reload} />
        <Link to={`/pos${q}`} className="mt-4 inline-block underline">Back to tables</Link>
      </div>
    )
  }

  const isOpen = order.status === 'open'
  const isBilled = order.status === 'billed'
  if (!isOpen && !isBilled) {
    return (
      <div className="mx-auto max-w-lg py-10">
        <Notice>This order is {ORDER_STATUS[order.status].label.toLowerCase()}.</Notice>
        <Link to={`/pos/history/${order.id}${q}`} className="mt-4 inline-block underline">View order details</Link>
      </div>
    )
  }

  const editable = isOpen && canManage
  const online = navigator.onLine
  const lines = order.lines ?? []
  const live = lines.filter(lineIsLive)
  const splits = order.bill?.splits ?? []
  const billHasPayments = (order.payments ?? []).some((p) => p.status !== 'void' && p.bill_id === order.bill?.id)
  const voided = lines.filter((l) => !lineIsLive(l))
  const busy = loaded.loading || sending

  return (
    <div className="lg:grid lg:h-[calc(100vh-5rem)] lg:grid-cols-[1fr_24rem] lg:gap-4">
      <div className="mb-3 flex gap-1 lg:hidden" role="tablist">
        <button role="tab" aria-selected={tab === 'menu'} onClick={() => setTab('menu')} className={`flex-1 rounded-md py-3 text-sm font-medium ${tab === 'menu' ? 'bg-slate-900 text-white' : 'bg-white'}`}>Menu</button>
        <button role="tab" aria-selected={tab === 'order'} onClick={() => setTab('order')} className={`flex-1 rounded-md py-3 text-sm font-medium ${tab === 'order' ? 'bg-slate-900 text-white' : 'bg-white'}`}>Order ({live.length + tray.length})</button>
      </div>

      <section className={`${tab === 'menu' ? '' : 'hidden'} min-h-0 lg:block lg:overflow-y-auto`}>
        {editable ? (
          <MenuPane menu={menu.data} loading={menu.loading} error={menu.error} onRetry={refreshMenu} onRefresh={refreshMenu}
            onPick={(item) => {
              const sizes = item.variants.filter((v) => v.is_available)
              if (sizes.length === 1 && !item.modifier_groups.length && item.kind !== 'combo') {
                addToTray({ item_variant_id: sizes[0].id, label: sizes[0].name === 'Regular' ? item.name : `${item.name} (${sizes[0].name})`, quantity: 1, modifier_option_ids: [], modifierNames: [], note: '', unitCents: cents(sizes[0].price) })
              } else setPicking(item)
            }} />
        ) : (
          <Notice>{canManage ? 'Items can’t be changed while the bill is issued. Reopen the bill to change items.' : 'View only.'}</Notice>
        )}
      </section>

      <aside className={`${tab === 'order' ? 'flex' : 'hidden'} min-h-0 flex-col rounded-lg border border-slate-200 bg-white lg:flex`}>
        <div className="border-b border-slate-200 p-3">
          <div className="flex items-start justify-between gap-2">
            <div>
              <p className="text-lg font-semibold">#<span className="font-mono">{order.order_number}</span></p>
              <p className="text-sm text-slate-600">{orderTypeText(order)}{order.assigned_user && ` · Waiter ${order.assigned_user.name}`}{order.source === 'kiosk' && ' · Kiosk'}{order.awaiting_payment && ' · Awaiting payment'}</p>
              {order.order_type === 'delivery' && order.delivery_address && <DeliveryAddress address={order.delivery_address} />}
              <CustomerChip branchId={branchId} order={order} canEdit={canManage && (order.status === 'open' || order.status === 'billed')} onChanged={applyOrder} />
            </div>
            <div className="flex items-center gap-2">
              {can('kds.view') && <ConnectionPill small mode={kitchen.mode} denied={kitchen.denied} lastUpdate={kitchen.lastUpdate} />}
              <Badge tone={ORDER_STATUS[order.status].tone}>{ORDER_STATUS[order.status].label}</Badge>
              <div className="relative">
                <button aria-label="More actions" aria-expanded={menuOpen} className="rounded-md px-3 py-2 text-lg leading-none hover:bg-slate-100" onClick={() => setMenuOpen((o) => !o)}>⋯</button>
                {menuOpen && (
                  <div className="absolute right-0 z-10 mt-1 w-44 rounded-md border border-slate-200 bg-white py-1 text-sm shadow-lg" onClick={() => setMenuOpen(false)}>
                    {editable && <button className="block w-full px-4 py-2.5 text-left hover:bg-slate-100" onClick={() => setModal('details')}>Edit details</button>}
                    {editable && order.order_type === 'dine_in' && <MenuItem label="Transfer table" online={online} onClick={() => setModal('transfer')} />}
                    {editable && can('orders.cancel') && <MenuItem label="Merge orders" online={online} disabled={held} onClick={() => setModal('merge')} />}
                    {editable && <MenuItem label="Move items" online={online} disabled={held || live.length < 2} onClick={() => setModal('move')} />}
                    {can('pos.order.assign') && (order.status === 'open' || order.status === 'billed') && <MenuItem label="Assign waiter…" online={online} onClick={() => setModal('assign')} />}
                    {qrStaff && order.order_type === 'dine_in' && order.table && <MenuItem label="Close QR session" online={online} onClick={() => setModal('qrClose')} />}
                    {can('orders.cancel') && <button className="block w-full px-4 py-2.5 text-left text-red-700 hover:bg-slate-100" onClick={() => setModal('cancel')}>Cancel order</button>}
                    <button className="block w-full px-4 py-2.5 text-left hover:bg-slate-100" onClick={() => { reload(); refreshMenu() }}>Refresh</button>
                  </div>
                )}
              </div>
            </div>
          </div>
          {order.note && <p className="mt-1 text-xs italic text-slate-500">{order.note}</p>}
        </div>

        {held && (
          <div role="status" className="flex items-center justify-between gap-2 border-b border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">
            <span>⏸ Parked{order.held_by ? ` by ${order.held_by.name}` : ''}{order.held_at ? ` at ${formatTime(order.held_at)}` : ''}{order.hold_label ? ` · ${order.hold_label}` : ''} — kitchen not sent.</span>
            {canManage && <Button size="lg" disabled={resuming || busy} onClick={() => void resume()}>{resuming ? 'Resuming…' : 'Resume'}</Button>}
          </div>
        )}

        {qrStaff && isOpen && <QrWaitingGroup branchId={branchId} orderId={order.id} online={online} onChanged={reload} />}

        {kitchenNote && (
          <div role="status" className="flex items-start justify-between gap-2 border-b border-green-200 bg-green-50 p-3 text-sm text-green-800">
            <span>{kitchenNote}</span>
            <button className="underline" onClick={() => setKitchenNote(null)}>Dismiss</button>
          </div>
        )}
        {banner && (
          <div role="alert" className="flex items-start justify-between gap-2 border-b border-red-200 bg-red-50 p-3 text-sm text-red-800">
            <span>{banner}</span>
            <button className="underline" onClick={() => setBanner(null)}>{tray.length ? 'Try again' : 'Dismiss'}</button>
          </div>
        )}

        {tray.length > 0 && (
          <div className="border-b border-amber-200 bg-amber-50 p-3">
            <div className="mb-2 flex items-center justify-between text-sm font-medium text-amber-900">
              <span>{tray.reduce((n, l) => n + l.quantity, 0)} new {tray.length === 1 && tray[0].quantity === 1 ? 'item' : 'items'}</span>
              <Button size="lg" disabled={sending || busy} onClick={() => void sendTray()}>{sending ? 'Sending…' : 'Send'}</Button>
            </div>
            <ul className="space-y-1">
              {tray.map((l) => (
                <li key={l.tmp} className="flex items-start justify-between gap-2 rounded border border-dashed border-amber-400 bg-white px-2 py-1.5 text-sm">
                  <span>{l.quantity} × {l.label}{!!l.componentNames?.length && <span className="block text-xs text-slate-500">{l.componentNames.join(', ')}</span>}{l.modifierNames.length > 0 && <span className="block text-xs text-slate-500">{l.modifierNames.map((m) => `+ ${m}`).join(', ')}</span>}{l.note && <span className="block text-xs italic text-slate-500">{l.note}</span>}</span>
                  <button aria-label={`Remove ${l.label}`} className="px-2 text-slate-500 hover:text-slate-900" onClick={() => setTray((t) => t.filter((x) => x.tmp !== l.tmp))}>×</button>
                </li>
              ))}
            </ul>
          </div>
        )}

        <ul className="min-h-24 flex-1 divide-y divide-slate-100 overflow-y-auto">
          {!live.length && !tray.length && <li className="p-6 text-center text-sm text-slate-500">No items yet.{editable && ' Tap an item on the menu to add it.'}</li>}
          {live.map((l) => <LineRow key={l.id} line={l} onTap={editable ? () => setLineSheet(l) : undefined} />)}
          {showVoided && voided.map((l) => <LineRow key={l.id} line={l} />)}
        </ul>
        {voided.length > 0 && (
          <button className="border-t border-slate-100 px-3 py-2 text-left text-xs text-slate-500 underline" onClick={() => setShowVoided((s) => !s)}>
            {showVoided ? 'Hide voided' : `Show voided (${voided.length})`}
          </button>
        )}

        <div className="border-t border-slate-200 p-3">
          <Totals order={order} onEditDiscount={editable && can('pos.discount') ? () => setModal('discount') : undefined}
            onRedeem={editable && loyaltyOn && !!order.customer_id && can('loyalty.redeem') ? () => setModal('redeem') : undefined} />
          <div className="mt-3 grid gap-2">
            {(isOpen || isBilled) && canSend && (
              <div className="relative flex gap-1">
                <Button size="lg" className="flex-1" disabled={busy || kSending || pendingCount === 0 || held} title={held ? 'Resume the order first.' : undefined} onClick={() => void sendKitchen('normal')}>
                  {kSending ? 'Sending…' : pendingCount === 0 ? 'All sent' : `Send to kitchen (${pendingCount})`}
                </Button>
                <Button size="lg" variant="secondary" aria-label="More send options" aria-expanded={rushMenu} disabled={busy || kSending || pendingCount === 0 || held} onClick={() => setRushMenu((o) => !o)}>▾</Button>
                {rushMenu && (
                  <div className="absolute bottom-full right-0 z-10 mb-1 w-44 rounded-md border border-slate-200 bg-white py-1 text-sm shadow-lg">
                    <button className="block w-full px-4 py-2.5 text-left font-medium text-red-700 hover:bg-slate-100" onClick={() => { setRushMenu(false); void sendKitchen('rush') }}>Send as rush</button>
                    <button className="block w-full px-4 py-2.5 text-left hover:bg-slate-100" onClick={() => { setRushMenu(false); void sendKitchen('normal', true) }}>Send &amp; hold</button>
                  </div>
                )}
              </div>
            )}
            {(isOpen || isBilled) && <OrderKot key={kotKey} branchId={branchId} branchName={branchName} orderId={order.id} canSend={canSend} />}
            {isOpen && canManage && (
              <>
                {can('pos.discount') && <Button variant="secondary" size="lg" disabled={busy} onClick={() => setModal('discount')}>Order discount</Button>}
                <Button size="lg" disabled={busy || held || (!live.length && !tray.length)} title={held ? 'Resume the order first.' : undefined}
                  onClick={() => void sendTray().then((ok) => ok && setModal('bill'))}>Issue bill</Button>
                {!held && <Button variant="secondary" size="lg" disabled={busy} onClick={() => setModal('hold')}>Park order</Button>}
              </>
            )}
            {splits.length > 0 && (
              <SplitParts splits={splits} canPay={can('payments.take')} canUndo={canManage} busy={busy}
                onPay={(s) => setModal({ payPart: s })} onUndo={() => setModal('unsplit')} />
            )}
            {isBilled && !splits.length && canManage && !billHasPayments && order.bill && (order.bill.lines?.length ?? 0) > 1 && (
              <Button variant="secondary" size="lg" disabled={busy} onClick={() => setModal('split')}>Split bill</Button>
            )}
            {isBilled && !splits.length && (
              <>
                {can('payments.take') && <Button size="lg" disabled={busy} onClick={() => setModal('pay')}>Pay</Button>}
                {order.bill && <Button variant="secondary" size="lg" onClick={() => window.open(`/pos/receipt/${order.bill!.id}${q}`, '_blank')}>Print bill</Button>}
                {can('orders.cancel') && <Button variant="secondary" size="lg" disabled={busy} onClick={() => setModal('reopen')}>Reopen</Button>}
              </>
            )}
          </div>
        </div>
      </aside>

      {picking && <AddItemModal item={picking} onClose={() => setPicking(null)} onAdd={(l) => { addToTray(l); setPicking(null) }} />}

      {lineSheet && (
        <Modal title={`${Number(lineSheet.quantity)} × ${lineSheet.item_name}`} onClose={() => setLineSheet(null)}>
          <div className="grid gap-2">
            <Button size="lg" variant="secondary" onClick={() => {
              const l = lineSheet
              addToTray({ item_variant_id: l.item_variant_id, label: l.variant_name === 'Regular' ? l.item_name : `${l.item_name} (${l.variant_name})`, quantity: 1, modifier_option_ids: [], modifierNames: l.modifiers.map((m) => m.option_name), note: l.note ?? '', unitCents: cents(l.unit_price) + cents(l.modifiers_total) })
              setLineSheet(null)
            }} disabled={lineSheet.modifiers.length > 0 || !!lineSheet.components?.length}>Add again</Button>
            {(lineSheet.modifiers.length > 0 || !!lineSheet.components?.length) && <p className="-mt-1 text-xs text-slate-500">Items with choices: add them again from the menu.</p>}
            {can('pos.discount') && <Button size="lg" variant="secondary" onClick={() => { setModal({ lineDiscount: lineSheet }); setLineSheet(null) }}>Discount</Button>}
            {canManage && <Button size="lg" variant="secondary" onClick={() => { setModal({ seat: lineSheet }); setLineSheet(null) }}>{lineSheet.seat_no ? `Seat ${lineSheet.seat_no}: change` : 'Set seat'}</Button>}
            <Button size="lg" variant="danger" onClick={() => { setModal({ voidLine: lineSheet }); setLineSheet(null) }}>Void line</Button>
          </div>
        </Modal>
      )}

      {modal && typeof modal === 'object' && 'voidLine' in modal && (
        <ReasonModal title="Void line" confirmLabel="Void line" danger chips={['Customer changed mind', 'Wrong item', 'Kitchen issue']}
          body={<>
            <p className="text-sm">{Number(modal.voidLine.quantity)} × {modal.voidLine.item_name} ({modal.voidLine.variant_name}) · {formatRs(modal.voidLine.line_subtotal)}</p>
            {modal.voidLine.kitchen_status && ['sent', 'preparing', 'ready'].includes(modal.voidLine.kitchen_status) && (
              <p className="mt-2 text-sm text-amber-800">{modal.voidLine.station_name ?? 'The kitchen'} has this item. It will show as cancelled on their screen.</p>
            )}
            {modal.voidLine.kitchen_status === 'served' && modal.voidLine.station_name && (
              <p className="mt-2 text-sm text-amber-800">Already served. The kitchen record stays served; the bill line will be voided.</p>
            )}
          </>}
          forbidden="Only a manager can void this line now." onClose={() => setModal(null)} onConflict={reload}
          send={(reason) => api<Order>(`/branches/${branchId}/orders/${order.id}/lines/${modal.voidLine.id}/void`, { method: 'POST', body: { version: order.version, reason } })}
          onDone={(res) => { applyOrder(res); setModal(null) }} />
      )}
      {modal === 'cancel' && (
        <ReasonModal title="Cancel order" confirmLabel="Cancel order" danger chips={['Walked out', 'Customer left', 'Opened by mistake']}
          body={<p className="text-sm">Cancel order #{order.order_number}? {order.table ? 'The table will be freed. ' : ''}This can’t be undone.</p>}
          onClose={() => setModal(null)} onConflict={reload}
          send={(reason) => api<Order>(`/branches/${branchId}/orders/${order.id}/cancel`, { method: 'POST', body: { version: order.version, reason } })}
          onDone={() => { setTray([]); navigate(`/pos${q}`) }} />
      )}
      {modal === 'reopen' && (
        <ReasonModal title="Reopen bill" confirmLabel="Reopen bill" chips={['Added an item', 'Wrong item billed']}
          body={<p className="text-sm">Reopen the bill? It will be voided and the order can be changed again.</p>}
          onClose={() => setModal(null)} onConflict={reload}
          send={(reason) => api<Order>(`/branches/${branchId}/orders/${order.id}/reopen`, { method: 'POST', body: { version: order.version, reason } })}
          onDone={(res) => { applyOrder(res); setModal(null) }} />
      )}
      {modal === 'redeem' && <LoyaltyRedeemModal branchId={branchId} order={order} onClose={() => setModal(null)} onConflict={() => { setModal(null); reload() }} onDone={(res) => { setOrder(res); setModal(null) }} />}
      {modal === 'discount' && (
        <DiscountModal title="Order discount" current={order.discount} baseCents={cents(order.subtotal)} canApprove={can('pos.discount.approve')}
          onClose={() => setModal(null)} onConflict={reload}
          send={(body) => api<Order>(`/branches/${branchId}/orders/${order.id}/discount`, { method: 'PUT', body: { version: order.version, ...body } })}
          onDone={(res) => { applyOrder(res); setModal(null) }} />
      )}
      {modal && typeof modal === 'object' && 'lineDiscount' in modal && (
        <DiscountModal title={`Discount · ${modal.lineDiscount.item_name}`} current={modal.lineDiscount.discount} baseCents={cents(modal.lineDiscount.line_subtotal)}
          canApprove={can('pos.discount.approve')} onClose={() => setModal(null)} onConflict={reload}
          send={(body) => api<Order>(`/branches/${branchId}/orders/${order.id}/lines/${modal.lineDiscount.id}/discount`, { method: 'PUT', body: { version: order.version, ...body } })}
          onDone={(res) => { applyOrder(res); setModal(null) }} />
      )}
      {modal === 'details' && <DetailsModal branchId={branchId} order={order} onClose={() => setModal(null)} onConflict={reload} onDone={(res) => { applyOrder(res); setModal(null) }} />}
      {modal === 'bill' && (
        <IssueBillModal branchId={branchId} order={order} pending={pendingCount} onClose={() => setModal(null)} onConflict={reload}
          onDone={() => { setModal(null); setPayNext(can('payments.take')); reload() }} />
      )}
      {leaveAsk && (
        <Modal title="Items not sent" onClose={() => { setLeaveAsk(false); blocker.reset?.() }}>
          <p className="text-sm">{pendingCount} {pendingCount === 1 ? 'item' : 'items'} not sent to the kitchen.</p>
          <div className="mt-4 grid gap-2">
            <Button size="lg" disabled={kSending} onClick={() => void sendKitchen('normal').then((ok) => { setLeaveAsk(false); if (ok) blocker.proceed?.(); else blocker.reset?.() })}>Send now</Button>
            <Button size="lg" variant="secondary" disabled={kSending} onClick={() => { setLeaveAsk(false); blocker.proceed?.() }}>Leave unsent</Button>
          </div>
        </Modal>
      )}
      {modal === 'assign' && <AssignWaiterModal branchId={branchId} order={order} onClose={() => setModal(null)} onDone={(res) => { applyOrder(res); setModal(null); setKitchenNote(`Waiter set to ${res.assigned_user?.name ?? 'nobody'}.`) }} />}
      {modal === 'qrClose' && (
        <ConfirmModal title="Close QR session" confirmLabel="Close session" busy={qrClose.busy} error={qrClose.error}
          body="Guests at this table can no longer order or call staff from their phones. They need to scan the code again to start a new session."
          onClose={() => { setModal(null); setQrClose({ busy: false, error: null }) }}
          onConfirm={async () => {
            setQrClose({ busy: true, error: null })
            try {
              const r = await api<{ closed: number }>(`/branches/${branchId}/orders/${order.id}/qr-session/close`, { method: 'POST' })
              setModal(null); setQrClose({ busy: false, error: null })
              setKitchenNote(r.closed ? 'QR session closed.' : 'No open QR session on this table.')
            } catch (e) { setQrClose({ busy: false, error: e instanceof ApiError ? posErrorText(e) : 'Could not close the session.' }) }
          }} />
      )}
      {modal === 'hold' && <HoldModal branchId={branchId} order={order} onClose={() => setModal(null)} onConflict={onMoveConflict} onDone={(res) => { setOrder(res); setModal(null) }} />}
      {modal === 'transfer' && (
        <TransferModal branchId={branchId} order={order} onClose={() => setModal(null)} onConflict={onMoveConflict} onMerge={() => setModal('merge')}
          onDone={(res) => { setOrder(res); setModal(null); setKitchenNote(`Order moved to ${res.table?.code ?? 'the new table'}. Kitchen updated.`) }} />
      )}
      {modal === 'merge' && (
        <MergeModal branchId={branchId} order={order} onClose={() => setModal(null)} onConflict={onMoveConflict}
          onDone={(res, warnings) => {
            setOrder(res); setModal(null)
            setKitchenNote([`Merged.${res.table ? ` Kitchen tickets now show ${res.table.code}.` : ''}`, ...warnings.map((w) => w.message)].join(' '))
          }} />
      )}
      {modal === 'move' && (
        <MoveLinesModal branchId={branchId} order={order} onClose={() => setModal(null)} onConflict={onMoveConflict}
          onDone={(source, target) => { setOrder(source); setModal(null); setKitchenNote(`Items moved to #${target.order_number}.`) }} />
      )}
      {modal && typeof modal === 'object' && 'seat' in modal && (
        <SeatModal branchId={branchId} order={order} line={modal.seat} onClose={() => setModal(null)} onDone={(res) => { setOrder(res); setModal(null) }} />
      )}
      {modal === 'split' && (
        <SplitBillModal branchId={branchId} order={order} onClose={() => setModal(null)} onConflict={() => { setModal(null); setBanner('This order changed on another device. Check it and split again.'); reload() }}
          onDone={() => { setModal(null); setKitchenNote('Bill split. Pay each part below.'); reload() }} />
      )}
      {modal === 'unsplit' && (
        <UndoSplitModal branchId={branchId} order={order} onClose={() => setModal(null)} onConflict={() => { setModal(null); reload() }}
          onDone={() => { setModal(null); setKitchenNote('Split undone.'); reload() }} />
      )}
      {modal && typeof modal === 'object' && 'payPart' in modal && (
        <PayModal branchId={branchId} order={order} splitId={modal.payPart.id} canVoid={can('pos.payment.void')}
          onClose={() => { setModal(null); reload() }}
          onPaid={() => { setModal(null); reload() }} />
      )}
      {modal === 'pay' && order.bill && (
        <PayModal branchId={branchId} order={order} canVoid={can('pos.payment.void')}
          onClose={() => { setModal(null); reload() }} onTaken={reload} onPaid={() => navigate(`/pos${q}`)} />
      )}
    </div>
  )
}

function MenuItem({ label, online, disabled, onClick }: { label: string; online: boolean; disabled?: boolean; onClick: () => void }) {
  return (
    <button className="block w-full px-4 py-2.5 text-left hover:bg-slate-100 disabled:text-slate-400 disabled:hover:bg-transparent" disabled={!online || disabled}
      title={!online ? 'Needs a connection' : undefined} onClick={onClick}>{label}</button>
  )
}

function OrderSkeleton() {
  return (
    <div className="lg:grid lg:grid-cols-[1fr_24rem] lg:gap-4" aria-busy="true" role="status" aria-label="Loading order">
      <div className="grid grid-cols-2 gap-3 md:grid-cols-3">{Array.from({ length: 9 }, (_, i) => <div key={i} className="h-20 animate-pulse rounded-lg bg-slate-200" />)}</div>
      <div className="mt-4 space-y-3 rounded-lg border border-slate-200 bg-white p-3 lg:mt-0">{Array.from({ length: 6 }, (_, i) => <div key={i} className="h-6 animate-pulse rounded bg-slate-200" />)}</div>
    </div>
  )
}

function LineRow({ line, onTap }: { line: OrderLine; onTap?: () => void }) {
  const voided = !!line.voided_at
  const body = (
    <>
      <span className="min-w-0">
        <span className={voided ? 'text-slate-400 line-through' : ''}>{Number(line.quantity)} × {line.item_name}{line.variant_name !== 'Regular' && ` (${line.variant_name})`}</span>
        {!!line.components?.length && <ul className="text-xs text-slate-600">{line.components.map((c, i) => <li key={i} className="pl-2">· {c.name}{c.variant_name !== 'Regular' && ` (${c.variant_name})`}{cents(c.price_delta) > 0 && <span className="text-slate-500"> + {formatRs(c.price_delta)}</span>}</li>)}</ul>}
        {line.modifiers.length > 0 && <span className="block text-xs text-slate-500">{line.modifiers.map((m) => `+ ${m.option_name}`).join(', ')}</span>}
        {line.note && <span className="block text-xs italic text-slate-500">{line.note}</span>}
        {line.promotion && cents(line.promotion.discount) > 0 && <span className="block text-xs text-emerald-700">{line.promotion.name}: − {formatRs(line.promotion.discount)}</span>}
        {line.seat_no ? <span className="block text-xs text-slate-600">Seat {line.seat_no}</span> : null}
        <KitchenChip line={line} />
        {voided && <span className="block text-xs text-slate-500">Voided: {line.void_reason}</span>}
      </span>
      <span className="shrink-0 text-right tabular-nums">
        <span className={voided ? 'text-slate-400 line-through' : ''}>{formatRs(line.line_subtotal)}</span>
        {cents(line.discount_amount) > 0 && <span className="block text-xs text-amber-700">− {formatRs(line.discount_amount)}{line.discount?.type === 'percent' && ` (${Number(line.discount.value)}%)`}</span>}
      </span>
    </>
  )
  return (
    <li>
      {onTap ? <button className="flex w-full items-start justify-between gap-3 px-3 py-3 text-left text-sm hover:bg-slate-50" onClick={onTap}>{body}</button>
        : <div className="flex items-start justify-between gap-3 px-3 py-3 text-sm">{body}</div>}
    </li>
  )
}

const KITCHEN_CHIP: Record<string, [string, string]> = {
  pending: ['Not sent', 'border border-slate-300 text-slate-600'],
  sent: ['Sent', 'bg-blue-100 text-blue-800'],
  preparing: ['Cooking', 'bg-amber-100 text-amber-800'],
  ready: ['Ready', 'bg-green-100 font-bold text-green-800'],
  served: ['Served', 'bg-slate-100 text-slate-500'],
  cancelled: ['Cancelled', 'bg-red-100 text-red-700'],
}

function KitchenChip({ line }: { line: OrderLine }) {
  const s = line.kitchen_status
  const chip = s ? KITCHEN_CHIP[s] : undefined
  // Non-kitchen items have no station once sent: show nothing.
  if (!chip || (s !== 'pending' && !line.station_name) || (line.voided_at && s !== 'cancelled')) return null
  const label = s === 'sent' ? `Sent · ${line.station_name}` : chip[0]
  const at = line.kitchen_updated_at ? new Date(line.kitchen_updated_at).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }) : null
  return <span title={at ? `Updated ${at}` : undefined} className={`mt-1 inline-block rounded px-1.5 py-0.5 text-[11px] leading-none ${chip[1]}`}>{label}</span>
}

function Totals({ order, onEditDiscount, onRedeem }: { order: Order; onEditDiscount?: () => void; onRedeem?: () => void }) {
  const row = (label: ReactNode, value: string, extra?: ReactNode) => (
    <div className="flex justify-between gap-2"><dt>{label}{extra}</dt><dd className="tabular-nums">{value}</dd></div>
  )
  return (
    <div>
      <dl className="space-y-1 text-sm">
        {row('Subtotal', formatRs(order.subtotal))}
        {cents(order.discount_total) > 0 && row(<>Discount{order.discount?.reason && ` (${order.discount.reason})`}</>, `− ${formatRs(order.discount_total)}`,
          onEditDiscount && <button className="ml-2 text-xs underline" onClick={onEditDiscount}>edit</button>)}
        {order.loyalty && <div className="flex justify-between gap-2 pl-3 text-xs text-slate-500"><dt>incl. {order.loyalty.points} points{onRedeem && <button className="ml-2 underline" onClick={onRedeem}>edit</button>}</dt><dd className="tabular-nums">− {formatRs(order.loyalty.amount)}</dd></div>}
        {!order.loyalty && onRedeem && <div><button className="text-xs underline" onClick={onRedeem}>Redeem points</button></div>}
        {cents(order.delivery_fee) > 0 && row('Delivery fee', formatRs(order.delivery_fee ?? '0'))}
        {cents(order.service_charge_total) > 0 && row('Service charge', formatRs(order.service_charge_total))}
        {cents(order.tax_total) > 0 && row('Tax', formatRs(order.tax_total))}
        <div className="flex justify-between gap-2 pt-1 text-xl font-semibold"><dt>Total</dt><dd className="tabular-nums">{formatRs(order.grand_total)}</dd></div>
        {cents(order.paid_total) > 0 && row('Paid', formatRs(order.paid_total))}
      </dl>
      {order.totals_are_estimate && <p className="mt-1 text-xs text-slate-500">Tax and service charge are estimates until the bill is issued.</p>}
    </div>
  )
}

function MenuPane({ menu, loading, error, onRetry, onRefresh, onPick }: {
  menu: BranchMenu | null; loading: boolean; error: string | null; onRetry: () => void; onRefresh: () => void; onPick: (item: BranchMenuItem) => void
}) {
  const [categoryId, setCategoryId] = useState('')
  const [search, setSearch] = useState('')
  const categories = useMemo(() => (menu?.categories ?? [])
    .map((c) => ({ ...c, items: c.items.filter((i) => i.variants.some((v) => v.is_available)) }))
    .filter((c) => c.items.length), [menu])

  if (!menu) return <Status loading={loading} error={error} onRetry={onRetry} />
  if (!categories.length) return <p className="rounded-md border border-dashed border-slate-300 p-6 text-center text-sm text-slate-500">No items are available at this branch. Check the Branch menu.</p>

  const term = search.trim().toLowerCase()
  const items = categories
    .filter((c) => term || !categoryId || c.id === categoryId)
    .flatMap((c) => c.items)
    .filter((i) => !term || i.name.toLowerCase().includes(term))

  return (
    <div>
      <div className="mb-3 flex flex-wrap items-center gap-2">
        <div className="flex max-w-full gap-1 overflow-x-auto">
          {[{ id: '', name: 'All' }, ...categories].map((c) => (
            <button key={c.id} onClick={() => setCategoryId(c.id)} aria-pressed={categoryId === c.id}
              className={`whitespace-nowrap rounded-full px-4 py-2.5 text-sm ${categoryId === c.id ? 'bg-slate-900 text-white' : 'bg-white text-slate-700 hover:bg-slate-100'}`}>{c.name}</button>
          ))}
        </div>
        <div className="ml-auto flex items-center gap-2">
          <div className="w-48"><Input type="search" aria-label="Search menu" placeholder="Search" value={search} onChange={(e) => setSearch(e.target.value)} /></div>
          <Button variant="secondary" onClick={onRefresh} disabled={loading}>{loading ? 'Loading…' : 'Refresh menu'}</Button>
        </div>
      </div>
      {!items.length ? <p className="p-6 text-center text-sm text-slate-500">No items match “{search}”.</p> : (
        <ul className="grid grid-cols-2 gap-3 md:grid-cols-3 xl:grid-cols-4">
          {items.map((item) => {
            const prices = item.variants.filter((v) => v.is_available).map((v) => cents(v.price))
            const low = Math.min(...prices)
            const off = item.available_now === false
            return (
              <li key={item.id}>
                <button onClick={() => onPick(item)} disabled={off} aria-disabled={off}
                  className={`flex min-h-20 w-full flex-col justify-between rounded-lg border p-3 text-left ${off ? 'cursor-not-allowed border-dashed border-slate-200 bg-slate-100 text-slate-400' : 'border-slate-200 bg-white hover:bg-slate-50'}`}>
                  <span className="flex items-start gap-2">
                    {item.thumb_url && <img src={item.thumb_url} alt="" loading="lazy" width={40} height={40} className={`h-10 w-10 shrink-0 rounded object-cover ${off ? 'opacity-40' : ''}`} />}
                    <span className="line-clamp-2 font-medium">{item.name}</span>
                  </span>
                  {off ? <span className="text-xs font-medium">Not available now</span>
                    : <span className="text-sm tabular-nums text-slate-600">{prices.length > 1 ? 'from ' : ''}{formatRs(fromCents(low))}</span>}
                </button>
              </li>
            )
          })}
        </ul>
      )}
    </div>
  )
}

function AddItemModal({ item, onClose, onAdd }: { item: BranchMenuItem; onClose: () => void; onAdd: (l: Omit<TrayLine, 'tmp'>) => void }) {
  const sizes = item.variants.filter((v) => v.is_available)
  const groups = item.modifier_groups.map((g) => ({ ...g, options: g.options.filter((o) => o.is_active !== false) }))
  const [variantId, setVariantId] = useState(sizes[0]?.id ?? '')
  const [picked, setPicked] = useState<Record<string, string[]>>({})
  const [qty, setQty] = useState(1)
  const [note, setNote] = useState('')
  const [tried, setTried] = useState(false)
  const combos = item.kind === 'combo' ? (item.combo_groups ?? []) : []
  const [chosen, setChosen] = useState<Record<string, string[]>>(() => Object.fromEntries(combos.map((g) => [g.id, g.choices.filter((c) => c.is_default).slice(0, g.max_select).map((c) => c.item_variant_id)])))
  const pickChoice = (g: ComboGroup, vid: string) => setChosen((p) => {
    const cur = p[g.id] ?? []
    if (cur.includes(vid)) return { ...p, [g.id]: cur.filter((x) => x !== vid) }
    if (g.max_select === 1) return { ...p, [g.id]: [vid] }
    if (cur.length >= g.max_select) return p
    return { ...p, [g.id]: [...cur, vid] }
  })
  const comboUnmet = combos.filter((g) => (chosen[g.id]?.length ?? 0) < g.min_select)
  const comboPicks = combos.flatMap((g) => (chosen[g.id] ?? []).map((vid) => ({ g, c: g.choices.find((c) => c.item_variant_id === vid)! })))

  const variant = sizes.find((v) => v.id === variantId)
  const toggle = (g: ModifierGroup, optionId: string) => setPicked((p) => {
    const cur = p[g.id] ?? []
    if (cur.includes(optionId)) return { ...p, [g.id]: cur.filter((x) => x !== optionId) }
    if (g.max_select === 1) return { ...p, [g.id]: [optionId] }
    if (cur.length >= g.max_select) return p
    return { ...p, [g.id]: [...cur, optionId] }
  })
  const unmet = groups.filter((g) => (picked[g.id]?.length ?? 0) < g.min_select)
  const optionIds = groups.flatMap((g) => picked[g.id] ?? [])
  const options = groups.flatMap((g) => g.options).filter((o) => optionIds.includes(o.id))
  const unitCents = cents(variant?.price) + options.reduce((n, o) => n + cents(o.price_delta), 0)
    + comboPicks.reduce((n, p) => n + cents(p.c.price_delta), 0)

  const add = () => {
    setTried(true)
    if (!variant || unmet.length || comboUnmet.length) return
    onAdd({
      item_variant_id: variant.id, label: variant.name === 'Regular' && sizes.length === 1 ? item.name : `${item.name} (${variant.name})`,
      quantity: qty, modifier_option_ids: optionIds, modifierNames: options.map((o) => o.name), note, unitCents,
      ...(combos.length ? { components: comboPicks.map((p) => ({ group_id: p.g.id, item_variant_id: p.c.item_variant_id })), componentNames: comboPicks.map((p) => choiceLabel(p.c)) } : {}),
    })
  }

  return (
    <Modal title={item.name} onClose={onClose} wide>
      <div className="max-h-[65vh] space-y-5 overflow-y-auto pr-1">
        {sizes.length > 1 && (
          <fieldset>
            <legend className="mb-2 text-sm font-medium">Size</legend>
            <div className="flex flex-wrap gap-2">
              {sizes.map((v) => (
                <button key={v.id} aria-pressed={v.id === variantId} onClick={() => setVariantId(v.id)}
                  className={`rounded-md border px-4 py-3 text-sm ${v.id === variantId ? 'border-slate-900 bg-slate-900 text-white' : 'border-slate-300 bg-white hover:bg-slate-50'}`}>
                  {v.name} · {formatRs(v.price)}
                </button>
              ))}
            </div>
          </fieldset>
        )}
        {combos.map((g) => {
          const bad = tried && comboUnmet.includes(g)
          return (
            <fieldset key={g.id}>
              <legend className={`mb-1 text-sm font-medium ${bad ? 'text-red-700' : ''}`}>{g.name} <span className="font-normal text-slate-500">· {groupRule(g)}</span></legend>
              {bad && <p className="mb-1 text-xs text-red-700">Pick {g.min_select}</p>}
              <div className="flex flex-wrap gap-2">
                {g.choices.map((c) => {
                  const on = chosen[g.id]?.includes(c.item_variant_id) ?? false
                  return (
                    <button key={c.item_variant_id} aria-pressed={on} onClick={() => pickChoice(g, c.item_variant_id)}
                      className={`rounded-md border px-4 py-3 text-sm ${on ? 'border-slate-900 bg-slate-900 text-white' : 'border-slate-300 bg-white hover:bg-slate-50'}`}>
                      {choiceLabel(c)} <span className={on ? 'text-slate-300' : 'text-slate-500'}>{cents(c.price_delta) ? `+ ${formatRs(c.price_delta)}` : 'Included'}</span>
                    </button>
                  )
                })}
              </div>
            </fieldset>
          )
        })}
        {groups.map((g) => {
          const bad = tried && unmet.includes(g)
          return (
            <fieldset key={g.id}>
              <legend className={`mb-1 text-sm font-medium ${bad ? 'text-red-700' : ''}`}>{g.name} <span className="font-normal text-slate-500">· {groupRule(g)}</span></legend>
              {bad && <p className="mb-1 text-xs text-red-700">Pick {g.min_select}</p>}
              <div className="flex flex-wrap gap-2">
                {g.options.map((o) => {
                  const on = picked[g.id]?.includes(o.id) ?? false
                  return (
                    <button key={o.id} aria-pressed={on} onClick={() => toggle(g, o.id)}
                      className={`rounded-md border px-4 py-3 text-sm ${on ? 'border-slate-900 bg-slate-900 text-white' : 'border-slate-300 bg-white hover:bg-slate-50'}`}>
                      {o.name} <span className={on ? 'text-slate-300' : 'text-slate-500'}>{cents(o.price_delta) ? `+ ${formatRs(o.price_delta)}` : 'Free'}</span>
                    </button>
                  )
                })}
              </div>
            </fieldset>
          )
        })}
        <div className="flex items-center gap-2">
          <span className="text-sm font-medium">Quantity</span>
          <Button variant="secondary" size="lg" aria-label="Less" onClick={() => setQty((n) => Math.max(1, n - 1))}>−</Button>
          <input aria-label="Quantity" inputMode="numeric" className="w-16 rounded-md border border-slate-300 py-2.5 text-center" value={qty}
            onChange={(e) => setQty(Math.min(999, Math.max(1, Number(e.target.value.replace(/\D/g, '')) || 1)))} />
          <Button variant="secondary" size="lg" aria-label="More" onClick={() => setQty((n) => Math.min(999, n + 1))}>+</Button>
        </div>
        <Field label="Note (optional)"><Textarea rows={2} maxLength={255} placeholder="e.g. no onion" value={note} onChange={(e) => setNote(e.target.value)} /></Field>
      </div>
      <div className="mt-4 flex items-center justify-between gap-3 border-t border-slate-200 pt-4">
        <span className="text-sm tabular-nums">{qty} × {formatRs(fromCents(unitCents))} = <strong>{formatRs(fromCents(unitCents * qty))}</strong></span>
        <Button size="lg" onClick={add} disabled={tried && (unmet.length > 0 || comboUnmet.length > 0)}>Add to order</Button>
      </div>
    </Modal>
  )
}

function ReasonModal({ title, body, chips, confirmLabel, danger = false, forbidden, send, onDone, onClose, onConflict }: {
  title: string; body: ReactNode; chips: string[]; confirmLabel: string; danger?: boolean; forbidden?: string
  send: (reason: string) => Promise<unknown>; onDone: (res: unknown) => void; onClose: () => void; onConflict: () => void
}) {
  const [reason, setReason] = useState('')
  const { busy, error, fields, code, run } = usePosSubmit()
  useEffect(() => { if (code === 'order_version_conflict') onConflict() }, [code, onConflict])
  const submit = async (e: FormEvent) => {
    e.preventDefault()
    let res: unknown
    if (await run(async () => { res = await send(reason.trim()) }, { forbidden })) onDone(res)
  }
  return (
    <Modal title={title} onClose={onClose}>
      <form onSubmit={(e) => void submit(e)} className="space-y-4">
        {body}
        <ReasonField value={reason} onChange={setReason} chips={chips} error={fields.reason} />
        <FormError error={error} />
        <div className="flex justify-end gap-2">
          <Button variant="secondary" size="lg" onClick={onClose}>Back</Button>
          <Button type="submit" size="lg" variant={danger ? 'danger' : 'primary'} disabled={busy || reason.trim().length < 3}>{busy ? 'Saving…' : confirmLabel}</Button>
        </div>
      </form>
    </Modal>
  )
}

function DiscountModal({ title, current, baseCents, canApprove, send, onDone, onClose, onConflict }: {
  title: string; current: Discount; baseCents: number; canApprove: boolean
  send: (body: { type: 'percent' | 'fixed' | null; value?: string; reason?: string }) => Promise<unknown>
  onDone: (res: unknown) => void; onClose: () => void; onConflict: () => void
}) {
  const [type, setType] = useState<'percent' | 'fixed'>(current?.type ?? 'percent')
  const [value, setValue] = useState(current ? String(Number(current.value)) : '')
  const [reason, setReason] = useState(current?.reason ?? '')
  const { busy, error, fields, code, run } = usePosSubmit()
  useEffect(() => { if (code === 'order_version_conflict') onConflict() }, [code, onConflict])
  const forbidden = 'Discounts above 10% need a manager.'

  const preview = type === 'percent' ? Math.round((baseCents * Math.min(100, Number(value) || 0)) / 100) : Math.min(baseCents, cents(value))
  const overLimit = !canApprove && preview > baseCents * 0.1

  const save = async (e: FormEvent) => {
    e.preventDefault()
    let res: unknown
    if (await run(async () => { res = await send({ type, value: String(Number(value)), reason: reason.trim() }) }, { forbidden })) onDone(res)
  }
  const remove = async () => {
    let res: unknown
    if (await run(async () => { res = await send({ type: null }) }, { forbidden })) onDone(res)
  }

  return (
    <Modal title={title} onClose={onClose}>
      <form onSubmit={(e) => void save(e)} className="space-y-4">
        <div className="flex gap-1" role="group" aria-label="Discount type">
          {(['percent', 'fixed'] as const).map((t) => (
            <button type="button" key={t} aria-pressed={type === t} onClick={() => setType(t)}
              className={`flex-1 rounded-md border px-4 py-3 text-sm ${type === t ? 'border-slate-900 bg-slate-900 text-white' : 'border-slate-300 bg-white'}`}>{t === 'percent' ? '%' : 'Rs'}</button>
          ))}
        </div>
        <Field label={type === 'percent' ? 'Percent (0–100)' : 'Amount'} error={fields.value}>
          {type === 'percent'
            ? <Input inputMode="decimal" required pattern={String.raw`\d{1,3}(\.\d{1,2})?`} value={value} onChange={(e) => setValue(e.target.value)} />
            : <MoneyInput required value={value} onChange={(e) => setValue(e.target.value)} />}
        </Field>
        <ReasonField value={reason} onChange={setReason} chips={['Regular guest', 'Staff meal', 'Complaint']} error={fields.reason} />
        <div className="text-sm">
          <p>Discount: <strong className="tabular-nums">− {formatRs(fromCents(preview))}</strong></p>
          {overLimit && <p className="mt-1 text-amber-700">Above 10% needs a manager.</p>}
        </div>
        <FormError error={error} />
        <div className="flex flex-wrap justify-end gap-2">
          {current && <Button variant="secondary" size="lg" disabled={busy} onClick={() => void remove()}>Remove discount</Button>}
          <Button variant="secondary" size="lg" onClick={onClose}>Back</Button>
          <Button type="submit" size="lg" disabled={busy || !value || reason.trim().length < 3}>{busy ? 'Saving…' : 'Save discount'}</Button>
        </div>
      </form>
    </Modal>
  )
}

function DetailsModal({ branchId, order, onDone, onClose, onConflict }: { branchId: string; order: Order; onDone: (res: unknown) => void; onClose: () => void; onConflict: () => void }) {
  const dineIn = order.order_type === 'dine_in'
  const tables = useLoad(useCallback(() => (dineIn ? api<PosFloor[]>(`/branches/${branchId}/pos/tables`) : Promise.resolve([] as PosFloor[])), [branchId, dineIn]))
  const [tableId, setTableId] = useState(order.table?.id ?? '')
  const [guests, setGuests] = useState(order.guest_count ? String(order.guest_count) : '')
  const [name, setName] = useState(order.customer_name ?? '')
  const [phone, setPhone] = useState(order.customer_phone ?? '')
  const [note, setNote] = useState(order.note ?? '')
  const { busy, error, fields, code, run } = usePosSubmit()
  useEffect(() => { if (code === 'order_version_conflict' || code === 'table_unavailable') { onConflict(); tables.reload() } }, [code, onConflict, tables])

  const submit = async (e: FormEvent) => {
    e.preventDefault()
    const body: Record<string, unknown> = { version: order.version, note: note.trim() || null, customer_name: name.trim() || null, customer_phone: phone.trim() || null }
    if (dineIn) { body.table_id = tableId; body.guest_count = guests ? Number(guests) : null }
    let res: unknown
    if (await run(async () => { res = await api<Order>(`/branches/${branchId}/orders/${order.id}`, { method: 'PATCH', body }) })) onDone(res)
  }

  return (
    <Modal title="Edit details" onClose={onClose}>
      <form onSubmit={(e) => void submit(e)} className="space-y-4">
        {dineIn && (
          <>
            <Field label="Table" error={fields.table_id}>
              <select className="w-full rounded-md border border-slate-300 bg-white px-3 py-2.5 text-sm" value={tableId} onChange={(e) => setTableId(e.target.value)}>
                {order.table && <option value={order.table.id}>{order.table.code} (current)</option>}
                {(tables.data ?? []).map((f) => (
                  <optgroup key={f.id} label={f.name}>
                    {f.tables.filter((t) => t.status === 'available' && t.id !== order.table?.id).map((t) => <option key={t.id} value={t.id}>{t.code} · {t.seats} seats</option>)}
                  </optgroup>
                ))}
              </select>
            </Field>
            <Field label="Guests" error={fields.guest_count}><Input type="number" min={1} max={99} value={guests} onChange={(e) => setGuests(e.target.value)} /></Field>
          </>
        )}
        <Field label="Customer name" error={fields.customer_name}><Input maxLength={60} value={name} onChange={(e) => setName(e.target.value)} /></Field>
        <Field label="Phone" error={fields.customer_phone}><Input maxLength={20} inputMode="tel" value={phone} onChange={(e) => setPhone(e.target.value)} /></Field>
        <Field label="Note" error={fields.note}><Textarea rows={2} maxLength={255} value={note} onChange={(e) => setNote(e.target.value)} /></Field>
        <FormError error={error} />
        <div className="flex justify-end gap-2">
          <Button variant="secondary" size="lg" onClick={onClose}>Cancel</Button>
          <Button type="submit" size="lg" disabled={busy}>{busy ? 'Saving…' : 'Save'}</Button>
        </div>
      </form>
    </Modal>
  )
}

function IssueBillModal({ branchId, order, pending, onDone, onClose, onConflict }: { branchId: string; order: Order; pending: number; onDone: () => void; onClose: () => void; onConflict: () => void }) {
  const { busy, error, code, run } = usePosSubmit()
  useEffect(() => { if (code === 'order_version_conflict') onConflict() }, [code, onConflict])
  const issue = async () => {
    if (await run(() => api(`/branches/${branchId}/orders/${order.id}/bill`, { method: 'POST', body: { version: order.version } }))) onDone()
  }
  return (
    <ConfirmModal title="Issue bill" confirmLabel="Issue bill" busy={busy} error={error}
      body={`Issue bill for ${formatRs(order.grand_total)}${order.totals_are_estimate ? ' (estimate)' : ''}? Items can't be changed after this unless a manager reopens it.${pending > 0 ? ` ${pending} ${pending === 1 ? "item hasn't" : "items haven't"} gone to the kitchen. ${pending === 1 ? 'It' : 'They'} will be sent ${order.source === 'kiosk' ? 'to the kitchen when payment is taken' : 'now'}.` : ''}`}
      onConfirm={() => void issue()} onClose={onClose} />
  )
}

/** M10c c1: one line, tap to show the whole address. */
function DeliveryAddress({ address }: { address: string }) {
  const [open, setOpen] = useState(false)
  return (
    <button type="button" aria-expanded={open} onClick={() => setOpen((o) => !o)}
      className={`block max-w-full text-left text-sm text-slate-700 ${open ? 'whitespace-pre-line' : 'truncate'}`} title={open ? undefined : address}>
      📍 {address}
    </button>
  )
}

/** M10c c1: PATCH orders/{id}/assign (pos.order.assign). The server checks the waiter is active and in this branch. */
function AssignWaiterModal({ branchId, order, onClose, onDone }: { branchId: string; order: Order; onClose: () => void; onDone: (o: Order) => void }) {
  const waiters = useLoad(useCallback(() => loadWaiters(branchId), [branchId]))
  const [id, setId] = useState(order.assigned_user?.id ?? '')
  const { busy, error, fields, run } = usePosSubmit()
  const save = async () => {
    let res: Order | null = null
    const ok = await run(async () => { res = await api<Order>(`/branches/${branchId}/orders/${order.id}/assign`, { method: 'PATCH', body: { assigned_user_id: id || null, version: order.version } }) })
    if (ok && res) onDone(res)
  }
  return (
    <Modal title="Assign waiter" onClose={onClose}>
      <Status loading={waiters.loading} error={waiters.error} onRetry={waiters.reload} />
      {waiters.data && (
        <Field label="Waiter" error={fields.assigned_user_id}>
          <Select value={id} onChange={(e) => setId(e.target.value)}>
            <option value="">Nobody</option>
            {order.assigned_user && !waiters.data.some((w) => w.id === order.assigned_user?.id) && <option value={order.assigned_user.id}>{order.assigned_user.name}</option>}
            {waiters.data.map((w) => <option key={w.id} value={w.id}>{w.name}</option>)}
          </Select>
        </Field>
      )}
      <FormError error={error} />
      <div className="mt-4 flex justify-end gap-2">
        <Button variant="secondary" size="lg" onClick={onClose}>Cancel</Button>
        <Button size="lg" disabled={busy || !waiters.data || id === (order.assigned_user?.id ?? '')} onClick={() => void save()}>{busy ? 'Saving…' : 'Save'}</Button>
      </div>
    </Modal>
  )
}
