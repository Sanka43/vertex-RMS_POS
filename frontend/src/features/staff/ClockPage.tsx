import { useState } from 'react'
import { api, ApiError } from '../../shared/api'
import { isRuleCode, ruleMessage } from '../../shared/rules'
import { Button, Field, FormError, Input, Notice, PageHeader, Select } from '../../shared/ui'
import { useInventoryBranch } from '../inventory/inventoryShared'
import { time, type Attendance } from './staffShared'

/** /admin/clock and /pos/clock (m12-spec §b decision 7): shared device clock by employee code + PIN, or as yourself. */
export default function ClockPage() {
  const { branches, branchId, setBranchId } = useInventoryBranch('attendance.clock')
  const [code, setCode] = useState('')
  const [pin, setPin] = useState('')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [done, setDone] = useState<string | null>(null)

  async function clock(action: 'in' | 'out', self: boolean) {
    setBusy(true); setError(null); setDone(null)
    try {
      const r = await api<Attendance>(`/branches/${branchId}/attendance/clock`, { method: 'POST', body: self ? { action } : { action, employee_code: code.trim(), pin } })
      setDone(action === 'in' ? `${r.employee_name ?? 'Employee'} clocked in at ${time(r.clock_in_at)}.` : `${r.employee_name ?? 'Employee'} clocked out at ${time(r.clock_out_at ?? r.clock_in_at)}.`)
      setCode(''); setPin('')
    } catch (e) {
      if (e instanceof ApiError) {
        if (e.status === 429 && e.details.scope === 'device') setError(`Too many wrong PINs from this device. Clock-in by PIN is paused here for everyone; try again in ${Math.ceil((Number(e.details.retry_after) || 600) / 60)} minute(s) or ask a manager.`)
        else if (e.status === 429) setError(`Too many wrong PINs. Try again in ${Number(e.details.retry_after) || 60} seconds.`)
        else setError(isRuleCode(e.code) ? ruleMessage(e) : e.status === 403 ? 'You do not have permission to clock in here.' : e.message)
      } else setError('Something went wrong.')
      setPin('')
    } finally { setBusy(false) }
  }

  const pinReady = code.trim() !== '' && pin.length >= 4
  return (
    <div className="mx-auto max-w-md">
      <PageHeader title="Clock in / out" />
      {branches.length > 1 && <div className="mb-3"><Field label="Branch"><Select value={branchId} onChange={(e) => setBranchId(e.target.value)}>{branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</Select></Field></div>}
      {done && <Notice tone="success">{done}</Notice>}
      <FormError error={error} />
      <div className="mt-3 space-y-3 rounded-lg border border-slate-200 bg-white p-4">
        <Field label="Employee code"><Input autoComplete="off" value={code} onChange={(e) => setCode(e.target.value)} /></Field>
        <Field label="PIN"><Input type="password" inputMode="numeric" autoComplete="off" maxLength={6} value={pin} onChange={(e) => setPin(e.target.value.replace(/\D/g, ''))} /></Field>
        <div className="grid grid-cols-2 gap-2">
          <Button size="lg" disabled={busy || !branchId || !pinReady} onClick={() => void clock('in', false)}>Clock in</Button>
          <Button size="lg" variant="secondary" disabled={busy || !branchId || !pinReady} onClick={() => void clock('out', false)}>Clock out</Button>
        </div>
      </div>
      <div className="mt-4 rounded-lg border border-slate-200 bg-white p-4">
        <p className="mb-2 text-sm text-slate-600">Or clock as yourself (your login must be linked to an employee):</p>
        <div className="grid grid-cols-2 gap-2">
          <Button variant="secondary" disabled={busy || !branchId} onClick={() => void clock('in', true)}>Clock me in</Button>
          <Button variant="secondary" disabled={busy || !branchId} onClick={() => void clock('out', true)}>Clock me out</Button>
        </div>
      </div>
    </div>
  )
}
