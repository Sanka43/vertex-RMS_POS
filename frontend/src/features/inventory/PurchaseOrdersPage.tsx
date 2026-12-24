import { useCallback, useState, type FormEvent } from 'react'
import { Link, useNavigate } from 'react-router-dom'
import { api } from '../../shared/api'
import { useLoad, useSubmit } from '../../shared/hooks'
import { formatRs } from '../../shared/format'
import { useAuth } from '../../shared/use-auth'
import type { Branch } from '../../shared/types'
import { Badge, Button, Card, Field, FormError, MoneyInput, Notice, PageHeader, Pagination, Select, Status } from '../../shared/ui'
import { useInventoryBranch } from './inventoryShared'
import { PoForm } from './PoForm'
import { purchasingPage, PO_STATUS, usePurchasingCan, type PoStatus, type PurchaseOrder } from './purchasingShared'

/** Purchase orders per branch (m11-spec §c): list by status, new draft, PO approval limit. */
export default function PurchaseOrdersPage() {
  const can = usePurchasingCan()
  const { can: canPerm } = useAuth()
  const navigate = useNavigate()
  const { branches, branchId, setBranchId } = useInventoryBranch('purchasing.view')
  const [status, setStatus] = useState<PoStatus | ''>('')
  const [page, setPage] = useState(1)
  const [creating, setCreating] = useState(false)
  const list = useLoad(useCallback(() => (branchId ? purchasingPage<PurchaseOrder>(`/branches/${branchId}/purchase-orders`, { query: { status, page, per_page: 25 } }) : Promise.resolve({ items: [], meta: { total: 0, page: 1, per_page: 25 } })), [branchId, status, page]))

  if (!branches.length) return <><PageHeader title="Purchase orders" /><p className="text-slate-500">You have no branch with purchasing access.</p></>
  return (
    <>
      <PageHeader title="Purchase orders">{can('purchasing.manage') && <Button onClick={() => setCreating(true)}>New purchase order</Button>}</PageHeader>
      <div className="mb-4 flex flex-wrap items-end gap-3">
        {branches.length > 1 && <div className="w-48"><Field label="Branch"><Select value={branchId} onChange={(e) => { setBranchId(e.target.value); setPage(1) }}>{branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</Select></Field></div>}
        <div className="w-48"><Field label="Status"><Select value={status} onChange={(e) => { setStatus(e.target.value as PoStatus | ''); setPage(1) }}>
          <option value="">All</option>{Object.entries(PO_STATUS).map(([k, v]) => <option key={k} value={k}>{v.label}</option>)}
        </Select></Field></div>
      </div>
      <Status loading={list.loading} error={list.error} empty={!list.loading && list.data?.items.length === 0} onRetry={list.reload} />
      {!!list.data?.items.length && (
        <div className="overflow-x-auto rounded-lg border border-slate-200 bg-white">
          <table className="w-full text-left text-sm">
            <thead className="bg-slate-50 text-slate-600"><tr><th className="p-3">PO</th><th className="p-3">Supplier</th><th className="p-3">Ordered</th><th className="p-3">Expected</th><th className="p-3 text-right">Total</th><th className="p-3">Status</th></tr></thead>
            <tbody>
              {list.data.items.map((po) => (
                <tr key={po.id} className="border-t border-slate-100 hover:bg-slate-50">
                  <td className="p-3 font-medium"><Link className="text-blue-700 underline" to={`/admin/purchasing/orders/${po.id}?branch=${branchId}`}>{po.po_number}</Link></td>
                  <td className="p-3">{po.supplier_name}</td>
                  <td className="p-3">{po.order_date}</td>
                  <td className="p-3">{po.expected_date ?? '—'}</td>
                  <td className="p-3 text-right tabular-nums">{formatRs(po.total)}</td>
                  <td className="p-3"><Badge tone={PO_STATUS[po.status].tone}>{PO_STATUS[po.status].label}</Badge></td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
      {list.data && <div className="mt-3"><Pagination page={page} total={list.data.meta.total} perPage={25} onPage={setPage} /></div>}
      {canPerm('branches.manage') && branchId && <div className="mt-6"><PoApprovalLimit key={branchId} branchId={branchId} /></div>}
      {creating && <PoForm branchId={branchId} order={null} onClose={() => setCreating(false)} onSaved={(po) => navigate(`/admin/purchasing/orders/${po.id}?branch=${branchId}`)} />}
    </>
  )
}

/** Branch setting po_approval_threshold: a submitted order whose total is above it waits for purchasing.approve. */
function PoApprovalLimit({ branchId }: { branchId: string }) {
  const branch = useLoad(useCallback(() => api<Branch>(`/branches/${branchId}`), [branchId]))
  const [value, setValue] = useState<string | null>(null)
  const [saved, setSaved] = useState(false)
  const { busy, error, fields, run } = useSubmit()
  const current = value ?? branch.data?.po_approval_threshold ?? '0.00'
  const save = async (e: FormEvent) => {
    e.preventDefault()
    setSaved(false)
    if (await run(() => api(`/branches/${branchId}`, { method: 'PATCH', body: { po_approval_threshold: current.trim() } }))) setSaved(true)
  }
  return (
    <Card title="Purchase order approval limit">
      {branch.error ? <Status loading={false} error={branch.error} onRetry={branch.reload} /> : (
        <form className="flex flex-wrap items-end gap-3" onSubmit={(e) => void save(e)}>
          <div className="w-56"><Field label="Order total needing approval (LKR)" error={fields.po_approval_threshold}>
            <MoneyInput value={current} disabled={branch.loading} onChange={(e) => { setSaved(false); setValue(e.target.value) }} />
          </Field></div>
          <Button type="submit" disabled={busy || branch.loading}>{busy ? 'Saving…' : 'Save'}</Button>
          <p className="basis-full text-xs text-slate-500">Orders at or under this total are placed as soon as they are submitted. Above it, a manager with purchase approval must approve. At 0, every order with a total needs approval.</p>
          {saved && <div className="basis-full"><Notice tone="success">Saved.</Notice></div>}
          <div className="basis-full"><FormError error={error} /></div>
        </form>
      )}
    </Card>
  )
}
