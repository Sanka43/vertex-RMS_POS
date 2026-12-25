import { useCallback, useState } from 'react'
import { api, apiWithMeta } from '../../shared/api'
import { useLoad, useSubmit } from '../../shared/hooks'
import { Badge, Button, ConfirmModal, Field, FormError, Input, Modal, Notice, PageHeader, Select, Status, Textarea, Toggle } from '../../shared/ui'
import { useAuth } from '../../shared/use-auth'
import type { DiningTable } from '../../shared/types'
import { addYmd, browserZone, todayIn, tzFromLocalInput, tzTime, tzToLocalInput } from '../../shared/tz'
import { useInventoryBranch } from '../inventory/inventoryShared'
import { RES_LABEL, RES_TONE, seatWarnings, useBranchTables, type Reservation, type ResStatus } from './reservationsShared'

/** /admin/reservations (m13-spec §a): one branch-local day, create/edit, table allocation, status flow, cancel with reason. */
export default function ReservationsPage() {
  const { can, branchesFor } = useAuth()
  const { branches, branchId, setBranchId } = useInventoryBranch('reservations.view')
  const fallbackTz = branches.find((b) => b.id === branchId)?.timezone ?? browserZone()
  const [date, setDate] = useState(() => todayIn(fallbackTz))
  const [status, setStatus] = useState('')
  const loaded = useLoad(useCallback(() => (branchId ? apiWithMeta<Reservation[]>(`/branches/${branchId}/reservations`, { query: { date, status: status || undefined } }) : Promise.resolve(null)), [branchId, date, status]))
  const tz = (loaded.data?.meta.branch_timezone as string | undefined) ?? fallbackTz
  const tables = useBranchTables(branchId)
  const [modal, setModal] = useState<null | 'new' | { edit: Reservation } | { view: Reservation } | { status: Reservation; to: ResStatus }>(null)
  const [notice, setNotice] = useState<string | null>(null)
  const [warnings, setWarnings] = useState<string[]>([])
  const [now] = useState(() => Date.now())
  const rows = loaded.data?.data ?? []
  const manage = can('reservations.manage')
  const canOrder = branchesFor('orders.manage').some((b) => b.id === branchId)
  const done = (m: string, w: string[] = []) => { setModal(null); setNotice(m); setWarnings(w); loaded.reload() }

  return (
    <div>
      <PageHeader title="Reservations">{manage && <Button disabled={!branchId} onClick={() => setModal('new')}>New reservation</Button>}</PageHeader>
      {notice && <Notice tone="success">{notice}</Notice>}
      {warnings.map((w) => <Notice key={w} tone="info">{w}</Notice>)}
      <div className="mb-3 flex flex-wrap items-end gap-2">
        {branches.length > 1 && <div className="w-44"><Field label="Branch"><Select value={branchId} onChange={(e) => setBranchId(e.target.value)}>{branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</Select></Field></div>}
        <Button variant="secondary" aria-label="Previous day" onClick={() => setDate((d) => addYmd(d, -1))}>←</Button>
        <div className="w-40"><Field label="Day"><Input type="date" value={date} onChange={(e) => e.target.value && setDate(e.target.value)} /></Field></div>
        <Button variant="secondary" aria-label="Next day" onClick={() => setDate((d) => addYmd(d, 1))}>→</Button>
        <Button variant="secondary" onClick={() => setDate(todayIn(tz))}>Today</Button>
        <div className="w-36"><Field label="Status"><Select value={status} onChange={(e) => setStatus(e.target.value)}><option value="">All</option>{Object.entries(RES_LABEL).map(([k, v]) => <option key={k} value={k}>{v}</option>)}</Select></Field></div>
      </div>
      {tz !== browserZone() && <p className="mb-2 text-xs text-slate-500">Times shown in branch time ({tz}).</p>}
      <Status loading={loaded.loading && !loaded.data} error={loaded.error} empty={!!loaded.data && rows.length === 0} onRetry={loaded.reload} />
      {rows.length > 0 && (
        <div className="overflow-x-auto rounded-lg border border-slate-200 bg-white">
          <table className="w-full text-sm">
            <thead className="bg-slate-50 text-left text-xs text-slate-500"><tr><th className="px-3 py-2">Time</th><th>Guest</th><th className="text-right">Guests</th><th>Table</th><th>Status</th><th /></tr></thead>
            <tbody>
              {rows.map((r) => (
                <tr key={r.id} className="border-t border-slate-100 align-top">
                  <td className="px-3 py-2 whitespace-nowrap tabular-nums">{tzTime(r.starts_at, tz)}–{tzTime(r.ends_at, tz)}</td>
                  <td><button className="text-left underline" onClick={() => setModal({ view: r })}>{r.guest_name}</button>{r.guest_phone && <div className="text-xs text-slate-500">{r.guest_phone}</div>}{r.special_requests && <div className="max-w-64 truncate text-xs text-slate-600">{r.special_requests}</div>}</td>
                  <td className="text-right tabular-nums">{r.party_size}</td>
                  <td>{r.table_code ?? <span className="text-slate-400">—</span>}</td>
                  <td><Badge tone={RES_TONE[r.status]}>{RES_LABEL[r.status]}</Badge>{r.cancel_reason && <div className="text-xs text-slate-500">{r.cancel_reason}</div>}</td>
                  <td className="space-x-2 px-3 text-right whitespace-nowrap">{manage && <Actions now={now} r={r} onEdit={() => setModal({ edit: r })} onStatus={(to) => setModal({ status: r, to })} />}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
      {(modal === 'new' || (modal && typeof modal === 'object' && 'edit' in modal)) && (
        <ReservationForm branchId={branchId} tz={tz} date={date} tables={tables.data ?? []} defaultMinutes={branches.find((b) => b.id === branchId)?.reservation_default_minutes ?? 90}
          reservation={modal === 'new' ? null : modal.edit} onClose={() => setModal(null)} onSaved={(m) => done(m)} />
      )}
      {modal && typeof modal === 'object' && 'view' in modal && <ReservationDetail branchId={branchId} tz={tz} id={modal.view.id} onClose={() => setModal(null)} />}
      {modal && typeof modal === 'object' && 'status' in modal && <StatusModal branchId={branchId} r={modal.status} to={modal.to} tables={tables.data ?? []} canOrder={canOrder} onClose={() => setModal(null)} onDone={done} />}
    </div>
  )
}

function Actions({ now, r, onEdit, onStatus }: { now: number; r: Reservation; onEdit: () => void; onStatus: (to: ResStatus) => void }) {
  const open = r.status === 'pending' || r.status === 'confirmed'
  const started = new Date(r.starts_at).getTime() <= now
  return (
    <>
      {open && <button className="underline" onClick={onEdit}>Edit</button>}
      {r.status === 'pending' && <button className="underline" onClick={() => onStatus('confirmed')}>Confirm</button>}
      {r.status === 'confirmed' && <button className="underline" onClick={() => onStatus('seated')}>Seat</button>}
      {r.status === 'seated' && <button className="underline" onClick={() => onStatus('completed')}>Complete</button>}
      {open && started && <button className="underline" onClick={() => onStatus('no_show')}>No-show</button>}
      {open && <button className="text-red-700 underline" onClick={() => onStatus('cancelled')}>Cancel</button>}
    </>
  )
}

function tableLabel(t: DiningTable) { return `${t.code} · ${t.seats} seats${t.status !== 'available' ? ` · ${t.status.replace('_', ' ')}` : ''}` }

function ReservationForm({ branchId, tz, date, tables, defaultMinutes, reservation, onClose, onSaved }: {
  branchId: string; tz: string; date: string; tables: DiningTable[]; defaultMinutes: number; reservation: Reservation | null; onClose: () => void; onSaved: (m: string) => void
}) {
  const r = reservation
  const [f, setF] = useState({
    guest_name: r?.guest_name ?? '', guest_phone: r?.guest_phone ?? '', party_size: String(r?.party_size ?? 2),
    starts_at: r ? tzToLocalInput(r.starts_at, tz) : `${date}T19:00`, duration_minutes: String(r?.duration_minutes ?? defaultMinutes),
    special_requests: r?.special_requests ?? '', table_id: r?.table_id ?? '', source: 'phone', status: 'pending',
  })
  const s = useSubmit()
  const set = (k: keyof typeof f) => (e: { target: { value: string } }) => setF((p) => ({ ...p, [k]: e.target.value }))
  const party = Number(f.party_size) || 0
  const save = () => s.run(async () => {
    const body: Record<string, unknown> = {
      guest_name: f.guest_name.trim(), guest_phone: f.guest_phone.trim() || null, party_size: party, starts_at: tzFromLocalInput(f.starts_at, tz),
      duration_minutes: Number(f.duration_minutes) || undefined, special_requests: f.special_requests.trim() || null, table_id: f.table_id || null,
    }
    if (!r) { body.source = f.source; body.status = f.status }
    await api(r ? `/branches/${branchId}/reservations/${r.id}` : `/branches/${branchId}/reservations`, { method: r ? 'PATCH' : 'POST', body })
    onSaved(r ? 'Reservation updated.' : 'Reservation created.')
  })
  const err = s.code === 'reservation_table_conflict' ? 'That table already has a reservation overlapping this time. Pick another table or time.' : s.error
  return (
    <Modal title={r ? 'Edit reservation' : 'New reservation'} onClose={onClose} wide>
      <div className="grid gap-3 sm:grid-cols-2">
        <Field label="Guest name" error={s.fields.guest_name}><Input maxLength={120} value={f.guest_name} onChange={set('guest_name')} /></Field>
        <Field label="Phone" error={s.fields.guest_phone}><Input type="tel" value={f.guest_phone} onChange={set('guest_phone')} placeholder="077 123 4567" /></Field>
        <Field label="Guests" error={s.fields.party_size}><Input type="number" min={1} max={100} value={f.party_size} onChange={set('party_size')} /></Field>
        <Field label={`Starts (branch time${tz !== browserZone() ? `, ${tz}` : ''})`} error={s.fields.starts_at}><Input type="datetime-local" value={f.starts_at} onChange={set('starts_at')} /></Field>
        <Field label="Length (minutes)" error={s.fields.duration_minutes}><Input type="number" min={15} max={720} step={15} value={f.duration_minutes} onChange={set('duration_minutes')} /></Field>
        <Field label="Table (optional)" error={s.fields.table_id}>
          <Select value={f.table_id} onChange={set('table_id')}>
            <option value="">Not allocated</option>
            {tables.map((t) => <option key={t.id} value={t.id} disabled={t.seats < party}>{tableLabel(t)}{t.seats < party ? ' (too small)' : ''}</option>)}
            {r?.table_id && !tables.some((t) => t.id === r.table_id) && <option value={r.table_id}>{r.table_code}</option>}
          </Select>
        </Field>
        {!r && <Field label="Source"><Select value={f.source} onChange={set('source')}><option value="phone">Phone</option><option value="walk_in">Walk-in</option><option value="admin">Admin</option></Select></Field>}
        {!r && <Field label="Status"><Select value={f.status} onChange={set('status')}><option value="pending">Pending</option><option value="confirmed">Confirmed</option></Select></Field>}
        <div className="sm:col-span-2"><Field label="Special requests" error={s.fields.special_requests}><Textarea maxLength={500} value={f.special_requests} onChange={set('special_requests')} /></Field></div>
      </div>
      <div className="mt-3"><FormError error={err} /></div>
      <div className="mt-3 flex justify-end gap-2"><Button variant="secondary" onClick={onClose}>Cancel</Button><Button disabled={s.busy || !f.guest_name.trim() || !f.starts_at || party < 1} onClick={() => void save()}>{s.busy ? 'Saving…' : 'Save'}</Button></div>
    </Modal>
  )
}

function StatusModal({ branchId, r, to, tables, canOrder, onClose, onDone }: { branchId: string; r: Reservation; to: ResStatus; tables: DiningTable[]; canOrder: boolean; onClose: () => void; onDone: (m: string, warnings?: string[]) => void }) {
  const [reason, setReason] = useState('')
  const [tableId, setTableId] = useState(r.table_id ?? '')
  const [openOrder, setOpenOrder] = useState(false)
  const s = useSubmit()
  const go = () => s.run(async () => {
    const body: Record<string, unknown> = { status: to }
    if (to === 'cancelled') body.reason = reason.trim()
    if (to === 'seated') { body.table_id = tableId || undefined; if (canOrder && openOrder) body.open_order = true }
    const { meta } = await apiWithMeta(`/branches/${branchId}/reservations/${r.id}/status`, { method: 'POST', body })
    onDone(`${r.guest_name}: ${RES_LABEL[to].toLowerCase()}.`, seatWarnings(meta))
  })
  const extra = to === 'cancelled'
    ? <Field label="Reason" error={s.fields.reason}><Textarea maxLength={255} value={reason} onChange={(e) => setReason(e.target.value)} /></Field>
    : to === 'seated'
      ? <div className="space-y-3">
          <Field label="Table" error={s.fields.table_id}><Select value={tableId} onChange={(e) => setTableId(e.target.value)}><option value="">No table</option>{tables.map((t) => <option key={t.id} value={t.id} disabled={t.id !== r.table_id && t.status !== 'available'}>{tableLabel(t)}</option>)}</Select></Field>
          {canOrder && <Toggle label="Open a dine-in order on this table" checked={openOrder} onChange={setOpenOrder} />}
        </div>
      : undefined
  return (
    <ConfirmModal title={`${RES_LABEL[to]}: ${r.guest_name}`} danger={to === 'cancelled' || to === 'no_show'} confirmLabel={to === 'cancelled' ? 'Cancel reservation' : RES_LABEL[to]} busy={s.busy || (to === 'cancelled' && reason.trim().length < 3)} error={s.error}
      body={<p>{r.party_size} guests{r.table_code ? ` · table ${r.table_code}` : ''}.</p>} extra={extra} onClose={onClose} onConfirm={() => void go()} />
  )
}

function ReservationDetail({ branchId, tz, id, onClose }: { branchId: string; tz: string; id: string; onClose: () => void }) {
  const d = useLoad(useCallback(() => api<Reservation>(`/branches/${branchId}/reservations/${id}`), [branchId, id]))
  const r = d.data
  return (
    <Modal title={r ? r.guest_name : 'Reservation'} onClose={onClose}>
      <Status loading={d.loading && !r} error={d.error} onRetry={d.reload} />
      {r && (
        <dl className="grid grid-cols-3 gap-x-3 gap-y-1 text-sm">
          <dt className="text-slate-500">When</dt><dd className="col-span-2">{tzToLocalInput(r.starts_at, tz).replace('T', ' ')} – {tzTime(r.ends_at, tz)}</dd>
          <dt className="text-slate-500">Guests</dt><dd className="col-span-2">{r.party_size}</dd>
          <dt className="text-slate-500">Phone</dt><dd className="col-span-2">{r.guest_phone ?? '—'}</dd>
          <dt className="text-slate-500">Table</dt><dd className="col-span-2">{r.table_code ?? '—'}</dd>
          <dt className="text-slate-500">Status</dt><dd className="col-span-2"><Badge tone={RES_TONE[r.status]}>{RES_LABEL[r.status]}</Badge> <span className="text-xs text-slate-500">via {r.source.replace('_', '-')}</span></dd>
          {r.special_requests && <><dt className="text-slate-500">Requests</dt><dd className="col-span-2 whitespace-pre-wrap">{r.special_requests}</dd></>}
          {r.order_id && <><dt className="text-slate-500">Order</dt><dd className="col-span-2">Dine-in order opened</dd></>}
          {!!r.customer_notes?.length && <><dt className="text-slate-500">Customer notes</dt><dd className="col-span-2"><ul className="space-y-1">{r.customer_notes.map((n) => <li key={n.id}><Badge tone="grey">{n.kind}</Badge> {n.body}</li>)}</ul></dd></>}
        </dl>
      )}
    </Modal>
  )
}
