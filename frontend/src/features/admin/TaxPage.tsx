import { useCallback, useState, type FormEvent } from 'react'
import { api } from '../../shared/api'
import { useAuth } from '../../shared/use-auth'
import type { TaxProfile } from '../../shared/types'
import { formatLkr } from '../../shared/format'
import { useLoad, useSubmit } from '../../shared/hooks'
import { Badge, Button, Field, FormError, Input, Modal, PageHeader, Select, Status } from '../../shared/ui'

export default function TaxPage() {
  const { me, can } = useAuth()
  const branches = me?.branches ?? []
  const [branchId, setBranchId] = useState(branches[0]?.id ?? '')
  const profiles = useLoad(useCallback(() => (branchId ? api<TaxProfile[]>(`/branches/${branchId}/tax-profiles`) : Promise.resolve([])), [branchId]))
  const [editing, setEditing] = useState<TaxProfile | 'new' | null>(null)
  const canManage = can('tax.manage')

  if (!branches.length) return <><PageHeader title="Taxes & charges" /><Status loading={false} error={null} empty /></>

  return (
    <>
      <PageHeader title="Taxes & charges">
        {canManage && <Button onClick={() => setEditing('new')}>Add tax or charge</Button>}
      </PageHeader>
      <div className="mb-4 max-w-xs">
        <Field label="Branch">
          <Select value={branchId} onChange={(e) => setBranchId(e.target.value)}>
            {branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
          </Select>
        </Field>
      </div>
      <Status loading={profiles.loading} error={profiles.error} empty={profiles.data?.length === 0} onRetry={profiles.reload} />
      {!!profiles.data?.length && (
        <div className="overflow-x-auto rounded-lg border border-slate-200 bg-white">
          <table className="w-full text-left text-sm">
            <thead className="bg-slate-50 text-slate-600">
              <tr><th className="p-3">Name</th><th className="p-3">Type</th><th className="p-3 text-right">Rate</th><th className="p-3">Pricing</th><th className="p-3 text-right">On {formatLkr(1000)}</th><th className="p-3">Status</th><th className="p-3"><span className="sr-only">Actions</span></th></tr>
            </thead>
            <tbody>
              {profiles.data.map((p) => {
                const rate = Number(p.rate)
                const example = p.is_inclusive ? 1000 - 1000 / (1 + rate / 100) : 1000 * rate / 100
                return (
                  <tr key={p.id} className="border-t border-slate-100">
                    <td className="p-3 font-medium">{p.tax_name}</td>
                    <td className="p-3">{p.tax_type === 'service_charge' ? 'Service charge' : 'Tax'}</td>
                    <td className="p-3 text-right tabular-nums">{rate}%</td>
                    <td className="p-3">{p.is_inclusive ? 'Included in price' : 'Added to price'}</td>
                    <td className="p-3 text-right tabular-nums">{formatLkr(example)}</td>
                    <td className="p-3"><Badge tone={p.is_active ? 'green' : 'grey'}>{p.is_active ? 'Active' : 'Off'}</Badge></td>
                    <td className="p-3 text-right">{canManage && <Button variant="secondary" onClick={() => setEditing(p)}>Edit</Button>}</td>
                  </tr>
                )
              })}
            </tbody>
          </table>
        </div>
      )}
      <p className="mt-3 text-xs text-slate-500">Example amounts are for guidance only. The order in which taxes apply is confirmed with your accountant.</p>
      {editing && <TaxForm branchId={branchId} profile={editing === 'new' ? null : editing} onClose={() => setEditing(null)} onSaved={() => { setEditing(null); profiles.reload() }} />}
    </>
  )
}

function TaxForm({ branchId, profile, onClose, onSaved }: { branchId: string; profile: TaxProfile | null; onClose: () => void; onSaved: () => void }) {
  const [form, setForm] = useState({
    tax_name: profile?.tax_name ?? '',
    rate: profile ? String(Number(profile.rate)) : '',
    tax_type: profile?.tax_type ?? 'tax',
    is_inclusive: profile?.is_inclusive ?? false,
    is_active: profile?.is_active ?? true,
  })
  const { busy, error, fields, run } = useSubmit()

  const submit = async (e: FormEvent) => {
    e.preventDefault()
    const path = `/branches/${branchId}/tax-profiles${profile ? `/${profile.id}` : ''}`
    if (await run(() => api(path, { method: profile ? 'PATCH' : 'POST', body: form }))) onSaved()
  }

  return (
    <Modal title={profile ? `Edit ${profile.tax_name}` : 'Add tax or charge'} onClose={onClose}>
      <form onSubmit={submit} className="space-y-3">
        <FormError error={error} />
        <Field label="Name" error={fields.tax_name}><Input value={form.tax_name} onChange={(e) => setForm({ ...form, tax_name: e.target.value })} required maxLength={60} placeholder="e.g. VAT" /></Field>
        <div className="grid gap-3 sm:grid-cols-2">
          <Field label="Rate (%)" error={fields.rate}><Input type="number" inputMode="decimal" min={0} max={100} step="0.0001" value={form.rate} onChange={(e) => setForm({ ...form, rate: e.target.value })} required /></Field>
          <Field label="Type" error={fields.tax_type}>
            <Select value={form.tax_type} onChange={(e) => setForm({ ...form, tax_type: e.target.value as TaxProfile['tax_type'] })}>
              <option value="tax">Tax</option><option value="service_charge">Service charge</option>
            </Select>
          </Field>
        </div>
        <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={form.is_inclusive} onChange={(e) => setForm({ ...form, is_inclusive: e.target.checked })} /> Included in menu prices</label>
        <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={form.is_active} onChange={(e) => setForm({ ...form, is_active: e.target.checked })} /> Active</label>
        <div className="flex justify-end gap-2 pt-2">
          <Button variant="secondary" onClick={onClose}>Cancel</Button>
          <Button type="submit" disabled={busy}>{busy ? 'Saving…' : 'Save'}</Button>
        </div>
      </form>
    </Modal>
  )
}
