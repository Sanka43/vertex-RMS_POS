import { useCallback, useState, type FormEvent } from 'react'
import { api } from '../../shared/api'
import { useAuth } from '../../shared/use-auth'
import type { Branch, Business } from '../../shared/types'
import { useLoad, useSubmit } from '../../shared/hooks'
import { Badge, Button, Field, FormError, Input, Modal, PageHeader, Select, Status } from '../../shared/ui'

export default function BranchesPage() {
  const { can } = useAuth()
  const branches = useLoad(useCallback(() => api<Branch[]>('/branches'), []))
  const [editing, setEditing] = useState<Branch | 'new' | null>(null)
  const canManage = can('branches.manage')

  return (
    <>
      <PageHeader title="Branches">
        {canManage && <Button onClick={() => setEditing('new')}>Add branch</Button>}
      </PageHeader>
      <Status loading={branches.loading} error={branches.error} empty={branches.data?.length === 0} onRetry={branches.reload} />
      {!!branches.data?.length && (
        <div className="overflow-x-auto rounded-lg border border-slate-200 bg-white">
          <table className="w-full text-left text-sm">
            <thead className="bg-slate-50 text-slate-600">
              <tr><th className="p-3">Name</th><th className="p-3">Code</th><th className="p-3">Phone</th><th className="p-3">Currency</th><th className="p-3">Status</th><th className="p-3"><span className="sr-only">Actions</span></th></tr>
            </thead>
            <tbody>
              {branches.data.map((b) => (
                <tr key={b.id} className="border-t border-slate-100">
                  <td className="p-3 font-medium">{b.name}</td>
                  <td className="p-3 font-mono text-xs">{b.branch_code}</td>
                  <td className="p-3">{b.phone ?? '—'}</td>
                  <td className="p-3">{b.currency}</td>
                  <td className="p-3"><Badge tone={b.status === 'inactive' ? 'grey' : 'green'}>{b.status === 'inactive' ? 'Inactive' : 'Active'}</Badge></td>
                  <td className="p-3 text-right">{canManage && <Button variant="secondary" onClick={() => setEditing(b)}>Edit</Button>}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
      {editing && <BranchForm branch={editing === 'new' ? null : editing} onClose={() => setEditing(null)} onSaved={() => { setEditing(null); branches.reload() }} />}
    </>
  )
}

function BranchForm({ branch, onClose, onSaved }: { branch: Branch | null; onClose: () => void; onSaved: () => void }) {
  const businesses = useLoad(useCallback(() => (branch ? Promise.resolve([]) : api<Business[]>('/businesses')), [branch]))
  const [form, setForm] = useState({
    business_id: branch?.business_id ?? '',
    name: branch?.name ?? '',
    branch_code: branch?.branch_code ?? '',
    address: branch?.address ?? '',
    phone: branch?.phone ?? '',
    email: branch?.email ?? '',
    status: branch?.status ?? 'active',
    reservation_default_minutes: String(branch?.reservation_default_minutes ?? 90),
  })
  const { busy, error, fields, run } = useSubmit()
  const set = (key: keyof typeof form) => (e: { target: { value: string } }) => setForm({ ...form, [key]: e.target.value })
  const businessId = form.business_id || businesses.data?.[0]?.id || ''

  const submit = async (e: FormEvent) => {
    e.preventDefault()
    const body = { ...form, reservation_default_minutes: branch ? Number(form.reservation_default_minutes) || 90 : undefined, address: form.address || null, phone: form.phone || null, email: form.email || null }
    const ok = await run(() => branch
      ? api(`/branches/${branch.id}`, { method: 'PATCH', body: { ...body, business_id: undefined } })
      : api('/branches', { method: 'POST', body: { ...body, business_id: businessId } }))
    if (ok) onSaved()
  }

  return (
    <Modal title={branch ? `Edit ${branch.name}` : 'Add branch'} onClose={onClose}>
      <form onSubmit={submit} className="space-y-3">
        <FormError error={error} />
        {!branch && (
          <Field label="Business" error={fields.business_id}>
            <Select value={businessId} onChange={set('business_id')} required disabled={businesses.loading}>
              {businesses.data?.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
            </Select>
          </Field>
        )}
        <Field label="Name" error={fields.name}><Input value={form.name} onChange={set('name')} required maxLength={150} /></Field>
        <Field label="Branch code" error={fields.branch_code}><Input value={form.branch_code} onChange={set('branch_code')} required maxLength={20} pattern="[A-Za-z0-9_\-]+" title="Letters, numbers, dashes and underscores" /></Field>
        <Field label="Address" error={fields.address}><Input value={form.address} onChange={set('address')} maxLength={255} /></Field>
        <div className="grid gap-3 sm:grid-cols-2">
          <Field label="Phone" error={fields.phone}><Input type="tel" value={form.phone} onChange={set('phone')} maxLength={30} placeholder="+94 …" /></Field>
          <Field label="Email" error={fields.email}><Input type="email" value={form.email} onChange={set('email')} maxLength={255} /></Field>
        </div>
        {branch && (
          <Field label="Default reservation length (minutes)" error={fields.reservation_default_minutes}>
            <Input type="number" min={15} max={720} step={15} value={form.reservation_default_minutes} onChange={set('reservation_default_minutes')} />
          </Field>
        )}
        {branch && (
          <Field label="Status" error={fields.status}>
            <Select value={form.status} onChange={set('status')}><option value="active">Active</option><option value="inactive">Inactive</option></Select>
          </Field>
        )}
        <div className="flex justify-end gap-2 pt-2">
          <Button variant="secondary" onClick={onClose}>Cancel</Button>
          <Button type="submit" disabled={busy}>{busy ? 'Saving…' : 'Save'}</Button>
        </div>
      </form>
    </Modal>
  )
}
