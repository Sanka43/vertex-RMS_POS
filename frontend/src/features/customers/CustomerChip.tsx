import { useEffect, useState, type FormEvent } from 'react'
import { api, ApiError, apiPage } from '../../shared/api'
import { useSubmit } from '../../shared/hooks'
import { useModule } from '../../shared/modules'
import type { Order } from '../../shared/types'
import { Button, Field, FormError, Input, Modal } from '../../shared/ui'
import { useAuth } from '../../shared/use-auth'
import { useOfflineSync } from '../pos/offline/useOfflineSync'
import { customerName, type Customer } from './customersShared'

/**
 * POS "Customer" chip (m8-spec Frontend 2): search by phone/name, new customer inline, clear.
 * Hidden without the customers module, customers.view, or a connection.
 */
export default function CustomerChip({ branchId, businessId, order, canEdit, onChanged }: {
  branchId: string; businessId?: string; order: Order; canEdit: boolean; onChanged: (o: Order) => void
}) {
  const { can } = useAuth()
  const on = useModule('customers')
  const { online } = useOfflineSync()
  const [open, setOpen] = useState(false)
  if (!on || !can('customers.view') || !online) return null
  const linked = order.customer_id ? (order.customer_name || 'Customer') : null
  return (
    <>
      <button
        type="button"
        disabled={!canEdit}
        onClick={() => setOpen(true)}
        className="mt-1 inline-flex max-w-full items-center gap-1 rounded-full border border-slate-300 px-2.5 py-0.5 text-xs text-slate-700 hover:bg-slate-100 disabled:hover:bg-transparent"
        aria-label={linked ? `Customer: ${linked}. Change customer` : 'Add customer'}
      >
        <span aria-hidden>👤</span><span className="truncate">{linked ?? 'Add customer'}</span>
      </button>
      {open && <PickerModal branchId={branchId} businessId={businessId} order={order} onClose={() => setOpen(false)} onDone={(o) => { onChanged(o); setOpen(false) }} />}
    </>
  )
}

function PickerModal({ branchId, businessId: givenBusiness, order, onClose, onDone }: { branchId: string; businessId?: string; order: Order; onClose: () => void; onDone: (o: Order) => void }) {
  const { can, me } = useAuth()
  // Customers belong to a business: search and create in the order's branch business.
  const businessId = givenBusiness ?? me?.branches.find((b) => b.id === branchId)?.business_id
  const [q, setQ] = useState('')
  const [results, setResults] = useState<Customer[] | null>(null)
  const [searchError, setSearchError] = useState<string | null>(null)
  const [creating, setCreating] = useState(false)
  const [name, setName] = useState('')
  const [phone, setPhone] = useState('')
  const [existing, setExisting] = useState<string | null>(null)
  const attach = useSubmit()
  const create = useSubmit()

  useEffect(() => {
    const term = q.trim()
    if (term.length < 2) return
    let live = true
    const t = setTimeout(() => {
      apiPage<Customer>('/customers', { query: { q: term, status: 'active', per_page: 10, business_id: businessId } })
        .then((r) => { if (live) { setResults(r.items); setSearchError(null) } })
        .catch((e: Error) => { if (live) setSearchError(e.message) })
    }, 250)
    return () => { live = false; clearTimeout(t) }
  }, [q, businessId])

  const link = (customerId: string | null) => attach.run(async () => {
    onDone(await api<Order>(`/branches/${branchId}/orders/${order.id}`, { method: 'PATCH', body: { version: order.version, customer_id: customerId } }))
  })

  async function submitNew(e: FormEvent) {
    e.preventDefault()
    setExisting(null)
    let made: Customer | null = null
    await create.run(async () => {
      try {
        made = await api<Customer>('/customers', { method: 'POST', body: { first_name: name.trim(), phone: phone.trim() || null, business_id: businessId } })
      } catch (err) {
        if (err instanceof ApiError && typeof err.details.customer_id === 'string') setExisting(err.details.customer_id)
        throw err
      }
    })
    if (made) await link((made as Customer).id)
  }

  return (
    <Modal title="Customer" onClose={onClose}>
      <div className="space-y-3">
        <FormError error={attach.error} />
        {!creating ? (
          <>
            <Input type="search" autoFocus aria-label="Search customers" placeholder="Phone or name" value={q} onChange={(e) => setQ(e.target.value)} />
            {searchError && <p className="text-sm text-red-700" role="alert">{searchError}</p>}
            {q.trim().length >= 2 && results && (
              <ul className="max-h-64 divide-y divide-slate-100 overflow-y-auto rounded-md border border-slate-200">
                {results.length === 0 && <li className="p-3 text-sm text-slate-500">No match.</li>}
                {results.map((c) => (
                  <li key={c.id}>
                    <button type="button" disabled={attach.busy} className="flex w-full justify-between gap-2 px-3 py-2.5 text-left text-sm hover:bg-slate-50" onClick={() => void link(c.id)}>
                      <span>{customerName(c)}</span><span className="text-slate-500">{c.phone ?? c.customer_code}</span>
                    </button>
                  </li>
                ))}
              </ul>
            )}
            <div className="flex flex-wrap justify-between gap-2 pt-1">
              {order.customer_id ? <Button variant="danger" disabled={attach.busy} onClick={() => void link(null)}>Remove customer</Button> : <span />}
              {can('customers.manage') && <Button variant="secondary" onClick={() => setCreating(true)}>New customer</Button>}
            </div>
          </>
        ) : (
          <form className="space-y-3" onSubmit={submitNew}>
            <FormError error={create.error} />
            {existing && <Button onClick={() => void link(existing)}>Use existing customer</Button>}
            <Field label="Name" error={create.fields.first_name}><Input required autoFocus maxLength={60} value={name} onChange={(e) => setName(e.target.value)} /></Field>
            <Field label="Phone" error={create.fields.phone}><Input inputMode="tel" maxLength={20} placeholder="077 123 4567" value={phone} onChange={(e) => setPhone(e.target.value)} /></Field>
            <div className="flex justify-end gap-2">
              <Button variant="secondary" onClick={() => setCreating(false)}>Back</Button>
              <Button type="submit" disabled={create.busy || attach.busy}>{create.busy ? 'Saving…' : 'Save and add'}</Button>
            </div>
          </form>
        )}
      </div>
    </Modal>
  )
}
