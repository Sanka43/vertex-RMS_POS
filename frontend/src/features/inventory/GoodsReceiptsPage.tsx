import { useCallback, useState } from 'react'

import { useLoad } from '../../shared/hooks'
import { formatRs } from '../../shared/format'
import { Field, PageHeader, Pagination, Select, Status } from '../../shared/ui'
import { useInventoryBranch } from './inventoryShared'
import { ReceiptModal } from './PurchaseOrderPage'
import { purchasingPage, type GoodsReceipt } from './purchasingShared'

/** Goods receipts per branch (m11-spec §c): list, open one for its lines. Receiving happens from the purchase order. */
export default function GoodsReceiptsPage() {
  const { branches, branchId, setBranchId } = useInventoryBranch('purchasing.view')
  const [page, setPage] = useState(1)
  const [open, setOpen] = useState<string | null>(null)
  const list = useLoad(useCallback(() => (branchId ? purchasingPage<GoodsReceipt>(`/branches/${branchId}/goods-receipts`, { query: { page, per_page: 25 } }) : Promise.resolve({ items: [], meta: { total: 0, page: 1, per_page: 25 } })), [branchId, page]))
  if (!branches.length) return <><PageHeader title="Goods receipts" /><p className="text-slate-500">You have no branch with purchasing access.</p></>
  return (
    <>
      <PageHeader title="Goods receipts" />
      {branches.length > 1 && <div className="mb-4 w-48"><Field label="Branch"><Select value={branchId} onChange={(e) => { setBranchId(e.target.value); setPage(1) }}>{branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</Select></Field></div>}
      <p className="mb-3 text-sm text-slate-600">To receive goods, open the purchase order and choose Receive goods.</p>
      <Status loading={list.loading} error={list.error} empty={!list.loading && list.data?.items.length === 0} onRetry={list.reload} />
      {!!list.data?.items.length && (
        <div className="overflow-x-auto rounded-lg border border-slate-200 bg-white">
          <table className="w-full text-left text-sm">
            <thead className="bg-slate-50 text-slate-600"><tr><th className="p-3">Receipt</th><th className="p-3">PO</th><th className="p-3">Supplier</th><th className="p-3">Received</th><th className="p-3 text-right">Total</th></tr></thead>
            <tbody>
              {list.data.items.map((g) => (
                <tr key={g.id} className="border-t border-slate-100">
                  <td className="p-3"><button type="button" className="font-medium text-blue-700 underline" onClick={() => setOpen(g.id)}>{g.receipt_number}</button></td>
                  <td className="p-3">{g.po_number ?? '—'}</td><td className="p-3">{g.supplier_name}</td><td className="p-3">{g.received_date}</td>
                  <td className="p-3 text-right tabular-nums">{formatRs(g.total)}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
      {list.data && <Pagination page={page} total={list.data.meta.total} perPage={25} onPage={setPage} />}
      {open && <ReceiptModal branchId={branchId} receiptId={open} onClose={() => setOpen(null)} />}
    </>
  )
}
