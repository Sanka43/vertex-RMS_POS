import { useCallback, useState, type FormEvent } from 'react'
import { Link, useParams, useSearchParams } from 'react-router-dom'
import { api } from '../../shared/api'
import { useLoad, useSubmit } from '../../shared/hooks'
import { formatDateTime, formatRs } from '../../shared/format'
import { Badge, Button, ConfirmModal, Field, FormError, Input, Modal, Notice, PageHeader, Status, Textarea } from '../../shared/ui'
import { isQty, qty, useInventoryBranch } from './inventoryShared'
import { PoForm } from './PoForm'
import { PO_STATUS, isCost, today, usePurchasingCan, type GoodsReceipt, type PurchaseOrder } from './purchasingShared'

/** One purchase order (m11-spec §c): lines with received/remaining, submit/approve/reject/cancel, receive (partial allowed), receipts. */
export default function PurchaseOrderPage() {
  const { orderId = '' } = useParams()
  const [search] = useSearchParams()
  const { branchId: fallback } = useInventoryBranch('purchasing.view')
  const branchId = search.get('branch') ?? fallback
  const can = usePurchasingCan()
  const po = useLoad(useCallback(() => api<PurchaseOrder>(`/branches/${branchId}/purchase-orders/${orderId}`), [branchId, orderId]))
  const act = useSubmit()
  const [msg, setMsg] = useState<string | null>(null)
  const [editing, setEditing] = useState(false)
  const [rejecting, setRejecting] = useState(false)
  const [cancelling, setCancelling] = useState(false)
  const [receiving, setReceiving] = useState(false)
  const [receiptId, setReceiptId] = useState<string | null>(null)

  const action = async (verb: 'submit' | 'approve', done: string) => {
    setMsg(null)
    let res: PurchaseOrder | null = null
    if (await act.run(async () => { res = await api<PurchaseOrder>(`/branches/${branchId}/purchase-orders/${orderId}/${verb}`, { method: 'POST' }) })) {
      const r = res as PurchaseOrder | null
      setMsg(verb === 'submit' ? (r?.status === 'approved' ? 'Order placed with the supplier.' : 'Sent for approval: the total is above the branch limit.') : done)
      po.reload()
    }
  }

  const o = po.data
  return (
    <>
      <PageHeader title={o ? `Purchase order ${o.po_number}` : 'Purchase order'}><Link className="text-sm text-blue-700 underline" to="/admin/purchasing/orders">All purchase orders</Link></PageHeader>
      <Status loading={po.loading && !o} error={po.error} onRetry={po.reload} />
      {o && (
        <div className="space-y-4">
          <div className="flex flex-wrap items-center gap-3 text-sm">
            <Badge tone={PO_STATUS[o.status].tone}>{PO_STATUS[o.status].label}</Badge>
            <span>Supplier: <span className="font-medium">{o.supplier_name}</span></span>
            <span>Ordered {o.order_date}</span>{o.expected_date && <span>· Expected {o.expected_date}</span>}
            <span className="ml-auto font-semibold tabular-nums">Total {formatRs(o.total)}</span>
          </div>
          {o.note && <p className="text-sm text-slate-600">Note: {o.note}</p>}
          {o.status === 'draft' && o.rejection_note && <Notice>Sent back by the approver: {o.rejection_note}</Notice>}
          {msg && <Notice tone="success">{msg}</Notice>}
          <FormError error={act.error} />
          <div className="flex flex-wrap gap-2">
            {o.status === 'draft' && can('purchasing.manage') && <>
              <Button variant="secondary" onClick={() => setEditing(true)}>Edit</Button>
              <Button disabled={act.busy} onClick={() => void action('submit', '')}>Submit</Button>
            </>}
            {o.status === 'submitted' && can('purchasing.approve') && <>
              <Button disabled={act.busy} onClick={() => void action('approve', 'Order approved and placed.')}>Approve</Button>
              <Button variant="secondary" onClick={() => setRejecting(true)}>Send back</Button>
            </>}
            {(o.status === 'approved' || o.status === 'partially_received') && can('purchasing.receive') && <Button onClick={() => setReceiving(true)}>Receive goods</Button>}
            {['draft', 'submitted', 'approved'].includes(o.status) && can('purchasing.manage') && <Button variant="danger" onClick={() => setCancelling(true)}>Cancel order</Button>}
          </div>
          <div className="overflow-x-auto rounded-lg border border-slate-200 bg-white">
            <table className="w-full text-left text-sm">
              <thead className="bg-slate-50 text-slate-600"><tr><th className="p-3">Item</th><th className="p-3 text-right">Ordered</th><th className="p-3 text-right">Unit cost</th><th className="p-3 text-right">Received</th><th className="p-3 text-right">Still to come</th><th className="p-3 text-right">Line</th></tr></thead>
              <tbody>
                {o.items?.map((l) => (
                  <tr key={l.id} className="border-t border-slate-100">
                    <td className="p-3">{l.name} <span className="text-xs text-slate-500">{l.item_code}</span></td>
                    <td className="p-3 text-right tabular-nums">{qty(l.quantity)} {l.unit}</td>
                    <td className="p-3 text-right tabular-nums">{formatRs(l.unit_cost)}</td>
                    <td className="p-3 text-right tabular-nums">{qty(l.received_base_quantity)} {l.base_unit}</td>
                    <td className="p-3 text-right tabular-nums">{qty(l.remaining_base_quantity)} {l.base_unit}</td>
                    <td className="p-3 text-right tabular-nums">{formatRs(l.line_total)}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
          <div>
            <h2 className="mb-2 font-semibold">Goods receipts</h2>
            {!o.receipts?.length ? <p className="text-sm text-slate-500">Nothing received yet.</p> : (
              <ul className="divide-y divide-slate-100 rounded-lg border border-slate-200 bg-white text-sm">
                {o.receipts.map((r) => (
                  <li key={r.id} className="flex items-center justify-between p-3">
                    <button type="button" className="text-blue-700 underline" onClick={() => setReceiptId(r.id)}>{r.receipt_number}</button>
                    <span>{r.received_date}</span><span className="tabular-nums">{formatRs(r.total)}</span>
                  </li>
                ))}
              </ul>
            )}
          </div>
        </div>
      )}
      {editing && o && <PoForm branchId={branchId} order={o} onClose={() => setEditing(false)} onSaved={() => { setEditing(false); setMsg('Draft saved.'); po.reload() }} />}
      {rejecting && <RejectModal branchId={branchId} orderId={orderId} onClose={() => setRejecting(false)} onDone={() => { setRejecting(false); setMsg('Sent back to draft.'); po.reload() }} />}
      {cancelling && <CancelPo branchId={branchId} orderId={orderId} onClose={() => setCancelling(false)} onDone={() => { setCancelling(false); setMsg('Order cancelled.'); po.reload() }} />}
      {receiving && o && <ReceiveModal branchId={branchId} order={o} onClose={() => setReceiving(false)} onDone={(g) => { setReceiving(false); setMsg(`Received as ${g.receipt_number}. Stock is updated.`); po.reload() }} />}
      {receiptId && <ReceiptModal branchId={branchId} receiptId={receiptId} onClose={() => setReceiptId(null)} />}
    </>
  )
}

function RejectModal({ branchId, orderId, onClose, onDone }: { branchId: string; orderId: string; onClose: () => void; onDone: () => void }) {
  const [note, setNote] = useState('')
  const { busy, error, fields, run } = useSubmit()
  const submit = async (e: FormEvent) => {
    e.preventDefault()
    if (await run(() => api(`/branches/${branchId}/purchase-orders/${orderId}/reject`, { method: 'POST', body: { note: note.trim() } }))) onDone()
  }
  return (
    <Modal title="Send back to draft" onClose={onClose}>
      <form onSubmit={(e) => void submit(e)} className="space-y-3">
        <FormError error={error} />
        <Field label="What should change?" error={fields.note}><Textarea value={note} onChange={(e) => setNote(e.target.value)} required minLength={3} maxLength={255} rows={3} /></Field>
        <div className="flex justify-end gap-2"><Button variant="secondary" onClick={onClose}>Cancel</Button><Button type="submit" disabled={busy}>{busy ? 'Sending…' : 'Send back'}</Button></div>
      </form>
    </Modal>
  )
}

function CancelPo({ branchId, orderId, onClose, onDone }: { branchId: string; orderId: string; onClose: () => void; onDone: () => void }) {
  const { busy, error, run } = useSubmit()
  return <ConfirmModal title="Cancel this order?" body="The supplier order is cancelled. This cannot be undone." confirmLabel="Cancel order" danger busy={busy} error={error}
    onClose={onClose} onConfirm={() => void run(() => api(`/branches/${branchId}/purchase-orders/${orderId}/cancel`, { method: 'POST' })).then((ok) => ok && onDone())} />
}

/** Receive against the PO in base units; a partial receipt leaves the rest open. Sends an Idempotency-Key. */
function ReceiveModal({ branchId, order, onClose, onDone }: { branchId: string; order: PurchaseOrder; onClose: () => void; onDone: (g: GoodsReceipt) => void }) {
  const open = (order.items ?? []).filter((l) => Number(l.remaining_base_quantity) > 0)
  const [lines, setLines] = useState(() => open.map((l) => ({ id: l.id, quantity: String(Number(l.remaining_base_quantity)), unit_cost: '', batch_number: '', expiry_date: '' })))
  const [date, setDate] = useState(today())
  const [ref, setRef] = useState('')
  const [note, setNote] = useState('')
  const [key] = useState(() => crypto.randomUUID())
  const { busy, error, fields, run, setError } = useSubmit()
  const edit = (i: number, patch: Partial<(typeof lines)[number]>) => setLines(lines.map((l, j) => (j === i ? { ...l, ...patch } : l)))
  const submit = async (e: FormEvent) => {
    e.preventDefault()
    const send = lines.filter((l) => l.quantity.trim() !== '' && Number(l.quantity) > 0)
    if (!send.length || !send.every((l) => isQty(l.quantity) && (l.unit_cost.trim() === '' || isCost(l.unit_cost)))) { setError('Enter a received quantity above 0 for at least one item. Costs take up to 4 decimals.'); return }
    let g: GoodsReceipt | null = null
    const ok = await run(async () => {
      g = await api<GoodsReceipt>(`/branches/${branchId}/purchase-orders/${order.id}/receipts`, {
        method: 'POST', headers: { 'Idempotency-Key': key },
        body: { received_date: date, supplier_reference: ref.trim() || null, note: note.trim() || null,
          items: send.map((l) => ({ purchase_order_item_id: l.id, quantity: l.quantity.trim(), ...(l.unit_cost.trim() ? { unit_cost: l.unit_cost.trim() } : {}),
            batch_number: l.batch_number.trim() || null, expiry_date: l.expiry_date || null })) },
      })
    })
    if (ok && g) onDone(g)
  }
  return (
    <Modal title={`Receive goods for ${order.po_number}`} onClose={onClose} wide>
      <form onSubmit={(e) => void submit(e)} className="space-y-3">
        <FormError error={error} />
        <p className="text-sm text-slate-600">Enter what arrived, in the order’s unit. Leave a line at 0 if it didn’t come; the rest stays open for a later delivery. Leave cost empty to use the order cost.</p>
        <table className="w-full text-left text-sm">
          <thead className="text-slate-600"><tr><th className="p-2">Item</th><th className="p-2 text-right">Still to come</th><th className="p-2 w-28">Received</th><th className="p-2 w-36">Cost per base unit</th><th className="p-2 w-32">Batch no.</th><th className="p-2 w-40">Expiry</th></tr></thead>
          <tbody>
            {open.map((l, i) => (
              <tr key={l.id} className="border-t border-slate-100">
                <td className="p-2">{l.name}</td>
                <td className="p-2 text-right tabular-nums">{qty(l.remaining_base_quantity)} {l.base_unit}</td>
                <td className="p-2"><Input aria-label={`Received ${l.name}`} inputMode="decimal" value={lines[i].quantity} onChange={(e) => edit(i, { quantity: e.target.value })} /></td>
                <td className="p-2"><Input aria-label={`Cost ${l.name}`} inputMode="decimal" value={lines[i].unit_cost} onChange={(e) => edit(i, { unit_cost: e.target.value })} placeholder="Order cost" /></td>
                <td className="p-2"><Input aria-label={`Batch number ${l.name}`} value={lines[i].batch_number} onChange={(e) => edit(i, { batch_number: e.target.value })} maxLength={40} placeholder="Optional" /></td>
                <td className="p-2"><Input aria-label={`Expiry date ${l.name}`} type="date" value={lines[i].expiry_date} onChange={(e) => edit(i, { expiry_date: e.target.value })} /></td>
              </tr>
            ))}
          </tbody>
        </table>
        <div className="grid gap-3 sm:grid-cols-3">
          <Field label="Received on" error={fields.received_date}><Input type="date" value={date} onChange={(e) => setDate(e.target.value)} /></Field>
          <Field label="Supplier delivery note no." error={fields.supplier_reference}><Input value={ref} onChange={(e) => setRef(e.target.value)} maxLength={60} /></Field>
          <Field label="Note" error={fields.note}><Input value={note} onChange={(e) => setNote(e.target.value)} maxLength={255} /></Field>
        </div>
        <div className="flex justify-end gap-2"><Button variant="secondary" onClick={onClose}>Cancel</Button><Button type="submit" disabled={busy}>{busy ? 'Receiving…' : 'Receive'}</Button></div>
      </form>
    </Modal>
  )
}

export function ReceiptModal({ branchId, receiptId, onClose }: { branchId: string; receiptId: string; onClose: () => void }) {
  const g = useLoad(useCallback(() => api<GoodsReceipt>(`/branches/${branchId}/goods-receipts/${receiptId}`), [branchId, receiptId]))
  return (
    <Modal title={g.data ? `Goods receipt ${g.data.receipt_number}` : 'Goods receipt'} onClose={onClose} wide>
      <Status loading={g.loading} error={g.error} onRetry={g.reload} />
      {g.data && (
        <div className="space-y-3 text-sm">
          <p>{g.data.supplier_name} · PO {g.data.po_number ?? '—'} · received {g.data.received_date}{g.data.supplier_reference && ` · delivery note ${g.data.supplier_reference}`}</p>
          <p className="text-xs text-slate-500">Recorded {formatDateTime(g.data.created_at)}{g.data.note && ` · ${g.data.note}`}</p>
          <table className="w-full text-left">
            <thead className="text-slate-600"><tr><th className="p-2">Item</th><th className="p-2">Batch</th><th className="p-2">Expiry</th><th className="p-2 text-right">Quantity</th><th className="p-2 text-right">Unit cost</th><th className="p-2 text-right">Line</th></tr></thead>
            <tbody>{g.data.items?.map((l) => <tr key={l.id} className="border-t border-slate-100"><td className="p-2">{l.name}</td><td className="p-2">{l.batch_number ?? '—'}</td><td className="p-2">{l.expiry_date?.slice(0, 10) ?? '—'}</td><td className="p-2 text-right tabular-nums">{qty(l.quantity)} {l.unit}</td><td className="p-2 text-right tabular-nums">{formatRs(l.unit_cost)}</td><td className="p-2 text-right tabular-nums">{formatRs(l.line_total)}</td></tr>)}</tbody>
          </table>
          <p className="text-right font-semibold tabular-nums">Total {formatRs(g.data.total)}</p>
        </div>
      )}
    </Modal>
  )
}
