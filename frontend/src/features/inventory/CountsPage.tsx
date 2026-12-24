import { useCallback, useState, type FormEvent } from 'react'
import { Link, useNavigate } from 'react-router-dom'
import { api, apiPage } from '../../shared/api'
import { formatDateTime, formatRs } from '../../shared/format'
import { useLoad, useSubmit } from '../../shared/hooks'
import { Badge, Button, Card, Field, FormError, Input, Modal, MoneyInput, Notice, PageHeader, Select, Status } from '../../shared/ui'
import type { Branch } from '../../shared/types'
import { useAuth } from '../../shared/use-auth'
import { COUNT_STATUS, type CountStatus, type StockCount } from './countShared'
import { locQuery, useInvCategories, useInventoryBranch, useLocationPick } from './inventoryShared'
import { LocationSelect } from './LocationSelect'

/** Stock counts (m11-spec §a): list per branch and start a new count. */
export default function CountsPage() {
  const { branches, branchId, setBranchId } = useInventoryBranch('inventory.adjust')
  const [status, setStatus] = useState<CountStatus | ''>('')
  const [starting, setStarting] = useState(false)
  const [page, setPage] = useState(1)
  const { locations } = useLocationPick(branchId)
  const list = useLoad(useCallback(() => (branchId ? apiPage<StockCount>(`/branches/${branchId}/stock/counts`, { query: { status: status || undefined, per_page: 20, page } }) : Promise.resolve(null)), [branchId, status, page]))
  const meta = list.data?.meta as unknown as { last_page?: number } | undefined
  const canSetLimit = useAuth().branchesFor('branches.manage').some((b) => b.id === branchId)

  if (!branches.length) return <><PageHeader title="Stock counts" /><p className="text-slate-500">You have no branch where you can count stock.</p></>

  return (
    <>
      <PageHeader title="Stock counts"><Button onClick={() => setStarting(true)}>Start count</Button></PageHeader>
      <div className="mb-4 flex flex-wrap items-end gap-3">
        {branches.length > 1 && (
          <div className="w-48"><Field label="Branch"><Select value={branchId} onChange={(e) => { setBranchId(e.target.value); setPage(1) }}>{branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</Select></Field></div>
        )}
        <div className="w-40"><Field label="Status"><Select value={status} onChange={(e) => { setStatus(e.target.value as CountStatus | ''); setPage(1) }}>
          <option value="">All</option>{(Object.keys(COUNT_STATUS) as CountStatus[]).map((s) => <option key={s} value={s}>{COUNT_STATUS[s][0]}</option>)}
        </Select></Field></div>
      </div>
      <Status loading={list.loading} error={list.error} empty={list.data?.items.length === 0} onRetry={list.reload} />
      {!!list.data?.items.length && (
        <div className="overflow-x-auto rounded-lg border border-slate-200 bg-white">
          <table className="w-full text-left text-sm">
            <thead className="bg-slate-50 text-slate-600"><tr><th className="p-3">Count</th><th className="p-3">Store</th><th className="p-3">Started</th><th className="p-3">Status</th><th className="p-3 text-right">Variance value</th></tr></thead>
            <tbody>
              {list.data.items.map((c) => (
                <tr key={c.id} className="border-t border-slate-100">
                  <td className="p-3 font-medium"><Link className="underline" to={`/admin/inventory/counts/${c.id}?branch=${branchId}`}>{c.count_number}</Link>{c.note && <span className="block text-xs font-normal text-slate-500">{c.note}</span>}</td>
                  <td className="p-3">{locations.find((l) => l.id === c.location_id)?.name ?? '—'}</td>
                  <td className="p-3">{formatDateTime(c.created_at)}</td>
                  <td className="p-3"><Badge tone={COUNT_STATUS[c.status][1]}>{COUNT_STATUS[c.status][0]}</Badge></td>
                  <td className="p-3 text-right tabular-nums">{c.variance_value == null ? '—' : formatRs(c.variance_value)}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
      {!!meta?.last_page && meta.last_page > 1 && (
        <div className="mt-3 flex items-center gap-3 text-sm">
          <Button variant="secondary" disabled={page <= 1} onClick={() => setPage(page - 1)}>Newer</Button>
          <span>Page {page} of {meta.last_page}</span>
          <Button variant="secondary" disabled={page >= meta.last_page} onClick={() => setPage(page + 1)}>Older</Button>
        </div>
      )}
      {canSetLimit && <div className="mt-6 max-w-xl"><ApprovalLimit key={branchId} branchId={branchId} /></div>}
      {starting && <StartCount branchId={branchId} onClose={() => setStarting(false)} />}
    </>
  )
}

function StartCount({ branchId, onClose }: { branchId: string; onClose: () => void }) {
  const navigate = useNavigate()
  const { locations, locationId, setLocationId } = useLocationPick(branchId)
  const categories = useInvCategories(branchId)
  const [categoryId, setCategoryId] = useState('')
  const [note, setNote] = useState('')
  const { busy, error, fields, run } = useSubmit()

  const start = async () => {
    let c: StockCount | null = null
    const ok = await run(async () => { c = await api<StockCount>(`/branches/${branchId}/stock/counts`, { method: 'POST', body: { ...locQuery(locationId), category_id: categoryId || null, note: note.trim() || null } }) })
    if (ok && c) navigate(`/admin/inventory/counts/${(c as StockCount).id}?branch=${branchId}`)
  }

  return (
    <Modal title="Start stock count" onClose={onClose}>
      <div className="space-y-3">
        <FormError error={error} />
        <p className="text-sm text-slate-600">The system quantity of each item is saved now. Sales made while you count are allowed for when the count is posted.</p>
        <LocationSelect locations={locations} value={locationId} onChange={setLocationId} />
        <Field label="Category" error={fields.category_id}>
          <Select value={categoryId} onChange={(e) => setCategoryId(e.target.value)}><option value="">All active items</option>{(categories.data ?? []).map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}</Select>
        </Field>
        <Field label="Note (optional)" error={fields.note}><Input value={note} maxLength={255} onChange={(e) => setNote(e.target.value)} placeholder="e.g. Month-end count" /></Field>
        <div className="flex justify-end gap-2 pt-2">
          <Button variant="secondary" onClick={onClose}>Cancel</Button>
          <Button disabled={busy} onClick={() => void start()}>{busy ? 'Starting…' : 'Start count'}</Button>
        </div>
      </div>
    </Modal>
  )
}

/** Branch setting count_approval_threshold: a count whose variance value is above it needs inventory.count.approve to post. */
function ApprovalLimit({ branchId }: { branchId: string }) {
  const branch = useLoad(useCallback(() => api<Branch>(`/branches/${branchId}`), [branchId]))
  const [value, setValue] = useState<string | null>(null)
  const [saved, setSaved] = useState(false)
  const { busy, error, fields, run } = useSubmit()
  const current = value ?? branch.data?.count_approval_threshold ?? '0.00'
  const save = async (e: FormEvent) => {
    e.preventDefault()
    setSaved(false)
    if (await run(() => api(`/branches/${branchId}`, { method: 'PATCH', body: { count_approval_threshold: current.trim() } }))) setSaved(true)
  }
  return (
    <Card title="Count approval limit">
      {branch.error ? <Status loading={false} error={branch.error} onRetry={branch.reload} /> : (
        <form className="flex flex-wrap items-end gap-3" onSubmit={(e) => void save(e)}>
          <div className="w-56"><Field label="Variance value needing approval (LKR)" error={fields.count_approval_threshold}>
            <MoneyInput value={current} disabled={branch.loading} onChange={(e) => { setSaved(false); setValue(e.target.value) }} />
          </Field></div>
          <Button type="submit" disabled={busy || branch.loading}>{busy ? 'Saving…' : 'Save'}</Button>
          <p className="basis-full text-xs text-slate-500">Shortages and surpluses are added together at standard cost. Above this value, only a manager with count approval can post. At 0, any costed variance needs approval.</p>
          {saved && <div className="basis-full"><Notice tone="success">Saved.</Notice></div>}
          <div className="basis-full"><FormError error={error} /></div>
        </form>
      )}
    </Card>
  )
}
