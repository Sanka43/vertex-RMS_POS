import { useCallback, useState } from 'react'
import { apiPage } from '../../shared/api'
import { useAuth } from '../../shared/use-auth'
import type { AuditEntry } from '../../shared/types'
import { formatDateTime } from '../../shared/format'
import { useLoad } from '../../shared/hooks'
import { Button, Field, Input, PageHeader, Select, Status } from '../../shared/ui'

export default function AuditLogPage() {
  const { me } = useAuth()
  const [branchId, setBranchId] = useState('')
  const [entityType, setEntityType] = useState('')
  const [applied, setApplied] = useState({ branch_id: '', entity_type: '', page: 1 })
  const log = useLoad(useCallback(() => apiPage<AuditEntry>('/audit-logs', { query: applied }), [applied]))
  const [open, setOpen] = useState<string | null>(null)
  const meta = log.data?.meta
  const pages = meta ? Math.max(1, Math.ceil(meta.total / meta.per_page)) : 1
  const branchName = (id: string | null) => (id ? me?.branches.find((b) => b.id === id)?.name ?? '—' : 'Company-wide')

  return (
    <>
      <PageHeader title="Audit log" />
      <form className="mb-4 flex flex-wrap items-end gap-3" onSubmit={(e) => { e.preventDefault(); setApplied({ branch_id: branchId, entity_type: entityType.trim(), page: 1 }) }}>
        <div className="w-48"><Field label="Branch"><Select value={branchId} onChange={(e) => setBranchId(e.target.value)}>
          <option value="">All</option>
          {me?.branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
        </Select></Field></div>
        <div className="w-48"><Field label="Record type"><Input value={entityType} onChange={(e) => setEntityType(e.target.value)} placeholder="e.g. branch" maxLength={60} /></Field></div>
        <Button type="submit">Apply</Button>
      </form>
      <Status loading={log.loading} error={log.error} empty={log.data?.items.length === 0} onRetry={log.reload} />
      {!!log.data?.items.length && (
        <div className="overflow-x-auto rounded-lg border border-slate-200 bg-white">
          <table className="w-full text-left text-sm">
            <thead className="bg-slate-50 text-slate-600">
              <tr><th className="p-3">When</th><th className="p-3">Who</th><th className="p-3">Action</th><th className="p-3">Record</th><th className="p-3">Branch</th><th className="p-3"><span className="sr-only">Details</span></th></tr>
            </thead>
            <tbody>
              {log.data.items.map((a) => (
                <FragmentRow key={a.id} entry={a} branch={branchName(a.branch_id)} open={open === a.id} onToggle={() => setOpen(open === a.id ? null : a.id)} />
              ))}
            </tbody>
          </table>
        </div>
      )}
      {meta && (
        <div className="mt-3 flex items-center gap-3 text-sm">
          <Button variant="secondary" disabled={applied.page <= 1} onClick={() => setApplied({ ...applied, page: applied.page - 1 })}>Previous</Button>
          <span>Page {applied.page} of {pages} · {meta.total} entries</span>
          <Button variant="secondary" disabled={applied.page >= pages} onClick={() => setApplied({ ...applied, page: applied.page + 1 })}>Next</Button>
        </div>
      )}
    </>
  )
}

function FragmentRow({ entry, branch, open, onToggle }: { entry: AuditEntry; branch: string; open: boolean; onToggle: () => void }) {
  const hasDetails = entry.old_values != null || entry.new_values != null
  return (
    <>
      <tr className="border-t border-slate-100">
        <td className="whitespace-nowrap p-3">{formatDateTime(entry.created_at)}</td>
        <td className="p-3">{entry.user_name ?? 'System'}</td>
        <td className="p-3">{entry.action.replaceAll('_', ' ')}</td>
        <td className="p-3">{entry.entity_type}</td>
        <td className="p-3">{branch}</td>
        <td className="p-3 text-right">{hasDetails && <button className="text-sm underline" aria-expanded={open} onClick={onToggle}>{open ? 'Hide' : 'Changes'}</button>}</td>
      </tr>
      {open && (
        <tr className="bg-slate-50">
          <td colSpan={6} className="p-3">
            <div className="grid gap-3 md:grid-cols-2">
              <Values title="Before" value={entry.old_values} />
              <Values title="After" value={entry.new_values} />
            </div>
          </td>
        </tr>
      )}
    </>
  )
}

function Values({ title, value }: { title: string; value: unknown }) {
  const parsed = typeof value === 'string' ? safeParse(value) : value
  return (
    <div>
      <p className="mb-1 text-xs font-medium text-slate-600">{title}</p>
      <pre className="max-h-64 overflow-auto rounded bg-white p-2 text-xs">{parsed == null ? '—' : JSON.stringify(parsed, null, 2)}</pre>
    </div>
  )
}

function safeParse(value: string) {
  try { return JSON.parse(value) } catch { return value }
}
