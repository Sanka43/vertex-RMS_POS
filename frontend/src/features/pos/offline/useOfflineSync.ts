import { useEffect, useState } from 'react'
import { startSync, subscribe, type SyncState } from './sync'

/** Live connection and queue state for the POS header and pages. */
export function useOfflineSync(): SyncState {
  const [s, setS] = useState<SyncState | null>(null)
  useEffect(() => { startSync(); return subscribe(setS) }, [])
  return s ?? { online: navigator.onLine, syncing: false, pending: 0, problems: [], lastError: null, lastSyncAt: null }
}
