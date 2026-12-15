import { useCallback } from 'react'
import { apiPage } from '../../shared/api'
import { useLoad } from '../../shared/hooks'
import type { KitchenTicket } from '../../shared/types'
import { formatAge } from './kdsShared'

/** Today's completed tickets, newest first, with recall inside the recall window (m5-ui §2.5). */
export default function CompletedDrawer({ branchId, stationId, recallMinutes, now, canUpdate, onRecall, onClose }: {
  branchId: string; stationId?: string; recallMinutes: number; now: number; canUpdate: boolean
  onRecall: (t: KitchenTicket) => Promise<boolean>; onClose: () => void
}) {
  const load = useLoad(useCallback(() => apiPage<KitchenTicket>(`/branches/${branchId}/kitchen/tickets`, { query: { status: 'completed', station_id: stationId } }), [branchId, stationId]))
  const rows = [...(load.data?.items ?? [])].sort((a, b) => (b.completed_at ?? '').localeCompare(a.completed_at ?? ''))
  const time = (iso: string) => new Date(iso).toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit' })
  return (
    <div className="fixed inset-0 z-40 flex justify-end bg-black/50" onClick={onClose}>
      <aside className="flex h-full w-full max-w-md flex-col bg-slate-800 text-slate-100 shadow-2xl" onClick={(e) => e.stopPropagation()} aria-label="Completed tickets">
        <div className="flex items-center justify-between border-b border-slate-700 p-4">
          <h2 className="text-2xl font-semibold">Completed today</h2>
          <button type="button" onClick={onClose} className="min-h-14 rounded-md px-4 text-lg hover:bg-slate-700">Close</button>
        </div>
        <div className="flex-1 overflow-y-auto p-2">
          {load.loading && !load.data ? [0, 1, 2, 3].map((i) => <div key={i} className="m-2 h-14 animate-pulse rounded bg-slate-700" />)
            : load.error ? <p className="p-4 text-lg text-red-300" role="alert">{load.error} <button className="underline" onClick={load.reload}>Retry</button></p>
            : !rows.length ? <p className="p-4 text-lg text-slate-300">Nothing completed today.</p>
            : rows.map((t) => {
              const done = t.completed_at ? new Date(t.completed_at).getTime() : now
              const open = now - done < recallMinutes * 60000
              return (
                <div key={t.id} className="flex items-center gap-3 border-b border-slate-700 px-2 py-3 text-lg">
                  <span className="flex-1">#{t.ticket_number} · {t.table_code ?? 'Takeaway'} · {formatAge(done - new Date(t.received_at).getTime())} total · completed {t.completed_at ? time(t.completed_at) : '—'}</span>
                  {canUpdate && (
                    <button type="button" disabled={!open} title={open ? undefined : `Recall window passed (${recallMinutes} min)`}
                      onClick={async () => { if (await onRecall(t)) load.reload() }}
                      className="min-h-14 rounded-md bg-slate-100 px-4 font-semibold text-slate-900 disabled:bg-slate-600 disabled:text-slate-300">
                      {open ? 'Recall' : `Recall window passed (${recallMinutes} min)`}
                    </button>
                  )}
                </div>
              )
            })}
        </div>
      </aside>
    </div>
  )
}
