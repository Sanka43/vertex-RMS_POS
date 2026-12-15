import { useCallback, useState } from 'react'
import { Navigate, useNavigate, useSearchParams } from 'react-router-dom'
import { api } from '../../shared/api'
import { useLoad } from '../../shared/hooks'
import type { KitchenStation } from '../../shared/types'
import { useAuth } from '../../shared/use-auth'
import KdsLayout from './KdsLayout'
import { readChoice, saveChoice } from './kdsShared'

/** /kds: pick branch + station; a remembered, still-valid choice jumps straight to the board (m5-ui §2.1). */
export default function StationPicker() {
  const { branchesFor } = useAuth()
  const branches = branchesFor('kds.view')
  const [params, setParams] = useSearchParams()
  const navigate = useNavigate()
  const [saved] = useState(readChoice)
  const pick = params.get('pick') === '1'
  const branchId = params.get('branch') ?? (saved && branches.some((b) => b.id === saved.branchId) ? saved.branchId : branches[0]?.id ?? '')
  const branch = branches.find((b) => b.id === branchId)

  const stations = useStations(branchId)
  const list = [...(stations.data ?? [])].filter((s) => !s.archived_at).sort((a, b) => a.sort_order - b.sort_order || a.name.localeCompare(b.name))

  // Remembered choice: still allowed and not archived → straight to the board.
  const savedValid = !!saved && saved.branchId === branchId && (saved.stationId === 'all' || list.some((s) => s.id === saved.stationId))
  const savedStale = !!saved && !pick && stations.data !== null && !savedValid && saved.branchId === branchId
  if (saved && !pick && stations.data && savedValid) return <Navigate to={`/kds/${saved.stationId}?branch=${saved.branchId}`} replace />

  const choose = (stationId: string) => { saveChoice({ branchId, stationId }); navigate(`/kds/${stationId}?branch=${branchId}`) }

  if (!branches.length) {
    return <KdsLayout title="Kitchen display"><p className="py-20 text-center text-2xl">You don't have access to any kitchen.</p></KdsLayout>
  }

  return (
    <KdsLayout title="Kitchen display" subtitle={branch?.name}>
      <div className="mx-auto max-w-5xl">
        <h1 className="mb-4 text-3xl font-semibold">Pick a station</h1>
        {savedStale && <p className="mb-4 rounded-md bg-slate-800 p-3 text-lg" role="status">The saved station is no longer available. Pick one.</p>}
        {branches.length > 1 && (
          <label className="mb-6 block max-w-sm text-lg">
            <span className="text-slate-300">Branch</span>
            <select className="mt-1 block min-h-14 w-full rounded-md border border-slate-600 bg-slate-800 px-3 text-lg" value={branchId}
              onChange={(e) => setParams({ branch: e.target.value, pick: '1' })}>
              {branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
            </select>
          </label>
        )}
        {stations.loading && !stations.data ? (
          <div className="flex flex-wrap gap-4" aria-busy="true">{[0, 1, 2].map((i) => <div key={i} className="h-[120px] w-[200px] animate-pulse rounded-xl bg-slate-800" />)}</div>
        ) : stations.error ? (
          <div className="rounded-md bg-red-900/60 p-4 text-lg" role="alert">{stations.error} <button className="ml-2 underline" onClick={stations.reload}>Retry</button></div>
        ) : !list.length ? (
          <p className="text-xl text-slate-300">No stations. Ask a manager to set one up.</p>
        ) : (
          <div className="flex flex-wrap gap-4">
            {list.map((s) => (
              <button key={s.id} type="button" onClick={() => choose(s.id)}
                className="min-h-[120px] min-w-[200px] rounded-xl bg-slate-800 p-4 text-left hover:bg-slate-700 focus:outline-none focus:ring-4 focus:ring-sky-400">
                <span className="block text-2xl font-semibold">{s.name}</span>
                {s.is_default && <span className="mt-1 inline-block rounded bg-slate-600 px-2 text-sm">Default</span>}
                <span className="mt-2 block text-slate-300">{s.active_ticket_count} active</span>
              </button>
            ))}
            <button type="button" onClick={() => choose('all')}
              className="min-h-[120px] min-w-[200px] rounded-xl border-2 border-dashed border-slate-600 p-4 text-left hover:bg-slate-800 focus:outline-none focus:ring-4 focus:ring-sky-400">
              <span className="block text-2xl font-semibold">All stations</span>
              <span className="mt-2 block text-slate-300">Expo view</span>
            </button>
          </div>
        )}
      </div>
    </KdsLayout>
  )
}

function useStations(branchId: string) {
  return useLoad(useCallback(() => (branchId ? api<KitchenStation[]>(`/branches/${branchId}/kitchen/stations`) : Promise.resolve([])), [branchId]))
}
