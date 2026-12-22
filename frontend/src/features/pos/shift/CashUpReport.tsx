import { useCallback, useEffect } from 'react'
import { Link, useParams, useSearchParams } from 'react-router-dom'
import { api } from '../../../shared/api'
import { formatDateTime, formatRs } from '../../../shared/format'
import { useLoad } from '../../../shared/hooks'
import type { ShiftReport } from '../../../shared/types'
import { useAuth } from '../../../shared/use-auth'
import { Badge, Button, Notice, Status } from '../../../shared/ui'
import { formatTime, usePosBranch } from '../posShared'
import { useDrawers } from './useShift'

/** docs/m10-ui.md §2.5: cash-up report, screen and 80 mm print. */
export default function CashUpReport() {
  const { shiftId = '' } = useParams()
  const { branchId, branch, q } = usePosBranch()
  const { me } = useAuth()
  const [params] = useSearchParams()
  const report = useLoad(useCallback(() => api<ShiftReport>(`/branches/${branchId}/shifts/${shiftId}/report`), [branchId, shiftId]))
  const { drawers } = useDrawers(branchId)
  useEffect(() => { if (report.data && params.get('closed')) document.getElementById('cashup-print')?.focus() }, [report.data, params])

  if (report.loading && !report.data) return <Status loading error={null} />
  if (!report.data) {
    const text = report.status === 404 ? 'Shift not found. You can only view your own shift reports.' : report.status === 403 ? 'You can only view your own shift reports.' : report.error
    return (
      <div className="mx-auto max-w-lg py-10">
        <Status loading={false} error={text ?? 'Shift not found.'} onRetry={report.status && report.status < 500 ? undefined : report.reload} />
        <Link to={`/pos${q}`} className="mt-4 inline-block underline">Back to tables</Link>
      </div>
    )
  }

  const r = report.data
  const t = r.totals
  const open = r.status === 'open'
  const drawer = drawers?.find((d) => d.id === r.cash_drawer_id)?.name ?? 'Drawer'
  const method = (list: ShiftReport['payments_by_method'], m: 'cash' | 'card') => list.find((x) => x.method === m) ?? { count: 0, total: '0.00' }
  const lateTotal = r.post_close_adjustments.reduce((s, a) => s + Math.round(Number(a.amount) * 100), 0)
  const row = (label: string, value: string, strong = false) => (
    <div className={`flex justify-between gap-4 py-0.5 ${strong ? 'border-t border-slate-300 font-semibold print:border-black' : ''}`}><dt>{label}</dt><dd className="tabular-nums">{value}</dd></div>
  )
  const section = 'mt-4 print:mt-3'
  const h = 'mb-1 text-sm font-semibold uppercase tracking-wide text-slate-500 print:text-black'

  return (
    <div className="mx-auto max-w-lg print:max-w-[80mm] print:text-[11px] print:text-black">
      <style>{'@media print { @page { size: 80mm auto; margin: 4mm } header, nav, .no-print { display: none !important } main { padding: 0 !important } }'}</style>
      <div className="no-print mb-4 flex flex-wrap items-center justify-between gap-2">
        <Link to={`/pos${q}`} className="text-sm underline">Back to tables</Link>
        <Button id="cashup-print" size="lg" onClick={() => window.print()}>Print</Button>
      </div>
      {open && <div className="no-print"><Notice>Shift still open — numbers are live.</Notice></div>}
      {params.get('closed') && <div className="no-print"><Notice tone="success">Shift closed.</Notice></div>}

      <div className="rounded-lg border border-slate-200 bg-white p-4 print:border-0 print:p-0">
        <div className="text-center">
          <p className="font-semibold">{me?.tenant.name}</p>
          <p className="text-sm">{branch?.name}</p>
          <p className="mt-1 text-base font-semibold">Cash-up report</p>
        </div>
        <dl className="mt-3 text-sm">
          {row('Drawer', drawer)}
          {row('Cashier', r.user?.name ?? '—')}
          {row('Opened', formatDateTime(r.opened_at))}
          {row('Closed', r.closed_at ? formatDateTime(r.closed_at) : '—')}
          <div className="flex justify-between py-0.5"><dt>Status</dt><dd><Badge tone={open ? 'blue' : 'grey'}>{open ? 'Open' : 'Closed'}</Badge></dd></div>
        </dl>

        <div className={section}>
          <h2 className={h}>Totals</h2>
          <dl className="text-sm">
            {row('Opening float', formatRs(t.float))}
            {row('+ Cash sales', formatRs(t.cash_sales))}
            {row('− Cash refunds', formatRs(t.cash_refunds))}
            {row('+ Cash in', formatRs(t.cash_in))}
            {row('− Cash out', formatRs(t.cash_out))}
            {row('= Expected cash', formatRs(r.expected_cash ?? t.expected), true)}
            {r.counted_cash !== null && row('Counted cash', formatRs(r.counted_cash))}
            {r.variance !== null && row('Variance', formatRs(r.variance), true)}
          </dl>
        </div>

        <div className={section}>
          <h2 className={h}>By payment method</h2>
          <table className="w-full text-sm tabular-nums">
            <thead><tr className="text-left text-slate-500 print:text-black"><th className="font-normal">Method</th><th className="text-right font-normal">Count</th><th className="text-right font-normal">Amount</th></tr></thead>
            <tbody>
              {(['cash', 'card'] as const).map((m) => <tr key={m}><td>{m === 'cash' ? 'Cash' : 'Card'} sales</td><td className="text-right">{method(r.payments_by_method, m).count}</td><td className="text-right">{formatRs(method(r.payments_by_method, m).total)}</td></tr>)}
              {(['cash', 'card'] as const).map((m) => method(r.refunds_by_method, m).count > 0 && <tr key={`r${m}`}><td>{m === 'cash' ? 'Cash' : 'Card'} refunds</td><td className="text-right">{method(r.refunds_by_method, m).count}</td><td className="text-right">− {formatRs(method(r.refunds_by_method, m).total)}</td></tr>)}
            </tbody>
          </table>
        </div>

        <div className={`${section} print:hidden`}>
          <h2 className={h}>Cash movements</h2>
          {!r.movements.length ? <p className="text-sm text-slate-500">None.</p> : (
            <ul className="divide-y divide-slate-100 text-sm">
              {r.movements.map((m) => (
                <li key={m.id} className="flex justify-between gap-3 py-1.5">
                  <span>{formatTime(m.created_at)} · {m.type === 'in' ? 'In' : 'Out'} · {m.reason}{m.user && <span className="text-slate-500"> · {m.user.name}</span>}</span>
                  <span className="tabular-nums">{m.type === 'out' ? '− ' : '+ '}{formatRs(m.amount)}</span>
                </li>
              ))}
            </ul>
          )}
        </div>

        {!open && (
          <div className={section}>
            <h2 className={h}>Variance</h2>
            <dl className="text-sm">
              {row('Amount', formatRs(r.variance ?? '0'))}
              {r.variance_reason && row('Reason', r.variance_reason)}
              {row('Approval', r.approved_by ? `Approved by ${r.approved_by.name}` : 'No approval needed')}
              {r.closed_by && row('Closed by', r.closed_by.name)}
            </dl>
          </div>
        )}

        {r.post_close_adjustments.length > 0 && (
          <div className={section}>
            <h2 className={h}>Post-close adjustments</h2>
            <p className="text-xs text-slate-500 print:text-black">Synced after close — not in counted cash.</p>
            <ul className="text-sm">
              {r.post_close_adjustments.map((a) => (
                <li key={a.payment_id} className="flex justify-between py-0.5"><span>{formatDateTime(a.received_at)}{a.is_offline && ' · offline'}</span><span className="tabular-nums">{formatRs(a.amount)}</span></li>
              ))}
            </ul>
            <dl className="text-sm">{row('Subtotal', formatRs((lateTotal / 100).toFixed(2)), true)}</dl>
          </div>
        )}

        <div className="mt-8 hidden gap-6 text-sm print:flex">
          <span className="flex-1">Cashier ________</span><span className="flex-1">Manager ________</span>
        </div>
      </div>
    </div>
  )
}
