import { useCallback, useEffect, useRef, useState } from 'react'
import { api, apiWithMeta } from '../../shared/api'
import { formatDateTime, formatRs } from '../../shared/format'
import { useLoad, useSubmit } from '../../shared/hooks'
import { useOnlineOrderEvents } from '../../shared/realtime'
import { Badge, Button, ConfirmModal, Field, Modal, Notice, PageHeader, Select, Status, Textarea } from '../../shared/ui'
import { useAuth } from '../../shared/use-auth'
import { useInventoryBranch } from '../inventory/inventoryShared'
import type { Employee } from '../staff/staffShared'
import { ACTION_LABEL, NEEDS_REASON, ONLINE_LABEL, ONLINE_TONE, type OnlineOrder, type OnlineOrderDetail, type OnlineStatus } from './onlineShared'

/**
 * /admin/online/orders (m13-spec §b decisions 5, 7, 8): live queue. Refetches on `online.order.created`
 * (foh channel); polls every meta.poll_seconds (20 s) while the socket is not up, 60 s as a safety net when live.
 */
export default function OnlineQueuePage() {
  const { branches, branchId, setBranchId } = useInventoryBranch('online.orders')
  const [fulfilment, setFulfilment] = useState('')
  const loaded = useLoad(useCallback(() => (branchId ? apiWithMeta<OnlineOrder[]>(`/branches/${branchId}/online/orders`, { query: { fulfilment: fulfilment || undefined } }) : Promise.resolve(null)), [branchId, fulfilment]))
  const reloadRef = useRef(loaded.reload)
  useEffect(() => { reloadRef.current = loaded.reload })
  const refresh = useCallback(() => reloadRef.current(), [])
  const [fresh, setFresh] = useState<string | null>(null)
  const live = useOnlineOrderEvents(branchId, (p) => { setFresh(typeof p.order_number === 'string' ? p.order_number : 'new'); refresh() })
  const pollSeconds = Number(loaded.data?.meta.poll_seconds) || 20
  useEffect(() => {
    if (!branchId) return
    const id = window.setInterval(refresh, (live ? 60 : pollSeconds) * 1000)
    return () => window.clearInterval(id)
  }, [branchId, live, pollSeconds, refresh])

  const [modal, setModal] = useState<null | { view: OnlineOrder } | { move: OnlineOrder; to: OnlineStatus }>(null)
  const [notice, setNotice] = useState<string | null>(null)
  const done = (m: string) => { setModal(null); setNotice(m); refresh() }
  const rows = loaded.data?.data ?? []
  const pending = rows.filter((o) => o.online_status === 'pending').length

  return (
    <div>
      <PageHeader title="Online orders">
        <span className="text-xs text-slate-500" role="status">{live ? 'Live' : `Checking every ${pollSeconds} s`}</span>
      </PageHeader>
      {fresh && <Notice tone="success">New online order {fresh !== 'new' ? fresh : ''} arrived. <button type="button" className="underline" onClick={() => setFresh(null)}>Dismiss</button></Notice>}
      {notice && <Notice tone="success">{notice}</Notice>}
      <div className="mb-3 flex flex-wrap items-end gap-2">
        {branches.length > 1 && <div className="w-44"><Field label="Branch"><Select value={branchId} onChange={(e) => setBranchId(e.target.value)}>{branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</Select></Field></div>}
        <div className="w-40"><Field label="Type"><Select value={fulfilment} onChange={(e) => setFulfilment(e.target.value)}><option value="">All</option><option value="pickup">Pickup</option><option value="delivery">Delivery</option></Select></Field></div>
        <Button variant="secondary" onClick={refresh}>Refresh</Button>
        {pending > 0 && <Badge tone="amber">{pending} waiting to accept</Badge>}
      </div>
      <Status loading={loaded.loading && !loaded.data} error={loaded.error} empty={!loaded.loading && !rows.length} onRetry={loaded.reload} />
      <ul className="grid gap-3 md:grid-cols-2 xl:grid-cols-3">
        {rows.map((o) => (
          <li key={o.id} className={`rounded-lg border bg-white p-3 ${o.online_status === 'pending' ? 'border-amber-400' : 'border-slate-200'}`}>
            <div className="flex items-start justify-between gap-2">
              <button type="button" className="text-left" onClick={() => setModal({ view: o })}>
                <p className="font-semibold">{o.order_number} <span className="font-normal text-slate-500">· {o.fulfilment === 'pickup' ? 'Pickup' : 'Delivery'}</span></p>
                <p className="text-sm">{o.customer_name} · <a className="underline" href={`tel:${o.customer_phone}`} onClick={(e) => e.stopPropagation()}>{o.customer_phone}</a></p>
              </button>
              <Badge tone={ONLINE_TONE[o.online_status]}>{ONLINE_LABEL[o.online_status]}</Badge>
            </div>
            {o.fulfilment === 'delivery' && <p className="mt-1 text-sm text-slate-700">{o.zone?.name}{o.delivery_address ? ` · ${o.delivery_address}` : ''}</p>}
            {o.note && <p className="mt-1 text-sm italic text-slate-600">“{o.note}”</p>}
            <p className="mt-1 text-xs text-slate-500">Placed {formatDateTime(o.placed_at)}{o.eta_at ? ` · ETA ${formatDateTime(o.eta_at)}` : ''} · {o.line_count} items · <span className="tabular-nums">{formatRs(o.grand_total)}</span></p>
            {o.fulfilment === 'delivery' && <RiderPicker branchId={branchId} o={o} onDone={refresh} />}
            <div className="mt-2 flex flex-wrap gap-2">
              {o.next.map((to) => (
                <Button key={to} variant={NEEDS_REASON(to) ? 'secondary' : 'primary'} onClick={() => setModal({ move: o, to })}>{ACTION_LABEL[to]}</Button>
              ))}
            </div>
          </li>
        ))}
      </ul>
      {modal && 'view' in modal && <Detail branchId={branchId} o={modal.view} onClose={() => setModal(null)} />}
      {modal && 'move' in modal && <MoveModal branchId={branchId} o={modal.move} to={modal.to} onClose={() => setModal(null)} onDone={done} />}
    </div>
  )
}

function MoveModal({ branchId, o, to, onClose, onDone }: { branchId: string; o: OnlineOrder; to: OnlineStatus; onClose: () => void; onDone: (m: string) => void }) {
  const [reason, setReason] = useState('')
  const s = useSubmit()
  const needs = NEEDS_REASON(to)
  return (
    <ConfirmModal title={`${ACTION_LABEL[to]}: ${o.order_number}`} danger={needs} confirmLabel={ACTION_LABEL[to]} busy={s.busy || (needs && reason.trim().length < 3)} error={s.error} onClose={onClose}
      body={<p>{o.customer_name} · {formatRs(o.grand_total)}.{to === 'accepted' ? ' The items go to the kitchen.' : ''}{needs ? ' The POS order is cancelled.' : ''}</p>}
      extra={needs ? <Field label="Reason (the customer may be told this)" error={s.fields.reason}><Textarea maxLength={255} value={reason} onChange={(e) => setReason(e.target.value)} /></Field> : undefined}
      onConfirm={() => void s.run(async () => {
        await api(`/branches/${branchId}/online/orders/${o.id}/status`, { method: 'POST', body: { status: to, reason: needs ? reason.trim() : undefined } })
        onDone(`${o.order_number}: ${ONLINE_LABEL[to].toLowerCase()}.`)
      })} />
  )
}

function RiderPicker({ branchId, o, onDone }: { branchId: string; o: OnlineOrder; onDone: () => void }) {
  const [open, setOpen] = useState(false)
  const s = useSubmit()
  const assign = (employee_id: string | null) => void s.run(() => api(`/branches/${branchId}/online/orders/${o.id}/rider`, { method: 'PUT', body: { employee_id } })).then((ok) => { if (ok) { setOpen(false); onDone() } })
  return (
    <div className="mt-1 text-sm">
      {o.rider ? <span>Rider: <strong>{o.rider.name}</strong></span> : <span className="text-slate-500">No rider</span>}
      {' '}<button type="button" className="text-sky-700 underline" onClick={() => setOpen((v) => !v)}>{o.rider ? 'Change' : 'Assign'}</button>
      {o.rider && <> · <button type="button" className="text-sky-700 underline" disabled={s.busy} onClick={() => assign(null)}>Remove</button></>}
      {open && <RiderSelect branchId={branchId} current={o.rider?.employee_id ?? ''} busy={s.busy} onPick={assign} />}
      {s.error && <p className="text-xs text-red-700">{s.fields.employee_id?.[0] ?? s.error}</p>}
    </div>
  )
}

function RiderSelect({ branchId, current, busy, onPick }: { branchId: string; current: string; busy: boolean; onPick: (id: string) => void }) {
  const staff = useLoad(useCallback(() => api<Employee[]>('/employees', { query: { branch_id: branchId, status: 'active' } }), [branchId]))
  if (staff.error) return <p className="text-xs text-red-700">{staff.error}</p>
  return (
    <Select aria-label="Rider" disabled={busy || staff.loading} value={current} onChange={(e) => e.target.value && onPick(e.target.value)} className="mt-1">
      <option value="">{staff.loading ? 'Loading staff…' : 'Pick a rider'}</option>
      {(staff.data ?? []).map((e) => <option key={e.id} value={e.id}>{e.name}{e.job_title ? ` · ${e.job_title}` : ''}</option>)}
    </Select>
  )
}

function Detail({ branchId, o, onClose }: { branchId: string; o: OnlineOrder; onClose: () => void }) {
  const d = useLoad(useCallback(() => api<OnlineOrderDetail>(`/branches/${branchId}/online/orders/${o.id}`), [branchId, o.id]))
  const { can } = useAuth()
  const x = d.data
  return (
    <Modal title={`Online order ${o.order_number}`} onClose={onClose} wide>
      <Status loading={d.loading} error={d.error} onRetry={d.reload} />
      {x && (
        <div className="space-y-3 text-sm">
          <p><Badge tone={ONLINE_TONE[x.online_status]}>{ONLINE_LABEL[x.online_status]}</Badge> {x.fulfilment === 'pickup' ? 'Pickup' : `Delivery to ${x.zone?.name ?? ''}`}{x.reason ? ` · Reason: ${x.reason}` : ''}</p>
          <p>{x.customer_name} · {x.customer_phone}{x.delivery_address ? ` · ${x.delivery_address}` : ''}</p>
          <ul className="divide-y divide-slate-100">
            {x.lines.map((l, i) => (
              <li key={i} className="flex justify-between gap-2 py-1">
                <span>{l.qty} × {l.name}{l.variant ? ` (${l.variant})` : ''}{[...l.modifiers, ...l.components].length ? <span className="block text-xs text-slate-500">{[...l.modifiers, ...l.components].join(', ')}</span> : null}{l.note && <span className="block text-xs italic text-slate-500">{l.note}</span>}</span>
                <span className="tabular-nums">{formatRs(l.price)}</span>
              </li>
            ))}
          </ul>
          <dl className="grid grid-cols-2 gap-1 tabular-nums">
            <dt>Subtotal</dt><dd className="text-right">{formatRs(x.totals.subtotal)}</dd>
            {x.totals.discount_total !== '0.00' && <><dt>Discount</dt><dd className="text-right">−{formatRs(x.totals.discount_total)}</dd></>}
            {x.totals.service_charge_total !== '0.00' && <><dt>Service charge</dt><dd className="text-right">{formatRs(x.totals.service_charge_total)}</dd></>}
            <dt>Tax</dt><dd className="text-right">{formatRs(x.totals.tax_total)}</dd>
            {x.fulfilment === 'delivery' && <><dt>Delivery fee</dt><dd className="text-right">{formatRs(x.totals.delivery_fee)}</dd></>}
            <dt className="font-semibold">Total (pay at counter / on delivery)</dt><dd className="text-right font-semibold">{formatRs(x.totals.grand_total)}</dd>
          </dl>
          <div>
            <h3 className="mb-1 font-medium">History</h3>
            <ul className="text-xs text-slate-600">
              {x.events.map((e, i) => <li key={i}>{formatDateTime(e.at)} · {e.type === 'placed' ? 'Placed' : e.type === 'rider' ? (e.rider_employee_id ? 'Rider assigned' : 'Rider removed') : `${e.from ?? ''} → ${e.to ?? ''}`}{e.reason ? ` (${e.reason})` : ''}</li>)}
            </ul>
          </div>
          {can('orders.view') && <p className="text-xs text-slate-500">Take payment on the POS order {x.order_number} as usual.</p>}
        </div>
      )}
    </Modal>
  )
}
