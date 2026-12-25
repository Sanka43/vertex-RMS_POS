import { useCallback, useState } from 'react'
import { api } from '../../shared/api'
import { formatDateTime } from '../../shared/format'
import { useLoad, useSubmit } from '../../shared/hooks'
import { Badge, Button, Card, Field, FormError, Input, Modal, Notice, PageHeader, Select, Status, Textarea } from '../../shared/ui'
import { useAuth } from '../../shared/use-auth'
import { useInventoryBranch } from '../inventory/inventoryShared'
import { rulesMessage } from './financeErrors'
import { today, type DayClose, type MonthClose } from './financeShared'

function lastMonth(): string {
  const d = new Date(); d.setDate(1); d.setMonth(d.getMonth() - 1)
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}`
}

/** /admin/finance/close (m12-spec §c, decision 14): lock branch-days and months; reopen with a reason. */
export default function ClosePage() {
  const { can } = useAuth()
  const { branches, branchId, setBranchId } = useInventoryBranch('finance.view')
  const days = useLoad(useCallback(() => (branchId ? api<DayClose[]>(`/branches/${branchId}/finance/day-close`) : Promise.resolve([])), [branchId]))
  const months = useLoad(useCallback(() => api<MonthClose[]>('/finance/month-close'), []))
  const [date, setDate] = useState(today)
  const [month, setMonth] = useState(lastMonth)
  const [notice, setNotice] = useState<string | null>(null)
  const [reopen, setReopen] = useState<null | { kind: 'day' | 'month'; key: string }>(null)
  const day = useSubmit()
  const mon = useSubmit()
  const [dayErr, setDayErr] = useState<string | null>(null)
  const [monErr, setMonErr] = useState<string | null>(null)

  const closeDay = async () => { setDayErr(null); await day.run(async () => { try { await api(`/branches/${branchId}/finance/day-close`, { method: 'POST', body: { date } }) } catch (e) { setDayErr(rulesMessage(e)); throw e } setNotice(`Day ${date} closed.`); days.reload() }) }
  const closeMonth = async () => { setMonErr(null); await mon.run(async () => { try { await api('/finance/month-close', { method: 'POST', body: { month } }) } catch (e) { setMonErr(rulesMessage(e)); throw e } setNotice(`Month ${month} closed.`); months.reload() }) }

  const active = <T extends { reopened_at: string | null }>(r: T) => r.reopened_at === null

  return (
    <div>
      <PageHeader title="Day and month close" />
      {notice && <Notice tone="success">{notice}</Notice>}
      <p className="mb-3 text-sm text-slate-600">A closed day blocks new sales edits, expenses, petty cash and reconciliation for that branch-day. A month closes once it has ended and every branch-day in it is closed.</p>
      <div className="grid gap-4 lg:grid-cols-2">
        <Card title="Day close">
          <div className="mb-3 flex flex-wrap items-end gap-2">
            {branches.length > 1 && <div className="w-44"><Field label="Branch"><Select value={branchId} onChange={(e) => setBranchId(e.target.value)}>{branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</Select></Field></div>}
            {can('finance.close') && <><div className="w-40"><Field label="Business day"><Input type="date" max={today()} value={date} onChange={(e) => setDate(e.target.value)} /></Field></div><Button disabled={day.busy || !branchId} onClick={() => void closeDay()}>Close day</Button></>}
          </div>
          <FormError error={dayErr ?? day.error} />
          <Status loading={days.loading && !days.data} error={days.error} empty={!!days.data && days.data.length === 0} onRetry={days.reload} />
          {!!days.data?.length && <History rows={days.data.map((d) => ({ ...d, key: d.business_date }))} canReopen={can('finance.reopen')} isActive={active} onReopen={(key) => setReopen({ kind: 'day', key })} />}
        </Card>
        <Card title="Month close">
          {can('finance.close') && <div className="mb-3 flex items-end gap-2"><div className="w-40"><Field label="Month"><Input type="month" value={month} onChange={(e) => setMonth(e.target.value)} /></Field></div><Button disabled={mon.busy} onClick={() => void closeMonth()}>Close month</Button></div>}
          <FormError error={monErr ?? mon.error} />
          <Status loading={months.loading && !months.data} error={months.error} empty={!!months.data && months.data.length === 0} onRetry={months.reload} />
          {!!months.data?.length && <History rows={months.data.map((m) => ({ ...m, key: m.month }))} canReopen={can('finance.reopen')} isActive={active} onReopen={(key) => setReopen({ kind: 'month', key })} />}
        </Card>
      </div>
      {reopen && <ReopenModal branchId={branchId} target={reopen} onClose={() => setReopen(null)} onDone={(m) => { setReopen(null); setNotice(m); days.reload(); months.reload() }} />}
    </div>
  )
}

type HistoryRow = { id: string; key: string; closed_at: string; reopened_at: string | null; reopen_reason: string | null }
function History({ rows, canReopen, isActive, onReopen }: { rows: HistoryRow[]; canReopen: boolean; isActive: (r: HistoryRow) => boolean; onReopen: (key: string) => void }) {
  return (
    <table className="w-full text-sm">
      <thead className="text-left text-xs text-slate-500"><tr><th className="py-1">Period</th><th>Closed</th><th>Status</th><th /></tr></thead>
      <tbody>
        {rows.map((r) => (
          <tr key={r.id} className="border-t border-slate-100 align-top">
            <td className="py-1">{r.key}</td>
            <td>{formatDateTime(r.closed_at)}</td>
            <td>{isActive(r) ? <Badge tone="green">Closed</Badge> : <><Badge tone="grey">Reopened</Badge><div className="text-xs text-slate-500">{r.reopened_at && formatDateTime(r.reopened_at)} · {r.reopen_reason}</div></>}</td>
            <td className="text-right">{canReopen && isActive(r) && <button className="underline" onClick={() => onReopen(r.key)}>Reopen</button>}</td>
          </tr>
        ))}
      </tbody>
    </table>
  )
}

function ReopenModal({ branchId, target, onClose, onDone }: { branchId: string; target: { kind: 'day' | 'month'; key: string }; onClose: () => void; onDone: (m: string) => void }) {
  const [reason, setReason] = useState('')
  const s = useSubmit()
  const go = () => s.run(async () => {
    const path = target.kind === 'day' ? `/branches/${branchId}/finance/day-close/${target.key}/reopen` : `/finance/month-close/${target.key}/reopen`
    await api(path, { method: 'POST', body: { reason } })
    onDone(`${target.kind === 'day' ? 'Day' : 'Month'} ${target.key} reopened.`)
  })
  return (
    <Modal title={`Reopen ${target.kind} ${target.key}`} onClose={onClose}>
      <div className="space-y-3">
        <p className="text-sm text-slate-600">Reopening is audited. {target.kind === 'day' ? 'A day inside a closed month cannot be reopened until the month is.' : 'Days stay closed; reopen them one by one if needed.'}</p>
        <Field label="Reason (at least 5 characters)" error={s.fields.reason}><Textarea value={reason} onChange={(e) => setReason(e.target.value)} /></Field>
        <FormError error={s.error} />
        <div className="flex justify-end gap-2"><Button variant="secondary" onClick={onClose}>Cancel</Button><Button variant="danger" disabled={s.busy || reason.trim().length < 5} onClick={() => void go()}>Reopen</Button></div>
      </div>
    </Modal>
  )
}
