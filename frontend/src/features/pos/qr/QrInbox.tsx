import { useCallback, useEffect, useRef, useState } from 'react'
import { api, ApiError } from '../../../shared/api'
import { ruleMessage } from '../../../shared/rules'
import type { QrInboxItem, ServiceRequest } from '../../../shared/types'
import { Button, FormError, Modal, Textarea } from '../../../shared/ui'
import { formatRs } from '../../../shared/format'
import { minutesSince } from '../posShared'
import { useQrEvents } from '../../../shared/realtime'

/**
 * M10b §3: QR inbox (approve/reject) and service-request toasts in the POS top bar.
 * Live hints (qr.order.submitted / qr.request.created) trigger a refetch; polling is the fallback:
 * 15 s while the socket is down, 60 s safety net while it is up.
 */
const POLL_MS = 15_000
const LIVE_POLL_MS = 60_000
const CHIME_KEY = 'rms.qr.chime'
const REASONS = ['Item not available', 'Duplicate order', 'Not our table', 'Kitchen closed']

function usePoll<T>(load: () => Promise<T>, online: boolean, live = false) {
  const [data, setData] = useState<T | null>(null)
  const [error, setError] = useState<string | null>(null)
  const refresh = useCallback(() => load().then((d) => { setData(d); setError(null) }, (e: Error) => setError(e.message)), [load])
  useEffect(() => {
    if (!online) return
    void refresh()
    const t = setInterval(() => { if (document.visibilityState === 'visible') void refresh() }, live ? LIVE_POLL_MS : POLL_MS)
    return () => clearInterval(t)
  }, [refresh, online, live])
  return { data, error, refresh, setData }
}

function chime() {
  try {
    const ctx = new AudioContext()
    const o = ctx.createOscillator(), g = ctx.createGain()
    o.frequency.value = 880; g.gain.value = 0.08
    o.connect(g).connect(ctx.destination)
    o.start(); o.stop(ctx.currentTime + 0.25)
  } catch { /* no audio */ }
}

export default function QrInboxButton({ branchId, online, canApprove }: { branchId: string; online: boolean; canApprove: boolean }) {
  const load = useCallback(() => api<QrInboxItem[]>(`/branches/${branchId}/qr/inbox`), [branchId])
  const [live, setLive] = useState(false)
  const inbox = usePoll(load, online && canApprove, live)
  const [open, setOpen] = useState(false)
  const [toast, setToast] = useState<string | null>(null)
  const [sound, setSound] = useState(() => localStorage.getItem(CHIME_KEY) !== 'off')
  const seen = useRef<Set<string> | null>(null)
  const items = inbox.data ?? []

  useEffect(() => {
    if (!inbox.data) return
    const ids = new Set(inbox.data.map((q) => q.id))
    if (seen.current) {
      const fresh = inbox.data.filter((q) => !seen.current!.has(q.id))
      if (fresh.length) {
        const q = fresh[0]
        setToast(`New QR order · ${q.table_code ?? 'Table'} · ${q.lines.reduce((n, l) => n + l.quantity, 0)} items`)
        if (sound) chime()
      }
    }
    seen.current = ids
  }, [inbox.data, sound])
  useEffect(() => { if (!toast) return; const t = setTimeout(() => setToast(null), 6000); return () => clearTimeout(t) }, [toast])

  const refreshInbox = inbox.refresh
  useEffect(() => {
    const f = () => void refreshInbox()
    window.addEventListener(QR_ORDER_EVENT, f)
    return () => window.removeEventListener(QR_ORDER_EVENT, f)
  }, [refreshInbox])
  const drop = (id: string, message: string) => { inbox.setData((d) => (d ?? []).filter((q) => q.id !== id)); setToast(message); window.dispatchEvent(new Event(QR_ORDER_EVENT)) }

  return (
    <>
      {canApprove && (
        <button type="button" onClick={() => setOpen(true)} className="relative rounded-full border border-slate-300 px-3 py-1.5 text-sm font-medium" aria-label={`QR inbox, ${items.length} waiting`}>
          QR{items.length > 0 && <span className="ml-1.5 rounded-full bg-red-600 px-1.5 py-0.5 text-xs font-semibold text-white">{items.length}</span>}
        </button>
      )}
      <QrLive branchId={branchId} enabled={canApprove} onLive={setLive} />
      <ServiceRequestToasts branchId={branchId} online={online} enabled={canApprove} live={live} />
      {toast && (
        <div className="fixed right-4 bottom-4 z-30 flex items-center gap-3 rounded-lg bg-slate-900 px-4 py-3 text-sm text-white shadow-lg" role="status">
          {toast}
          {!open && toast.startsWith('New QR') && <button type="button" className="underline" onClick={() => { setOpen(true); setToast(null) }}>Open</button>}
        </div>
      )}
      {open && (
        <div className="fixed inset-0 z-20 flex justify-end bg-slate-900/40" onMouseDown={(e) => e.target === e.currentTarget && setOpen(false)}>
          <aside role="dialog" aria-modal="true" aria-label="QR inbox" className="flex h-full w-full flex-col bg-slate-50 shadow-xl md:w-[420px]">
            <header className="flex items-center justify-between gap-2 border-b border-slate-200 bg-white p-4">
              <h2 className="text-lg font-semibold">QR inbox</h2>
              <div className="flex items-center gap-3 text-sm">
                <span className="rounded-full bg-slate-100 px-2 py-0.5 text-xs text-slate-700">{!online ? 'Offline' : live ? 'Live' : 'Polling'}</span>
                <label className="flex items-center gap-1"><input type="checkbox" checked={sound} onChange={(e) => { setSound(e.target.checked); localStorage.setItem(CHIME_KEY, e.target.checked ? 'on' : 'off') }} />Chime</label>
                <button type="button" aria-label="Close" onClick={() => setOpen(false)} className="text-slate-500">✕</button>
              </div>
            </header>
            <div className="flex-1 space-y-3 overflow-y-auto p-4">
              {!online && <p className="rounded-md bg-amber-50 p-3 text-sm text-amber-900">QR inbox needs a connection.</p>}
              {inbox.error && <p className="rounded-md bg-red-50 p-3 text-sm text-red-800" role="alert">{inbox.error} <button className="underline" onClick={() => void inbox.refresh()}>Try again</button></p>}
              {!inbox.data && !inbox.error && online && [0, 1].map((i) => <div key={i} className="h-40 animate-pulse rounded-lg bg-slate-200" />)}
              {inbox.data && !items.length && <p className="rounded-md border border-dashed border-slate-300 p-6 text-center text-sm text-slate-500">No QR orders waiting.</p>}
              {items.map((q) => <InboxCard key={q.id} q={q} branchId={branchId} online={online} onDone={drop} />)}
            </div>
          </aside>
        </div>
      )}
    </>
  )
}

function InboxCard({ q, branchId, online, onDone }: { q: QrInboxItem; branchId: string; online: boolean; onDone: (id: string, message: string) => void }) {
  const [picked, setPicked] = useState<string[]>(() => q.lines.map((l) => l.id))
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [rejecting, setRejecting] = useState(false)
  const [now, setNow] = useState(() => Date.now())
  useEffect(() => { const t = setInterval(() => setNow(Date.now()), 30_000); return () => clearInterval(t) }, [])
  const age = minutesSince(q.created_at)
  const left = Math.max(0, Math.ceil((new Date(q.expires_at).getTime() - now) / 60_000))
  const table = q.table_code ?? 'Table'
  const all = picked.length === q.lines.length

  const decide = async (approve: boolean, reason?: string) => {
    setBusy(true)
    setError(null)
    try {
      await api(`/branches/${branchId}/qr-orders/${q.id}/${approve ? 'approve' : 'reject'}`, { method: 'POST', body: { ...(all ? {} : { line_ids: picked }), ...(reason ? { reason } : {}) } })
      if (approve && !all) onDone(q.id, `Sent to kitchen · ${table} (${picked.length} of ${q.lines.length})`)
      else onDone(q.id, approve ? `Sent to kitchen · ${table}` : `Rejected · ${table}`)
      return true
    } catch (e) {
      if (e instanceof ApiError && ['qr_lines_already_handled', 'qr_order_expired', 'qr_order_not_found', 'qr_session_closed'].includes(e.code)) { onDone(q.id, ruleMessage(e)); return true }
      setError(e instanceof ApiError ? ruleMessage(e) : 'Something went wrong.')
      return false
    } finally { setBusy(false) }
  }

  return (
    <article className={`rounded-lg border bg-white p-4 shadow-sm ${left === 0 ? 'opacity-60' : ''}`}>
      <div className="flex items-baseline justify-between gap-2">
        <h3 className="text-lg font-semibold">{table}</h3>
        <span className={`text-sm font-medium ${age > 20 ? 'text-red-700' : age > 10 ? 'text-amber-700' : 'text-slate-600'}`}>{age} min · {left === 0 ? 'Timed out' : `Expires in ${left} min`}</span>
      </div>
      <p className="text-xs text-slate-500">QR order</p>
      <ul className="mt-2 divide-y divide-slate-100">
        {q.lines.map((l) => (
          <li key={l.id} className="flex items-start gap-2 py-2">
            {q.lines.length > 1 && <input type="checkbox" className="mt-1 h-5 w-5" aria-label={`Include ${l.item_name}`} checked={picked.includes(l.id)} onChange={(e) => setPicked((p) => (e.target.checked ? [...p, l.id] : p.filter((x) => x !== l.id)))} />}
            <div className="min-w-0 flex-1 text-sm">
              <p className="font-medium">{l.quantity} × {l.item_name}{l.variant_name ? ` · ${l.variant_name}` : ''}</p>
              {!!l.components?.length && <p className="text-slate-600">{l.components.join(', ')}</p>}
              {l.modifiers.length > 0 && <p className="text-slate-600">{l.modifiers.join(', ')}</p>}
              {l.note && <p className="border-l-2 border-slate-300 pl-2 italic text-slate-600">{l.note}</p>}
            </div>
            <span className="text-sm tabular-nums">{formatRs(l.line_subtotal)}</span>
          </li>
        ))}
      </ul>
      <p className="mt-1 text-right text-sm font-semibold tabular-nums">Total {formatRs(q.total)}</p>
      <FormError error={error} />
      <div className="mt-3 flex gap-2">
        <Button size="lg" className="min-h-14 flex-1" disabled={busy || !online || !picked.length || left === 0} onClick={() => void decide(true)}>
          {all ? 'Approve all' : `Approve ${picked.length} of ${q.lines.length}`}
        </Button>
        <Button size="lg" variant="secondary" className="min-h-14" disabled={busy || !online || !picked.length} onClick={() => setRejecting(true)}>Reject…</Button>
      </div>
      {rejecting && <RejectModal busy={busy} onClose={() => setRejecting(false)} onReject={async (reason) => { if (await decide(false, reason)) setRejecting(false) }} />}
    </article>
  )
}

export function RejectModal({ busy, onClose, onReject }: { busy: boolean; onClose: () => void; onReject: (reason: string) => void }) {
  const [chip, setChip] = useState(REASONS[0])
  const [text, setText] = useState('')
  const reason = (text.trim() ? `${chip}: ${text.trim()}` : chip).slice(0, 200)
  return (
    <Modal title="Reject QR order" onClose={onClose}>
      <p className="mb-2 text-sm text-slate-700">The table sees this reason.</p>
      <div className="mb-3 flex flex-wrap gap-2">
        {REASONS.map((r) => (
          <button key={r} type="button" onClick={() => setChip(r)} aria-pressed={chip === r}
            className={`rounded-full border px-3 py-2 text-sm ${chip === r ? 'border-slate-900 bg-slate-900 text-white' : 'border-slate-300'}`}>{r}</button>
        ))}
      </div>
      <Textarea aria-label="More detail (optional)" placeholder="More detail (optional)" maxLength={150} value={text} onChange={(e) => setText(e.target.value)} />
      <div className="mt-4 flex justify-end gap-2">
        <Button variant="secondary" onClick={onClose}>Cancel</Button>
        <Button variant="danger" disabled={busy} onClick={() => onReject(reason)}>{busy ? 'Saving…' : 'Reject'}</Button>
      </div>
    </Modal>
  )
}

/**
 * M10b §3.2: "Waiting approval" group on the order screen: this order's QR lines not yet approved.
 * Same cards as the inbox; approving or rejecting reloads the order.
 */
export function QrWaitingGroup({ branchId, orderId, online, onChanged }: { branchId: string; orderId: string; online: boolean; onChanged: () => void }) {
  const load = useCallback(() => api<QrInboxItem[]>(`/branches/${branchId}/qr/inbox`), [branchId])
  const inbox = usePoll(load, online)
  const refresh = inbox.refresh
  useEffect(() => {
    const f = () => void refresh()
    window.addEventListener(QR_ORDER_EVENT, f)
    return () => window.removeEventListener(QR_ORDER_EVENT, f)
  }, [refresh])
  const mine = (inbox.data ?? []).filter((q) => q.order_id === orderId)
  if (!mine.length) return null
  return (
    <section aria-label="Waiting approval" className="border-b border-violet-200 bg-violet-50 p-3">
      <h3 className="mb-2 text-sm font-semibold text-violet-900">Waiting approval ({mine.reduce((n, q) => n + q.lines.length, 0)})</h3>
      <div className="space-y-2">
        {mine.map((q) => <InboxCard key={q.id} q={q} branchId={branchId} online={online} onDone={(id) => { inbox.setData((d) => (d ?? []).filter((x) => x.id !== id)); onChanged(); window.dispatchEvent(new Event(QR_ORDER_EVENT)) }} />)}
      </div>
    </section>
  )
}

const REQ_EVENT = 'rms:qr-request'
/** "QR orders changed": a live hint or an approve/reject anywhere. Inbox badge and order-screen group both refetch. */
export const QR_ORDER_EVENT = 'rms:qr-order'

/** One subscription for the top bar; fans hints out as window events. */
function QrLive({ branchId, enabled, onLive }: { branchId: string; enabled: boolean; onLive: (live: boolean) => void }) {
  const live = useQrEvents(enabled ? branchId : '', (name) => {
    window.dispatchEvent(new Event(name === 'qr.order.submitted' ? QR_ORDER_EVENT : REQ_EVENT))
  })
  useEffect(() => { onLive(live) }, [live, onLive])
  return null
}

/** §3.1: sticky toasts for open waiter/bill requests, max 3 shown. */
function ServiceRequestToasts({ branchId, online, enabled, live }: { branchId: string; online: boolean; enabled: boolean; live: boolean }) {
  const load = useCallback(() => api<ServiceRequest[]>(`/branches/${branchId}/qr/requests`), [branchId])
  const reqs = usePoll(load, online && enabled, live)
  const refreshReqs = reqs.refresh
  useEffect(() => {
    const f = () => void refreshReqs()
    window.addEventListener(REQ_EVENT, f)
    return () => window.removeEventListener(REQ_EVENT, f)
  }, [refreshReqs])
  const [note, setNote] = useState<string | null>(null)
  const [showAll, setShowAll] = useState(false)
  useEffect(() => { if (!note) return; const t = setTimeout(() => setNote(null), 4000); return () => clearTimeout(t) }, [note])
  const open = (reqs.data ?? []).filter((r) => r.status === 'open')
  const shown = showAll ? open : open.slice(0, 3)

  const act = async (r: ServiceRequest, action: 'acknowledge' | 'dismiss') => {
    try {
      await api(`/branches/${branchId}/qr/requests/${r.id}/${action}`, { method: 'POST' })
    } catch (e) {
      if (e instanceof ApiError) setNote(ruleMessage(e))
    }
    reqs.setData((d) => (d ?? []).filter((x) => x.id !== r.id))
  }

  if (!enabled || (!open.length && !note)) return null
  return (
    <div className="fixed top-16 right-4 z-30 w-80 space-y-2" aria-live="polite">
      {shown.map((r) => (
        <div key={r.id} className="rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm shadow-md">
          <p className="font-medium">{r.type === 'bill' ? '🧾' : '🔔'} {r.table_code ?? 'A table'} {r.type === 'bill' ? 'asks for the bill' : 'calls a waiter'}</p>
          <p className="text-xs text-slate-600">{minutesSince(r.created_at)} min ago</p>
          <div className="mt-2 flex gap-2">
            <Button onClick={() => void act(r, 'acknowledge')}>On my way</Button>
            <Button variant="secondary" onClick={() => void act(r, 'dismiss')}>Dismiss</Button>
          </div>
        </div>
      ))}
      {!showAll && open.length > 3 && <button type="button" className="w-full rounded-lg bg-white p-2 text-sm underline shadow" onClick={() => setShowAll(true)}>+{open.length - 3} more</button>}
      {note && <p className="rounded-lg bg-slate-900 p-3 text-sm text-white">{note}</p>}
    </div>
  )
}
