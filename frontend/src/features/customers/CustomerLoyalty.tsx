import { useCallback, useState } from 'react'
import { Link } from 'react-router-dom'
import { api, apiWithMeta } from '../../shared/api'
import { formatDateTime, formatRs } from '../../shared/format'
import { useLoad, useSubmit } from '../../shared/hooks'
import { Badge, Button, Card, Field, FormError, Input, Modal, Pagination, Select, Status, Textarea, Toggle } from '../../shared/ui'
import { useAuth } from '../../shared/use-auth'
import { CONSENT_SOURCE, NOTE_KINDS, type CustomerDetail, type CustomerNote, type LoyaltyLedger, type LoyaltyTx } from './customersShared'

/** m12-spec §a decision 1: consent toggle with source and opt-in/opt-out times. */
export function ConsentPanel({ customer, editable, onChanged }: { customer: CustomerDetail; editable: boolean; onChanged: () => void }) {
  const { busy, error, run } = useSubmit()
  const c = customer
  async function toggle(value: boolean) {
    if (await run(() => api(`/customers/${c.id}/consent`, { method: 'PUT', body: { marketing_consent: value, consent_source: 'admin' } }))) onChanged()
  }
  return (
    <div className="mt-4 border-t border-slate-100 pt-3">
      <FormError error={error} />
      <Toggle label="Agrees to marketing messages" checked={c.marketing_consent} disabled={!editable || busy} onChange={(v) => void toggle(v)} />
      <dl className="mt-1 grid grid-cols-[8rem_1fr] gap-y-0.5 text-xs text-slate-500">
        {c.consent_source && <><dt>Source</dt><dd>{CONSENT_SOURCE[c.consent_source] ?? c.consent_source}</dd></>}
        {c.opt_in_at && <><dt>Opted in</dt><dd>{formatDateTime(c.opt_in_at)}</dd></>}
        {c.opt_out_at && <><dt>Opted out</dt><dd>{formatDateTime(c.opt_out_at)}</dd></>}
      </dl>
      {!c.marketing_consent && <p className="mt-1 text-xs text-slate-500">Not included in campaign exports.</p>}
    </div>
  )
}

/** Notes & preferences (allergies, favourites, seating, tags). */
export function NotesPanel({ customerId, editable }: { customerId: string; editable: boolean }) {
  const loaded = useLoad(useCallback(() => api<CustomerNote[]>(`/customers/${customerId}/notes`), [customerId]))
  const [kind, setKind] = useState<CustomerNote['kind']>('allergy')
  const [body, setBody] = useState('')
  const { busy, error, fields, run } = useSubmit()
  const label = (k: string) => NOTE_KINDS.find((n) => n.value === k)?.label ?? k

  async function add() {
    if (await run(() => api(`/customers/${customerId}/notes`, { method: 'POST', body: { kind, body: body.trim() } }))) { setBody(''); loaded.reload() }
  }
  async function remove(id: string) {
    if (await run(() => api(`/customers/${customerId}/notes/${id}`, { method: 'DELETE' }))) loaded.reload()
  }

  return (
    <Card title="Notes & preferences">
      <FormError error={error} />
      <Status loading={loaded.loading} error={loaded.error} onRetry={loaded.reload} />
      {loaded.data && (loaded.data.length === 0 ? <p className="text-sm text-slate-500">No notes yet.</p> : (
        <ul className="divide-y divide-slate-100 text-sm">
          {loaded.data.map((n) => (
            <li key={n.id} className="flex items-start justify-between gap-2 py-1.5">
              <span><Badge tone={n.kind === 'allergy' ? 'red' : 'grey'}>{label(n.kind)}</Badge> <span className="whitespace-pre-wrap">{n.body}</span></span>
              {editable && <button className="text-xs text-red-700 underline" disabled={busy} onClick={() => void remove(n.id)}>Remove</button>}
            </li>
          ))}
        </ul>
      ))}
      {editable && (
        <div className="mt-3 grid gap-2 sm:grid-cols-[10rem_1fr_auto] sm:items-end">
          <Field label="Kind" error={fields.kind}><Select value={kind} onChange={(e) => setKind(e.target.value as CustomerNote['kind'])}>{NOTE_KINDS.map((k) => <option key={k.value} value={k.value}>{k.label}</option>)}</Select></Field>
          <Field label="Text" error={fields.body}><Input maxLength={500} value={body} onChange={(e) => setBody(e.target.value)} /></Field>
          <Button disabled={busy || !body.trim()} onClick={() => void add()}>Add</Button>
        </div>
      )}
    </Card>
  )
}

const TX_LABEL: Record<LoyaltyTx['type'], string> = { earn: 'Earned', redeem: 'Redeemed', adjust: 'Adjusted', expire: 'Expired', reverse: 'Reversed' }

/** Points balance, tier and ledger; manual adjust with loyalty.manage. */
export function PointsPanel({ customerId, canAdjust }: { customerId: string; canAdjust: boolean }) {
  const { can } = useAuth()
  const [page, setPage] = useState(1)
  const loaded = useLoad(useCallback(async () => {
    const { data, meta } = await apiWithMeta<LoyaltyLedger>(`/customers/${customerId}/loyalty`, { query: { page } })
    return { ...data, meta: meta as { total: number; per_page: number } }
  }, [customerId, page]))
  const [adjusting, setAdjusting] = useState(false)
  const l = loaded.data

  return (
    <Card title="Points">
      <Status loading={loaded.loading && !l} error={loaded.error} onRetry={loaded.reload} />
      {l && (
        <>
          <div className="mb-3 flex flex-wrap items-end justify-between gap-3">
            <dl className="grid grid-cols-[8rem_1fr] gap-y-1 text-sm">
              <dt className="text-slate-500">Balance</dt><dd className="text-lg font-semibold tabular-nums">{l.points_balance.toLocaleString()} pts</dd>
              <dt className="text-slate-500">Tier</dt><dd>{l.tier ? <>{l.tier.name} <span className="text-slate-500">×{l.tier.multiplier}</span></> : '—'}</dd>
              <dt className="text-slate-500">12-month spend</dt><dd className="tabular-nums">{formatRs(l.rolling_spend)}</dd>
            </dl>
            {canAdjust && <Button variant="secondary" onClick={() => setAdjusting(true)}>Adjust points</Button>}
          </div>
          {l.transactions.length === 0 ? <p className="text-sm text-slate-500">No points activity yet.</p> : (
            <div className="overflow-x-auto">
              <table className="w-full text-sm">
                <thead className="text-left text-xs text-slate-500"><tr><th className="py-1">When</th><th>Type</th><th>Detail</th><th className="text-right">Points</th><th className="text-right">Balance</th></tr></thead>
                <tbody>
                  {l.transactions.map((t) => (
                    <tr key={t.id} className="border-t border-slate-100">
                      <td className="py-1.5">{t.created_at ? formatDateTime(t.created_at) : '—'}</td>
                      <td>{TX_LABEL[t.type] ?? t.type}</td>
                      <td>{t.order_id && can('orders.view') ? <Link className="underline" to={`/admin/orders/${t.order_id}`}>Order</Link> : null}{t.reason && <span className="ml-1 text-slate-500">{t.reason}</span>}</td>
                      <td className={`text-right tabular-nums ${t.points < 0 ? 'text-red-700' : 'text-emerald-700'}`}>{t.points > 0 ? '+' : ''}{t.points}</td>
                      <td className="text-right tabular-nums">{t.balance_after}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
          <Pagination page={page} total={l.meta.total ?? 0} perPage={l.meta.per_page || 25} onPage={setPage} />
        </>
      )}
      {adjusting && <AdjustModal customerId={customerId} onClose={() => setAdjusting(false)} onDone={() => { setAdjusting(false); loaded.reload() }} />}
    </Card>
  )
}

function AdjustModal({ customerId, onClose, onDone }: { customerId: string; onClose: () => void; onDone: () => void }) {
  const [points, setPoints] = useState('')
  const [reason, setReason] = useState('')
  const { busy, error, fields, run } = useSubmit()
  const n = Number(points)
  const ready = Number.isInteger(n) && n !== 0 && reason.trim().length >= 3
  return (
    <Modal title="Adjust points" onClose={onClose}>
      <div className="space-y-3">
        <FormError error={error} />
        <Field label="Points (use − to remove)" error={fields.points}><Input inputMode="numeric" value={points} onChange={(e) => setPoints(e.target.value)} placeholder="e.g. 50 or -20" /></Field>
        <Field label="Reason" error={fields.reason}><Textarea maxLength={255} value={reason} onChange={(e) => setReason(e.target.value)} /></Field>
        <div className="flex justify-end gap-2 pt-2">
          <Button variant="secondary" onClick={onClose}>Cancel</Button>
          <Button disabled={!ready || busy} onClick={async () => { if (await run(() => api(`/customers/${customerId}/loyalty/adjust`, { method: 'POST', body: { points: n, reason: reason.trim() } }))) onDone() }}>{busy ? 'Saving…' : 'Save'}</Button>
        </div>
      </div>
    </Modal>
  )
}
