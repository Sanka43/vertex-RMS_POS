import { useCallback, useEffect, useMemo, useState, type FormEvent } from 'react'
import { Link, useNavigate } from 'react-router-dom'
import { api, apiPage } from '../../shared/api'
import { formatRs } from '../../shared/format'
import { useLoad } from '../../shared/hooks'
import type { Order, PosFloor, PosTable, UserRef } from '../../shared/types'
import { useAuth } from '../../shared/use-auth'
import { useFohOrderEvents, type FohOrderEventName } from '../../shared/realtime'
import { Badge, Button, Field, FormError, Input, Modal, MoneyInput, Select, Status, Textarea } from '../../shared/ui'
import { formatTime, loadWaiters, minutesSince, newKey, ORDER_TYPE_LABEL, orderTypeText, ORDER_STATUS, shortNo, TABLE_BORDER, useBranchCan, usePosBranch, usePosSubmit } from './posShared'
import { FloorPlanView } from '../tables/FloorLayout'
import { isPlaced } from '../tables/layoutGeometry'

const PLAN_COLOUR = {
  available: 'border-emerald-500 bg-emerald-50 text-emerald-900',
  occupied: 'border-red-500 bg-red-50 text-red-900',
  reserved: 'border-sky-500 bg-sky-50 text-sky-900',
  out_of_service: 'border-slate-400 bg-slate-100 text-slate-600',
} as const
const TABLE_LABEL = { available: 'Available', occupied: 'Occupied', reserved: 'Reserved', out_of_service: 'Out of service' } as const

export default function PosHome() {
  const { branchId, q } = usePosBranch()
  const can = useBranchCan(branchId)
  const canManage = can('orders.manage')
  const navigate = useNavigate()
  const [floorId, setFloorId] = useState('')
  const [tableView, setTableView] = useState<'plan' | 'list'>('plan')
  const [updatedAt, setUpdatedAt] = useState<string | null>(null)
  const [newTable, setNewTable] = useState<PosTable | null>(null)
  const [takeaway, setTakeaway] = useState(false)

  const tables = useLoad(useCallback(() => api<PosFloor[]>(`/branches/${branchId}/pos/tables`).then((d) => { setUpdatedAt(new Date().toISOString()); return d }), [branchId]))
  // Takeaway, pickup and delivery together; the list API filters one type per call.
  const takeaways = useLoad(useCallback(() => {
    const one = (t: string) => apiPage<Order>(`/branches/${branchId}/orders`, { query: { order_type: t, status: 'open,billed' } }).then((r) => r.items)
    // M13c: eat-in kiosk orders are dine_in with no table, so they never show on the floor plan: list them here.
    const kioskEatIn = one('dine_in').then((l) => l.filter((o) => o.source === 'kiosk')).catch(() => [])
    return Promise.all([one('takeaway'), one('pickup').catch(() => []), one('delivery').catch(() => []), kioskEatIn])
      .then((lists) => lists.flat().sort((a, b) => a.opened_at.localeCompare(b.opened_at)))
  }, [branchId]))
  const { reload: reloadTables } = tables
  const { reload: reloadTakeaways } = takeaways

  // M13: kiosk and online orders arrive live on the foh channel; the 30 s poll and focus refresh stay as fallback.
  useFohOrderEvents(branchId, FOH_EVENTS, () => reloadTakeaways())
  useEffect(() => {
    const refresh = () => { if (document.visibilityState === 'visible') { reloadTables(); reloadTakeaways() } }
    const t = setInterval(refresh, 30000)
    window.addEventListener('focus', refresh)
    return () => { clearInterval(t); window.removeEventListener('focus', refresh) }
  }, [reloadTables, reloadTakeaways])

  const floors = tables.data ?? []
  const floor = floors.find((f) => f.id === floorId) ?? floors[0]
  const open = (id: string) => navigate(`/pos/orders/${id}${q}`)
  const tapFor = (t: PosTable) => (t.open_order ? () => open(t.open_order?.id ?? '') : t.status === 'available' && canManage ? () => setNewTable(t) : undefined)

  return (
    <div>
      <div className="mb-4 flex flex-wrap items-center gap-2">
        <div role="tablist" aria-label="Floors" className="flex gap-1 overflow-x-auto">
          {floors.map((f) => (
            <button key={f.id} role="tab" aria-selected={f.id === floor?.id} onClick={() => setFloorId(f.id)}
              className={`whitespace-nowrap rounded-md px-4 py-2.5 text-sm ${f.id === floor?.id ? 'bg-slate-900 text-white' : 'bg-white text-slate-700 hover:bg-slate-100'}`}>
              {f.name}
            </button>
          ))}
        </div>
        <div className="ml-auto flex items-center gap-3">
          {updatedAt && <span className="text-xs text-slate-500">Updated {formatTime(updatedAt)}</span>}
          <Button variant="secondary" onClick={() => { reloadTables(); reloadTakeaways() }}>Refresh</Button>
          {canManage && <Button size="lg" onClick={() => setTakeaway(true)}>New order</Button>}
        </div>
      </div>

      {tables.loading && !tables.data ? <Status loading error={null} /> : tables.error ? <Status loading={false} error={tables.error} onRetry={reloadTables} /> : !floors.length ? (
        <p className="rounded-md border border-dashed border-slate-300 p-6 text-center text-sm text-slate-500">
          No tables set up for this branch. Takeaway orders still work.
          {can('tables.manage') && <> <Link className="underline" to="/admin/tables">Floors & tables</Link></>}
        </p>
      ) : !floor?.tables.length ? (
        <p className="rounded-md border border-dashed border-slate-300 p-6 text-center text-sm text-slate-500">No tables on this floor.</p>
      ) : (
<>
        {floor.tables.some(isPlaced) && (
          <div className="mb-3 flex gap-1 text-sm" role="tablist" aria-label="Table view">
            {([['plan', 'Floor plan'], ['list', 'List']] as const).map(([v, label]) => (
              <button key={v} role="tab" aria-selected={tableView === v} onClick={() => setTableView(v)}
                className={`rounded-md px-3 py-2 ${tableView === v ? 'bg-slate-200 font-medium' : 'text-slate-600 hover:bg-slate-100'}`}>{label}</button>
            ))}
          </div>
        )}
        {floor.tables.some(isPlaced) && tableView === 'plan' ? (
          <>
            <FloorPlanView tables={floor.tables} label={`Floor plan for ${floor.name}`} render={(t, style, round) => {
              const order = t.open_order
              const blocked = t.status === 'reserved' || t.status === 'out_of_service'
              const tap = tapFor(t)
              return (
                <button key={t.id} style={style} disabled={!tap} onClick={tap}
                  aria-label={`Table ${t.code}, ${TABLE_LABEL[t.status]}${order ? `, order ${shortNo(order.order_number)}, ${formatRs(order.grand_total)}` : ''}`}
                  className={`flex flex-col items-center justify-center overflow-hidden border-2 p-0.5 text-center ${round ? 'rounded-full' : 'rounded-md'} ${PLAN_COLOUR[t.status]} ${blocked ? 'opacity-60' : 'hover:brightness-95'} disabled:cursor-default`}>
                  <span className="truncate text-sm font-semibold">{t.code}</span>
                  {order && <span className="truncate text-[10px] tabular-nums sm:text-xs">{formatRs(order.grand_total)}</span>}
                </button>
              )
            }} />
            {floor.tables.some((t) => !isPlaced(t)) && <p className="mt-2 text-xs text-slate-500">Some tables are not on the plan yet. Switch to List to see them.</p>}
          </>
        ) : (
        <ul className="grid grid-cols-3 gap-3 sm:grid-cols-4 lg:grid-cols-6">
          {floor.tables.map((t) => {
            const blocked = t.status === 'reserved' || t.status === 'out_of_service'
            const order = t.open_order
            const tap = tapFor(t)
            return (
              <li key={t.id}>
                <button disabled={!tap} onClick={tap}
                  aria-label={`Table ${t.code}, ${TABLE_LABEL[t.status]}${order ? `, order ${shortNo(order.order_number)}, ${formatRs(order.grand_total)}` : ''}`}
                  className={`flex min-h-24 w-full flex-col items-start rounded-lg border border-l-4 border-slate-200 bg-white p-3 text-left ${TABLE_BORDER[t.status]} ${blocked ? 'opacity-50' : 'hover:bg-slate-50'} disabled:cursor-default`}>
                  <span className="text-lg font-semibold">{t.code}</span>
                  {order ? (
                    <>
                      <span className="font-mono text-xs text-slate-500">{shortNo(order.order_number)} · {minutesSince(order.opened_at)} min</span>
                      <span className="mt-auto text-sm font-medium tabular-nums">{formatRs(order.grand_total)}</span>
                    </>
                  ) : blocked ? (
                    <span className="mt-auto"><Badge tone={t.status === 'reserved' ? 'blue' : 'grey'}>{TABLE_LABEL[t.status]}</Badge></span>
                  ) : (
                    <span className="mt-auto text-sm text-slate-500">{t.seats} seats{t.status === 'occupied' ? ' · Occupied' : ''}</span>
                  )}
                </button>
              </li>
            )
          })}
        </ul>
        )}
        </>
      )}

      <section className="mt-6">
        <h2 className="mb-2 text-sm font-semibold text-slate-700">Open takeaway, pickup, delivery and kiosk</h2>
        {takeaways.error ? <Status loading={false} error={takeaways.error} onRetry={reloadTakeaways} />
          : !takeaways.data?.length ? <p className="text-sm text-slate-500">{takeaways.loading ? 'Loading…' : 'None.'}</p> : (
          <div className="flex flex-wrap gap-2">
            {takeaways.data.map((o) => (
              <button key={o.id} onClick={() => open(o.id)} className="flex items-center gap-2 rounded-full border border-slate-300 bg-white px-4 py-2.5 text-sm hover:bg-slate-50">
                <span className="font-mono">{shortNo(o.order_number)}</span>
                <span>{orderTypeText(o)}</span>
                <span className="tabular-nums text-slate-600">{formatRs(o.grand_total)}</span>
                <Badge tone={ORDER_STATUS[o.status].tone}>{ORDER_STATUS[o.status].label}</Badge>
                {o.source === 'kiosk' && <Badge tone="blue">Kiosk</Badge>}
                {o.awaiting_payment && <Badge tone="amber">Awaiting payment</Badge>}
              </button>
            ))}
          </div>
        )}
      </section>

      {newTable && <StartOrderModal branchId={branchId} table={newTable} onClose={() => setNewTable(null)} onDone={open} onTableTaken={() => { setNewTable(null); reloadTables() }} />}
      {takeaway && <StartOrderModal branchId={branchId} onClose={() => setTakeaway(false)} onDone={open} />}
    </div>
  )
}

const FOH_EVENTS: readonly FohOrderEventName[] = ['kiosk.order.created', 'online.order.created']

type AwayType = 'takeaway' | 'pickup' | 'delivery'

/** Today's pickup slots in 15-minute steps from now (Asia/Colombo), as ISO strings. */
function pickupSlots(now = new Date()) {
  const step = 15 * 60_000
  const first = Math.ceil(now.getTime() / step) * step
  const end = new Date(now); end.setHours(23, 59, 0, 0)
  const out: string[] = []
  for (let t = first; t <= end.getTime(); t += step) out.push(new Date(t).toISOString())
  return out
}

/** M10c c1: dine-in (from a table) or takeaway / pickup / delivery, with an optional waiter. */
function StartOrderModal({ branchId, table, onClose, onDone, onTableTaken }: { branchId: string; table?: PosTable; onClose: () => void; onDone: (id: string) => void; onTableTaken?: () => void }) {
  const { me } = useAuth()
  const can = useBranchCan(branchId)
  const canAssign = can('pos.order.assign')
  const [type, setType] = useState<AwayType>('takeaway')
  const [guests, setGuests] = useState(table ? Math.min(table.seats, 2) : 0)
  const [note, setNote] = useState('')
  const [name, setName] = useState('')
  const [phone, setPhone] = useState('')
  const [pickupAt, setPickupAt] = useState('')
  const [address, setAddress] = useState('')
  const [fee, setFee] = useState('')
  const defaultWaiter = table?.assigned_user ?? (me ? { id: me.user.id, name: me.user.name } : null)
  const [waiterId, setWaiterId] = useState(defaultWaiter?.id ?? '')
  const waiters = useLoad(useCallback(() => (canAssign ? loadWaiters(branchId) : Promise.resolve([] as UserRef[])), [branchId, canAssign]))
  const slots = useMemo(() => pickupSlots(), [])
  // One key per opened form, reused if the same submit is retried.
  const [key] = useState(newKey)
  const { busy, error, fields, code, run } = usePosSubmit()

  const needsContact = !table && type !== 'takeaway'
  const feeBad = fee.trim() !== '' && !/^\d+(\.\d{1,2})?$/.test(fee.trim())
  const missing = needsContact && (!name.trim() || !phone.trim() || (type === 'delivery' && !address.trim()))

  const submit = async (e: FormEvent) => {
    e.preventDefault()
    if (missing || feeBad) return
    let id = ''
    const assign = canAssign && waiterId ? { assigned_user_id: waiterId } : {}
    const body = table
      ? { order_type: 'dine_in', table_id: table.id, guest_count: guests || null, note: note.trim() || null, ...assign }
      : {
          order_type: type, customer_name: name.trim() || null, customer_phone: phone.trim() || null, note: note.trim() || null, ...assign,
          ...(type === 'pickup' ? { pickup_at: pickupAt || null } : {}),
          ...(type === 'delivery' ? { delivery_address: address.trim(), delivery_fee: fee.trim() || null } : {}),
        }
    const ok = await run(async () => { id = (await api<Order>(`/branches/${branchId}/orders`, { method: 'POST', body, headers: { 'Idempotency-Key': key } })).id })
    if (ok) onDone(id)
  }

  const options = [...(defaultWaiter ? [defaultWaiter] : []), ...(waiters.data ?? []).filter((w) => w.id !== defaultWaiter?.id)]
  return (
    <Modal title={table ? `New dine-in order · ${table.code}` : 'New order'} onClose={onClose}>
      <form onSubmit={(e) => void submit(e)} className="space-y-4">
        {table ? (
          <Field label="Guests (optional)" error={fields.guest_count}>
            <div className="flex items-center gap-2">
              <Button variant="secondary" size="lg" aria-label="Fewer guests" onClick={() => setGuests((g) => Math.max(0, g - 1))}>−</Button>
              <span className="w-12 text-center text-lg tabular-nums" aria-live="polite">{guests || '–'}</span>
              <Button variant="secondary" size="lg" aria-label="More guests" onClick={() => setGuests((g) => Math.min(99, g + 1))}>+</Button>
            </div>
          </Field>
        ) : (
          <>
            <div role="radiogroup" aria-label="Order type" className="grid grid-cols-3 gap-2">
              {(['takeaway', 'pickup', 'delivery'] as const).map((t) => (
                <button key={t} type="button" role="radio" aria-checked={type === t} onClick={() => setType(t)}
                  className={`min-h-12 rounded-md border text-sm font-medium ${type === t ? 'border-slate-900 bg-slate-900 text-white' : 'border-slate-300 bg-white'}`}>{ORDER_TYPE_LABEL[t]}</button>
              ))}
            </div>
            <Field label={needsContact ? 'Customer name' : 'Customer name (optional)'} error={fields.customer_name}><Input value={name} maxLength={60} required={needsContact} onChange={(e) => setName(e.target.value)} /></Field>
            <Field label={needsContact ? 'Phone' : 'Phone (optional)'} error={fields.customer_phone}><Input value={phone} maxLength={20} inputMode="tel" required={needsContact} onChange={(e) => setPhone(e.target.value)} /></Field>
            {type === 'pickup' && (
              <Field label="Pickup time (optional)" error={fields.pickup_at}>
                <Select value={pickupAt} onChange={(e) => setPickupAt(e.target.value)}>
                  <option value="">As soon as ready</option>
                  {slots.map((s) => <option key={s} value={s}>{formatTime(s)}</option>)}
                </Select>
              </Field>
            )}
            {type === 'delivery' && (
              <>
                <Field label="Delivery address" error={fields.delivery_address}>
                  <Textarea rows={3} maxLength={500} required value={address} aria-describedby="addr-count" onChange={(e) => setAddress(e.target.value)} />
                </Field>
                <p id="addr-count" className="-mt-3 text-right text-xs text-slate-500">{address.length} / 500</p>
                <Field label="Delivery fee (LKR, optional)" error={feeBad ? ['Up to 2 decimals'] : fields.delivery_fee}>
                  <MoneyInput inputMode="decimal" value={fee} invalid={feeBad} onChange={(e) => setFee(e.target.value)} />
                </Field>
              </>
            )}
          </>
        )}
        {canAssign ? (
          <Field label="Waiter" error={fields.assigned_user_id}>
            <Select value={waiterId} onChange={(e) => setWaiterId(e.target.value)}>
              {options.map((w) => <option key={w.id} value={w.id}>{w.name}{w.id === me?.user.id ? ' (me)' : ''}</option>)}
            </Select>
          </Field>
        ) : defaultWaiter && <p className="text-sm text-slate-600">Waiter: {defaultWaiter.name}</p>}
        <Field label="Note (optional)" error={fields.note}><Textarea rows={2} maxLength={255} value={note} onChange={(e) => setNote(e.target.value)} /></Field>
        <FormError error={error} />
        {code === 'table_unavailable' && <Button variant="secondary" onClick={onTableTaken}>Back to tables</Button>}
        <div className="flex justify-end gap-2">
          <Button variant="secondary" size="lg" onClick={onClose}>Cancel</Button>
          <Button type="submit" size="lg" disabled={busy || missing || feeBad}>{busy ? 'Starting…' : 'Start order'}</Button>
        </div>
      </form>
    </Modal>
  )
}
