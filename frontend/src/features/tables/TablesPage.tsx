import { useCallback, useState, type FormEvent } from 'react'
import { api, apiPage } from '../../shared/api'
import { useLoad, useSubmit } from '../../shared/hooks'
import type { DiningTable, Floor, TableStatus } from '../../shared/types'
import { Badge, Button, ConfirmModal, Field, FormError, Input, Modal, PageHeader, Pagination, Select, Status, type BadgeTone } from '../../shared/ui'
import { useAuth } from '../../shared/use-auth'
import { loadWaiters } from '../pos/posShared'
import { LayoutEditor } from './FloorLayout'
import { browserZone, tzTime } from '../../shared/tz'

const STATUSES: { value: TableStatus; label: string; tone: BadgeTone; border: string }[] = [
  { value: 'available', label: 'Available', tone: 'green', border: 'border-l-emerald-500' },
  { value: 'occupied', label: 'Occupied', tone: 'red', border: 'border-l-red-500' },
  { value: 'reserved', label: 'Reserved', tone: 'blue', border: 'border-l-sky-500' },
  { value: 'out_of_service', label: 'Out of service', tone: 'grey', border: 'border-l-slate-400' },
]
const statusInfo = (s: TableStatus) => STATUSES.find((x) => x.value === s) ?? STATUSES[0]

export default function TablesPage() {
  const { branchesFor } = useAuth()
  const branches = branchesFor('tables.view')
  const [branchId, setBranchId] = useState(branches[0]?.id ?? '')
  const branch = branches.find((b) => b.id === branchId)
  const canManage = branchesFor('tables.manage').some((b) => b.id === branchId)
  const [showArchived, setShowArchived] = useState(false)
  const [floorId, setFloorId] = useState('')
  const [status, setStatus] = useState<TableStatus | ''>('')
  const [page, setPage] = useState(1)
  const [view, setView] = useState<'list' | 'layout'>('list')
  const [floorModal, setFloorModal] = useState<Floor | 'new' | null>(null)
  const [tableModal, setTableModal] = useState<DiningTable | 'new' | null>(null)
  const archivedFlag = canManage && showArchived ? 1 : undefined

  const floors = useLoad(useCallback(() => (branchId ? apiPage<Floor>(`/branches/${branchId}/floors`, { query: { include_archived: archivedFlag } }).then((r) => r.items.toSorted((a, b) => a.sort_order - b.sort_order || a.name.localeCompare(b.name))) : Promise.resolve([] as Floor[])), [branchId, archivedFlag]))
  const floorList = floors.data ?? []
  const floor = floorList.find((f) => f.id === floorId) ?? floorList[0]
  const activeFloorId = floor?.id ?? ''

  const tables = useLoad(useCallback(
    () => (branchId && activeFloorId ? apiPage<DiningTable>(`/branches/${branchId}/tables`, { query: { floor_id: activeFloorId, status: status || undefined, include_archived: archivedFlag, page } }) : Promise.resolve(null)),
    [branchId, activeFloorId, status, archivedFlag, page],
  ))

  if (!branches.length) return <><PageHeader title="Floors & tables" /><Status loading={false} error={null} empty /></>

  const chooseFloor = (id: string) => { setFloorId(id); setPage(1) }
  const afterFloorSave = () => { setFloorModal(null); floors.reload(); tables.reload() }
  const afterTableSave = () => { setTableModal(null); tables.reload(); floors.reload() }

  return (
    <>
      <PageHeader title="Floors & tables">
        {canManage && <Button onClick={() => setTableModal('new')} disabled={!floorList.some((f) => !f.archived_at)}>Add table</Button>}
        {canManage && <Button variant="secondary" onClick={() => setFloorModal('new')}>Add floor</Button>}
      </PageHeader>
      {branches.length === 1 && <p className="-mt-4 mb-4 text-sm text-slate-500">{branch?.name}</p>}
      <div className="mb-4 flex flex-wrap items-end gap-3">
        {branches.length > 1 && (
          <div className="w-56"><Field label="Branch"><Select value={branchId} onChange={(e) => { setBranchId(e.target.value); setFloorId(''); setPage(1) }}>
            {branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
          </Select></Field></div>
        )}
        {canManage && (
        <label className="flex items-center gap-2 pb-2 text-sm"><input type="checkbox" checked={showArchived} onChange={(e) => { setShowArchived(e.target.checked); setPage(1) }} /> Show archived</label>
        )}
      </div>
      <Status loading={floors.loading && !floors.data} error={floors.error} onRetry={floors.reload} />
      {floors.data && !floorList.length && (
        <div className="rounded-lg border border-slate-200 bg-white p-6 text-center text-sm text-slate-500">
          {canManage ? 'No floors yet. Add a floor, then add its tables.' : 'No floors yet.'}
          {canManage && <div className="mt-3"><Button onClick={() => setFloorModal('new')}>Add floor</Button></div>}
        </div>
      )}
      {!!floorList.length && (
        <>
          <div className="mb-3 flex items-center gap-1 overflow-x-auto pb-1" role="tablist" aria-label="Floors">
            {floorList.map((f) => (
              <button key={f.id} role="tab" aria-selected={f.id === activeFloorId} onClick={() => chooseFloor(f.id)}
                className={`whitespace-nowrap rounded-md px-3 py-2 text-sm ${f.id === activeFloorId ? 'bg-slate-900 text-white' : 'text-slate-700 hover:bg-slate-100'} ${f.archived_at && f.id !== activeFloorId ? 'text-slate-400' : ''}`}>
                {f.name} ({f.table_count}){f.archived_at ? ' · Archived' : ''}
              </button>
            ))}
            {canManage && floor && <Button variant="secondary" className="ml-2 whitespace-nowrap" onClick={() => setFloorModal(floor)}>Edit floor</Button>}
          </div>
          <div className="mb-3 flex gap-1 text-sm" role="tablist" aria-label="View">
            {([['list', 'Tables'], ['layout', 'Layout']] as const).map(([v, label]) => (
              <button key={v} role="tab" aria-selected={view === v} onClick={() => setView(v)}
                className={`rounded-md border px-3 py-1.5 ${view === v ? 'border-slate-900 bg-white font-medium' : 'border-transparent text-slate-600 hover:bg-slate-100'}`}>{label}</button>
            ))}
          </div>
          {view === 'layout' && floor && <LayoutEditor key={`${branchId}:${floor.id}`} branchId={branchId} floorId={floor.id} floorName={floor.name} readOnly={!canManage || !!floor.archived_at} />}
          {view === 'list' && <>
          <div className="mb-4 flex flex-wrap gap-1 text-sm" aria-label="Filter by status">
            {[{ value: '' as const, label: 'All' }, ...STATUSES].map((s) => (
              <button key={s.value} aria-pressed={status === s.value} onClick={() => { setStatus(s.value); setPage(1) }}
                className={`rounded-md px-3 py-1 ${status === s.value ? 'bg-slate-200 font-medium' : 'text-slate-600 hover:bg-slate-100'}`}>{s.label}</button>
            ))}
          </div>
          <Status loading={tables.loading && !tables.data} error={tables.error} onRetry={tables.reload} />
          {tables.data && !tables.data.items.length && (
            <div className="rounded-lg border border-dashed border-slate-300 p-6 text-center text-sm text-slate-500">
              {status ? 'No tables match this filter.' : 'No tables on this floor.'}
              {canManage && !status && !floor?.archived_at && <div className="mt-3"><Button onClick={() => setTableModal('new')}>Add table</Button></div>}
            </div>
          )}
          {!!tables.data?.items.length && (
            <ul className="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-5">
              {tables.data.items.map((t) => {
                const s = statusInfo(t.status)
                const body = (
                  <>
                    <span className="block font-mono text-lg font-semibold">{t.code}</span>
                    <span className="block text-sm text-slate-500">{t.seats} {t.seats === 1 ? 'seat' : 'seats'}{t.assigned_user && ` · ${t.assigned_user.name}`}</span>
                    <span className="mt-2 flex flex-wrap gap-1"><Badge tone={s.tone}>{s.label}</Badge>{t.archived_at && <Badge tone="grey">Archived</Badge>}</span>
                    {t.next_reservation && <span className="mt-1 block truncate text-xs text-sky-800" title={`Reservation ${t.next_reservation.guest_name}`}>Reserved {tzTime(t.next_reservation.starts_at, branch?.timezone ?? browserZone())} · {t.next_reservation.guest_name}</span>}
                  </>
                )
                const cls = `block w-full rounded-lg border border-l-4 border-slate-200 bg-white p-4 text-left ${s.border} ${t.archived_at ? 'opacity-60' : ''}`
                return (
                  <li key={t.id}>
                    {canManage
                      ? <button className={`${cls} hover:border-slate-400`} aria-label={`Table ${t.code}, ${t.seats} seats, ${s.label}`} onClick={() => setTableModal(t)}>{body}</button>
                      : <div className={cls}>{body}</div>}
                  </li>
                )
              })}
            </ul>
          )}
          {tables.data && <Pagination page={page} total={tables.data.meta.total} perPage={tables.data.meta.per_page} onPage={setPage} />}
          </>}
        </>
      )}
      {floorModal && <FloorModal branchId={branchId} floor={floorModal === 'new' ? null : floorModal} onClose={() => setFloorModal(null)} onSaved={afterFloorSave} />}
      {tableModal && (
        <TableModal branchId={branchId} table={tableModal === 'new' ? null : tableModal} floors={floorList} defaultFloorId={floor && !floor.archived_at ? floor.id : ''}
          onClose={() => setTableModal(null)} onSaved={afterTableSave} onStatus={() => { tables.reload() }} />
      )}
    </>
  )
}

function FloorModal({ branchId, floor, onClose, onSaved }: { branchId: string; floor: Floor | null; onClose: () => void; onSaved: () => void }) {
  const [form, setForm] = useState({ name: floor?.name ?? '', sort_order: String(floor?.sort_order ?? 0) })
  const [confirming, setConfirming] = useState(false)
  const { busy, error, fields, run } = useSubmit()
  const archiveSubmit = useSubmit()
  const base = `/branches/${branchId}/floors`

  const submit = async (e: FormEvent) => {
    e.preventDefault()
    const body = { name: form.name, sort_order: Number(form.sort_order) }
    if (await run(() => api(floor ? `${base}/${floor.id}` : base, { method: floor ? 'PATCH' : 'POST', body }))) onSaved()
  }
  const archive = async () => { if (floor && await archiveSubmit.run(() => api(`${base}/${floor.id}/archive`, { method: 'POST' }))) onSaved() }
  const restore = async () => { if (floor && await archiveSubmit.run(() => api(`${base}/${floor.id}/restore`, { method: 'POST' }))) onSaved() }

  return (
    <Modal title={floor ? `Edit ${floor.name}` : 'Add floor'} onClose={onClose}>
      <form onSubmit={submit} className="space-y-3">
        <FormError error={error ?? (confirming ? null : archiveSubmit.error)} />
        <Field label="Name" error={fields.name}><Input value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} required maxLength={60} placeholder="e.g. Ground floor" /></Field>
        <Field label="Sort order" error={fields.sort_order}><Input type="number" min={0} max={9999} value={form.sort_order} onChange={(e) => setForm({ ...form, sort_order: e.target.value })} /></Field>
        <div className="flex flex-wrap justify-between gap-2 pt-2">
          <div>
            {floor && (floor.archived_at
              ? <Button variant="secondary" disabled={archiveSubmit.busy} onClick={() => void restore()}>Restore</Button>
              : <Button variant="danger" disabled={floor.table_count > 0} title={floor.table_count > 0 ? 'Archive its tables first' : undefined} onClick={() => { archiveSubmit.clear(); setConfirming(true) }}>Archive floor</Button>)}
          </div>
          <div className="flex gap-2">
            <Button variant="secondary" onClick={onClose}>Cancel</Button>
            <Button type="submit" disabled={busy}>{busy ? 'Saving…' : 'Save'}</Button>
          </div>
        </div>
      </form>
      {confirming && floor && (
        <ConfirmModal title={`Archive ${floor.name}`} danger confirmLabel="Archive" busy={archiveSubmit.busy} error={archiveSubmit.code === 'parent_archived' ? 'This is inside an archived floor. Restore it first.' : archiveSubmit.error}
          body={`Archive ${floor.name}? It is hidden from the floor plan.`} onConfirm={() => void archive()} onClose={() => setConfirming(false)} />
      )}
    </Modal>
  )
}

function TableModal({ branchId, table, floors, defaultFloorId, onClose, onSaved, onStatus }: {
  branchId: string; table: DiningTable | null; floors: Floor[]; defaultFloorId: string; onClose: () => void; onSaved: () => void; onStatus: () => void
}) {
  const [form, setForm] = useState({ floor_id: table?.floor_id ?? defaultFloorId, code: table?.code ?? '', seats: String(table?.seats ?? 4), sort_order: String(table?.sort_order ?? 0), assigned_user_id: table?.assigned_user?.id ?? '' })
  // M10c c1: section waiter. Hidden when the staff list can't be read.
  const waiters = useLoad(useCallback(() => loadWaiters(branchId).catch(() => null), [branchId]))
  const [current, setCurrent] = useState<TableStatus>(table?.status ?? 'available')
  const [confirming, setConfirming] = useState(false)
  const { busy, error, fields, code, run } = useSubmit()
  const statusSubmit = useSubmit()
  const archiveSubmit = useSubmit()
  const base = `/branches/${branchId}/tables`
  const parentMsg = 'This is inside an archived floor. Restore it first.'
  const inUse = current === 'occupied' || current === 'reserved'

  const submit = async (e: FormEvent) => {
    e.preventDefault()
    const body = { floor_id: form.floor_id, code: form.code.toUpperCase(), seats: Number(form.seats), sort_order: Number(form.sort_order), ...(waiters.data ? { assigned_user_id: form.assigned_user_id || null } : {}) }
    if (await run(() => api(table ? `${base}/${table.id}` : base, { method: table ? 'PATCH' : 'POST', body }))) onSaved()
  }
  const setStatus = async (s: TableStatus) => {
    if (!table || s === current) return
    if (await statusSubmit.run(() => api(`${base}/${table.id}/status`, { method: 'PATCH', body: { status: s } }))) { setCurrent(s); onStatus() }
  }
  const archive = async () => { if (table && await archiveSubmit.run(() => api(`${base}/${table.id}/archive`, { method: 'POST' }))) onSaved() }
  const restore = async () => { if (table && await archiveSubmit.run(() => api(`${base}/${table.id}/restore`, { method: 'POST' }))) onSaved() }

  return (
    <Modal title={table ? `Edit table ${table.code}` : 'Add table'} onClose={onClose}>
      <form onSubmit={submit} className="space-y-3">
        <FormError error={code === 'parent_archived' ? parentMsg : error ?? (confirming ? null : archiveSubmit.error)} />
        <Field label="Floor" error={fields.floor_id}>
          <Select value={form.floor_id} onChange={(e) => setForm({ ...form, floor_id: e.target.value })} required>
            <option value="" disabled>Choose a floor</option>
            {floors.filter((f) => !f.archived_at || f.id === form.floor_id).map((f) => <option key={f.id} value={f.id}>{f.name}</option>)}
          </Select>
        </Field>
        <div className="grid grid-cols-3 gap-3">
          <Field label="Code" error={fields.code}>
            <input className="w-full rounded-md border border-slate-300 bg-white px-3 py-2 font-mono text-sm uppercase focus:border-slate-500 focus:outline-none focus:ring-2 focus:ring-slate-200"
              value={form.code} onChange={(e) => setForm({ ...form, code: e.target.value.toUpperCase() })} required maxLength={20} pattern="[A-Za-z0-9_\-]+" title="Letters, numbers, dashes and underscores" placeholder="T1" />
          </Field>
          <Field label="Seats" error={fields.seats}><Input type="number" min={1} max={50} value={form.seats} onChange={(e) => setForm({ ...form, seats: e.target.value })} required /></Field>
          <Field label="Sort order" error={fields.sort_order}><Input type="number" min={0} max={9999} value={form.sort_order} onChange={(e) => setForm({ ...form, sort_order: e.target.value })} /></Field>
          {waiters.data && (
            <Field label="Section waiter" error={fields.assigned_user_id}>
              <Select value={form.assigned_user_id} onChange={(e) => setForm({ ...form, assigned_user_id: e.target.value })}>
                <option value="">None</option>
                {table?.assigned_user && !waiters.data.some((w) => w.id === table.assigned_user?.id) && <option value={table.assigned_user.id}>{table.assigned_user.name}</option>}
                {waiters.data.map((w) => <option key={w.id} value={w.id}>{w.name}</option>)}
              </Select>
            </Field>
          )}
        </div>
        {table && !table.archived_at && (
          <fieldset className="rounded-md border border-slate-200 p-3">
            <legend className="px-1 text-sm font-medium text-slate-700">Status</legend>
            <FormError error={statusSubmit.code === 'parent_archived' ? parentMsg : statusSubmit.error} />
            <div className="flex flex-wrap gap-1">
              {STATUSES.map((s) => (
                <Button key={s.value} variant={current === s.value ? 'primary' : 'secondary'} aria-pressed={current === s.value} disabled={statusSubmit.busy} onClick={() => void setStatus(s.value)}>{s.label}</Button>
              ))}
            </div>
            <p className="mt-2 text-xs text-slate-500">From M4, orders set Occupied and Available automatically.</p>
          </fieldset>
        )}
        <div className="flex flex-wrap justify-between gap-2 pt-2">
          <div>
            {table && (table.archived_at
              ? <Button variant="secondary" disabled={archiveSubmit.busy} onClick={() => void restore()}>Restore</Button>
              : <Button variant="danger" disabled={inUse} title={inUse ? 'Set it to Available or Out of service first' : undefined} onClick={() => { archiveSubmit.clear(); setConfirming(true) }}>Archive table</Button>)}
          </div>
          <div className="flex gap-2">
            <Button variant="secondary" onClick={onClose}>Cancel</Button>
            <Button type="submit" disabled={busy}>{busy ? 'Saving…' : 'Save'}</Button>
          </div>
        </div>
      </form>
      {confirming && table && (
        <ConfirmModal title={`Archive table ${table.code}`} danger confirmLabel="Archive" busy={archiveSubmit.busy} error={archiveSubmit.error}
          body={`Archive ${table.code}? It is hidden from the floor plan.`} onConfirm={() => void archive()} onClose={() => setConfirming(false)} />
      )}
    </Modal>
  )
}
