import { useCallback, useEffect, useState } from 'react'
import { Link, Navigate, useNavigate, useParams, useSearchParams } from 'react-router-dom'
import { api, ApiError, apiPage } from '../../shared/api'
import { useLoad } from '../../shared/hooks'
import { useKitchenChannel, type KitchenEventName } from '../../shared/realtime'
import { ruleMessage } from '../../shared/rules'
import type { KitchenItemStatus, KitchenSettings, KitchenStation, KitchenTicket, KitchenTicketItem } from '../../shared/types'
import { useAuth } from '../../shared/use-auth'
import CompletedDrawer from './CompletedDrawer'
import ConnectionPill from './ConnectionPill'
import KdsLayout from './KdsLayout'
import TicketCard from './TicketCard'
import { printKots } from './kot'
import { ACTIVE, beep, deriveStatus, isNewer, ITEM_WORD, MUTE_KEY, nextStatus, prevStatus, saveChoice, sortTickets, unlockAudio } from './kdsShared'

const DEFAULT_SETTINGS: KitchenSettings = { warn_minutes: 10, late_minutes: 20, recall_minutes: 30 }
type Toast = { id: number; text: string; undo?: () => void }

/** /kds/:stationId?branch= — the dark ticket board (m5-ui §2.2–§3). */
export default function TicketBoard() {
  const { stationId = 'all' } = useParams()
  const [params] = useSearchParams()
  const navigate = useNavigate()
  const { branchesFor } = useAuth()
  const branchId = params.get('branch') ?? ''
  const branch = branchesFor('kds.view').find((b) => b.id === branchId)
  const canUpdate = branchesFor('kds.update').some((b) => b.id === branchId)
  const canSend = branchesFor('kds.send').some((b) => b.id === branchId)
  const [showHeld, setShowHeld] = useState(true)
  const filter = stationId === 'all' ? undefined : stationId

  const [offset, setOffset] = useState(0)
  const [now, setNow] = useState(() => Date.now())
  const [tickets, setTickets] = useState<KitchenTicket[]>([])
  const [busy, setBusy] = useState<Set<string>>(() => new Set())
  const [leaving, setLeaving] = useState<Set<string>>(() => new Set())
  const [flash, setFlash] = useState<Record<string, number>>({})
  const [highlight, setHighlight] = useState<Record<string, number>>({})
  const [pinned, setPinned] = useState<{ id: string; index: number; until: number } | null>(null)
  const [toast, setToast] = useState<Toast | null>(null)
  const [drawer, setDrawer] = useState(false)
  const [muted, setMuted] = useState(() => localStorage.getItem(MUTE_KEY) === '1')
  const [soundReady, setSoundReady] = useState(false)
  const [announce, setAnnounce] = useState('')

  const stations = useLoad(useCallback(() => (branchId ? api<KitchenStation[]>(`/branches/${branchId}/kitchen/stations`, { query: { include_archived: 1 } }) : Promise.resolve([])), [branchId]))
  const station = stations.data?.find((s) => s.id === stationId)
  const settings = station?.settings ?? stations.data?.[0]?.settings ?? DEFAULT_SETTINGS

  const channel = useKitchenChannel(branchId, {
    onEvent: (name, payload) => onEvent(name, payload),
    onPoll: (list) => { for (const t of list) upsert(t) },
    onResync: () => board.reload(),
  }, { stationId: filter })
  const { markServerTime } = channel

  const board = useLoad(useCallback(async () => {
    // M10c c4: held tickets are not in the active list; load them alongside (a failure there keeps the board working).
    const [res, held] = await Promise.all([
      apiPage<KitchenTicket>(`/branches/${branchId}/kitchen/tickets`, { query: { station_id: filter } }),
      apiPage<KitchenTicket>(`/branches/${branchId}/kitchen/tickets`, { query: { station_id: filter, status: 'held' } }).then((r) => r.items).catch(() => [] as KitchenTicket[]),
    ])
    const serverTime = (res.meta as unknown as { server_time?: string }).server_time
    markServerTime(serverTime)
    if (serverTime) setOffset(new Date(serverTime).getTime() - Date.now())
    return [...res.items.filter((t) => !held.some((h) => h.id === t.id)), ...held]
  }, [branchId, filter, markServerTime]))
  const [seen, setSeen] = useState(board.data)
  if (board.data !== seen) { setSeen(board.data); setTickets(board.data ?? []) }

  useEffect(() => { const id = window.setInterval(() => setNow(Date.now()), 1000); return () => window.clearInterval(id) }, [])
  useEffect(() => { if (!toast) return; const id = window.setTimeout(() => setToast(null), toast.undo ? 5000 : 4000); return () => window.clearTimeout(id) }, [toast])

  const showToast = (text: string, undo?: () => void) => setToast({ id: Date.now(), text, undo })
  const mark = (set: typeof setFlash, id: string, ms: number) => set((m) => ({ ...m, [id]: Date.now() + ms }))

  /** Replace or insert a ticket; completed ones fade out (D16). Events/polls apply only if newer; responses force. */
  function upsert(t: KitchenTicket, force = false) {
    if (filter && t.station_id !== filter) return
    if (t.status === 'completed' || (!ACTIVE.includes(t.status) && t.status !== 'cancelled' && t.status !== 'held')) {
      setLeaving((s) => new Set(s).add(t.id))
      window.setTimeout(() => {
        setTickets((list) => list.filter((x) => x.id !== t.id))
        setLeaving((s) => { const n = new Set(s); n.delete(t.id); return n })
      }, 200)
      setTickets((list) => list.map((x) => (x.id === t.id ? t : x)))
      return
    }
    setTickets((list) => {
      const held = list.find((x) => x.id === t.id)
      if (!held) return [...list, t]
      if (!force && !isNewer(t.updated_at, held.updated_at)) return list
      return list.map((x) => (x.id === t.id ? t : x))
    })
  }

  function onEvent(name: KitchenEventName, p: Record<string, unknown>) {
    if (name === 'kitchen.station.updated') { stations.reload(); return }
    if (name === 'kitchen.ticket.held') { const id = p.id as string; if (!filter || p.station_id === undefined || p.station_id === filter) void refetch(id); return }
    if (name === 'kitchen.ticket.fired') {
      const id = p.id as string
      if (filter && p.station_id !== undefined && p.station_id !== filter) return
      void refetch(id)
      mark(setHighlight, id, 2000)
      setAnnounce('Held ticket fired')
      if (!muted && soundReady) beep()
      return
    }
    if (name === 'kitchen.ticket.created') {
      const t = p as unknown as KitchenTicket
      if (filter && t.station_id !== filter) return
      upsert(t)
      mark(setHighlight, t.id, 2000)
      setAnnounce(`New ticket ${t.ticket_number}`)
      if (!muted && soundReady) beep()
      return
    }
    if (name === 'kitchen.ticket.updated') {
      const id = p.id as string
      const held = tickets.find((x) => x.id === id)
      if (!held) { if (!filter || p.station_id === filter) refetch(id); return }
      if (!isNewer(p.updated_at as string, held.updated_at)) return
      upsert({ ...held, status: p.status as KitchenTicket['status'], priority: p.priority as KitchenTicket['priority'], completed_at: (p.completed_at as string | null) ?? null, updated_at: p.updated_at as string })
      return
    }
    if (name === 'kitchen.item.updated') {
      const held = tickets.find((x) => x.id === p.ticket_id)
      if (!held) { if (!filter || p.station_id === filter) refetch(p.ticket_id as string); return }
      if (!isNewer(p.updated_at as string, held.updated_at)) return
      const items = held.items.map((i) => (i.id === p.id ? { ...i, status: p.status as KitchenItemStatus } : i))
      const next = { ...held, items, updated_at: p.updated_at as string }
      upsert({ ...next, status: deriveStatus(next) })
    }
  }

  async function refetch(id: string, flashIt = false) {
    try {
      upsert(await api<KitchenTicket>(`/branches/${branchId}/kitchen/tickets/${id}`), true)
      if (flashIt) mark(setFlash, id, 1000)
    } catch { /* the next poll or event catches up */ }
  }

  function errorText(e: unknown) {
    if (!(e instanceof ApiError)) return "Couldn't reach the server. Try again."
    if (e.status === 403) return "You don't have permission to do this at this branch."
    if (e.status === 0 || e.status >= 500) return "Couldn't reach the server. Try again."
    if (e.code === 'recall_window_expired') return `Too late to recall. Items can be recalled for ${settings.recall_minutes} minutes.`
    return ruleMessage(e)
  }

  /** Runs a ticket write: response replaces the card; 409/transition errors refetch it. */
  async function act(ticketId: string, call: () => Promise<KitchenTicket>, opts: { itemId?: string; rollback?: KitchenTicket } = {}) {
    if (opts.itemId) setBusy((s) => new Set(s).add(opts.itemId!))
    try {
      upsert(await call(), true)
      return true
    } catch (e) {
      if (opts.rollback) upsert(opts.rollback, true)
      showToast(errorText(e))
      if (e instanceof ApiError && (['kitchen_status_conflict', 'invalid_kitchen_transition', 'ticket_not_held', 'ticket_not_holdable'].includes(e.code))) void refetch(ticketId, true)
      return false
    } finally {
      if (opts.itemId) setBusy((s) => { const n = new Set(s); n.delete(opts.itemId!); return n })
    }
  }

  const base = `/branches/${branchId}/kitchen`
  const recallItem = (t: KitchenTicket, it: KitchenTicketItem, from: KitchenItemStatus) =>
    act(t.id, () => api<KitchenTicket>(`${base}/ticket-items/${it.id}/recall`, { method: 'POST', body: { from_status: from } }), { itemId: it.id })

  async function bumpItem(t: KitchenTicket, it: KitchenTicketItem) {
    const to = nextStatus(it.status)
    if (!to) return
    const optimistic = { ...t, items: t.items.map((i) => (i.id === it.id ? { ...i, status: to } : i)) }
    setTickets((list) => list.map((x) => (x.id === t.id ? { ...optimistic, status: deriveStatus(optimistic) } : x)))
    const ok = await act(t.id, () => api<KitchenTicket>(`${base}/ticket-items/${it.id}/bump`, { method: 'POST', body: { from_status: it.status } }), { itemId: it.id, rollback: t })
    if (ok) showToast(`Bumped ${it.item_name} → ${ITEM_WORD[to]}`, () => void recallItem(t, it, to))
  }

  async function bumpTicket(t: KitchenTicket) {
    const ok = await act(t.id, () => api<KitchenTicket>(`${base}/tickets/${t.id}/bump`, { method: 'POST', body: {} }))
    if (ok) showToast(`Bumped #${t.ticket_number}`, () => void act(t.id, () => api<KitchenTicket>(`${base}/tickets/${t.id}/recall`, { method: 'POST', body: {} })))
  }

  const recallTicket = (t: KitchenTicket) => act(t.id, () => api<KitchenTicket>(`${base}/tickets/${t.id}/recall`, { method: 'POST', body: {} }))
  const toggleRush = (t: KitchenTicket) => act(t.id, () => api<KitchenTicket>(`${base}/tickets/${t.id}/priority`, { method: 'PATCH', body: { priority: t.priority === 'rush' ? 'normal' : 'rush' } }))
  const holdTicket = (t: KitchenTicket) => act(t.id, () => api<KitchenTicket>(`${base}/tickets/${t.id}/hold`, { method: 'POST', body: {} }))
  const fireTicket = async (t: KitchenTicket) => { if (await act(t.id, () => api<KitchenTicket>(`${base}/tickets/${t.id}/fire`, { method: 'POST', body: {} }))) showToast(`Fired #${t.ticket_number}`) }
  const printTicket = async (t: KitchenTicket) => { const [done] = await printKots(branchId, branch?.name ?? '', [t]); if (done) upsert(done, true) }
  const touch = (id: string, index: number) => setPinned({ id, index, until: Date.now() + 3000 })

  if (!branch) return <Navigate to="/kds?pick=1" replace />
  const changeStation = () => { saveChoice(null); navigate(`/kds?branch=${branchId}&pick=1`) }

  // Don't move a card the cook touched in the last 3 s (§2.4).
  const heldList = tickets.filter((t) => t.status === 'held').sort((a, b) => (a.held_at ?? a.received_at).localeCompare(b.held_at ?? b.received_at))
  const sorted = tickets.filter((t) => t.status !== 'held').sort(sortTickets)
  let shown = sorted
  if (pinned && now < pinned.until && sorted.some((t) => t.id === pinned.id)) {
    const card = sorted.find((t) => t.id === pinned.id)!
    shown = sorted.filter((t) => t.id !== pinned.id)
    shown.splice(Math.min(pinned.index, shown.length), 0, card)
  }
  const counts = { new: 0, in_progress: 0, ready: 0 } as Record<string, number>
  for (const t of tickets) if (t.status in counts) counts[t.status]++
  const title = stationId === 'all' ? 'All stations' : station?.name ?? 'Kitchen'
  const serverNow = now + offset
  const forbidden = board.status === 403

  return (
    <KdsLayout title={title} subtitle={branch.name} muted={muted}
      onToggleMute={() => { const m = !muted; setMuted(m); localStorage.setItem(MUTE_KEY, m ? '1' : '0') }}
      centre={<span>{heldList.length ? `Held ${heldList.length} · ` : ''}New {counts.new} · Cooking {counts.in_progress} · Ready {counts.ready}</span>}
      right={<>
        {!canUpdate && <span className="rounded-full bg-slate-700 px-3 py-1.5 text-sm">View only</span>}
        {!soundReady && !muted && <span className="rounded-full border border-slate-600 px-3 py-1.5 text-sm">Tap to enable sound</span>}
        <ConnectionPill dark mode={channel.mode} denied={channel.denied} lastUpdate={channel.lastUpdate} />
        <button type="button" onClick={() => setDrawer(true)} className="rounded-md border border-slate-600 px-3 py-1.5 text-sm hover:bg-slate-800">Completed</button>
        <button type="button" onClick={changeStation} className="rounded-md border border-slate-600 px-3 py-1.5 text-sm hover:bg-slate-800">Change station</button>
      </>}>
      <div onPointerDown={() => { if (!soundReady) { unlockAudio(); setSoundReady(true) } }} className="min-h-[70vh]">
        <p className="sr-only" aria-live="polite">{announce}</p>
        {channel.mode === 'offline' && <p className="mb-4 rounded-md bg-red-800 p-3 text-xl font-semibold" role="alert">Can't reach the server. Tickets may be out of date.</p>}
        {forbidden ? (
          <div className="py-24 text-center">
            <p className="text-3xl">You don't have access to this branch's kitchen.</p>
            <button type="button" onClick={changeStation} className="mt-6 min-h-14 rounded-lg bg-slate-100 px-6 text-xl font-semibold text-slate-900">Change station</button>
          </div>
        ) : board.loading && !board.data ? (
          <div className="flex flex-wrap gap-4" aria-busy="true" aria-label="Loading tickets">{[0, 1, 2, 3].map((i) => <div key={i} className="h-72 w-80 animate-pulse rounded-xl bg-slate-800" />)}</div>
        ) : board.error && !board.data ? (
          <div className="py-24 text-center" role="alert">
            <p className="text-3xl">{board.error}</p>
            <button type="button" onClick={board.reload} className="mt-6 min-h-14 rounded-lg bg-slate-100 px-6 text-xl font-semibold text-slate-900">Retry</button>
          </div>
        ) : (<>
        {heldList.length > 0 && (
          <section className="mb-6 rounded-xl border border-violet-700/60 bg-violet-950/30 p-3" aria-label="Held tickets">
            <button type="button" aria-expanded={showHeld} onClick={() => setShowHeld((v) => !v)} className="mb-2 min-h-12 text-xl font-semibold text-violet-200">
              {showHeld ? '▾' : '▸'} Held ({heldList.length}) <span className="text-base font-normal text-violet-300">· not cooking until fired</span>
            </button>
            {showHeld && (
              <div className="flex flex-wrap items-start gap-4">
                {heldList.map((t) => (
                  <TicketCard key={t.id} ticket={t} now={serverNow} settings={settings} canUpdate={canUpdate} canSend={canSend} busy={busy}
                    flash={(flash[t.id] ?? 0) > now} highlight={(highlight[t.id] ?? 0) > now} leaving={leaving.has(t.id)} showStation={stationId === 'all'}
                    onTouch={() => {}} onBumpItem={() => {}} onRecallItem={() => {}} onBumpTicket={() => {}} onRecallTicket={() => {}} onRush={() => {}} onClear={() => {}}
                    onHold={() => {}} onFire={() => void fireTicket(t)} onPrint={() => void printTicket(t)} />
                ))}
              </div>
            )}
          </section>
        )}
        {!shown.length ? (
          <div className="py-24 text-center">
            <p className="text-4xl font-semibold">No open tickets</p>
            <p className="mt-2 text-xl text-slate-400">New orders appear here automatically.</p>
            <p className="mt-6 font-mono text-5xl tabular-nums text-slate-300">{new Date(serverNow).toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit' })}</p>
          </div>
        ) : (
          <div className="flex flex-wrap items-start gap-4">
            {shown.map((t, i) => (
              <TicketCard key={t.id} ticket={t} now={serverNow} settings={settings} canUpdate={canUpdate} busy={busy}
                flash={(flash[t.id] ?? 0) > now} highlight={(highlight[t.id] ?? 0) > now} leaving={leaving.has(t.id)} showStation={stationId === 'all'}
                onTouch={() => touch(t.id, i)}
                onBumpItem={(it) => void bumpItem(t, it)}
                onRecallItem={(it) => { const from = it.status; if (prevStatus(from)) void recallItem(t, it, from) }}
                onBumpTicket={() => void bumpTicket(t)}
                onRecallTicket={() => void recallTicket(t)}
                onRush={() => void toggleRush(t)}
                onClear={() => (t.status === 'cancelled' ? setTickets((l) => l.filter((x) => x.id !== t.id)) : void bumpTicket(t))}
                canSend={canSend} onHold={() => void holdTicket(t)} onFire={() => void fireTicket(t)} onPrint={() => void printTicket(t)} />
            ))}
          </div>
        )}
        </>)}
      </div>

      {toast && (
        <div key={toast.id} className="fixed inset-x-0 bottom-6 z-50 mx-auto flex w-fit max-w-[90vw] items-center gap-4 rounded-lg bg-slate-100 px-5 py-3 text-xl text-slate-900 shadow-2xl" role="status">
          {toast.text}
          {toast.undo && <button type="button" className="min-h-12 rounded-md bg-slate-900 px-4 font-semibold text-white" onClick={() => { toast.undo!(); setToast(null) }}>Undo</button>}
        </div>
      )}
      {drawer && (
        <CompletedDrawer branchId={branchId} stationId={filter} recallMinutes={settings.recall_minutes} now={serverNow} canUpdate={canUpdate}
          onRecall={(t) => recallTicket(t)} onClose={() => setDrawer(false)} />
      )}
      <p className="sr-only"><Link to="/kds?pick=1">Change station</Link></p>
    </KdsLayout>
  )
}
