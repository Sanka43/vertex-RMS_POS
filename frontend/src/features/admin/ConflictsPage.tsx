import { useCallback, useState } from 'react'
import { api, ApiError } from '../../shared/api'
import { formatDateTime } from '../../shared/format'
import { useLoad } from '../../shared/hooks'
import { Badge, Button, FormError, PageHeader, Status } from '../../shared/ui'

type Conflict = {
  id: string; conflict_type: string; resolution_status: 'open' | 'accepted' | 'voided'
  device?: { id: string; name: string } | null; event_type?: string; server_version?: unknown; client_version?: unknown; created_at: string
}

const LABEL: Record<string, string> = { price_changed: 'Price changed while offline', version_conflict: 'Order edited on another device',
  total_mismatch: 'Total differs from server bill — cash not recorded until accepted',
}

/** Manager review of offline sync conflicts (m6-spec: GET /sync/conflicts, POST /sync/conflicts/{id}/resolve). */
export default function ConflictsPage() {
  const list = useLoad(useCallback(() => api<Conflict[]>('/sync/conflicts'), []))
  const [busy, setBusy] = useState<string | null>(null)
  const [error, setError] = useState<string | null>(null)

  const resolve = async (id: string, action: 'accept' | 'void') => {
    setBusy(id); setError(null)
    try { await api(`/sync/conflicts/${id}/resolve`, { method: 'POST', body: { action } }); list.reload() }
    catch (e) { setError(e instanceof ApiError ? e.message : 'Could not resolve the conflict.') }
    finally { setBusy(null) }
  }

  return (
    <div>
      <PageHeader title="Offline conflicts" />
      <p className="mb-4 text-sm text-slate-600">Sales taken offline that the server could not apply as recorded. Accept keeps the server’s version; Void cancels it.</p>
      <FormError error={error} />
      {list.loading && !list.data ? <Status loading error={null} /> : list.error ? <Status loading={false} error={list.error} onRetry={list.reload} /> : !list.data?.length ? (
        <p className="rounded-md border border-dashed border-slate-300 p-6 text-center text-sm text-slate-500">No conflicts.</p>
      ) : (
        <ul className="space-y-2">
          {list.data.map((c) => (
            <li key={c.id} className="flex flex-wrap items-center gap-3 rounded-lg border border-slate-200 bg-white p-3 text-sm">
              <div className="min-w-0 flex-1">
                <p className="font-medium">{LABEL[c.conflict_type] ?? c.conflict_type}</p>
                <p className="text-xs text-slate-500">{formatDateTime(c.created_at)}{c.device && ` · ${c.device.name}`}{c.event_type && ` · ${c.event_type}`}</p>
                {(c.client_version != null || c.server_version != null) && (
                  <p className="mt-1 font-mono text-xs text-slate-600">Device: {JSON.stringify(c.client_version)} · Server: {JSON.stringify(c.server_version)}</p>
                )}
              </div>
              {c.resolution_status === 'open' ? (
                <div className="flex gap-2">
                  <Button variant="secondary" disabled={busy === c.id} onClick={() => void resolve(c.id, 'accept')}>Accept</Button>
                  <Button variant="danger" disabled={busy === c.id} onClick={() => void resolve(c.id, 'void')}>Void</Button>
                </div>
              ) : <Badge tone={c.resolution_status === 'accepted' ? 'green' : 'grey'}>{c.resolution_status === 'accepted' ? 'Accepted' : 'Voided'}</Badge>}
            </li>
          ))}
        </ul>
      )}
    </div>
  )
}
