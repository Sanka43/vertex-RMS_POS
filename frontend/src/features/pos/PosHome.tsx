import { useCallback, useEffect, useState, type FormEvent } from 'react'
import { Link, useNavigate } from 'react-router-dom'
import { api, apiPage } from '../../shared/api'
import { formatRs } from '../../shared/format'
import { useLoad } from '../../shared/hooks'
import type { Order, PosFloor, PosTable } from '../../shared/types'
import { Badge, Button, Field, FormError, Input, Modal, Status, Textarea } from '../../shared/ui'
import { formatTime, minutesSince, newKey, ORDER_STATUS, shortNo, TABLE_BORDER, useBranchCan, usePosBranch, usePosSubmit } from './posShared'

const TABLE_LABEL = { available: 'Available', occupied: 'Occupied', reserved: 'Reserved', out_of_service: 'Out of service' } as const

export default function PosHome() {
  const { branchId, q } = usePosBranch()
  const can = useBranchCan(branchId)
  const canManage = can('orders.manage')
  const navigate = useNavigate()
  const [floorId, setFloorId] = useState('')
  const [updatedAt, setUpdatedAt] = useState<string | null>(null)
  const [newTable, setNewTable] = useState<PosTable | null>(null)
  const [takeaway, setTakeaway] = useState(false)

  const tables = useLoad(useCallback(() => api<PosFloor[]>(`/branches/${branchId}/pos/tables`).then((d) => { setUpdatedAt(new Date().toISOString()); return d }), [branchId]))
  const takeaways = useLoad(useCallback(() => apiPage<Order>(`/branches/${branchId}/orders`, { query: { order_type: 'takeaway', status: 'open,billed' } }).then((r) => r.items), [branchId]))
  const { reload: reloadTables } = tables
  const { reload: reloadTakeaways } = takeaways

  // No live updates in M4: poll every 30 s while visible, and on focus.
  useEffect(() => {
    const refresh = () => { if (document.visibilityState === 'visible') { reloadTables(); reloadTakeaways() } }
    const t = setInterval(refresh, 30000)
    window.addEventListener('focus', refresh)
    return () => { clearInterval(t); window.removeEventListener('focus', refresh) }
  }, [reloadTables, reloadTakeaways])

  const floors = tables.data ?? []
  const floor = floors.find((f) => f.id === floorId) ?? floors[0]
  const open = (id: string) => navigate(`/pos/orders/${id}${q}`)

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
          {canManage && <Button size="lg" onClick={() => setTakeaway(true)}>New takeaway</Button>}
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
        <ul className="grid grid-cols-3 gap-3 sm:grid-cols-4 lg:grid-cols-6">
          {floor.tables.map((t) => {
            const blocked = t.status === 'reserved' || t.status === 'out_of_service'
            const order = t.open_order
            const tap = order ? () => open(order.id) : t.status === 'available' && canManage ? () => setNewTable(t) : undefined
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

      <section className="mt-6">
        <h2 className="mb-2 text-sm font-semibold text-slate-700">Open takeaways</h2>
        {takeaways.error ? <Status loading={false} error={takeaways.error} onRetry={reloadTakeaways} />
          : !takeaways.data?.length ? <p className="text-sm text-slate-500">{takeaways.loading ? 'Loading…' : 'None.'}</p> : (
          <div className="flex flex-wrap gap-2">
            {takeaways.data.map((o) => (
              <button key={o.id} onClick={() => open(o.id)} className="flex items-center gap-2 rounded-full border border-slate-300 bg-white px-4 py-2.5 text-sm hover:bg-slate-50">
                <span className="font-mono">{shortNo(o.order_number)}</span>
                {o.customer_name && <span>{o.customer_name}</span>}
                <span className="tabular-nums text-slate-600">{formatRs(o.grand_total)}</span>
                <Badge tone={ORDER_STATUS[o.status].tone}>{ORDER_STATUS[o.status].label}</Badge>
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

function StartOrderModal({ branchId, table, onClose, onDone, onTableTaken }: { branchId: string; table?: PosTable; onClose: () => void; onDone: (id: string) => void; onTableTaken?: () => void }) {
  const [guests, setGuests] = useState(table ? Math.min(table.seats, 2) : 0)
  const [note, setNote] = useState('')
  const [name, setName] = useState('')
  const [phone, setPhone] = useState('')
  // One key per opened form, reused if the same submit is retried.
  const [key] = useState(newKey)
  const { busy, error, fields, code, run } = usePosSubmit()

  const submit = async (e: FormEvent) => {
    e.preventDefault()
    let id = ''
    const body = table
      ? { order_type: 'dine_in', table_id: table.id, guest_count: guests || null, note: note.trim() || null }
      : { order_type: 'takeaway', customer_name: name.trim() || null, customer_phone: phone.trim() || null, note: note.trim() || null }
    const ok = await run(async () => { id = (await api<Order>(`/branches/${branchId}/orders`, { method: 'POST', body, headers: { 'Idempotency-Key': key } })).id })
    if (ok) onDone(id)
  }

  return (
    <Modal title={table ? `New dine-in order · ${table.code}` : 'New takeaway'} onClose={onClose}>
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
            <Field label="Customer name (optional)" error={fields.customer_name}><Input value={name} maxLength={60} onChange={(e) => setName(e.target.value)} /></Field>
            <Field label="Phone (optional)" error={fields.customer_phone}><Input value={phone} maxLength={20} inputMode="tel" onChange={(e) => setPhone(e.target.value)} /></Field>
          </>
        )}
        <Field label="Note (optional)" error={fields.note}><Textarea rows={2} maxLength={255} value={note} onChange={(e) => setNote(e.target.value)} /></Field>
        <FormError error={error} />
        {code === 'table_unavailable' && <Button variant="secondary" onClick={onTableTaken}>Back to tables</Button>}
        <div className="flex justify-end gap-2">
          <Button variant="secondary" size="lg" onClick={onClose}>Cancel</Button>
          <Button type="submit" size="lg" disabled={busy}>{busy ? 'Starting…' : 'Start order'}</Button>
        </div>
      </form>
    </Modal>
  )
}
