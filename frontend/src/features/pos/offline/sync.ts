import { api, ApiError } from '../../../shared/api'
import type { BranchMenu, TaxProfile } from '../../../shared/types'
import { addEvents, allEvents, kvGet, kvSet, putEvent, type EventType, type QueuedEvent } from './db'

/**
 * Offline sync engine (spec §8.2, m6-spec §2 and the /sync/* contract).
 * Events go to POST /sync/push in queue order, at most 100 a call. Accepted and duplicate
 * events are marked synced; conflicted and rejected ones stay for a manager to resolve.
 */

export type Snapshot = { branch_id: string; cursor: string | null; menu: BranchMenu; tax_profiles?: TaxProfile[]; saved_at: string; [key: string]: unknown }
type Applied = Exclude<QueuedEvent['status'], 'pending'>
type PushResult = { event_uuid: string; status: Applied | 'duplicate'; original_status?: Applied; server_id?: string | null; error_code?: string | null; message?: string | null; conflict?: unknown }

/** A replayed event reports `duplicate` plus the outcome it had the first time; keep that outcome. */
const outcome = (r: PushResult): Applied => (r.status === 'duplicate' ? r.original_status ?? 'accepted' : r.status)

export type SyncState = { online: boolean; syncing: boolean; pending: number; problems: QueuedEvent[]; lastError: string | null; lastSyncAt: string | null }

/** Labels for the server's per-event rejection codes. */
const PROBLEM_LABELS: Record<string, string> = {
  user_mismatch: 'Made by another cashier',
  occurred_at_invalid: 'Sale time is invalid',
}
export const problemLabel = (e: QueuedEvent) => (e.error_code && PROBLEM_LABELS[e.error_code]) || e.error_code || e.status

/** The signed-in user. Only their events are counted and pushed. */
let userId: string | null = null
export function setSyncUser(id: string | null) {
  if (userId === id) return
  userId = id
  void refreshCounts()
  if (id) void syncNow()
}

const mine = (events: QueuedEvent[]) => events.filter((e) => userId !== null && e.user_id === userId)

/** Offline sales (orders) of the signed-in user with events not yet synced. */
export async function pendingCount() {
  return new Set(mine(await allEvents()).filter((e) => e.status === 'pending').map((e) => e.payload.client_order_id ?? e.event_uuid)).size
}

let state: SyncState = { online: navigator.onLine, syncing: false, pending: 0, problems: [], lastError: null, lastSyncAt: null }
const listeners = new Set<(s: SyncState) => void>()

function set(patch: Partial<SyncState>) {
  state = { ...state, ...patch }
  for (const l of listeners) l(state)
}

export function subscribe(listener: (s: SyncState) => void) {
  listeners.add(listener)
  listener(state)
  return () => { listeners.delete(listener) }
}

export async function refreshCounts() {
  const events = mine(await allEvents())
  set({ pending: events.filter((e) => e.status === 'pending').length, problems: events.filter((e) => (e.status === 'conflict' || e.status === 'rejected') && !e.dismissed_at) })
}

type SavedDevice = { device_id: string; user_id: string }

/**
 * Registers this browser as a sync device for the branch and remembers it. A device belongs to the
 * user who registered it, so a saved device of another user (or an old id-only entry) is replaced.
 */
async function deviceFor(branchId: string): Promise<string> {
  if (!userId) throw new Error('Sign in to sync.')
  const known = await kvGet<SavedDevice | string>(`device:${branchId}`)
  if (known && typeof known === 'object' && known.user_id === userId) return known.device_id
  const { device_id } = await api<{ device_id: string }>('/sync/devices', { method: 'POST', body: { branch_id: branchId, name: `Web POS ${navigator.platform || ''}`.trim() } })
  await kvSet(`device:${branchId}`, { device_id, user_id: userId } satisfies SavedDevice)
  return device_id
}

export const readSnapshot = (branchId: string) => kvGet<Snapshot>(`snapshot:${branchId}`)

/** Downloads branch reference data. Falls back to the plain branch menu if the sync API refuses. */
export async function pullSnapshot(branchId: string): Promise<Snapshot> {
  const old = await readSnapshot(branchId)
  let snap: Snapshot
  try {
    const device_id = await deviceFor(branchId)
    const data = await api<Partial<Snapshot>>('/sync/pull', { query: { device_id, cursor: old?.cursor ?? undefined } })
    snap = { ...old, ...data, branch_id: branchId, menu: data.menu ?? old?.menu ?? await branchMenu(branchId), tax_profiles: data.tax_profiles ?? await taxProfiles(branchId), cursor: data.cursor ?? null, saved_at: new Date().toISOString() }
  } catch (e) {
    if (e instanceof ApiError && e.code === 'network_error') throw e
    snap = { ...old, branch_id: branchId, cursor: old?.cursor ?? null, menu: await branchMenu(branchId), tax_profiles: await taxProfiles(branchId), saved_at: new Date().toISOString() }
  }
  await kvSet(`snapshot:${branchId}`, snap)
  return snap
}

const taxProfiles = async (branchId: string) => (await api<TaxProfile[]>(`/branches/${branchId}/tax-profiles`)).filter((p) => p.is_active)

const branchMenu = (branchId: string) => api<BranchMenu>(`/branches/${branchId}/menu`, { query: { available_only: 1 } })

/** Queues one offline sale: the order, its lines, the kitchen send and the cash payment, in that order. */
export async function queueSale(branchId: string, sale: {
  order: Record<string, unknown>; lines: { variant_id: string; menu_item_id: string; modifier_option_ids: string[]; name: string; quantity: number; unit_price: string }[]
  totals: { tax_total: string; grand_total: string }
  send: boolean; cash: { amount: string; tendered: string }
}) {
  if (!userId) throw new Error('Sign in to queue an offline sale.')
  const user_id = userId
  const now = new Date().toISOString()
  const clientOrderId = crypto.randomUUID()
  const ev = (event_type: EventType, payload: Record<string, unknown>): QueuedEvent =>
    ({ event_uuid: crypto.randomUUID(), branch_id: branchId, user_id, event_type, occurred_at: now, payload: { client_order_id: clientOrderId, ...payload }, status: 'pending' })
  const events = [
    ev('order.created', { branch_id: branchId, ...sale.order, ...sale.totals }),
    ...sale.lines.map((l) => ev('order.item_added', { client_line_id: crypto.randomUUID(), ...l })),
    ...(sale.send ? [ev('order.sent', {})] : []),
    ev('payment.cash', { ...sale.cash, ...sale.totals }),
  ]
  await addEvents(events)
  await refreshCounts()
  void syncNow()
  return clientOrderId
}

/**
 * Dismisses a rejected event on the server (POST /sync/events/{uuid}/dismiss), then hides it here.
 * Never changes orders, payments or stock. A rejected cash payment needs a reason.
 */
export async function dismissEvent(e: QueuedEvent, reason?: string) {
  const res = await api<{ dismissed_at: string | null }>(`/sync/events/${e.event_uuid}/dismiss`, { method: 'POST', body: reason ? { reason } : {} })
  await putEvent({ ...e, dismissed_at: res.dismissed_at ?? new Date().toISOString() })
  await refreshCounts()
}

let running: Promise<void> | null = null
let failures = 0
let timer: ReturnType<typeof setTimeout> | undefined

/** Pushes pending events branch by branch, in queue order. Network failures retry with backoff (5 s … 5 min). */
export function syncNow(): Promise<void> {
  running ??= push().finally(() => { running = null })
  return running
}

async function push() {
  clearTimeout(timer)
  const pending = mine(await allEvents()).filter((e) => e.status === 'pending')
  if (!pending.length) { failures = 0; await refreshCounts(); return }
  set({ syncing: true })
  try {
    for (const branchId of [...new Set(pending.map((e) => e.branch_id))]) {
      const device_id = await deviceFor(branchId)
      const queue = pending.filter((e) => e.branch_id === branchId)
      for (let i = 0; i < queue.length; i += 100) {
        const batch = queue.slice(i, i + 100)
        const res = await api<{ results: PushResult[] } | PushResult[]>('/sync/push', {
          method: 'POST',
          body: { device_id, events: batch.map(({ event_uuid, user_id, event_type, occurred_at, payload }) => ({ event_uuid, user_id, event_type, occurred_at, payload })) },
        })
        const results = Array.isArray(res) ? res : res.results
        for (const r of results) {
          const e = batch.find((x) => x.event_uuid === r.event_uuid)
          if (e) await putEvent({ ...e, status: outcome(r), server_id: r.server_id ?? null, error_code: r.error_code ?? null, message: r.message ?? null, conflict: r.conflict })
        }
      }
    }
    failures = 0
    set({ lastError: null, lastSyncAt: new Date().toISOString() })
  } catch (e) {
    failures++
    set({ lastError: (e as Error).message })
    // A refused whole push (revoked device, lost permission) needs a person; only retry network failures.
    if (e instanceof ApiError && e.code === 'network_error') timer = setTimeout(() => void syncNow(), Math.min(300000, 5000 * 2 ** (failures - 1)))
  } finally {
    set({ syncing: false })
    await refreshCounts()
  }
}

let started = false

/** Starts listening for the connection once per page. */
export function startSync() {
  if (started) return
  started = true
  window.addEventListener('online', () => { set({ online: true }); failures = 0; void syncNow() })
  window.addEventListener('offline', () => set({ online: false }))
  void syncNow()
}
