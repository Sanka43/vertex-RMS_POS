import { useCallback, useState } from 'react'
import { api, apiDownload, apiWithMeta } from '../../shared/api'
import { formatDateTime } from '../../shared/format'
import { useLoad, useSubmit } from '../../shared/hooks'
import { Badge, Button, Field, FormError, Input, Modal, Notice, PageHeader, Select, Status, Textarea } from '../../shared/ui'
import { useAuth } from '../../shared/use-auth'
import { useInventoryBranch } from '../inventory/inventoryShared'
import { addDays, fromLocalInput, hm, mondayOf, toLocalInput, ymd, type Employee, type TimesheetRow } from './staffShared'

/** /admin/timesheets (m12-spec §b): attendance matched to rota, manager add/edit with reason, payroll CSV (staff.pay.view). */
export default function TimesheetPage() {
  const { can } = useAuth()
  const { branches, branchId, setBranchId } = useInventoryBranch('attendance.manage')
  const [from, setFrom] = useState(() => ymd(mondayOf(new Date())))
  const [to, setTo] = useState(() => ymd(addDays(mondayOf(new Date()), 6)))
  const loaded = useLoad(useCallback(() => (branchId ? apiWithMeta<{ rows: TimesheetRow[] }>(`/branches/${branchId}/timesheet`, { query: { from, to } }) : Promise.resolve(null)), [branchId, from, to]))
  const staff = useLoad(useCallback(() => (branchId ? api<Employee[]>('/employees', { query: { branch_id: branchId } }).catch(() => []) : Promise.resolve([])), [branchId]))
  const [modal, setModal] = useState<null | 'new' | TimesheetRow>(null)
  const [notice, setNotice] = useState<string | null>(null)
  const [exportErr, setExportErr] = useState<string | null>(null)
  const rows = loaded.data?.data.rows ?? []
  const definition = loaded.data?.meta.definition as string | undefined

  async function payroll() {
    setExportErr(null)
    try { await apiDownload(`/branches/${branchId}/payroll-export`, { query: { from, to } }, `payroll_${from}_${to}.csv`) } catch (e) { setExportErr((e as Error).message) }
  }

  return (
    <div>
      <PageHeader title="Timesheets">
        <Button variant="secondary" onClick={() => setModal('new')} disabled={!branchId}>Add record</Button>
        {can('staff.pay.view') && <Button variant="secondary" disabled={!branchId || !rows.length} onClick={() => void payroll()}>Payroll CSV</Button>}
      </PageHeader>
      {notice && <Notice tone="success">{notice}</Notice>}
      <FormError error={exportErr} />
      <div className="mb-3 flex flex-wrap items-end gap-2">
        {branches.length > 1 && <div className="w-44"><Field label="Branch"><Select value={branchId} onChange={(e) => setBranchId(e.target.value)}>{branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</Select></Field></div>}
        <div className="w-40"><Field label="From"><Input type="date" value={from} onChange={(e) => setFrom(e.target.value)} /></Field></div>
        <div className="w-40"><Field label="To"><Input type="date" value={to} onChange={(e) => setTo(e.target.value)} /></Field></div>
      </div>
      <Status loading={loaded.loading && !loaded.data} error={loaded.error} empty={!loaded.loading && !loaded.error && rows.length === 0} onRetry={loaded.reload} />
      {rows.length > 0 && (
        <div className="overflow-x-auto rounded-lg border border-slate-200 bg-white">
          <table className="w-full text-sm">
            <thead className="bg-slate-50 text-left text-xs text-slate-500"><tr><th className="px-3 py-2">Employee</th><th>In</th><th>Out</th><th>Scheduled</th><th className="text-right">Worked</th><th className="text-right">Late</th><th className="text-right">Left early</th><th className="text-right">Overtime</th><th /></tr></thead>
            <tbody>
              {rows.map((r) => (
                <tr key={r.attendance_id} className="border-t border-slate-100">
                  <td className="px-3 py-2">{r.employee_name ?? '—'}{r.edited && <span className="ml-1"><Badge tone="grey">edited</Badge></span>}</td>
                  <td>{formatDateTime(r.clock_in_at)}</td>
                  <td>{r.clock_out_at ? formatDateTime(r.clock_out_at) : r.stale_open ? <Badge tone="red">Open over 16h</Badge> : <Badge tone="amber">Clocked in</Badge>}</td>
                  <td className="text-xs text-slate-600">{r.scheduled_start && r.scheduled_end ? `${formatDateTime(r.scheduled_start)} – ${new Date(r.scheduled_end).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })}` : 'Not on rota'}</td>
                  <td className="text-right tabular-nums">{hm(r.worked_minutes)}</td>
                  <td className={`text-right tabular-nums ${r.late_minutes ? 'text-red-700' : ''}`}>{r.late_minutes ? hm(r.late_minutes) : '—'}</td>
                  <td className={`text-right tabular-nums ${r.early_leave_minutes ? 'text-amber-700' : ''}`}>{r.early_leave_minutes ? hm(r.early_leave_minutes) : '—'}</td>
                  <td className="text-right tabular-nums">{r.overtime_minutes ? hm(r.overtime_minutes) : '—'}</td>
                  <td className="px-3 text-right"><button className="underline" onClick={() => setModal(r)}>Edit</button></td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
      {definition && <p className="mt-2 text-xs text-slate-500">{definition} Open records are left out of payroll.</p>}
      {modal && (
        <AttendanceForm branchId={branchId} row={modal === 'new' ? null : modal} employees={staff.data ?? []} onClose={() => setModal(null)}
          onSaved={() => { setModal(null); setNotice('Attendance saved.'); loaded.reload() }} />
      )}
    </div>
  )
}

function AttendanceForm({ branchId, row, employees, onClose, onSaved }: { branchId: string; row: TimesheetRow | null; employees: Employee[]; onClose: () => void; onSaved: () => void }) {
  const [emp, setEmp] = useState(row?.employee_id ?? employees[0]?.id ?? '')
  const [inAt, setInAt] = useState(toLocalInput(row?.clock_in_at))
  const [outAt, setOutAt] = useState(toLocalInput(row?.clock_out_at))
  const [reason, setReason] = useState('')
  const { busy, error, fields, run } = useSubmit()

  async function save() {
    const times = { clock_in_at: fromLocalInput(inAt), clock_out_at: fromLocalInput(outAt) }
    const req = row
      ? api(`/branches/${branchId}/attendance/${row.attendance_id}`, { method: 'PATCH', body: { ...times, reason: reason.trim() } })
      : api(`/branches/${branchId}/attendance`, { method: 'POST', body: { employee_id: emp, ...times, reason: reason.trim() } })
    if (await run(() => req)) onSaved()
  }

  return (
    <Modal title={row ? `Edit attendance · ${row.employee_name ?? ''}` : 'Add attendance'} onClose={onClose}>
      <div className="space-y-3">
        <FormError error={error} />
        {!row && <Field label="Employee" error={fields.employee_id}><Select value={emp} onChange={(e) => setEmp(e.target.value)}>{employees.map((e) => <option key={e.id} value={e.id}>{e.name}</option>)}</Select></Field>}
        <div className="grid gap-3 sm:grid-cols-2">
          <Field label="Clock in" error={fields.clock_in_at}><Input type="datetime-local" value={inAt} onChange={(e) => setInAt(e.target.value)} /></Field>
          <Field label="Clock out" error={fields.clock_out_at}><Input type="datetime-local" value={outAt} onChange={(e) => setOutAt(e.target.value)} /></Field>
        </div>
        <Field label="Reason (kept in the audit log)" error={fields.reason}><Textarea maxLength={255} value={reason} onChange={(e) => setReason(e.target.value)} /></Field>
        <div className="flex justify-end gap-2 pt-2">
          <Button variant="secondary" onClick={onClose}>Cancel</Button>
          <Button disabled={busy || !inAt || !reason.trim() || (!row && !emp)} onClick={() => void save()}>{busy ? 'Saving…' : 'Save'}</Button>
        </div>
      </div>
    </Modal>
  )
}
