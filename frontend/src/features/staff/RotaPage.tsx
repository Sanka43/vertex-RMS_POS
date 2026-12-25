import { useCallback, useMemo, useState } from 'react'
import { api } from '../../shared/api'
import { useLoad, useSubmit } from '../../shared/hooks'
import { Badge, Button, ConfirmModal, Field, FormError, Input, Modal, Notice, PageHeader, Select, Status, Toggle } from '../../shared/ui'
import { useInventoryBranch } from '../inventory/inventoryShared'
import { addDays, fromLocalInput, mondayOf, time, toLocalInput, ymd, type Employee, type RotaShift } from './staffShared'

const DAYS = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun']

/** /admin/rota (m12-spec §b decision 6): week grid per branch, add/edit shifts, publish the week. */
export default function RotaPage() {
  const { branches, branchId, setBranchId } = useInventoryBranch('rota.manage')
  const [week, setWeek] = useState(() => mondayOf(new Date()))
  const from = ymd(week)
  const to = ymd(addDays(week, 6))
  const loaded = useLoad(useCallback(() => (branchId ? api<RotaShift[]>(`/branches/${branchId}/rota`, { query: { from, to } }) : Promise.resolve([])), [branchId, from, to]))
  const staff = useLoad(useCallback(() => (branchId ? api<Employee[]>('/employees', { query: { branch_id: branchId, status: 'active' } }).catch(() => []) : Promise.resolve([])), [branchId]))
  const [modal, setModal] = useState<null | { shift: RotaShift | null; day: Date; employeeId?: string } | { del: RotaShift }>(null)
  const [notice, setNotice] = useState<string | null>(null)
  const publish = useSubmit()
  const del = useSubmit()

  const rows = useMemo(() => {
    const byEmp = new Map<string, { name: string; days: RotaShift[][] }>()
    for (const e of staff.data ?? []) byEmp.set(e.id, { name: e.name, days: DAYS.map(() => []) })
    for (const s of loaded.data ?? []) {
      const row = byEmp.get(s.employee_id) ?? { name: s.employee_name ?? 'Employee', days: DAYS.map(() => []) }
      const idx = Math.floor((new Date(s.starts_at).getTime() - week.getTime()) / 86400000)
      if (idx >= 0 && idx < 7) row.days[idx].push(s)
      byEmp.set(s.employee_id, row)
    }
    return [...byEmp.entries()].sort((a, b) => a[1].name.localeCompare(b[1].name))
  }, [staff.data, loaded.data, week])
  const unpublished = (loaded.data ?? []).filter((s) => !s.published).length

  async function doPublish(flag: boolean) {
    if (await publish.run(() => api(`/branches/${branchId}/rota/publish`, { method: 'POST', body: { from, to, published: flag } }))) { setNotice(flag ? 'Week published.' : 'Week unpublished.'); loaded.reload() }
  }

  return (
    <div>
      <PageHeader title="Rota">
        {branches.length > 1 && <Select aria-label="Branch" value={branchId} onChange={(e) => setBranchId(e.target.value)}>{branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</Select>}
        <Button variant="secondary" disabled={publish.busy || !loaded.data?.length} onClick={() => void doPublish(unpublished > 0)}>{unpublished > 0 ? `Publish week (${unpublished})` : 'Unpublish week'}</Button>
      </PageHeader>
      {notice && <Notice tone="success">{notice}</Notice>}
      <FormError error={publish.error} />
      <div className="mb-3 flex items-center gap-2 text-sm">
        <Button variant="secondary" onClick={() => setWeek((w) => addDays(w, -7))}>← Previous</Button>
        <span className="font-medium">Week of {week.toLocaleDateString([], { day: 'numeric', month: 'short', year: 'numeric' })}</span>
        <Button variant="secondary" onClick={() => setWeek((w) => addDays(w, 7))}>Next →</Button>
        <Button variant="secondary" onClick={() => setWeek(mondayOf(new Date()))}>This week</Button>
      </div>
      <Status loading={loaded.loading && !loaded.data} error={loaded.error ?? staff.error} onRetry={loaded.reload} />
      {!loaded.loading && rows.length === 0 && <p className="rounded-md border border-dashed border-slate-300 p-6 text-center text-sm text-slate-500">No active employees at this branch. Add them on the Employees page.</p>}
      {rows.length > 0 && (
        <div className="overflow-x-auto rounded-lg border border-slate-200 bg-white">
          <table className="w-full min-w-[56rem] table-fixed text-sm">
            <thead className="bg-slate-50 text-xs text-slate-500">
              <tr><th className="w-40 px-3 py-2 text-left">Employee</th>{DAYS.map((d, i) => <th key={d} className="px-1 py-2 text-left">{d} {addDays(week, i).getDate()}</th>)}</tr>
            </thead>
            <tbody>
              {rows.map(([empId, r]) => (
                <tr key={empId} className="border-t border-slate-100 align-top">
                  <td className="px-3 py-2 font-medium">{r.name}</td>
                  {r.days.map((shifts, i) => (
                    <td key={i} className="px-1 py-1">
                      {shifts.map((s) => (
                        <button key={s.id} className={`mb-1 block w-full rounded border px-1.5 py-1 text-left text-xs ${s.published ? 'border-sky-300 bg-sky-50' : 'border-dashed border-slate-400 bg-white'}`} onClick={() => setModal({ shift: s, day: addDays(week, i) })}>
                          {time(s.starts_at)}–{time(s.ends_at)}{s.role && <span className="block text-slate-500">{s.role}</span>}
                        </button>
                      ))}
                      <button aria-label={`Add shift for ${r.name} on ${DAYS[i]}`} className="w-full rounded px-1 text-xs text-slate-400 hover:bg-slate-100 hover:text-slate-700" onClick={() => setModal({ shift: null, day: addDays(week, i), employeeId: empId })}>+</button>
                    </td>
                  ))}
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
      <p className="mt-2 text-xs text-slate-500"><Badge tone="blue">Published</Badge> shifts are solid; drafts are dashed.</p>
      {modal && 'day' in modal && (
        <ShiftForm branchId={branchId} shift={modal.shift} day={modal.day} employeeId={modal.employeeId} employees={staff.data ?? []}
          onClose={() => setModal(null)} onDelete={modal.shift ? () => { del.clear(); setModal({ del: modal.shift! }) } : undefined}
          onSaved={() => { setModal(null); setNotice('Shift saved.'); loaded.reload() }} />
      )}
      {modal && 'del' in modal && (
        <ConfirmModal title="Remove shift" danger body={`Remove ${modal.del.employee_name ?? 'this'}'s shift ${time(modal.del.starts_at)}–${time(modal.del.ends_at)}?`} confirmLabel="Remove" busy={del.busy} error={del.error}
          onClose={() => setModal(null)} onConfirm={async () => { const s = modal.del; if (await del.run(() => api(`/branches/${branchId}/rota/${s.id}`, { method: 'DELETE' }))) { setModal(null); setNotice('Shift removed.'); loaded.reload() } }} />
      )}
    </div>
  )
}

function ShiftForm({ branchId, shift, day, employeeId, employees, onClose, onSaved, onDelete }: {
  branchId: string; shift: RotaShift | null; day: Date; employeeId?: string; employees: Employee[]; onClose: () => void; onSaved: () => void; onDelete?: () => void
}) {
  const at = (h: number) => toLocalInput(new Date(day.getFullYear(), day.getMonth(), day.getDate(), h).toISOString())
  const [emp, setEmp] = useState(shift?.employee_id ?? employeeId ?? employees[0]?.id ?? '')
  const [start, setStart] = useState(shift ? toLocalInput(shift.starts_at) : at(9))
  const [end, setEnd] = useState(shift ? toLocalInput(shift.ends_at) : at(17))
  const [role, setRole] = useState(shift?.role ?? '')
  const [published, setPublished] = useState(shift?.published ?? false)
  const { busy, error, fields, run } = useSubmit()

  async function save() {
    const body = { employee_id: emp, starts_at: fromLocalInput(start), ends_at: fromLocalInput(end), role: role.trim() || null, published }
    if (await run(() => api(shift ? `/branches/${branchId}/rota/${shift.id}` : `/branches/${branchId}/rota`, { method: shift ? 'PUT' : 'POST', body }))) onSaved()
  }

  return (
    <Modal title={shift ? 'Edit shift' : 'Add shift'} onClose={onClose}>
      <div className="space-y-3">
        <FormError error={error} />
        <Field label="Employee" error={fields.employee_id}>
          <Select value={emp} onChange={(e) => setEmp(e.target.value)}>
            {employees.map((e) => <option key={e.id} value={e.id}>{e.name}</option>)}
            {shift && !employees.some((e) => e.id === shift.employee_id) && <option value={shift.employee_id}>{shift.employee_name}</option>}
          </Select>
        </Field>
        <div className="grid gap-3 sm:grid-cols-2">
          <Field label="Starts" error={fields.starts_at}><Input type="datetime-local" value={start} onChange={(e) => setStart(e.target.value)} /></Field>
          <Field label="Ends" error={fields.ends_at}><Input type="datetime-local" value={end} onChange={(e) => setEnd(e.target.value)} /></Field>
        </div>
        <Field label="Role (optional)" error={fields.role}><Input maxLength={40} value={role} onChange={(e) => setRole(e.target.value)} placeholder="e.g. Cashier, Grill" /></Field>
        <Toggle label="Published (visible to staff)" checked={published} onChange={setPublished} />
        <div className="flex flex-wrap justify-end gap-2 pt-2">
          {onDelete && <Button variant="danger" onClick={onDelete}>Remove</Button>}
          <Button variant="secondary" onClick={onClose}>Cancel</Button>
          <Button disabled={busy || !emp || !start || !end} onClick={() => void save()}>{busy ? 'Saving…' : 'Save'}</Button>
        </div>
      </div>
    </Modal>
  )
}
