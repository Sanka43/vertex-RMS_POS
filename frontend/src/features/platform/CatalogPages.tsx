import { useCallback, useState } from 'react'
import { api, apiPage } from '../../shared/api'
import { formatDateTime, formatRs } from '../../shared/format'
import { useLoad } from '../../shared/hooks'
import { Badge, Card, Input, PageHeader, Pagination, Status } from '../../shared/ui'
import { metaText, usePlans, type AuditRow, type PlatformModule } from './platformShared'

/** Plans and modules, read-only in M8 (seeded). */
export function PlansPage() {
  const plans = usePlans()
  const modules = useLoad(useCallback(() => api<PlatformModule[]>('/modules', { platform: true }), []))
  return (
    <div>
      <PageHeader title="Plans & modules" />
      <p className="mb-4 text-sm text-slate-500">Read-only. Plans and modules are seeded on the server.</p>
      <Status loading={plans.loading} error={plans.error} onRetry={plans.reload} />
      <div className="mb-6 grid gap-4 md:grid-cols-2">
        {(plans.data ?? []).map((p) => (
          <Card key={p.code} title={p.name}>
            <p className="text-sm">{formatRs(p.base_price)} / {p.billing_cycle} <Badge tone={p.status === 'active' ? 'green' : 'grey'}>{p.status}</Badge></p>
            <p className="mt-2 text-xs text-slate-600">{p.modules.join(', ') || 'No modules'}</p>
          </Card>
        ))}
      </div>
      <Status loading={modules.loading} error={modules.error} onRetry={modules.reload} />
      {modules.data && (
        <div className="overflow-x-auto rounded-lg border border-slate-200 bg-white">
          <table className="w-full text-sm">
            <thead className="bg-slate-50 text-left text-xs text-slate-500"><tr><th className="px-3 py-2">Module</th><th className="px-3 py-2">Code</th><th className="px-3 py-2">Needs</th><th className="px-3 py-2">Status</th></tr></thead>
            <tbody>{modules.data.map((m) => (
              <tr key={m.code} className="border-t border-slate-100"><td className="px-3 py-2">{m.name}{m.description && <span className="block text-xs text-slate-500">{m.description}</span>}</td><td className="px-3 py-2 font-mono text-xs">{m.code}</td><td className="px-3 py-2">{m.requires.join(', ') || '—'}</td><td className="px-3 py-2">{m.status}</td></tr>
            ))}</tbody>
          </table>
        </div>
      )}
    </div>
  )
}

export function AuditTable({ rows }: { rows: AuditRow[] }) {
  if (!rows.length) return <p className="text-sm text-slate-500">No entries.</p>
  return (
    <div className="overflow-x-auto">
      <table className="w-full text-sm">
        <thead className="text-left text-xs text-slate-500"><tr><th className="py-1">When</th><th>Action</th><th>By</th><th>Details</th></tr></thead>
        <tbody>{rows.map((a) => (
          <tr key={a.id} className="border-t border-slate-100 align-top"><td className="whitespace-nowrap py-1.5 pr-3">{formatDateTime(a.created_at)}</td><td className="pr-3 font-mono text-xs">{a.action}</td><td className="pr-3">{a.user_name ?? '—'}</td><td className="max-w-md break-all text-xs text-slate-600">{metaText(a.metadata)}</td></tr>
        ))}</tbody>
      </table>
    </div>
  )
}

export function AuditPage() {
  const [action, setAction] = useState('')
  const [from, setFrom] = useState('')
  const [to, setTo] = useState('')
  const [page, setPage] = useState(1)
  const list = useLoad(useCallback(() => apiPage<AuditRow>('/audit', { platform: true, query: { action: action.trim(), from, to, page } }), [action, from, to, page]))
  return (
    <div>
      <PageHeader title="Platform audit" />
      <div className="mb-4 flex flex-wrap items-end gap-3">
        <label className="text-sm"><span className="block font-medium text-slate-700">Action</span><Input placeholder="e.g. tenant.status" value={action} onChange={(e) => { setAction(e.target.value); setPage(1) }} /></label>
        <label className="text-sm"><span className="block font-medium text-slate-700">From</span><Input type="date" value={from} onChange={(e) => { setFrom(e.target.value); setPage(1) }} /></label>
        <label className="text-sm"><span className="block font-medium text-slate-700">To</span><Input type="date" value={to} min={from || undefined} onChange={(e) => { setTo(e.target.value); setPage(1) }} /></label>
      </div>
      <Status loading={list.loading && !list.data} error={list.error} empty={!list.loading && !list.data?.items.length} onRetry={list.reload} />
      {!!list.data?.items.length && <Card><AuditTable rows={list.data.items} /></Card>}
      {list.data && <Pagination page={page} total={list.data.meta.total} perPage={list.data.meta.per_page} onPage={setPage} />}
    </div>
  )
}
