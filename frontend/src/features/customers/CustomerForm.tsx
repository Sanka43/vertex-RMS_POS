import { useState, type FormEvent } from 'react'
import { api } from '../../shared/api'
import { useSubmit } from '../../shared/hooks'
import { Button, Field, FormError, Input, Modal, Select, Textarea, Toggle } from '../../shared/ui'
import type { Customer, CustomerDetail } from './customersShared'

/** Add / edit customer (m8-spec Frontend 1). On phone_taken offers to open the existing customer. */
export default function CustomerForm({ customer, onClose, onSaved, onUseExisting }: {
  customer?: CustomerDetail; onClose: () => void; onSaved: (c: Customer) => void; onUseExisting?: (id: string) => void
}) {
  const [form, setForm] = useState({
    first_name: customer?.first_name ?? '', last_name: customer?.last_name ?? '', phone: customer?.phone ?? '', email: customer?.email ?? '',
    date_of_birth: customer?.date_of_birth ?? '', notes: customer?.notes ?? '', status: customer?.status === 'inactive' ? 'inactive' : 'active',
    marketing_consent: customer?.marketing_consent ?? false,
  })
  const [existing, setExisting] = useState<string | null>(null)
  const { busy, error, fields, run } = useSubmit()
  const set = (k: keyof typeof form) => (e: { target: { value: string } }) => setForm((f) => ({ ...f, [k]: e.target.value }))

  async function submit(e: FormEvent) {
    e.preventDefault()
    setExisting(null)
    const body: Record<string, unknown> = {
      first_name: form.first_name.trim(), last_name: form.last_name.trim() || null, phone: form.phone.trim() || null, email: form.email.trim() || null,
      date_of_birth: form.date_of_birth || null, notes: form.notes.trim() || null, status: form.status,
    }
    if (!customer) body.marketing_consent = form.marketing_consent
    let saved: Customer | null = null
    const ok = await run(async () => {
      try {
        saved = await api<Customer>(customer ? `/customers/${customer.id}` : '/customers', { method: customer ? 'PATCH' : 'POST', body })
      } catch (err) {
        const id = (err as { details?: { customer_id?: string } }).details?.customer_id
        if (id) setExisting(id)
        throw err
      }
    })
    if (ok && saved) onSaved(saved)
  }

  return (
    <Modal title={customer ? 'Edit customer' : 'New customer'} onClose={onClose}>
      <form className="space-y-3" onSubmit={submit}>
        <FormError error={error} />
        {existing && onUseExisting && <Button variant="secondary" onClick={() => onUseExisting(existing)}>Open the existing customer</Button>}
        <div className="grid gap-3 sm:grid-cols-2">
          <Field label="First name" error={fields.first_name}><Input required maxLength={60} value={form.first_name} onChange={set('first_name')} autoFocus /></Field>
          <Field label="Last name" error={fields.last_name}><Input maxLength={60} value={form.last_name} onChange={set('last_name')} /></Field>
          <Field label="Phone" error={fields.phone}><Input maxLength={20} inputMode="tel" placeholder="077 123 4567" value={form.phone} onChange={set('phone')} /></Field>
          <Field label="Email" error={fields.email}><Input type="email" maxLength={255} value={form.email} onChange={set('email')} /></Field>
          <Field label="Date of birth" error={fields.date_of_birth}><Input type="date" value={form.date_of_birth} onChange={set('date_of_birth')} /></Field>
          {customer && (
            <Field label="Status" error={fields.status}>
              <Select value={form.status} onChange={set('status')}><option value="active">Active</option><option value="inactive">Inactive</option></Select>
            </Field>
          )}
        </div>
        <Field label="Notes" error={fields.notes}><Textarea maxLength={2000} value={form.notes} onChange={set('notes')} /></Field>
        {!customer && <Toggle label="Agrees to marketing messages" checked={form.marketing_consent} onChange={(v) => setForm((f) => ({ ...f, marketing_consent: v }))} />}
        <div className="flex justify-end gap-2 pt-2">
          <Button variant="secondary" onClick={onClose}>Cancel</Button>
          <Button type="submit" disabled={busy}>{busy ? 'Saving…' : 'Save'}</Button>
        </div>
      </form>
    </Modal>
  )
}
