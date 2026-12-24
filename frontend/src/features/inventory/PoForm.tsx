import { useState, type FormEvent } from 'react'
import { api } from '../../shared/api'
import { useSubmit } from '../../shared/hooks'
import { formatRs } from '../../shared/format'
import { Button, Field, FormError, Input, Modal, Select } from '../../shared/ui'
import { isQty, useLocationPick } from './inventoryShared'
import { isCost, today, useActiveItems, useSuppliers, type PurchaseOrder } from './purchasingShared'

type Line = { inventory_item_id: string; quantity: string; unit_cost: string; unit_id?: string; unit?: string }

/** Create or edit a draft purchase order. Lines are entered in the item's base unit. Create sends an Idempotency-Key. */
export function PoForm({ branchId, order, onClose, onSaved }: { branchId: string; order: PurchaseOrder | null; onClose: () => void; onSaved: (po: PurchaseOrder) => void }) {
  const suppliers = useSuppliers(branchId, 'active')
  const items = useActiveItems(branchId)
  const { locations } = useLocationPick(branchId)
  const [supplierId, setSupplierId] = useState(order?.supplier_id ?? '')
  const [locationId, setLocationId] = useState(order?.location_id ?? '')
  const [orderDate, setOrderDate] = useState(order?.order_date ?? today())
  const [expected, setExpected] = useState(order?.expected_date ?? '')
  const [note, setNote] = useState(order?.note ?? '')
  const [lines, setLines] = useState<Line[]>(order?.items?.map((l) => ({ inventory_item_id: l.inventory_item_id, quantity: String(Number(l.quantity)), unit_cost: String(Number(l.unit_cost)), unit_id: l.unit_id, unit: l.unit })) ?? [])
  const [pick, setPick] = useState('')
  const [key] = useState(() => crypto.randomUUID())
  const { busy, error, fields, run, setError } = useSubmit()
  const byId = new Map((items.data ?? []).map((i) => [i.id, i]))
  const total = lines.reduce((s, l) => s + (Number(l.quantity) || 0) * (Number(l.unit_cost) || 0), 0)
  const edit = (i: number, patch: Partial<Line>) => setLines(lines.map((l, j) => (j === i ? { ...l, ...patch } : l)))
  const add = () => {
    if (!pick || lines.some((l) => l.inventory_item_id === pick)) return
    const it = byId.get(pick)
    setLines([...lines, { inventory_item_id: pick, quantity: it?.reorder_quantity ? String(Number(it.reorder_quantity)) : '1', unit_cost: it?.standard_cost ? String(Number(it.standard_cost)) : '' }])
    setPick('')
  }

  const submit = async (e: FormEvent) => {
    e.preventDefault()
    if (!supplierId) { setError('Pick a supplier.'); return }
    if (!lines.length || !lines.every((l) => isQty(l.quantity) && Number(l.quantity) > 0 && isCost(l.unit_cost))) { setError('Add at least one item with a quantity above 0 and a unit cost (up to 4 decimals).'); return }
    const body = { supplier_id: supplierId, location_id: locationId || null, order_date: orderDate, expected_date: expected || null, note: note.trim() || null,
      items: lines.map((l) => ({ inventory_item_id: l.inventory_item_id, quantity: l.quantity.trim(), unit_cost: l.unit_cost.trim(), ...(l.unit_id ? { unit_id: l.unit_id } : {}) })) }
    let saved: PurchaseOrder | null = null
    const ok = await run(async () => {
      saved = await api<PurchaseOrder>(order ? `/branches/${branchId}/purchase-orders/${order.id}` : `/branches/${branchId}/purchase-orders`, {
        method: order ? 'PUT' : 'POST', body, headers: order ? undefined : { 'Idempotency-Key': key },
      })
    })
    if (ok && saved) onSaved(saved)
  }

  return (
    <Modal title={order ? `Edit ${order.po_number}` : 'New purchase order'} onClose={onClose} wide>
      <form onSubmit={(e) => void submit(e)} className="space-y-3">
        <FormError error={error} />
        <div className="grid gap-3 sm:grid-cols-2">
          <Field label="Supplier" error={fields.supplier_id}><Select value={supplierId} onChange={(e) => setSupplierId(e.target.value)} required>
            <option value="">Pick a supplier…</option>{(suppliers.data ?? []).map((s) => <option key={s.id} value={s.id}>{s.name} ({s.supplier_code})</option>)}
          </Select></Field>
          <Field label="Deliver to store" error={fields.location_id}><Select value={locationId} onChange={(e) => setLocationId(e.target.value)}>
            <option value="">Default store</option>{locations.map((l) => <option key={l.id} value={l.id}>{l.name}</option>)}
          </Select></Field>
          <Field label="Order date" error={fields.order_date}><Input type="date" value={orderDate} onChange={(e) => setOrderDate(e.target.value)} required /></Field>
          <Field label="Expected delivery" error={fields.expected_date}><Input type="date" value={expected} min={orderDate} onChange={(e) => setExpected(e.target.value)} /></Field>
        </div>
        {!suppliers.loading && !suppliers.data?.length && <p className="text-sm text-amber-700">No active suppliers. Add one under Suppliers first.</p>}
        <div className="rounded-lg border border-slate-200">
          <table className="w-full text-left text-sm">
            <thead className="bg-slate-50 text-slate-600"><tr><th className="p-2">Item</th><th className="p-2 w-28">Quantity</th><th className="p-2 w-32">Unit cost (Rs)</th><th className="p-2 text-right">Line</th><th className="p-2"><span className="sr-only">Remove</span></th></tr></thead>
            <tbody>
              {lines.map((l, i) => {
                const it = byId.get(l.inventory_item_id)
                return (
                  <tr key={l.inventory_item_id} className="border-t border-slate-100">
                    <td className="p-2">{it?.name ?? order?.items?.find((x) => x.inventory_item_id === l.inventory_item_id)?.name ?? '…'} <span className="text-xs text-slate-500">{l.unit ?? it?.unit}</span></td>
                    <td className="p-2"><Input aria-label="Quantity" inputMode="decimal" value={l.quantity} onChange={(e) => edit(i, { quantity: e.target.value })} /></td>
                    <td className="p-2"><Input aria-label="Unit cost" inputMode="decimal" value={l.unit_cost} onChange={(e) => edit(i, { unit_cost: e.target.value })} placeholder="0.00" /></td>
                    <td className="p-2 text-right tabular-nums">{formatRs((Number(l.quantity) || 0) * (Number(l.unit_cost) || 0))}</td>
                    <td className="p-2 text-right"><Button variant="secondary" onClick={() => setLines(lines.filter((_, j) => j !== i))}>Remove</Button></td>
                  </tr>
                )
              })}
              {!lines.length && <tr><td colSpan={5} className="p-3 text-slate-500">No items yet.</td></tr>}
            </tbody>
          </table>
        </div>
        <div className="flex flex-wrap items-end gap-2">
          <div className="w-72"><Field label="Add item"><Select value={pick} onChange={(e) => setPick(e.target.value)}>
            <option value="">Pick a stock item…</option>
            {(items.data ?? []).filter((i) => !lines.some((l) => l.inventory_item_id === i.id)).map((i) => <option key={i.id} value={i.id}>{i.name} ({i.unit})</option>)}
          </Select></Field></div>
          <Button variant="secondary" disabled={!pick} onClick={add}>Add</Button>
          <span className="ml-auto text-sm">Total before tax: <span className="font-semibold tabular-nums">{formatRs(total)}</span></span>
        </div>
        <Field label="Note" error={fields.note}><Input value={note} onChange={(e) => setNote(e.target.value)} maxLength={255} /></Field>
        <div className="flex justify-end gap-2 pt-2">
          <Button variant="secondary" onClick={onClose}>Cancel</Button>
          <Button type="submit" disabled={busy}>{busy ? 'Saving…' : 'Save draft'}</Button>
        </div>
      </form>
    </Modal>
  )
}
