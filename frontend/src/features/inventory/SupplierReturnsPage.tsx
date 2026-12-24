import { useCallback, useState, type FormEvent } from 'react'
import { api } from '../../shared/api'
import { useLoad, useSubmit } from '../../shared/hooks'
import { formatDateTime, formatRs } from '../../shared/format'
import { Button, Field, FormError, Input, Modal, Notice, PageHeader, Pagination, Select, Status } from '../../shared/ui'
import { isQty, qty, useInventoryBranch, useLocationPick } from './inventoryShared'
import { ReceiptModal } from './PurchaseOrderPage'
import { purchasingPage, useActiveItems, usePurchasingCan, useSuppliers, type GoodsReceipt, type SupplierReturn } from './purchasingShared'

const EMPTY = { items: [] as never[], meta: { total: 0, page: 1, per_page: 25 } }

/** Returns to supplier per branch (m11-spec §c): list and create, against a goods receipt or not. Stock leaves at once. */
export default function SupplierReturnsPage() {
  const can = usePurchasingCan()
  const { branches, branchId, setBranchId } = useInventoryBranch('purchasing.view')
  const [page, setPage] = useState(1)
  const [creating, setCreating] = useState(false)
  const [msg, setMsg] = useState<string | null>(null)
  const [grn, setGrn] = useState<string | null>(null)
  const list = useLoad(useCallback(() => (branchId ? purchasingPage<SupplierReturn>(`/branches/${branchId}/supplier-returns`, { query: { page, per_page: 25 } }) : Promise.resolve(EMPTY)), [branchId, page]))
  if (!branches.length) return <><PageHeader title="Supplier returns" /><p className="text-slate-500">You have no branch with purchasing access.</p></>
  return (
    <>
      <PageHeader title="Supplier returns">{can('purchasing.receive') && <Button onClick={() => { setMsg(null); setCreating(true) }}>Return goods</Button>}</PageHeader>
      {branches.length > 1 && <div className="mb-4 w-48"><Field label="Branch"><Select value={branchId} onChange={(e) => { setBranchId(e.target.value); setPage(1) }}>{branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</Select></Field></div>}
      {msg && <div className="mb-3"><Notice tone="success">{msg}</Notice></div>}
      <Status loading={list.loading} error={list.error} empty={!list.loading && list.data?.items.length === 0} onRetry={list.reload} />
      {!!list.data?.items.length && (
        <ul className="divide-y divide-slate-100 rounded-lg border border-slate-200 bg-white text-sm">
          {list.data.items.map((r) => (
            <li key={r.id} className="p-3">
              <div className="flex flex-wrap justify-between gap-2">
                <span><span className="font-medium">{r.return_number}</span> · {r.supplier_name}{r.goods_receipt_id && <> · <button type="button" className="text-blue-700 underline" onClick={() => setGrn(r.goods_receipt_id)}>receipt</button></>}</span>
                <span className="tabular-nums">{formatRs(r.total)}</span>
              </div>
              <p className="text-slate-600">{r.items.map((x) => `${x.name} ${qty(x.quantity)} ${x.unit}`).join(', ')}</p>
              <p className="text-xs text-slate-500">{r.reason} · {formatDateTime(r.created_at)}</p>
            </li>
          ))}
        </ul>
      )}
      {list.data && <Pagination page={page} total={list.data.meta.total} perPage={25} onPage={setPage} />}
      {creating && <ReturnForm branchId={branchId} onClose={() => setCreating(false)} onDone={(r) => { setCreating(false); setMsg(`Returned as ${r.return_number}. Stock is reduced.`); list.reload() }} />}
      {grn && <ReceiptModal branchId={branchId} receiptId={grn} onClose={() => setGrn(null)} />}
    </>
  )
}

type Line = { inventory_item_id: string; name: string; unit: string; quantity: string; max?: string }

function ReturnForm({ branchId, onClose, onDone }: { branchId: string; onClose: () => void; onDone: (r: SupplierReturn) => void }) {
  const suppliers = useSuppliers(branchId)
  const items = useActiveItems(branchId)
  const { locations } = useLocationPick(branchId)
  const [supplierId, setSupplierId] = useState('')
  const [grnId, setGrnId] = useState('')
  const [locationId, setLocationId] = useState('')
  const [reason, setReason] = useState('')
  const [lines, setLines] = useState<Line[]>([])
  const [pick, setPick] = useState('')
  const [key] = useState(() => crypto.randomUUID())
  const receipts = useLoad(useCallback(() => (supplierId ? purchasingPage<GoodsReceipt>(`/branches/${branchId}/goods-receipts`, { query: { supplier_id: supplierId, per_page: 50 } }).then((r) => r.items) : Promise.resolve([])), [branchId, supplierId]))
  const { busy, error, fields, run, setError } = useSubmit()

  const pickGrn = async (id: string) => {
    setGrnId(id)
    setLines([])
    if (!id) return
    const g = await api<GoodsReceipt>(`/branches/${branchId}/goods-receipts/${id}`).catch(() => null)
    if (g?.items) setLines(g.items.map((l) => ({ inventory_item_id: l.inventory_item_id, name: l.name, unit: l.unit, quantity: '', max: l.quantity })))
  }
  const add = () => {
    const it = (items.data ?? []).find((i) => i.id === pick)
    if (!it || lines.some((l) => l.inventory_item_id === pick)) return
    setLines([...lines, { inventory_item_id: it.id, name: it.name, unit: it.unit ?? '', quantity: '1' }])
    setPick('')
  }
  const submit = async (e: FormEvent) => {
    e.preventDefault()
    const send = lines.filter((l) => l.quantity.trim() !== '' && Number(l.quantity) > 0)
    if (!supplierId) { setError('Pick a supplier.'); return }
    if (!send.length || !send.every((l) => isQty(l.quantity))) { setError('Enter a quantity above 0 for at least one item.'); return }
    let r: SupplierReturn | null = null
    const ok = await run(async () => {
      r = await api<SupplierReturn>(`/branches/${branchId}/supplier-returns`, { method: 'POST', headers: { 'Idempotency-Key': key }, body: {
        supplier_id: supplierId, goods_receipt_id: grnId || null, ...(locationId && !grnId ? { location_id: locationId } : {}), reason: reason.trim(),
        items: send.map((l) => ({ inventory_item_id: l.inventory_item_id, quantity: l.quantity.trim() })) } })
    })
    if (ok && r) onDone(r)
  }
  return (
    <Modal title="Return goods to supplier" onClose={onClose} wide>
      <form onSubmit={(e) => void submit(e)} className="space-y-3">
        <FormError error={error} />
        <div className="grid gap-3 sm:grid-cols-3">
          <Field label="Supplier" error={fields.supplier_id}><Select value={supplierId} onChange={(e) => { setSupplierId(e.target.value); setGrnId(''); setLines([]) }} required>
            <option value="">Pick a supplier…</option>{(suppliers.data ?? []).map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
          </Select></Field>
          <Field label="Against goods receipt" error={fields.goods_receipt_id}><Select value={grnId} disabled={!supplierId} onChange={(e) => void pickGrn(e.target.value)}>
            <option value="">None (pick items)</option>{(receipts.data ?? []).map((g) => <option key={g.id} value={g.id}>{g.receipt_number} · {g.received_date}</option>)}
          </Select></Field>
          {!grnId && <Field label="From store" error={fields.location_id}><Select value={locationId} onChange={(e) => setLocationId(e.target.value)}>
            <option value="">Default store</option>{locations.map((l) => <option key={l.id} value={l.id}>{l.name}</option>)}
          </Select></Field>}
        </div>
        <table className="w-full text-left text-sm">
          <thead className="text-slate-600"><tr><th className="p-2">Item</th>{grnId && <th className="p-2 text-right">Received</th>}<th className="p-2 w-32">Return</th><th className="p-2"><span className="sr-only">Remove</span></th></tr></thead>
          <tbody>
            {lines.map((l, i) => (
              <tr key={l.inventory_item_id} className="border-t border-slate-100">
                <td className="p-2">{l.name} <span className="text-xs text-slate-500">{l.unit}</span></td>
                {grnId && <td className="p-2 text-right tabular-nums">{qty(l.max)} {l.unit}</td>}
                <td className="p-2"><Input aria-label={`Return ${l.name}`} inputMode="decimal" value={l.quantity} placeholder="0" onChange={(e) => setLines(lines.map((x, j) => (j === i ? { ...x, quantity: e.target.value } : x)))} /></td>
                <td className="p-2 text-right">{!grnId && <Button variant="secondary" onClick={() => setLines(lines.filter((_, j) => j !== i))}>Remove</Button>}</td>
              </tr>
            ))}
            {!lines.length && <tr><td colSpan={4} className="p-2 text-slate-500">{grnId ? 'Loading the receipt…' : 'No items yet.'}</td></tr>}
          </tbody>
        </table>
        {!grnId && (
          <div className="flex items-end gap-2">
            <div className="w-72"><Field label="Add item"><Select value={pick} onChange={(e) => setPick(e.target.value)}>
              <option value="">Pick a stock item…</option>{(items.data ?? []).filter((i) => !lines.some((l) => l.inventory_item_id === i.id)).map((i) => <option key={i.id} value={i.id}>{i.name} ({i.unit})</option>)}
            </Select></Field></div>
            <Button variant="secondary" disabled={!pick} onClick={add}>Add</Button>
          </div>
        )}
        <Field label="Reason" error={fields.reason}><Input value={reason} onChange={(e) => setReason(e.target.value)} required minLength={3} maxLength={255} placeholder="Damaged on delivery" /></Field>
        <p className="text-xs text-slate-500">Stock leaves the store as soon as you confirm. Returns can’t be undone.</p>
        <div className="flex justify-end gap-2"><Button variant="secondary" onClick={onClose}>Cancel</Button><Button type="submit" disabled={busy}>{busy ? 'Returning…' : 'Return goods'}</Button></div>
      </form>
    </Modal>
  )
}
