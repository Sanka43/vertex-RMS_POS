import { useCallback, useState, type FormEvent } from 'react'
import { api } from '../../shared/api'
import { useLoad, useSubmit } from '../../shared/hooks'
import { formatRs } from '../../shared/format'
import { Badge, Button, ConfirmModal, Field, FormError, Input, Modal, MoneyInput, Notice, PageHeader, Pagination, Select, Status, Toggle } from '../../shared/ui'
import { useInventoryBranch } from './inventoryShared'
import { purchasingPage, INVOICE_STATUS, PAY_METHODS, isMoney, today, usePurchasingCan, useSuppliers, type InvoiceStatus, type PayMethod, type PurchaseOrder, type SupplierInvoice } from './purchasingShared'

const EMPTY = { items: [] as never[], meta: { total: 0, page: 1, per_page: 25 } }

/** Supplier invoices per branch (m11-spec §c): list (status, overdue), record, detail with reconciliation and payments, pay, cancel. */
export default function SupplierInvoicesPage() {
  const can = usePurchasingCan()
  const { branches, branchId, setBranchId } = useInventoryBranch('purchasing.view')
  const [status, setStatus] = useState<InvoiceStatus | ''>('')
  const [overdue, setOverdue] = useState(false)
  const [page, setPage] = useState(1)
  const [creating, setCreating] = useState(false)
  const [open, setOpen] = useState<string | null>(null)
  const list = useLoad(useCallback(() => (branchId ? purchasingPage<SupplierInvoice>(`/branches/${branchId}/supplier-invoices`, { query: { status, overdue: overdue ? 1 : undefined, page, per_page: 25 } }) : Promise.resolve(EMPTY)), [branchId, status, overdue, page]))
  if (!branches.length) return <><PageHeader title="Supplier invoices" /><p className="text-slate-500">You have no branch with purchasing access.</p></>
  return (
    <>
      <PageHeader title="Supplier invoices">{can('purchasing.manage') && <Button onClick={() => setCreating(true)}>Record invoice</Button>}</PageHeader>
      <div className="mb-4 flex flex-wrap items-end gap-3">
        {branches.length > 1 && <div className="w-48"><Field label="Branch"><Select aria-label="Branch" value={branchId} onChange={(e) => { setBranchId(e.target.value); setPage(1) }}>{branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</Select></Field></div>}
        <div className="w-44"><Field label="Status"><Select aria-label="Status" value={status} onChange={(e) => { setStatus(e.target.value as InvoiceStatus | ''); setPage(1) }}>
          <option value="">All</option>{Object.entries(INVOICE_STATUS).map(([k, v]) => <option key={k} value={k}>{v.label}</option>)}
        </Select></Field></div>
        <div className="pb-2"><Toggle checked={overdue} onChange={(v) => { setOverdue(v); setPage(1) }} label="Overdue only" /></div>
      </div>
      <Status loading={list.loading} error={list.error} empty={!list.loading && list.data?.items.length === 0} onRetry={list.reload} />
      {!!list.data?.items.length && (
        <div className="overflow-x-auto rounded-lg border border-slate-200 bg-white">
          <table className="w-full text-left text-sm">
            <thead className="bg-slate-50 text-slate-600"><tr><th className="p-3">Invoice</th><th className="p-3">Supplier</th><th className="p-3">Date</th><th className="p-3">Due</th><th className="p-3 text-right">Total</th><th className="p-3 text-right">Balance</th><th className="p-3">Status</th></tr></thead>
            <tbody>
              {list.data.items.map((i) => (
                <tr key={i.id} className="border-t border-slate-100">
                  <td className="p-3"><button type="button" className="font-medium text-blue-700 underline" onClick={() => setOpen(i.id)}>{i.invoice_number}</button></td>
                  <td className="p-3">{i.supplier_name}</td><td className="p-3">{i.invoice_date}</td>
                  <td className="p-3">{i.due_date}{i.is_overdue && <span className="ml-1"><Badge tone="red">Overdue</Badge></span>}</td>
                  <td className="p-3 text-right tabular-nums">{formatRs(i.total)}</td><td className="p-3 text-right tabular-nums">{formatRs(i.balance)}</td>
                  <td className="p-3"><Badge tone={INVOICE_STATUS[i.status].tone}>{INVOICE_STATUS[i.status].label}</Badge></td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
      {list.data && <Pagination page={page} total={list.data.meta.total} perPage={25} onPage={setPage} />}
      {creating && <InvoiceForm branchId={branchId} onClose={() => setCreating(false)} onSaved={(inv) => { setCreating(false); list.reload(); setOpen(inv.id) }} />}
      {open && <InvoiceModal branchId={branchId} invoiceId={open} onClose={() => setOpen(null)} onChanged={list.reload} />}
    </>
  )
}

function InvoiceForm({ branchId, onClose, onSaved }: { branchId: string; onClose: () => void; onSaved: (inv: SupplierInvoice) => void }) {
  const suppliers = useSuppliers(branchId)
  const [f, setF] = useState({ supplier_id: '', purchase_order_id: '', invoice_number: '', invoice_date: today(), due_date: '', subtotal: '', tax_total: '', note: '' })
  const set = (k: keyof typeof f) => (e: { target: { value: string } }) => setF({ ...f, [k]: e.target.value })
  const orders = useLoad(useCallback(() => (f.supplier_id ? purchasingPage<PurchaseOrder>(`/branches/${branchId}/purchase-orders`, { query: { supplier_id: f.supplier_id, per_page: 100 } }).then((r) => r.items.filter((o) => o.status !== 'draft' && o.status !== 'cancelled')) : Promise.resolve([])), [branchId, f.supplier_id]))
  const { busy, error, fields, run, setError } = useSubmit()
  const submit = async (e: FormEvent) => {
    e.preventDefault()
    if (!isMoney(f.subtotal) || (f.tax_total.trim() && !isMoney(f.tax_total))) { setError('Enter amounts in rupees with up to 2 decimals.'); return }
    let inv: SupplierInvoice | null = null
    const ok = await run(async () => {
      inv = await api<SupplierInvoice>(`/branches/${branchId}/supplier-invoices`, { method: 'POST', body: {
        supplier_id: f.supplier_id, purchase_order_id: f.purchase_order_id || null, invoice_number: f.invoice_number.trim(), invoice_date: f.invoice_date,
        due_date: f.due_date || null, subtotal: f.subtotal.trim(), tax_total: f.tax_total.trim() || null, note: f.note.trim() || null } })
    })
    if (ok && inv) onSaved(inv)
  }
  return (
    <Modal title="Record supplier invoice" onClose={onClose} wide>
      <form onSubmit={(e) => void submit(e)} className="grid gap-3 sm:grid-cols-2">
        <div className="sm:col-span-2"><FormError error={error} /></div>
        <Field label="Supplier" error={fields.supplier_id}><Select aria-label="Supplier" value={f.supplier_id} onChange={(e) => setF({ ...f, supplier_id: e.target.value, purchase_order_id: '' })} required>
          <option value="">Pick a supplier…</option>{(suppliers.data ?? []).map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
        </Select></Field>
        <Field label="Purchase order (optional)" error={fields.purchase_order_id}><Select aria-label="Purchase order (optional)" value={f.purchase_order_id} onChange={set('purchase_order_id')} disabled={!f.supplier_id}>
          <option value="">None</option>{(orders.data ?? []).map((o) => <option key={o.id} value={o.id}>{o.po_number} · {formatRs(o.total)}</option>)}
        </Select></Field>
        <Field label="Invoice number" error={fields.invoice_number}><Input aria-label="Invoice number" value={f.invoice_number} onChange={set('invoice_number')} required maxLength={60} /></Field>
        <Field label="Invoice date" error={fields.invoice_date}><Input aria-label="Invoice date" type="date" value={f.invoice_date} onChange={set('invoice_date')} /></Field>
        <Field label="Subtotal (LKR)" error={fields.subtotal}><MoneyInput aria-label="Subtotal (LKR)" value={f.subtotal} onChange={set('subtotal')} required /></Field>
        <Field label="Tax (LKR)" error={fields.tax_total}><MoneyInput aria-label="Tax (LKR)" value={f.tax_total} onChange={set('tax_total')} /></Field>
        <Field label="Due date (blank = supplier terms)" error={fields.due_date}><Input aria-label="Due date (blank = supplier terms)" type="date" value={f.due_date} min={f.invoice_date} onChange={set('due_date')} /></Field>
        <Field label="Note" error={fields.note}><Input aria-label="Note" value={f.note} onChange={set('note')} maxLength={255} /></Field>
        <div className="flex justify-end gap-2 pt-2 sm:col-span-2"><Button variant="secondary" onClick={onClose}>Cancel</Button><Button type="submit" disabled={busy}>{busy ? 'Saving…' : 'Record invoice'}</Button></div>
      </form>
    </Modal>
  )
}

function InvoiceModal({ branchId, invoiceId, onClose, onChanged }: { branchId: string; invoiceId: string; onClose: () => void; onChanged: () => void }) {
  const can = usePurchasingCan()
  const inv = useLoad(useCallback(() => api<SupplierInvoice>(`/branches/${branchId}/supplier-invoices/${invoiceId}`), [branchId, invoiceId]))
  const [paying, setPaying] = useState(false)
  const [cancelling, setCancelling] = useState(false)
  const [msg, setMsg] = useState<string | null>(null)
  const cancel = useSubmit()
  const i = inv.data
  const r = i?.reconciliation
  return (
    <Modal title={i ? `Invoice ${i.invoice_number}` : 'Supplier invoice'} onClose={onClose} wide>
      <Status loading={inv.loading && !i} error={inv.error} onRetry={inv.reload} />
      {i && (
        <div className="space-y-4 text-sm">
          <div className="flex flex-wrap items-center gap-3">
            <Badge tone={INVOICE_STATUS[i.status].tone}>{INVOICE_STATUS[i.status].label}</Badge>{i.is_overdue && <Badge tone="red">Overdue</Badge>}
            <span>{i.supplier_name}</span><span>Dated {i.invoice_date} · due {i.due_date}</span>
          </div>
          {msg && <Notice tone="success">{msg}</Notice>}
          <dl className="grid max-w-sm grid-cols-2 gap-1">
            <dt className="text-slate-500">Subtotal</dt><dd className="text-right tabular-nums">{formatRs(i.subtotal)}</dd>
            <dt className="text-slate-500">Tax</dt><dd className="text-right tabular-nums">{formatRs(i.tax_total)}</dd>
            <dt className="font-medium">Total</dt><dd className="text-right font-medium tabular-nums">{formatRs(i.total)}</dd>
            <dt className="text-slate-500">Paid</dt><dd className="text-right tabular-nums">{formatRs(i.amount_paid)}</dd>
            <dt className="font-semibold">Balance</dt><dd className="text-right font-semibold tabular-nums">{formatRs(i.balance)}</dd>
          </dl>
          {r ? (
            <div className="rounded-lg border border-slate-200 p-3">
              <h3 className="mb-2 font-semibold">Check against deliveries</h3>
              <dl className="grid max-w-sm grid-cols-2 gap-1">
                <dt className="text-slate-500">Received value</dt><dd className="text-right tabular-nums">{formatRs(r.received_value)}</dd>
                <dt className="text-slate-500">Returned</dt><dd className="text-right tabular-nums">−{formatRs(r.returned_value)}</dd>
                <dt className="text-slate-500">Net received</dt><dd className="text-right tabular-nums">{formatRs(r.net_received_value)}</dd>
                <dt className="font-medium">Invoice subtotal − net</dt><dd className={`text-right font-medium tabular-nums ${Number(r.difference) !== 0 ? 'text-amber-700' : 'text-emerald-700'}`}>{formatRs(r.difference)}</dd>
              </dl>
              {Number(r.difference) !== 0 && <p className="mt-2 text-xs text-amber-700">The invoice doesn’t match what was received. Check with the supplier before paying.</p>}
            </div>
          ) : <p className="text-xs text-slate-500">Not linked to a purchase order, so there is no delivery check.</p>}
          <div>
            <h3 className="mb-2 font-semibold">Payments</h3>
            {!i.payments?.length ? <p className="text-slate-500">No payments yet.</p> : (
              <ul className="divide-y divide-slate-100 rounded-lg border border-slate-200">
                {i.payments.map((p) => <li key={p.id} className="flex justify-between p-2"><span>{PAY_METHODS[p.payment_method] ?? p.payment_method}{p.reference && ` · ${p.reference}`} <span className="text-xs text-slate-500">{p.paid_at.slice(0, 10)}</span></span><span className="tabular-nums">{formatRs(p.amount)}</span></li>)}
              </ul>
            )}
          </div>
          <FormError error={cancel.error} />
          <div className="flex justify-end gap-2">
            {can('purchasing.manage') && (i.status === 'unpaid') && <Button variant="danger" onClick={() => setCancelling(true)}>Cancel invoice</Button>}
            {can('purchasing.pay') && (i.status === 'unpaid' || i.status === 'partially_paid') && <Button onClick={() => setPaying(true)}>Record payment</Button>}
          </div>
        </div>
      )}
      {paying && i && <PayModal branchId={branchId} invoice={i} onClose={() => setPaying(false)} onDone={() => { setPaying(false); setMsg('Payment recorded.'); inv.reload(); onChanged() }} />}
      {cancelling && <ConfirmModal title="Cancel this invoice?" body="A cancelled invoice can’t be paid. Its number can be used again for this supplier." confirmLabel="Cancel invoice" danger busy={cancel.busy} error={cancel.error}
        onClose={() => setCancelling(false)} onConfirm={() => void cancel.run(() => api(`/branches/${branchId}/supplier-invoices/${invoiceId}/cancel`, { method: 'POST' })).then((ok) => { setCancelling(false); if (ok) { setMsg('Invoice cancelled.'); inv.reload(); onChanged() } })} />}
    </Modal>
  )
}

function PayModal({ branchId, invoice, onClose, onDone }: { branchId: string; invoice: SupplierInvoice; onClose: () => void; onDone: () => void }) {
  const [amount, setAmount] = useState(invoice.balance)
  const [method, setMethod] = useState<PayMethod>('bank_transfer')
  const [ref, setRef] = useState('')
  const [key] = useState(() => crypto.randomUUID())
  const { busy, error, fields, run, setError } = useSubmit()
  const submit = async (e: FormEvent) => {
    e.preventDefault()
    if (!isMoney(amount) || Number(amount) <= 0) { setError('Enter an amount above 0, up to 2 decimals.'); return }
    if (Number(amount) > Number(invoice.balance)) { setError(`The balance is ${formatRs(invoice.balance)}. Pay that or less.`); return }
    if (await run(() => api(`/branches/${branchId}/supplier-invoices/${invoice.id}/payments`, { method: 'POST', headers: { 'Idempotency-Key': key }, body: { amount: amount.trim(), payment_method: method, reference: ref.trim() || null } }))) onDone()
  }
  return (
    <Modal title={`Pay ${invoice.invoice_number}`} onClose={onClose}>
      <form onSubmit={(e) => void submit(e)} className="space-y-3">
        <FormError error={error} />
        <p className="text-sm">Balance: <span className="font-semibold tabular-nums">{formatRs(invoice.balance)}</span></p>
        <Field label="Amount (LKR)" error={fields.amount}><MoneyInput aria-label="Amount (LKR)" value={amount} onChange={(e) => setAmount(e.target.value)} required /></Field>
        <Field label="Method" error={fields.payment_method}><Select aria-label="Method" value={method} onChange={(e) => setMethod(e.target.value as PayMethod)}>{Object.entries(PAY_METHODS).map(([k, v]) => <option key={k} value={k}>{v}</option>)}</Select></Field>
        <Field label="Reference (cheque or transfer no.)" error={fields.reference}><Input aria-label="Reference (cheque or transfer no.)" value={ref} onChange={(e) => setRef(e.target.value)} maxLength={60} /></Field>
        <div className="flex justify-end gap-2"><Button variant="secondary" onClick={onClose}>Cancel</Button><Button type="submit" disabled={busy}>{busy ? 'Saving…' : 'Record payment'}</Button></div>
      </form>
    </Modal>
  )
}
