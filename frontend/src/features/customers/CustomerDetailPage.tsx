import { useCallback, useState } from 'react'
import { Link, useNavigate, useParams } from 'react-router-dom'
import { api } from '../../shared/api'
import { formatDateTime, formatRs } from '../../shared/format'
import { useLoad, useSubmit } from '../../shared/hooks'
import { Badge, Button, Card, Field, FormError, Input, Modal, Notice, PageHeader, Status, Textarea } from '../../shared/ui'
import { useAuth } from '../../shared/use-auth'
import CustomerForm from './CustomerForm'
import { FeedbackList } from './FeedbackPage'
import { ConsentPanel, NotesPanel, PointsPanel } from './CustomerLoyalty'
import { customerName, STATUS_TONE, type CustomerDetail } from './customersShared'

/** /admin/customers/:id (m8-spec Frontend 1): details, consent, recent orders, anonymise. */
export default function CustomerDetailPage() {
  const { customerId = '' } = useParams()
  const { can } = useAuth()
  const navigate = useNavigate()
  const loaded = useLoad(useCallback(() => api<CustomerDetail>(`/customers/${customerId}`), [customerId]))
  const [modal, setModal] = useState<null | 'edit' | 'anonymise'>(null)
  const [notice, setNotice] = useState<string | null>(null)
  const c = loaded.data
  if (!c) return <Status loading={loaded.loading} error={loaded.error} onRetry={loaded.reload} />
  const anonymised = c.status === 'anonymised'
  const manage = can('customers.manage') && !anonymised

  return (
    <div>
      <p className="mb-2 text-sm"><Link className="underline" to="/admin/customers">← Customers</Link></p>
      <PageHeader title={customerName(c)}>
        {manage && <Button variant="secondary" onClick={() => setModal('edit')}>Edit</Button>}
        {c.can_anonymise && <Button variant="danger" onClick={() => setModal('anonymise')}>Anonymise</Button>}
      </PageHeader>
      {notice && <Notice tone="success">{notice}</Notice>}
      {anonymised && <Notice>Personal details were removed{c.anonymised_at ? ` on ${formatDateTime(c.anonymised_at)}` : ''}. Orders and amounts are kept.</Notice>}
      <div className="grid gap-4 lg:grid-cols-2">
        <Card title="Details">
          <dl className="grid grid-cols-[8rem_1fr] gap-y-1 text-sm">
            <dt className="text-slate-500">Code</dt><dd className="font-mono">{c.customer_code}</dd>
            <dt className="text-slate-500">Status</dt><dd><Badge tone={STATUS_TONE[c.status]}>{c.status}</Badge></dd>
            <dt className="text-slate-500">Phone</dt><dd>{c.phone ?? '—'}</dd>
            <dt className="text-slate-500">Email</dt><dd className="break-all">{c.email ?? '—'}</dd>
            <dt className="text-slate-500">Date of birth</dt><dd>{c.date_of_birth ?? '—'}</dd>
            <dt className="text-slate-500">Notes</dt><dd className="whitespace-pre-wrap">{c.notes ?? '—'}</dd>
          </dl>
        </Card>
        <Card title="Visits">
          <dl className="grid grid-cols-[8rem_1fr] gap-y-1 text-sm">
            <dt className="text-slate-500">Visits</dt><dd className="tabular-nums">{c.visit_count}</dd>
            <dt className="text-slate-500">Total spend</dt><dd className="tabular-nums">{formatRs(c.total_spend)}</dd>
            <dt className="text-slate-500">Last visit</dt><dd>{c.last_visit_on ?? '—'}</dd>
          </dl>
          <p className="mt-2 text-xs text-slate-500">Counts paid orders at branches you can see, net of refunds.</p>
          <ConsentPanel customer={c} editable={manage} onChanged={loaded.reload} />
        </Card>
      </div>
      {!anonymised && (
        <div className="grid gap-4 lg:grid-cols-2">
          <NotesPanel customerId={c.id} editable={manage} />
          <PointsPanel customerId={c.id} canAdjust={can('loyalty.manage')} />
        </div>
      )}
      {!anonymised && can('customers.feedback') && <FeedbackList customerId={c.id} />}
      {!!c.recent_reservations?.length && (
        <Card title="Reservations">
          <table className="w-full text-sm">
            <thead className="text-left text-xs text-slate-500"><tr><th className="py-1">When</th><th>Branch</th><th className="text-right">Guests</th><th className="text-right">Status</th></tr></thead>
            <tbody>
              {c.recent_reservations.map((r) => (
                <tr key={r.id} className="border-t border-slate-100"><td className="py-1.5">{formatDateTime(r.starts_at)}</td><td>{r.branch_name}</td><td className="text-right tabular-nums">{r.party_size}</td><td className="text-right">{r.status.replace('_', ' ')}</td></tr>
              ))}
            </tbody>
          </table>
        </Card>
      )}
      <Card title="Recent orders">
        {c.recent_orders.length === 0 ? <p className="text-sm text-slate-500">No orders yet.</p> : (
          <div className="overflow-x-auto">
            <table className="w-full text-sm">
              <thead className="text-left text-xs text-slate-500"><tr><th className="py-1">Order</th><th>Date</th><th>Branch</th><th>Status</th><th className="text-right">Total</th></tr></thead>
              <tbody>
                {c.recent_orders.map((o) => (
                  <tr key={o.id} className="border-t border-slate-100">
                    <td className="py-1.5">{can('orders.view') ? <Link className="font-mono underline" to={`/admin/orders/${o.id}`}>#{o.order_number}</Link> : <span className="font-mono">#{o.order_number}</span>}</td>
                    <td>{o.business_date}</td><td>{o.branch_name}</td><td>{o.status}</td>
                    <td className="text-right tabular-nums">{formatRs(o.total)}{Number(o.refunded) > 0 && <span className="block text-xs text-slate-500">refunded {formatRs(o.refunded)}</span>}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </Card>
      {modal === 'edit' && <CustomerForm customer={c} onClose={() => setModal(null)} onSaved={() => { setModal(null); setNotice('Customer saved.'); loaded.reload() }} onUseExisting={(id) => { setModal(null); navigate(`/admin/customers/${id}`) }} />}
      {modal === 'anonymise' && <AnonymiseModal customer={c} onClose={() => setModal(null)} onDone={() => { setModal(null); setNotice('Customer anonymised.'); loaded.reload() }} />}
    </div>
  )
}

/** Irreversible: typed confirmation (the customer code) plus a reason. */
function AnonymiseModal({ customer, onClose, onDone }: { customer: CustomerDetail; onClose: () => void; onDone: () => void }) {
  const [typed, setTyped] = useState('')
  const [reason, setReason] = useState('')
  const { busy, error, fields, run } = useSubmit()
  const ready = typed.trim().toUpperCase() === customer.customer_code.toUpperCase() && reason.trim().length > 0
  return (
    <Modal title="Anonymise customer" onClose={onClose}>
      <div className="space-y-3">
        <FormError error={error} />
        <p className="text-sm text-slate-700">This removes the name, phone, email, date of birth and notes for good, and clears the name on their past orders. Orders and amounts stay. <strong>It can’t be undone.</strong></p>
        <Field label="Reason" error={fields.reason}><Textarea maxLength={255} value={reason} onChange={(e) => setReason(e.target.value)} /></Field>
        <Field label={`Type ${customer.customer_code} to confirm`}><Input value={typed} onChange={(e) => setTyped(e.target.value)} autoComplete="off" /></Field>
        <div className="flex justify-end gap-2 pt-2">
          <Button variant="secondary" onClick={onClose}>Cancel</Button>
          <Button variant="danger" disabled={!ready || busy} onClick={async () => { if (await run(() => api(`/customers/${customer.id}/anonymise`, { method: 'POST', body: { reason: reason.trim() } }))) onDone() }}>{busy ? 'Anonymising…' : 'Anonymise'}</Button>
        </div>
      </div>
    </Modal>
  )
}
