import { useCallback, useState } from 'react'
import { api, apiWithMeta } from '../../shared/api'
import { useLoad, useSubmit } from '../../shared/hooks'
import { Badge, Button, ConfirmModal, Field, FormError, Input, Modal, Notice, PageHeader, Select, Status, Toggle } from '../../shared/ui'
import { useAuth } from '../../shared/use-auth'
import { browserZone, tzTime } from '../../shared/tz'
import { useInventoryBranch } from '../inventory/inventoryShared'
import { seatWarnings, useBranchTables, WAIT_TONE, type WaitEntry, type WaitStatus } from './reservationsShared'

const mins = (m: number | null | undefined) => (m == null ? '—' : `${m} min`)

/** /admin/waitlist (m13-spec §a decision 4): queue order, quoted and estimated wait, notify / seat / left. */
export default function WaitlistPage() {
  const { can } = useAuth()
  const { branches, branchId, setBranchId } = useInventoryBranch('reservations.view')
  const [closed, setClosed] = useState(false)
  const loaded = useLoad(useCallback(() => (branchId ? apiWithMeta<WaitEntry[]>(`/branches/${branchId}/waitlist`, { query: { include_closed: closed ? 1 : undefined } }) : Promise.resolve(null)), [branchId, closed]))
  const tz = (loaded.data?.meta.branch_timezone as string | undefined) ?? branches.find((b) => b.id === branchId)?.timezone ?? browserZone()
  const avg = loaded.data?.meta.average_wait_minutes as number | null | undefined
  const tables = useBranchTables(branchId)
  const [modal, setModal] = useState<null | 'new' | { e: WaitEntry; to: WaitStatus }>(null)
  const [notice, setNotice] = useState<string | null>(null)
  const [warnings, setWarnings] = useState<string[]>([])
  const rows = loaded.data?.data ?? []
  const manage = can('reservations.manage')
  const done = (m: string, w: string[] = []) => { setModal(null); setNotice(m); setWarnings(w); loaded.reload(); tables.reload() }

  return (
    <div>
      <PageHeader title="Waitlist">
        <Button variant="secondary" onClick={loaded.reload}>Refresh</Button>
        {manage && <Button disabled={!branchId} onClick={() => setModal('new')}>Add to waitlist</Button>}
      </PageHeader>
      {notice && <Notice tone="success">{notice}</Notice>}
      {warnings.map((w) => <Notice key={w} tone="info">{w}</Notice>)}
      <div className="mb-3 flex flex-wrap items-end gap-3">
        {branches.length > 1 && <div className="w-44"><Field label="Branch"><Select value={branchId} onChange={(e) => setBranchId(e.target.value)}>{branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</Select></Field></div>}
        <Toggle label="Show today's seated and left" checked={closed} onChange={setClosed} />
        {loaded.data && <p className="pb-1 text-sm">Average wait today: <strong>{avg == null ? 'not enough data' : `${avg} min`}</strong></p>}
      </div>
      <Status loading={loaded.loading && !loaded.data} error={loaded.error} empty={!!loaded.data && rows.length === 0} onRetry={loaded.reload} />
      {rows.length > 0 && (
        <div className="overflow-x-auto rounded-lg border border-slate-200 bg-white">
          <table className="w-full text-sm">
            <thead className="bg-slate-50 text-left text-xs text-slate-500"><tr><th className="px-3 py-2">#</th><th>Guest</th><th className="text-right">Guests</th><th>Added</th><th className="text-right">Quoted</th><th className="text-right">Estimated</th><th>Status</th><th /></tr></thead>
            <tbody>
              {rows.map((e) => {
                const open = e.status === 'waiting' || e.status === 'notified'
                return (
                  <tr key={e.id} className={`border-t border-slate-100 ${open ? '' : 'text-slate-500'}`}>
                    <td className="px-3 py-2 tabular-nums">{e.position ?? '—'}</td>
                    <td>{e.guest_name}{e.guest_phone && <div className="text-xs text-slate-500">{e.guest_phone}</div>}</td>
                    <td className="text-right tabular-nums">{e.party_size}</td>
                    <td className="tabular-nums">{tzTime(e.created_at, tz)}</td>
                    <td className="text-right tabular-nums">{mins(e.quoted_wait_minutes)}</td>
                    <td className="text-right tabular-nums">{open ? mins(e.estimated_wait_minutes) : '—'}</td>
                    <td><Badge tone={WAIT_TONE[e.status]}>{e.status}</Badge>{e.table_code && <span className="ml-1 text-xs">table {e.table_code}</span>}</td>
                    <td className="space-x-2 px-3 text-right whitespace-nowrap">
                      {manage && e.status === 'waiting' && <button className="underline" onClick={() => setModal({ e, to: 'notified' })}>Notify</button>}
                      {manage && open && <button className="underline" onClick={() => setModal({ e, to: 'seated' })}>Seat</button>}
                      {manage && open && <button className="text-red-700 underline" onClick={() => setModal({ e, to: 'left' })}>Left</button>}
                    </td>
                  </tr>
                )
              })}
            </tbody>
          </table>
        </div>
      )}
      {modal === 'new' && <AddModal branchId={branchId} onClose={() => setModal(null)} onDone={done} />}
      {modal && modal !== 'new' && <WaitStatusModal branchId={branchId} e={modal.e} to={modal.to} tables={(tables.data ?? []).filter((t) => t.status === 'available')} onClose={() => setModal(null)} onDone={done} />}
    </div>
  )
}

function AddModal({ branchId, onClose, onDone }: { branchId: string; onClose: () => void; onDone: (m: string) => void }) {
  const [f, setF] = useState({ guest_name: '', guest_phone: '', party_size: '2', quoted_wait_minutes: '' })
  const s = useSubmit()
  const set = (k: keyof typeof f) => (e: { target: { value: string } }) => setF((p) => ({ ...p, [k]: e.target.value }))
  const save = () => s.run(async () => {
    await api(`/branches/${branchId}/waitlist`, { method: 'POST', body: { guest_name: f.guest_name.trim(), guest_phone: f.guest_phone.trim() || null, party_size: Number(f.party_size), quoted_wait_minutes: f.quoted_wait_minutes === '' ? null : Number(f.quoted_wait_minutes) } })
    onDone(`${f.guest_name.trim()} added to the waitlist.`)
  })
  return (
    <Modal title="Add to waitlist" onClose={onClose}>
      <div className="space-y-3">
        <Field label="Guest name" error={s.fields.guest_name}><Input maxLength={120} value={f.guest_name} onChange={set('guest_name')} /></Field>
        <Field label="Phone (optional)" error={s.fields.guest_phone}><Input type="tel" value={f.guest_phone} onChange={set('guest_phone')} placeholder="077 123 4567" /></Field>
        <div className="grid grid-cols-2 gap-3">
          <Field label="Guests" error={s.fields.party_size}><Input type="number" min={1} max={100} value={f.party_size} onChange={set('party_size')} /></Field>
          <Field label="Quoted wait (minutes)" error={s.fields.quoted_wait_minutes}><Input type="number" min={0} max={600} value={f.quoted_wait_minutes} onChange={set('quoted_wait_minutes')} /></Field>
        </div>
        <FormError error={s.error} />
        <div className="flex justify-end gap-2"><Button variant="secondary" onClick={onClose}>Cancel</Button><Button disabled={s.busy || !f.guest_name.trim()} onClick={() => void save()}>Add</Button></div>
      </div>
    </Modal>
  )
}

function WaitStatusModal({ branchId, e, to, tables, onClose, onDone }: { branchId: string; e: WaitEntry; to: WaitStatus; tables: { id: string; code: string; seats: number }[]; onClose: () => void; onDone: (m: string, warnings?: string[]) => void }) {
  const [tableId, setTableId] = useState('')
  const s = useSubmit()
  const label = { notified: 'Notify', seated: 'Seat', left: 'Mark as left', waiting: '' }[to]
  return (
    <ConfirmModal title={`${label}: ${e.guest_name}`} danger={to === 'left'} confirmLabel={label} busy={s.busy} error={s.error} onClose={onClose}
      body={<p>{e.party_size} guests{to === 'notified' ? '. Tell the guest their table is nearly ready.' : '.'}</p>}
      extra={to === 'seated' ? <Field label="Table (optional)" error={s.fields.table_id}><Select value={tableId} onChange={(x) => setTableId(x.target.value)}><option value="">No table</option>{tables.map((t) => <option key={t.id} value={t.id}>{t.code} · {t.seats} seats</option>)}</Select></Field> : undefined}
      onConfirm={() => void s.run(async () => { const { meta } = await apiWithMeta(`/branches/${branchId}/waitlist/${e.id}/status`, { method: 'POST', body: { status: to, table_id: to === 'seated' && tableId ? tableId : undefined } }); onDone(`${e.guest_name}: ${to}.`, seatWarnings(meta)) })} />
  )
}
