import { useCallback, useState } from 'react'
import { api } from '../../shared/api'
import { formatRs } from '../../shared/format'
import { useLoad, useSubmit } from '../../shared/hooks'
import type { UserRef } from '../../shared/types'
import { Badge, Button, Field, FormError, Input, Modal, MoneyInput, Notice, PageHeader, Select, Status } from '../../shared/ui'
import { useAuth } from '../../shared/use-auth'
import { STATUS_LABEL, STATUS_TONE, type Employee, type EmploymentStatus } from './staffShared'

/** /admin/employees (m12-spec §b): profiles, branch assignment, login link, PIN. Pay only with staff.pay.view (server sends null otherwise). */
export default function EmployeesPage() {
  const { branchesFor, can } = useAuth()
  const branches = branchesFor('staff.manage')
  const [branchId, setBranchId] = useState('')
  const [status, setStatus] = useState<'' | EmploymentStatus>('active')
  const [q, setQ] = useState('')
  const loaded = useLoad(useCallback(() => api<Employee[]>('/employees', { query: { branch_id: branchId || undefined, status: status || undefined, q: q.trim() || undefined } }), [branchId, status, q]))
  const users = useLoad(useCallback(() => (can('users.view') ? api<UserRef[]>('/users', { query: { per_page: 100 } }).catch(() => []) : Promise.resolve([] as UserRef[])), [can]))
  const [modal, setModal] = useState<null | 'new' | { edit: Employee } | { pin: Employee }>(null)
  const [notice, setNotice] = useState<string | null>(null)
  const branchName = (id: string) => branches.find((b) => b.id === id)?.name ?? '—'
  const payCol = can('staff.pay.view')

  return (
    <div>
      <PageHeader title="Employees"><Button onClick={() => setModal('new')}>Add employee</Button></PageHeader>
      {notice && <Notice tone="success">{notice}</Notice>}
      <div className="mb-3 flex flex-wrap gap-2">
        <div className="w-56"><Input type="search" aria-label="Search" placeholder="Name, code or phone" value={q} onChange={(e) => setQ(e.target.value)} /></div>
        {branches.length > 1 && <div className="w-44"><Select aria-label="Branch" value={branchId} onChange={(e) => setBranchId(e.target.value)}><option value="">All branches</option>{branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</Select></div>}
        <div className="w-40"><Select aria-label="Status" value={status} onChange={(e) => setStatus(e.target.value as typeof status)}><option value="">Any status</option>{Object.entries(STATUS_LABEL).map(([k, v]) => <option key={k} value={k}>{v}</option>)}</Select></div>
      </div>
      <Status loading={loaded.loading && !loaded.data} error={loaded.error} empty={loaded.data?.length === 0} onRetry={loaded.reload} />
      {loaded.data && loaded.data.length > 0 && (
        <div className="overflow-x-auto rounded-lg border border-slate-200 bg-white">
          <table className="w-full text-sm">
            <thead className="bg-slate-50 text-left text-xs text-slate-500"><tr><th className="px-3 py-2">Code</th><th>Name</th><th>Job</th><th>Branches</th><th>Status</th><th>PIN</th>{payCol && <th className="text-right">Hourly rate</th>}<th /></tr></thead>
            <tbody>
              {loaded.data.map((e) => (
                <tr key={e.id} className="border-t border-slate-100">
                  <td className="px-3 py-2 font-mono">{e.employee_code}</td>
                  <td>{e.name}{e.user_id && <span className="ml-1 text-xs text-slate-500">(login)</span>}</td>
                  <td>{e.job_title ?? '—'}</td>
                  <td>{e.branch_ids.map(branchName).join(', ')}</td>
                  <td><Badge tone={STATUS_TONE[e.employment_status]}>{STATUS_LABEL[e.employment_status]}</Badge></td>
                  <td>{e.has_pin ? 'Set' : '—'}</td>
                  {payCol && <td className="text-right tabular-nums">{e.hourly_rate != null ? formatRs(e.hourly_rate) : '—'}</td>}
                  <td className="whitespace-nowrap px-3 text-right">
                    <button className="underline" onClick={() => setModal({ edit: e })}>Edit</button>
                    <button className="ml-3 underline" onClick={() => setModal({ pin: e })}>PIN</button>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
      {(modal === 'new' || (modal && 'edit' in modal)) && (
        <EmployeeForm employee={modal === 'new' ? null : modal.edit} users={users.data ?? []} onClose={() => setModal(null)} onSaved={() => { setModal(null); setNotice('Employee saved.'); loaded.reload() }} />
      )}
      {modal && modal !== 'new' && 'pin' in modal && <PinModal employee={modal.pin} onClose={() => setModal(null)} onSaved={(m) => { setModal(null); setNotice(m); loaded.reload() }} />}
    </div>
  )
}

function EmployeeForm({ employee, users, onClose, onSaved }: { employee: Employee | null; users: UserRef[]; onClose: () => void; onSaved: () => void }) {
  const { branchesFor, can } = useAuth()
  const branches = branchesFor('staff.manage')
  const e = employee
  const [code, setCode] = useState(e?.employee_code ?? '')
  const [first, setFirst] = useState(e?.first_name ?? '')
  const [last, setLast] = useState(e?.last_name ?? '')
  const [job, setJob] = useState(e?.job_title ?? '')
  const [phone, setPhone] = useState(e?.phone ?? '')
  const [nic, setNic] = useState('')
  const [rate, setRate] = useState(e?.hourly_rate ?? '')
  const [status, setStatus] = useState<EmploymentStatus>(e?.employment_status ?? 'active')
  const [userId, setUserId] = useState(e?.user_id ?? '')
  const [branchIds, setBranchIds] = useState<string[]>(e?.branch_ids ?? (branches.length === 1 ? [branches[0].id] : []))
  const { busy, error, fields, run } = useSubmit()
  const payEditable = can('staff.pay.view') && (!e || e.pay_visible)

  async function save() {
    const body: Record<string, unknown> = {
      employee_code: code.trim(), first_name: first.trim(), last_name: last.trim() || null, job_title: job.trim() || null, phone: phone.trim() || null,
      employment_status: status, user_id: userId || null, branch_ids: branchIds,
    }
    if (nic.trim()) body.nic = nic.trim()
    if (payEditable) body.hourly_rate = rate === '' ? null : rate
    if (await run(() => api(e ? `/employees/${e.id}` : '/employees', { method: e ? 'PATCH' : 'POST', body }))) onSaved()
  }

  return (
    <Modal title={e ? `Edit ${e.name}` : 'Add employee'} onClose={onClose} wide>
      <div className="space-y-3">
        <FormError error={error} />
        <div className="grid gap-3 sm:grid-cols-2">
          <Field label="Employee code" error={fields.employee_code}><Input maxLength={20} value={code} onChange={(x) => setCode(x.target.value)} /></Field>
          <Field label="Status" error={fields.employment_status}><Select value={status} onChange={(x) => setStatus(x.target.value as EmploymentStatus)}>{Object.entries(STATUS_LABEL).map(([k, v]) => <option key={k} value={k}>{v}</option>)}</Select></Field>
          <Field label="First name" error={fields.first_name}><Input maxLength={80} value={first} onChange={(x) => setFirst(x.target.value)} /></Field>
          <Field label="Last name" error={fields.last_name}><Input maxLength={80} value={last} onChange={(x) => setLast(x.target.value)} /></Field>
          <Field label="Job title" error={fields.job_title}><Input maxLength={80} value={job} onChange={(x) => setJob(x.target.value)} /></Field>
          <Field label="Phone" error={fields.phone}><Input maxLength={30} inputMode="tel" value={phone} onChange={(x) => setPhone(x.target.value)} /></Field>
          <Field label={e?.nic_masked ? `NIC (now ${e.nic_masked}; leave blank to keep)` : 'NIC'} error={fields.nic}><Input maxLength={12} value={nic} onChange={(x) => setNic(x.target.value)} placeholder="123456789V or 200012345678" /></Field>
          {payEditable && <Field label="Hourly rate" error={fields.hourly_rate}><MoneyInput value={rate} onChange={(x) => setRate(x.target.value)} /></Field>}
          <Field label="Linked login (optional)" error={fields.user_id}>
            <Select value={userId} onChange={(x) => setUserId(x.target.value)}>
              <option value="">No login</option>
              {users.map((u) => <option key={u.id} value={u.id}>{u.name}</option>)}
              {userId && !users.some((u) => u.id === userId) && <option value={userId}>Current login</option>}
            </Select>
          </Field>
        </div>
        <fieldset className="text-sm">
          <legend className="font-medium text-slate-700">Branches</legend>
          <div className="mt-1 flex flex-wrap gap-3">{branches.map((b) => (
            <label key={b.id} className="flex items-center gap-1"><input type="checkbox" checked={branchIds.includes(b.id)} onChange={(x) => setBranchIds((ids) => (x.target.checked ? [...ids, b.id] : ids.filter((i) => i !== b.id)))} />{b.name}</label>
          ))}</div>
          {fields.branch_ids && <p className="mt-1 text-xs text-red-700">{fields.branch_ids[0]}</p>}
        </fieldset>
        <div className="flex justify-end gap-2 pt-2">
          <Button variant="secondary" onClick={onClose}>Cancel</Button>
          <Button disabled={busy || !code.trim() || !first.trim() || !branchIds.length} onClick={() => void save()}>{busy ? 'Saving…' : 'Save'}</Button>
        </div>
      </div>
    </Modal>
  )
}

function PinModal({ employee, onClose, onSaved }: { employee: Employee; onClose: () => void; onSaved: (msg: string) => void }) {
  const [pin, setPin] = useState('')
  const { busy, error, fields, run } = useSubmit()
  const send = async (value: string | null) => { if (await run(() => api(`/employees/${employee.id}/pin`, { method: 'PUT', body: { pin: value } }))) onSaved(value ? 'PIN set.' : 'PIN cleared.') }
  return (
    <Modal title={`Clock-in PIN · ${employee.name}`} onClose={onClose}>
      <div className="space-y-3">
        <FormError error={error} />
        <p className="text-sm text-slate-600">{employee.has_pin ? 'A PIN is set. Enter a new one to replace it.' : 'No PIN yet.'} The PIN is 4–6 digits and is never shown again.</p>
        <Field label="New PIN" error={fields.pin}><Input type="password" inputMode="numeric" autoComplete="new-password" maxLength={6} value={pin} onChange={(x) => setPin(x.target.value.replace(/\D/g, ''))} /></Field>
        <div className="flex flex-wrap justify-end gap-2 pt-2">
          {employee.has_pin && <Button variant="danger" disabled={busy} onClick={() => void send(null)}>Clear PIN</Button>}
          <Button variant="secondary" onClick={onClose}>Cancel</Button>
          <Button disabled={busy || pin.length < 4} onClick={() => void send(pin)}>{busy ? 'Saving…' : 'Set PIN'}</Button>
        </div>
      </div>
    </Modal>
  )
}
