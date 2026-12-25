import { useCallback, useState } from 'react'
import { api } from '../../shared/api'
import { formatDateTime, formatRs } from '../../shared/format'
import { useLoad, useSubmit } from '../../shared/hooks'
import { Badge, Button, Field, FormError, Input, Modal, MoneyInput, Notice, PageHeader, Select, Status, Textarea } from '../../shared/ui'
import { useAuth } from '../../shared/use-auth'
import { useInventoryBranch } from '../inventory/inventoryShared'
import { isNegative, isZero, today, type ReconRow } from './financeShared'

/** /admin/finance/reconciliation (m12-spec §c): per branch and day, counted vs expected per method, variance. */
export default function ReconciliationPage() {
  const { can } = useAuth()
  const { branches, branchId, setBranchId } = useInventoryBranch('finance.view')
  const [date, setDate] = useState(today)
  const loaded = useLoad(useCallback(() => (branchId ? api<{ date: string; day_closed: boolean; rows: ReconRow[] }>(`/branches/${branchId}/reconciliation`, { query: { date } }) : Promise.resolve(null)), [branchId, date]))
  const [edit, setEdit] = useState<ReconRow | null>(null)
  const [notice, setNotice] = useState<string | null>(null)
  const d = loaded.data

  return (
    <div>
      <PageHeader title="Payment reconciliation" />
      {notice && <Notice tone="success">{notice}</Notice>}
      <div className="mb-3 flex flex-wrap items-end gap-2">
        {branches.length > 1 && <div className="w-44"><Field label="Branch"><Select value={branchId} onChange={(e) => setBranchId(e.target.value)}>{branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</Select></Field></div>}
        <div className="w-40"><Field label="Business day"><Input type="date" max={today()} value={date} onChange={(e) => setDate(e.target.value)} /></Field></div>
        {d?.day_closed && <Badge tone="grey">Day closed</Badge>}
      </div>
      <Status loading={loaded.loading && !d} error={loaded.error} onRetry={loaded.reload} />
      {d && (
        <div className="overflow-x-auto rounded-lg border border-slate-200 bg-white">
          <table className="w-full text-sm">
            <thead className="bg-slate-50 text-left text-xs text-slate-500"><tr><th className="px-3 py-2">Method</th><th className="text-right">Expected</th><th className="text-right">Counted</th><th className="text-right">Variance</th><th>Status</th><th>Note</th><th /></tr></thead>
            <tbody>
              {d.rows.map((r) => (
                <tr key={r.method} className="border-t border-slate-100">
                  <td className="px-3 py-2 capitalize">{r.method}{r.method === 'cash' && !!r.open_shifts && <div className="text-xs text-amber-700">{r.open_shifts} shift(s) still open</div>}</td>
                  <td className="text-right tabular-nums">{formatRs(r.expected)}{r.status === 'reconciled' && r.live_expected !== r.expected && <div className="text-xs text-amber-700">Now {formatRs(r.live_expected)}</div>}</td>
                  <td className="text-right tabular-nums">{r.counted === null ? '—' : formatRs(r.counted)}</td>
                  <td className={`text-right tabular-nums ${r.variance && !isZero(r.variance) ? (isNegative(r.variance) ? 'text-red-700' : 'text-amber-700') : ''}`}>{r.variance === null ? '—' : formatRs(r.variance)}</td>
                  <td>{r.status === 'reconciled' ? <Badge tone="green">Reconciled</Badge> : <Badge tone="amber">Open</Badge>}{r.reconciled_at && <div className="text-xs text-slate-500">{formatDateTime(r.reconciled_at)}</div>}</td>
                  <td className="max-w-56 truncate text-xs text-slate-600">{r.note ?? ''}</td>
                  <td className="px-3 text-right">{can('finance.reconcile') && !d.day_closed && <button className="underline" onClick={() => setEdit(r)}>{r.status === 'reconciled' ? 'Reopen' : 'Reconcile'}</button>}</td>
                </tr>
              ))}
            </tbody>
          </table>
          <p className="px-3 py-2 text-xs text-slate-500">Cash counted comes from shift cash-ups; card counted is the settlement total you enter.</p>
        </div>
      )}
      {edit && d && <ReconcileModal branchId={branchId} date={d.date} row={edit} onClose={() => setEdit(null)} onDone={(m) => { setEdit(null); setNotice(m); loaded.reload() }} />}
    </div>
  )
}

function ReconcileModal({ branchId, date, row, onClose, onDone }: { branchId: string; date: string; row: ReconRow; onClose: () => void; onDone: (m: string) => void }) {
  const reopen = row.status === 'reconciled'
  const [counted, setCounted] = useState(row.counted ?? '')
  const [note, setNote] = useState(row.note ?? '')
  const s = useSubmit()
  const save = () => s.run(async () => {
    await api(`/branches/${branchId}/reconciliation/${date}/${row.method}`, { method: 'PUT', body: { counted: row.method === 'card' ? counted : undefined, note: note || null, status: reopen ? 'open' : 'reconciled' } })
    onDone(reopen ? 'Reconciliation reopened.' : 'Reconciliation saved.')
  })
  return (
    <Modal title={`${reopen ? 'Reopen' : 'Reconcile'} ${row.method} · ${date}`} onClose={onClose}>
      <div className="space-y-3">
        <p className="text-sm">Expected: <strong>{formatRs(row.live_expected)}</strong></p>
        {row.method === 'card' && !reopen && <Field label="Settlement total counted" error={s.fields.counted}><MoneyInput value={counted} onChange={(e) => setCounted(e.target.value)} /></Field>}
        {row.method === 'cash' && !reopen && <p className="text-sm text-slate-600">Counted cash: {row.counted === null ? 'not available until every shift is closed' : formatRs(row.counted)}</p>}
        <Field label="Note" error={s.fields.note}><Textarea value={note} onChange={(e) => setNote(e.target.value)} /></Field>
        <FormError error={s.error} />
        <div className="flex justify-end gap-2"><Button variant="secondary" onClick={onClose}>Cancel</Button><Button disabled={s.busy} onClick={() => void save()}>{reopen ? 'Reopen' : 'Mark reconciled'}</Button></div>
      </div>
    </Modal>
  )
}
