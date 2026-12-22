import { useCallback, useState } from 'react'
import { Link, useNavigate } from 'react-router-dom'
import { api } from '../../../shared/api'
import { formatRs, formatDateTime } from '../../../shared/format'
import { useLoad } from '../../../shared/hooks'
import type { Branch, ShiftReport } from '../../../shared/types'
import { Badge, Button, Card, ConfirmModal, Field, MoneyInput, Notice, PageHeader, Status, Toggle } from '../../../shared/ui'
import { cents, fromCents, useBranchCan, usePosBranch, usePosSubmit } from '../posShared'
import { ReasonField } from '../ReasonField'
import { setShift, useCurrentShift, useDrawers } from './useShift'

const DENOMS = [5000, 1000, 500, 100, 50, 20, 10, 5, 2, 1]
const MONEY = /^\d+(\.\d{1,2})?$/

/** docs/m10-ui.md §2.4: count the drawer, then see the variance and close. */
export default function CloseShiftPage() {
  const { branchId, branch, q } = usePosBranch()
  const can = useBranchCan(branchId)
  const navigate = useNavigate()
  const { shift, loading: shiftLoading, error: shiftError, refresh } = useCurrentShift(branchId)
  const { drawers } = useDrawers(branchId, shift?.id)
  const report = useLoad(useCallback(() => (shift ? api<ShiftReport>(`/branches/${branchId}/shifts/${shift.id}/report`) : Promise.resolve(null)), [branchId, shift]))

  // The limit is on the branch record (managers can read it); otherwise the server's refusal decides.
  const branchInfo = useLoad(useCallback(() => (can('branches.view') ? api<Branch>(`/branches/${branchId}`).catch(() => null) : Promise.resolve(null)), [branchId, can]))
  const [byNotes, setByNotes] = useState(false)
  const [qty, setQty] = useState<Record<number, string>>({})
  const [counted, setCounted] = useState('')
  const [reason, setReason] = useState('')
  const [confirm, setConfirm] = useState(false)
  const { busy, error, code, fields, run } = usePosSubmit()
  const online = navigator.onLine

  if (shiftLoading && !shift) return <Status loading error={null} />
  if (shiftError && !shift) return <Status loading={false} error={shiftError} onRetry={() => void refresh()} />
  if (!shift) {
    return (
      <div className="mx-auto max-w-lg py-10">
        <Notice>You have no open shift at this branch.</Notice>
        <Link to={`/pos${q}`} className="underline">Back to tables</Link>
      </div>
    )
  }

  const notesC = DENOMS.reduce((sum, d) => sum + d * 100 * Math.max(0, Math.floor(Number(qty[d] || 0))), 0)
  const countedC = byNotes ? notesC : MONEY.test(counted.trim()) ? cents(counted) : null
  const hasCount = countedC !== null && (byNotes ? notesC > 0 || Object.values(qty).some((v) => v !== '') : true)
  const t = report.data?.totals
  const varianceC = t && hasCount ? countedC - cents(t.expected) : null
  // The /me branch list has no threshold: trust the server's refusal when it isn't known here.
  const limit = branchInfo.data?.cash_variance_threshold ?? branch?.cash_variance_threshold
  const thresholdC = limit != null ? cents(limit) : null
  const refused = code === 'variance_approval_required' || code === 'variance_reason_required'
  const overLimit = varianceC !== null && varianceC !== 0 && ((thresholdC !== null && Math.abs(varianceC) > thresholdC) || refused)
  const canApprove = can('pos.shift.approve')
  const reasonNeeded = overLimit
  const reasonBad = reasonNeeded && reason.trim().length < 3
  const drawer = drawers?.find((d) => d.id === shift.cash_drawer_id)?.name ?? 'Drawer'

  const close = async () => {
    if (countedC === null) return
    const ok = await run(async () => {
      await api(`/branches/${branchId}/shifts/${shift.id}/close`, { method: 'POST', body: { counted_cash: fromCents(countedC), variance_reason: reason.trim() || null } })
    })
    setConfirm(false)
    if (ok) {
      setShift(branchId, null)
      navigate(`/pos/shift/${shift.id}/report${q}&closed=1`)
    }
  }

  const row = (label: string, value: string, strong = false) => (
    <div className={`flex justify-between py-1 ${strong ? 'border-t border-slate-200 font-semibold' : ''}`}><dt>{label}</dt><dd className="tabular-nums">{value}</dd></div>
  )

  return (
    <div className="mx-auto max-w-5xl">
      <PageHeader title="Close shift"><Link to={`/pos${q}`} className="self-center text-sm underline">Back to tables</Link></PageHeader>
      {!online && <Notice>Closing a shift needs a connection. Your count is kept on this screen.</Notice>}
      <div className="grid gap-4 lg:grid-cols-2">
        <Card title="1. Count the drawer">
          <div className="mb-3"><Toggle checked={byNotes} onChange={setByNotes} label="Count by notes and coins" /></div>
          {byNotes ? (
            <table className="w-full text-sm">
              <thead><tr className="text-left text-slate-500"><th className="py-1 font-normal">Note / coin</th><th className="font-normal">Qty</th><th className="text-right font-normal">Total</th></tr></thead>
              <tbody>
                {DENOMS.map((d) => (
                  <tr key={d}>
                    <td className="py-1">Rs {d.toLocaleString('en-LK')} {d >= 20 ? 'note' : 'coin'}</td>
                    <td className="w-24 py-1 pr-2">
                      <input aria-label={`Rs ${d} quantity`} inputMode="numeric" pattern="\d*" className="w-full rounded-md border border-slate-300 px-2 py-1.5 text-right tabular-nums"
                        value={qty[d] ?? ''} onChange={(e) => setQty((x) => ({ ...x, [d]: e.target.value.replace(/\D/g, '') }))} />
                    </td>
                    <td className="py-1 text-right tabular-nums">{formatRs(fromCents(d * 100 * Number(qty[d] || 0)))}</td>
                  </tr>
                ))}
              </tbody>
              <tfoot><tr className="font-semibold"><td colSpan={2} className="pt-2">Counted cash</td><td className="pt-2 text-right tabular-nums">{formatRs(fromCents(notesC))}</td></tr></tfoot>
            </table>
          ) : (
            <Field label="Counted cash (LKR)" error={fields.counted_cash}>
              <MoneyInput autoFocus value={counted} onChange={(e) => setCounted(e.target.value)} onBlur={() => MONEY.test(counted.trim()) && setCounted(fromCents(cents(counted)))} />
            </Field>
          )}
        </Card>

        <Card title="2. Summary">
          <p className="mb-2 text-sm text-slate-600">{drawer} · {shift.user?.name} · {formatDateTime(shift.opened_at)} – now</p>
          {report.loading ? <div className="space-y-2" aria-label="Loading summary">{[1, 2, 3, 4, 5].map((i) => <div key={i} className="h-5 animate-pulse rounded bg-slate-100" />)}</div>
            : report.error || !t ? <Status loading={false} error={report.error ?? 'Could not load the summary.'} onRetry={report.reload} />
            : (
              <>
                <dl className="text-sm">
                  {row('Opening float', formatRs(t.float))}
                  {row('+ Cash sales', formatRs(t.cash_sales))}
                  {row('− Cash refunds', formatRs(t.cash_refunds))}
                  {row('+ Cash in', formatRs(t.cash_in))}
                  {row('− Cash out', formatRs(t.cash_out))}
                  {row('= Expected cash', formatRs(t.expected), true)}
                  {hasCount ? (
                    <>
                      {row('Counted cash', formatRs(fromCents(countedC!)))}
                      <div className="flex items-center justify-between py-1 font-semibold">
                        <dt>Variance</dt>
                        <dd className="flex items-center gap-2 tabular-nums">
                          {formatRs(fromCents(varianceC!))}
                          {varianceC === 0 ? <Badge tone="green">✓ Balanced</Badge> : overLimit ? <Badge tone="red">⚠ Over limit</Badge> : <Badge tone="amber">{varianceC! < 0 ? '▼ Short' : '▲ Over'}</Badge>}
                        </dd>
                      </div>
                    </>
                  ) : <p className="py-2 text-sm text-slate-500">Count the drawer first to see the variance.</p>}
                  {row('Card sales (info)', formatRs(report.data?.payments_by_method.find((p) => p.method === 'card')?.total ?? '0'))}
                </dl>

                {hasCount && overLimit && (
                  <div className={`mt-3 rounded-md border p-3 text-sm ${canApprove ? 'border-amber-300 bg-amber-50 text-amber-900' : 'border-red-300 bg-red-50 text-red-800'}`} role="alert">
                    {canApprove ? 'This variance is over the branch limit. You are approving it as a manager.' : `A variance ${thresholdC !== null ? `over ${formatRs(fromCents(thresholdC))} ` : 'this large '}needs a manager. Ask a manager to sign in on this till and close the shift.`}
                  </div>
                )}
                {hasCount && varianceC !== 0 && (
                  <div className="mt-3">
                    <ReasonField value={reason} onChange={setReason} chips={['Wrong change given', 'Miscount at open', 'Unrecorded cash out']} error={fields.variance_reason} />
                    {!reasonNeeded && <p className="mt-1 text-xs text-slate-500">Optional for a small variance.</p>}
                  </div>
                )}
                {error && <p className="mt-3 rounded-md bg-red-50 p-3 text-sm text-red-800" role="alert">{error}</p>}
                <div className="mt-4 flex justify-end gap-2">
                  <Button variant="secondary" size="lg" onClick={() => navigate(`/pos${q}`)}>Cancel</Button>
                  <Button size="lg" disabled={!online || !hasCount || busy || reasonBad || (overLimit && !canApprove) || !!report.error} onClick={() => setConfirm(true)}>Close shift</Button>
                </div>
              </>
            )}
        </Card>
      </div>
      {confirm && (
        <ConfirmModal title="Close shift?" body="A closed shift cannot be reopened." confirmLabel="Close shift" busy={busy}
          error={code === 'shift_closed' ? error : null} onConfirm={() => void close()} onClose={() => setConfirm(false)} />
      )}
    </div>
  )
}
