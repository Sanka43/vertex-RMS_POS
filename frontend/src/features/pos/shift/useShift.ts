import { useCallback, useEffect, useState, useSyncExternalStore } from 'react'
import { api, readSession } from '../../../shared/api'
import type { CashDrawer, Shift } from '../../../shared/types'

/**
 * The user's open shift per branch (docs/m10-ui.md §0): one in-memory store shared by the
 * shift pill and the pay screen, mirrored to localStorage so an offline POS still knows.
 */
type Entry = { shift: Shift | null; loaded: boolean; loading: boolean; error: string | null }

const store = new Map<string, Entry>()
const listeners = new Set<() => void>()
const empty: Entry = { shift: null, loaded: false, loading: false, error: null }

const cacheKey = (branchId: string) => `rms.pos.shift.${readSession()?.tenant ?? ''}.${branchId}`

function set(branchId: string, patch: Partial<Entry>) {
  store.set(branchId, { ...(store.get(branchId) ?? empty), ...patch })
  listeners.forEach((l) => l())
}

function cached(branchId: string): Shift | null {
  try {
    return JSON.parse(localStorage.getItem(cacheKey(branchId)) ?? 'null') as Shift | null
  } catch {
    return null
  }
}

/** Only ids, times and the float are cached: nothing a cashier would mind on a shared till. */
function remember(branchId: string, shift: Shift | null) {
  if (shift) localStorage.setItem(cacheKey(branchId), JSON.stringify({ ...shift, totals: undefined }))
  else localStorage.removeItem(cacheKey(branchId))
}

export async function refreshShift(branchId: string) {
  if (!branchId) return
  set(branchId, { loading: true, error: null })
  try {
    const shift = await api<Shift | null>(`/branches/${branchId}/shifts/current`)
    remember(branchId, shift)
    set(branchId, { shift, loaded: true, loading: false })
  } catch (e) {
    const offline = !navigator.onLine
    set(branchId, { loading: false, loaded: true, shift: store.get(branchId)?.shift ?? cached(branchId), error: offline ? null : (e as Error).message })
  }
}

export function setShift(branchId: string, shift: Shift | null) {
  remember(branchId, shift)
  set(branchId, { shift, loaded: true, loading: false, error: null })
}

const subscribe = (l: () => void) => { listeners.add(l); return () => { listeners.delete(l) } }

export function useCurrentShift(branchId: string, enabled = true) {
  const entry = useSyncExternalStore(subscribe, () => store.get(branchId) ?? empty)
  useEffect(() => {
    if (!enabled || !branchId || store.get(branchId)?.loaded || store.get(branchId)?.loading) return
    const c = cached(branchId)
    if (c) set(branchId, { shift: c })
    void refreshShift(branchId)
  }, [branchId, enabled])
  const refresh = useCallback(() => refreshShift(branchId), [branchId])
  return { ...entry, loading: entry.loading || (enabled && !entry.loaded && !entry.error), refresh }
}

/** Drawers of a branch, reloaded on demand (open-shift dialog, admin page). */
export function useDrawers(branchId: string, key: unknown = null) {
  const [drawers, setDrawers] = useState<CashDrawer[] | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [attempt, setAttempt] = useState(0)
  useEffect(() => {
    let live = true
    if (!navigator.onLine) return
    api<CashDrawer[]>(`/branches/${branchId}/cash-drawers`)
      .then((d) => { if (live) { setDrawers(d); setError(null) } })
      .catch((e: Error) => { if (live) setError(e.message) })
    return () => { live = false }
  }, [branchId, attempt, key])
  const reload = useCallback(() => { setDrawers(null); setAttempt((n) => n + 1) }, [])
  return { drawers, error, loading: drawers === null && !error, reload }
}
