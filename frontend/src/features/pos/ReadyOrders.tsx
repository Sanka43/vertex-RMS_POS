import { useCallback, useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { apiPage } from '../../shared/api'
import type { Order } from '../../shared/types'
import { Modal, Toggle } from '../../shared/ui'
import { useAuth } from '../../shared/use-auth'
import { useFohChannel, type OrderReadyEvent } from '../../shared/realtime'

/**
 * M10d d2 (docs/m10d-spec.md d2.5, d2.6): "Ready" badge in the POS header, a "Ready to serve" list seeded
 * from `?kitchen_status=ready`, and a toast on `order.ready`. Refetches on each event, on socket
 * reconnect, on opening the list and every 60 s (serving sends no event, so that is how served orders drop out).
 */
const ALL_KEY = 'rms.ready.all'
const SOUND_KEY = 'rms.ready.sound'
const POLL_MS = 60_000

function chime() {
  try {
    const ctx = new AudioContext()
    const o = ctx.createOscillator(), g = ctx.createGain()
    o.frequency.value = 660; g.gain.value = 0.08
    o.connect(g).connect(ctx.destination)
    o.start(); o.stop(ctx.currentTime + 0.25)
  } catch { /* no audio */ }
}

type Toast = { text: string; orderId: string; mine: boolean }

export default function ReadyButton({ branchId, online, allByDefault }: { branchId: string; online: boolean; allByDefault: boolean }) {
  const { me } = useAuth()
  const myId = me?.user.id
  const [orders, setOrders] = useState<Order[]>([])
  const [open, setOpen] = useState(false)
  const [toast, setToast] = useState<Toast | null>(null)
  const [showAll, setShowAll] = useState(() => { const v = localStorage.getItem(ALL_KEY); return v === null ? allByDefault : v === 'on' })
  const [sound, setSound] = useState(() => localStorage.getItem(SOUND_KEY) === 'on')

  const refresh = useCallback(() => {
    apiPage<Order>(`/branches/${branchId}/orders`, { query: { kitchen_status: 'ready', per_page: 50 } })
      .then(({ items }) => setOrders(items), () => { /* keep the last list */ })
  }, [branchId])

  useEffect(() => {
    if (!online) return
    refresh()
    const t = setInterval(() => { if (document.visibilityState === 'visible') refresh() }, POLL_MS)
    return () => clearInterval(t)
  }, [online, refresh])

  const onReady = (e: OrderReadyEvent) => {
    refresh()
    const mine = !!myId && e.assigned_user_id === myId
    if (!mine && !showAll) return
    const where = [e.table_label, e.station_name].filter(Boolean).join(', ')
    setToast({ text: `Order #${e.order_number} ready${where ? ` (${where})` : ''}`, orderId: e.order_id, mine })
    if (sound) chime()
  }
  useFohChannel(branchId, onReady, refresh)
  useEffect(() => { if (!toast) return; const t = setTimeout(() => setToast(null), 8000); return () => clearTimeout(t) }, [toast])

  const visible = showAll ? orders : orders.filter((o) => o.assigned_user?.id === myId)
  const setAll = (v: boolean) => { setShowAll(v); localStorage.setItem(ALL_KEY, v ? 'on' : 'off') }
  const setSnd = (v: boolean) => { setSound(v); localStorage.setItem(SOUND_KEY, v ? 'on' : 'off') }

  return (
    <>
      <button type="button" onClick={() => { refresh(); setOpen(true) }} className="relative rounded-full border border-slate-300 px-3 py-1.5 text-sm font-medium" aria-label={`Ready to serve, ${visible.length} orders`}>
        Ready{visible.length > 0 && <span className="ml-1.5 rounded-full bg-emerald-600 px-1.5 py-0.5 text-xs font-semibold text-white">{visible.length}</span>}
      </button>
      {toast && (
        <div role="status" aria-live="polite" className={`fixed bottom-4 right-4 z-50 flex items-center gap-3 rounded-lg px-4 py-3 text-sm shadow-lg ${toast.mine ? 'bg-emerald-700 text-white ring-2 ring-emerald-300' : 'bg-slate-900 text-white'}`}>
          <Link to={`/pos/orders/${toast.orderId}?branch=${branchId}`} onClick={() => setToast(null)} className="font-medium underline">{toast.text}</Link>
          {toast.mine && <span className="rounded bg-white/20 px-1.5 py-0.5 text-xs">Yours</span>}
          <button type="button" aria-label="Dismiss" onClick={() => setToast(null)} className="text-white/80">✕</button>
        </div>
      )}
      {open && (
        <Modal title="Ready to serve" onClose={() => setOpen(false)}>
          <div className="mb-3 flex flex-wrap gap-4">
            <Toggle checked={showAll} onChange={setAll} label="All ready orders" />
            <Toggle checked={sound} onChange={setSnd} label="Sound" />
          </div>
          {visible.length === 0 ? <p className="text-sm text-slate-500">{showAll ? 'Nothing is waiting to be served.' : 'None of your orders are ready. Turn on "All ready orders" to see the rest.'}</p> : (
            <ul className="divide-y divide-slate-200">
              {visible.map((o) => (
                <li key={o.id}>
                  <Link to={`/pos/orders/${o.id}?branch=${branchId}`} onClick={() => setOpen(false)} className="flex items-center justify-between gap-3 py-2 hover:bg-slate-50">
                    <span className="font-medium">#{o.order_number}</span>
                    <span className="text-sm text-slate-600">{o.table?.code ?? o.order_type.replace('_', ' ')}</span>
                    <span className="text-sm text-slate-500">{o.assigned_user?.id === myId ? 'Yours' : o.assigned_user?.name ?? 'Unassigned'}</span>
                  </Link>
                </li>
              ))}
            </ul>
          )}
        </Modal>
      )}
    </>
  )
}
