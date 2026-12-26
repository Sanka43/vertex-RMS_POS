import { useCallback, useState } from 'react'
import { api, ApiError, apiWithMeta } from '../../shared/api'
import { formatDateTime } from '../../shared/format'
import { useLoad } from '../../shared/hooks'
import { Badge, Button, Card, Field, PageHeader, Pagination, Select, Status } from '../../shared/ui'
import { integrationLabels, type HealthRow, type LogRow } from './integrationsShared'

const word = { ok: '✓ Working', degraded: '! Some failures', failing: '✕ Failing' } as const
const tone = { ok: 'green', degraded: 'amber', failing: 'red' } as const

/** Integration health + log (integrations.view). Status is words and a symbol, not colour alone. */
export default function IntegrationHealthPage() {
  const health = useLoad(useCallback(() => api<{ integrations: HealthRow[]; sms_driver: string; mail_driver: string }>('/integrations/health')
    .catch((e: unknown) => { if (e instanceof ApiError && e.status === 403) return 'forbidden' as const; throw e }), []))
  const [integration, setIntegration] = useState('')
  const [ok, setOk] = useState('')
  const [page, setPage] = useState(1)
  const logs = useLoad(useCallback(() => apiWithMeta<LogRow[]>('/integrations/logs', { query: { page, ...(integration ? { integration } : {}), ...(ok ? { ok } : {}) } }), [page, integration, ok]))
  const total = Number((logs.data?.meta as { total?: number } | undefined)?.total ?? 0)
  const label = (h: { integration: string; target: string; name?: string | null }) => `${integrationLabels[h.integration] ?? h.integration}${h.name ? `: ${h.name}` : ''}`

  if (health.data === 'forbidden') {
    return (<><PageHeader title="Integration health" /><p className="text-slate-500">This page needs company-wide access. Your access covers only some branches, so ask an owner.</p></>)
  }

  return (
    <>
      <PageHeader title="Integration health"><Button variant="secondary" onClick={() => { health.reload(); logs.reload() }}>Refresh</Button></PageHeader>
      <Card>
        <Status loading={health.loading} error={health.error} onRetry={health.reload} />
        {health.data && (
          <>
            <p className="mb-3 text-sm text-slate-600">Email sends through <strong>{health.data.mail_driver}</strong>. SMS uses the <strong>{health.data.sms_driver}</strong> driver{health.data.sms_driver === 'log' ? ', which only writes to this log and sends nothing' : ''}. Owners get an alert after 3 failures in a row.</p>
            {health.data.integrations.length === 0 ? <p className="text-sm text-slate-500">Nothing has been sent yet.</p> : (
              <div className="overflow-x-auto">
                <table className="w-full text-left text-sm">
                  <thead className="bg-slate-50 text-slate-600"><tr><th className="p-2">Integration</th><th className="p-2">Status</th><th className="p-2">Failures in a row</th><th className="p-2">Failures, 24 h</th><th className="p-2">Last success</th><th className="p-2">Last failure</th></tr></thead>
                  <tbody>
                    {health.data.integrations.map((h) => (
                      <tr key={`${h.integration}|${h.target}`} className="border-t border-slate-100">
                        <td className="p-2">{label(h)}{!h.name && h.integration === 'webhook' && <span className="block text-xs text-slate-500">Removed webhook</span>}</td>
                        <td className="p-2"><Badge tone={tone[h.status]}>{word[h.status]}</Badge>{h.alerted_at && <span className="block text-xs text-slate-500">Owners alerted {formatDateTime(h.alerted_at)}</span>}</td>
                        <td className="p-2 tabular-nums">{h.consecutive_failures}</td>
                        <td className="p-2 tabular-nums">{h.failures_24h}</td>
                        <td className="p-2">{h.last_success_at ? formatDateTime(h.last_success_at) : 'Never'}</td>
                        <td className="p-2">{h.last_failure_at ? formatDateTime(h.last_failure_at) : '—'}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            )}
          </>
        )}
      </Card>
      <h2 className="mb-2 mt-6 text-base font-semibold">Log</h2>
      <div className="mb-3 flex flex-wrap items-end gap-3">
        <div className="w-44"><Field label="Integration"><Select value={integration} onChange={(e) => { setIntegration(e.target.value); setPage(1) }}>
          <option value="">All</option>{Object.entries(integrationLabels).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
        </Select></Field></div>
        <div className="w-44"><Field label="Result"><Select value={ok} onChange={(e) => { setOk(e.target.value); setPage(1) }}>
          <option value="">All</option><option value="1">Succeeded</option><option value="0">Failed</option>
        </Select></Field></div>
      </div>
      <Status loading={logs.loading} error={logs.error} empty={logs.data?.data.length === 0} onRetry={logs.reload} />
      {!!logs.data?.data.length && (
        <div className="overflow-x-auto rounded-lg border border-slate-200 bg-white">
          <table className="w-full text-left text-sm">
            <thead className="bg-slate-50 text-slate-600"><tr><th className="p-3">When</th><th className="p-3">Integration</th><th className="p-3">Action</th><th className="p-3">Result</th><th className="p-3">Detail</th></tr></thead>
            <tbody>
              {logs.data.data.map((l) => (
                <tr key={l.id} className="border-t border-slate-100">
                  <td className="whitespace-nowrap p-3">{formatDateTime(l.created_at)}</td>
                  <td className="p-3">{integrationLabels[l.integration] ?? l.integration}</td>
                  <td className="p-3">{l.action.replaceAll('_', ' ')}</td>
                  <td className="p-3">{l.ok ? <Badge tone="green">✓ Succeeded</Badge> : <Badge tone="red">✕ Failed</Badge>}</td>
                  <td className="break-all p-3 text-slate-600">{l.detail ?? '—'}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
      <Pagination page={page} total={total} perPage={50} onPage={setPage} />
    </>
  )
}
