import { useSearchParams } from 'react-router-dom'
import { useAuth } from '../../shared/use-auth'
import type { KitchenItemStatus, KitchenTicket, KitchenTicketStatus } from '../../shared/types'

export const CHOICE_KEY = 'rms.kds.choice'
export const MUTE_KEY = 'rms.kds.mute'
export type KdsChoice = { branchId: string; stationId: string }

export function readChoice(): KdsChoice | null {
  try { return JSON.parse(localStorage.getItem(CHOICE_KEY) ?? 'null') as KdsChoice | null } catch { return null }
}
export const saveChoice = (c: KdsChoice | null) => (c ? localStorage.setItem(CHOICE_KEY, JSON.stringify(c)) : localStorage.removeItem(CHOICE_KEY))

export const ACTIVE: KitchenTicketStatus[] = ['new', 'in_progress', 'ready']

export const ITEM_CHIP: Record<KitchenItemStatus, { label: string; cls: string }> = {
  pending: { label: 'New', cls: 'bg-slate-600 text-slate-50' },
  preparing: { label: 'Cooking', cls: 'bg-amber-400 text-slate-900' },
  ready: { label: 'Ready ✓', cls: 'bg-emerald-500 text-slate-950' },
  served: { label: 'Served', cls: 'bg-slate-700 text-slate-300' },
  cancelled: { label: 'CANCELLED', cls: 'bg-red-600 text-white' },
}

const NEXT: Partial<Record<KitchenItemStatus, KitchenItemStatus>> = { pending: 'preparing', preparing: 'ready', ready: 'served' }
const PREV: Partial<Record<KitchenItemStatus, KitchenItemStatus>> = { served: 'ready', ready: 'preparing', preparing: 'pending' }
export const nextStatus = (s: KitchenItemStatus) => NEXT[s]
export const prevStatus = (s: KitchenItemStatus) => PREV[s]
export const ITEM_WORD: Record<KitchenItemStatus, string> = { pending: 'New', preparing: 'Cooking', ready: 'Ready', served: 'Served', cancelled: 'Cancelled' }

const RANK: Record<KitchenItemStatus, number> = { pending: 0, preparing: 1, ready: 2, served: 3, cancelled: 9 }

/** Status the ticket bump moves (most advanced live status is what the server acts on; footer label follows ticket status). */
export function footerLabel(t: KitchenTicket): string | null {
  if (t.status === 'new') return 'Start all'
  if (t.status === 'in_progress') return 'Bump all → Ready'
  if (t.status === 'ready') return 'Bump all → Served'
  return null
}

/** Derive ticket status like the server (D6), for optimistic updates. */
export function deriveStatus(t: KitchenTicket): KitchenTicketStatus {
  const live = t.items.filter((i) => i.status !== 'cancelled')
  if (!live.length) return 'cancelled'
  if (live.every((i) => i.status === 'served')) return 'completed'
  if (live.every((i) => i.status === 'pending')) return 'new'
  if (live.every((i) => RANK[i.status] >= 2)) return 'ready'
  return 'in_progress'
}

/** Rush first, then oldest first (D9). */
export const sortTickets = (a: KitchenTicket, b: KitchenTicket) =>
  (a.priority === 'rush' ? 0 : 1) - (b.priority === 'rush' ? 0 : 1) || a.received_at.localeCompare(b.received_at) || a.ticket_number - b.ticket_number

export const isNewer = (incoming?: string | null, held?: string | null) => !held || !incoming || new Date(incoming).getTime() >= new Date(held).getTime()

export function formatAge(ms: number) {
  const s = Math.max(0, Math.floor(ms / 1000))
  const h = Math.floor(s / 3600), m = Math.floor((s % 3600) / 60), sec = s % 60
  const pad = (n: number) => String(n).padStart(2, '0')
  return h ? `${h}:${pad(m)}:${pad(sec)}` : `${pad(m)}:${pad(sec)}`
}

export const orderTypeWord = (t: string) => ({ dine_in: 'Dine-in', takeaway: 'Takeaway', delivery: 'Delivery' } as Record<string, string>)[t] ?? t

let audio: AudioContext | null = null
/** One short beep; browsers only allow it after the first tap. */
export function beep() {
  try {
    audio ??= new AudioContext()
    const o = audio.createOscillator(), g = audio.createGain()
    o.frequency.value = 880; g.gain.value = 0.15
    o.connect(g).connect(audio.destination)
    o.start(); o.stop(audio.currentTime + 0.18)
  } catch { /* no audio */ }
}
export const unlockAudio = () => { try { audio ??= new AudioContext(); void audio.resume() } catch { /* ignore */ } }

/** Branch picker for the kitchen admin pages: ?branch= in the URL, else the first allowed branch. */
export function useKitchenAdminBranch() {
  const { branchesFor } = useAuth()
  const branches = branchesFor('kds.stations.manage')
  const [params, setParams] = useSearchParams()
  const branch = branches.find((b) => b.id === params.get('branch')) ?? branches[0]
  const setBranch = (id: string) => setParams((p) => { const n = new URLSearchParams(p); n.set('branch', id); n.delete('station'); return n })
  return { branches, branch, branchId: branch?.id ?? '', setBranch, params, setParams }
}

