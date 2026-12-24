import { useCallback, useState, type FormEvent } from 'react'
import { api } from '../../shared/api'
import { useLoad, useSubmit } from '../../shared/hooks'
import { formatRs } from '../../shared/format'
import { Badge, Button, Field, FormError, Input, Modal, PageHeader, Select, Status, Textarea } from '../../shared/ui'
import { useInventoryBranch } from './inventoryShared'
import { usePurchasingCan, useSuppliers, type Supplier } from './purchasingShared'

/** Suppliers (m11-spec §c): business-wide list with balance due in this branch, add and edit. */
export default function SuppliersPage() {
  const can = usePurchasingCan()
  const { branches, branchId, setBranchId } = useInventoryBranch('purchasing.view')
  const list = useSuppliers(branchId)
  const [q, setQ] = useState('')
  const [editing, setEditing] = useState<Supplier | 'new' | null>(null)
  const [viewing, setViewing] = useState<Supplier | null>(null)
  const canManage = can('purchasing.manage')
  const shown = (list.data ?? []).filter((s) => !q.trim() || `${s.name} ${s.supplier_code}`.toLowerCase().includes(q.trim().toLowerCase()))

  if (!branches.length) return <><PageHeader title="Suppliers" /><p className="text-slate-500">You have no branch with purchasing access.</p></>
  return (
    <>
      <PageHeader title="Suppliers">{canManage && <Button onClick={() => setEditing('new')}>Add supplier</Button>}</PageHeader>
      <div className="mb-4 flex flex-wrap items-end gap-3">
        {branches.length > 1 && <div className="w-48"><Field label="Branch"><Select value={branchId} onChange={(e) => setBranchId(e.target.value)}>{branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</Select></Field></div>}
        <div className="w-64"><Field label="Search"><Input value={q} onChange={(e) => setQ(e.target.value)} placeholder="Name or code" /></Field></div>
      </div>
      <Status loading={list.loading} error={list.error} empty={!list.loading && shown.length === 0} onRetry={list.reload} />
      {!!shown.length && (
        <div className="overflow-x-auto rounded-lg border border-slate-200 bg-white">
          <table className="w-full text-left text-sm">
            <thead className="bg-slate-50 text-slate-600"><tr><th className="p-3">Code</th><th className="p-3">Supplier</th><th className="p-3">Contact</th><th className="p-3">Terms</th><th className="p-3">Status</th><th className="p-3"><span className="sr-only">Actions</span></th></tr></thead>
            <tbody>
              {shown.map((s) => (
                <tr key={s.id} className="border-t border-slate-100">
                  <td className="p-3 font-mono text-xs">{s.supplier_code}</td>
                  <td className="p-3 font-medium">{s.name}</td>
                  <td className="p-3 text-slate-600">{[s.contact_person, s.phone].filter(Boolean).join(' · ') || '—'}</td>
                  <td className="p-3">{s.payment_terms_days} days</td>
                  <td className="p-3"><Badge tone={s.status === 'active' ? 'green' : 'grey'}>{s.status === 'active' ? 'Active' : 'Inactive'}</Badge></td>
                  <td className="p-3 text-right whitespace-nowrap space-x-2">
                    <Button variant="secondary" onClick={() => setViewing(s)}>Balance</Button>
                    {canManage && <Button variant="secondary" onClick={() => setEditing(s)}>Edit</Button>}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
      {editing && <SupplierForm branchId={branchId} supplier={editing === 'new' ? null : editing} onClose={() => setEditing(null)} onSaved={() => { setEditing(null); list.reload() }} />}
      {viewing && <SupplierBalance branchId={branchId} supplier={viewing} onClose={() => setViewing(null)} />}
    </>
  )
}

function SupplierBalance({ branchId, supplier, onClose }: { branchId: string; supplier: Supplier; onClose: () => void }) {
  const one = useLoad(useCallback(() => api<Supplier>(`/suppliers/${supplier.id}`, { query: { branch_id: branchId } }), [branchId, supplier.id]))
  return (
    <Modal title={supplier.name} onClose={onClose}>
      <Status loading={one.loading} error={one.error} onRetry={one.reload} />
      {one.data && (
        <dl className="grid grid-cols-2 gap-2 text-sm">
          <dt className="text-slate-500">Balance due (this branch)</dt><dd className="text-right font-semibold tabular-nums">{formatRs(one.data.balance_due ?? '0')}</dd>
          <dt className="text-slate-500">Email</dt><dd className="text-right">{one.data.email ?? '—'}</dd>
          <dt className="text-slate-500">Tax number</dt><dd className="text-right">{one.data.tax_number ?? '—'}</dd>
          <dt className="text-slate-500">Address</dt><dd className="text-right">{one.data.address ?? '—'}</dd>
        </dl>
      )}
    </Modal>
  )
}

function SupplierForm({ branchId, supplier, onClose, onSaved }: { branchId: string; supplier: Supplier | null; onClose: () => void; onSaved: () => void }) {
  const [f, setF] = useState({
    supplier_code: supplier?.supplier_code ?? '', name: supplier?.name ?? '', contact_person: supplier?.contact_person ?? '', phone: supplier?.phone ?? '',
    email: supplier?.email ?? '', address: supplier?.address ?? '', tax_number: supplier?.tax_number ?? '', payment_terms_days: String(supplier?.payment_terms_days ?? 30),
    notes: supplier?.notes ?? '', status: supplier?.status ?? 'active',
  })
  const set = (k: keyof typeof f) => (e: { target: { value: string } }) => setF({ ...f, [k]: e.target.value })
  const { busy, error, fields, run } = useSubmit()
  const submit = async (e: FormEvent) => {
    e.preventDefault()
    const n = (v: string) => (v.trim() ? v.trim() : null)
    const body = { branch_id: branchId, supplier_code: f.supplier_code.trim(), name: f.name.trim(), contact_person: n(f.contact_person), phone: n(f.phone), email: n(f.email),
      address: n(f.address), tax_number: n(f.tax_number), payment_terms_days: Number(f.payment_terms_days), notes: n(f.notes), status: f.status }
    if (await run(() => api(supplier ? `/suppliers/${supplier.id}` : '/suppliers', { method: supplier ? 'PATCH' : 'POST', body }))) onSaved()
  }
  return (
    <Modal title={supplier ? `Edit ${supplier.name}` : 'Add supplier'} onClose={onClose} wide>
      <form onSubmit={(e) => void submit(e)} className="grid gap-3 sm:grid-cols-2">
        <div className="sm:col-span-2"><FormError error={error} /></div>
        <Field label="Code" error={fields.supplier_code}><Input value={f.supplier_code} onChange={set('supplier_code')} required maxLength={30} placeholder="SUP-001" /></Field>
        <Field label="Name" error={fields.name}><Input value={f.name} onChange={set('name')} required minLength={2} maxLength={120} /></Field>
        <Field label="Contact person" error={fields.contact_person}><Input value={f.contact_person} onChange={set('contact_person')} maxLength={120} /></Field>
        <Field label="Phone" error={fields.phone}><Input value={f.phone} onChange={set('phone')} maxLength={30} inputMode="tel" /></Field>
        <Field label="Email" error={fields.email}><Input type="email" value={f.email} onChange={set('email')} maxLength={150} /></Field>
        <Field label="Tax number" error={fields.tax_number}><Input value={f.tax_number} onChange={set('tax_number')} maxLength={40} /></Field>
        <Field label="Payment terms (days)" error={fields.payment_terms_days}><Input type="number" min={0} max={365} value={f.payment_terms_days} onChange={set('payment_terms_days')} required /></Field>
        <Field label="Status" error={fields.status}><Select value={f.status} onChange={set('status')}><option value="active">Active</option><option value="inactive">Inactive</option></Select></Field>
        <div className="sm:col-span-2"><Field label="Address" error={fields.address}><Input value={f.address} onChange={set('address')} maxLength={255} /></Field></div>
        <div className="sm:col-span-2"><Field label="Notes" error={fields.notes}><Textarea value={f.notes} onChange={set('notes')} maxLength={255} rows={2} /></Field></div>
        <div className="flex justify-end gap-2 pt-2 sm:col-span-2">
          <Button variant="secondary" onClick={onClose}>Cancel</Button>
          <Button type="submit" disabled={busy}>{busy ? 'Saving…' : 'Save'}</Button>
        </div>
      </form>
    </Modal>
  )
}
