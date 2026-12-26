import { useCallback, useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { api } from '../../shared/api'
import { formatMinutes, formatRs } from '../../shared/format'
import { useLoad } from '../../shared/hooks'
import { useModule } from '../../shared/modules'
import { Card, PageHeader, Select, Status } from '../../shared/ui'
import { useAuth } from '../../shared/use-auth'
import { Bars } from '../reports/ReportsPage'
import { ConsolidatedPanel } from '../reports/AnalyticsViews'
import { DASHBOARD_BRANCH_KEY } from '../reports/reportsShared'

type Headline = { orders: number; total_billed: string; average_bill: string; refunds: string; net_collected: string }
type Change = { orders: string | null; total_billed: string | null; net_collected: string | null }
type Dashboard = {
  branch_id: string; branch_name: string; business_date: string; timezone: string; today: Headline
  vs_yesterday: Change; vs_same_weekday_last_week: Change
  by_method: { method: string; payment_count: number; amount: string }[]
  hourly: { hour: number; today: { orders: number; total_billed: string }; last_week: { orders: number; total_billed: string } }[]
  top_items: { item_name: string; variant_name: string; quantity: string; net: string }[]
  open_orders: { open: number; billed: number; oldest_open_minutes: number | null }
  low_stock_count: number | null; offline_review: { rejected: number; conflicts: number }; generated_at: string
}
type BranchRow = { branch_id: string; branch_name: string; business_date: string; today: Headline; last_7_days: { date: string; orders: number; total_billed: string }[] }

const BRANCH_KEY = DASHBOARD_BRANCH_KEY
const time = new Intl.DateTimeFormat('en-LK', { hour: '2-digit', minute: '2-digit', timeZone: 'Asia/Colombo' })

/** Change ratio from the API ("0.1250") as ▲ 12.5% vs yesterday; never colour alone. */
function Delta({ ratio, against }: { ratio: string | null | undefined; against: string }) {
  if (ratio === null || ratio === undefined) return <p className="text-xs text-slate-500">No sales {against} to compare</p>
  const n = Number(ratio)
  const pct = Math.abs(n * 100).toLocaleString('en-LK', { maximumFractionDigits: 1 })
  if (n === 0) return <p className="text-xs text-slate-500">Same as {against}</p>
  return <p className={`text-xs ${n > 0 ? 'text-emerald-700' : 'text-red-700'}`}>{n > 0 ? '▲' : '▼'} {pct}% {n > 0 ? 'up' : 'down'} on {against}</p>
}

function Tile({ label, value, children }: { label: string; value: string; children?: React.ReactNode }) {
  return (
    <div className="rounded-lg border border-slate-200 bg-white p-4">
      <p className="text-xs text-slate-500">{label}</p>
      <p className="mt-1 text-2xl font-semibold">{value}</p>
      {children}
    </div>
  )
}

/** /admin home for dashboard.view (m8-spec Frontend 4). Refreshes every 60 s and on tab focus. */
export default function DashboardPage() {
  const { can, branchesFor } = useAuth()
  const inventoryOn = useModule('inventory')
  const branches = branchesFor('dashboard.view')
  const [picked, setPicked] = useState(() => localStorage.getItem(BRANCH_KEY) ?? '')
  const branchId = branches.some((b) => b.id === picked) ? picked : branches[0]?.id ?? ''
  const dash = useDashboard(branchId)
  const multi = branches.length > 1
  const all = useBranchRows(multi)
  const { reload: reloadDash } = dash
  const { reload: reloadAll } = all

  useEffect(() => {
    const refresh = () => { if (document.visibilityState === 'visible') { reloadDash(); reloadAll() } }
    const t = setInterval(refresh, 60_000)
    document.addEventListener('visibilitychange', refresh)
    return () => { clearInterval(t); document.removeEventListener('visibilitychange', refresh) }
  }, [reloadDash, reloadAll])
  const d = dash.data

  return (
    <div>
      <PageHeader title="Today">
        {multi && (
          <div className="w-48">
            <Select aria-label="Branch" value={branchId} onChange={(e) => { localStorage.setItem(BRANCH_KEY, e.target.value); setPicked(e.target.value) }}>
              {branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
            </Select>
          </div>
        )}
      </PageHeader>
      {!d && <Status loading={dash.loading} error={dash.error} onRetry={dash.reload} />}
      {d && (
        <div className={dash.loading ? 'opacity-70 transition-opacity' : ''}>
          {dash.error && <p className="mb-3 text-sm text-red-700" role="alert">Couldn’t refresh: {dash.error}</p>}
          <p className="mb-4 text-xs text-slate-500">{d.branch_name} · business date {d.business_date} · updated {time.format(new Date(d.generated_at))} · amounts in LKR</p>
          <div className="mb-4 grid grid-cols-2 gap-3 lg:grid-cols-5">
            <Tile label="Total billed" value={formatRs(d.today.total_billed)}><Delta ratio={d.vs_yesterday.total_billed} against="yesterday" /><Delta ratio={d.vs_same_weekday_last_week.total_billed} against="last week" /></Tile>
            <Tile label="Orders" value={String(d.today.orders)}><Delta ratio={d.vs_yesterday.orders} against="yesterday" /></Tile>
            <Tile label="Average bill" value={formatRs(d.today.average_bill)} />
            <Tile label="Refunds" value={formatRs(d.today.refunds)} />
            <Tile label="Net collected" value={formatRs(d.today.net_collected)}><Delta ratio={d.vs_yesterday.net_collected} against="yesterday" /></Tile>
          </div>
          <div className="mb-4 grid gap-3 sm:grid-cols-3">
            <Link to="/admin/orders" className="rounded-lg border border-slate-200 bg-white p-4 hover:bg-slate-50">
              <p className="text-xs text-slate-500">Open orders</p>
              <p className="mt-1 text-lg font-semibold">{d.open_orders.open} open · {d.open_orders.billed} billed</p>
              {d.open_orders.oldest_open_minutes !== null && <p className="text-xs text-slate-500">Oldest open {formatMinutes(d.open_orders.oldest_open_minutes)}</p>}
            </Link>
            {inventoryOn && can('inventory.view') && d.low_stock_count !== null && (
              <Link to="/admin/inventory/low" className="rounded-lg border border-slate-200 bg-white p-4 hover:bg-slate-50">
                <p className="text-xs text-slate-500">Low stock</p>
                <p className="mt-1 text-lg font-semibold">{d.low_stock_count} item{d.low_stock_count === 1 ? '' : 's'}</p>
              </Link>
            )}
            {(d.offline_review.rejected + d.offline_review.conflicts) > 0 && (
              <Link to="/admin/sync-conflicts" className="rounded-lg border border-amber-300 bg-amber-50 p-4 hover:bg-amber-100">
                <p className="text-xs text-amber-800">Offline sales</p>
                <p className="mt-1 text-lg font-semibold text-amber-900">{d.offline_review.rejected + d.offline_review.conflicts} offline event{d.offline_review.rejected + d.offline_review.conflicts === 1 ? '' : 's'} need review</p>
              </Link>
            )}
          </div>
          <Bars title="Total billed by hour today" data={d.hourly.map((h) => ({ label: String(h.hour).padStart(2, '0'), value: Number(h.today.total_billed) }))} />
          <div className="grid gap-4 lg:grid-cols-2">
            <Card title="Payments today">
              {d.by_method.length === 0 ? <p className="text-sm text-slate-500">No payments yet.</p> : (
                <table className="w-full text-sm"><tbody>
                  {d.by_method.map((m) => <tr key={m.method} className="border-t border-slate-100 first:border-0"><td className="py-1.5 capitalize">{m.method}</td><td className="text-right tabular-nums text-slate-500">{m.payment_count}</td><td className="text-right tabular-nums">{formatRs(m.amount)}</td></tr>)}
                </tbody></table>
              )}
            </Card>
            <Card title="Top items today">
              {d.top_items.length === 0 ? <p className="text-sm text-slate-500">No items sold yet.</p> : (
                <table className="w-full text-sm"><tbody>
                  {d.top_items.map((t) => <tr key={`${t.item_name}|${t.variant_name}`} className="border-t border-slate-100 first:border-0"><td className="py-1.5">{t.item_name}{t.variant_name && t.variant_name !== 'Regular' ? ` (${t.variant_name})` : ''}</td><td className="text-right tabular-nums text-slate-500">×{Number(t.quantity).toLocaleString('en-LK')}</td><td className="text-right tabular-nums">{formatRs(t.net)}</td></tr>)}
                </tbody></table>
              )}
            </Card>
          </div>
          {multi && all.data && all.data.length > 0 && (
            <Card title="All branches">
              <div className="overflow-x-auto">
                <table className="w-full text-sm">
                  <thead className="text-left text-xs text-slate-500"><tr><th className="py-1">Branch</th><th className="text-right">Orders</th><th className="text-right">Total billed</th><th className="text-right">Net collected</th><th className="pl-4">Last 7 days</th></tr></thead>
                  <tbody>
                    {all.data.map((b) => {
                      const max = Math.max(...b.last_7_days.map((x) => Number(x.total_billed)), 0)
                      return (
                        <tr key={b.branch_id} className="border-t border-slate-100">
                          <td className="py-1.5">{b.branch_name}</td>
                          <td className="text-right tabular-nums">{b.today.orders}</td>
                          <td className="text-right tabular-nums">{formatRs(b.today.total_billed)}</td>
                          <td className="text-right tabular-nums">{formatRs(b.today.net_collected)}</td>
                          <td className="pl-4"><div className="flex h-6 items-end gap-0.5" aria-label={`Last 7 days: ${b.last_7_days.map((x) => formatRs(x.total_billed)).join(', ')}`}>
                            {b.last_7_days.map((x) => <span key={x.date} title={`${x.date}: ${formatRs(x.total_billed)}`} className="w-2 rounded-t bg-slate-400" style={{ height: `${max ? Math.max((Number(x.total_billed) / max) * 100, 4) : 4}%` }} />)}
                          </div></td>
                        </tr>
                      )
                    })}
                  </tbody>
                </table>
              </div>
            </Card>
          )}
        </div>
      )}
      {can('reports.compare') && <ConsolidatedPanel />}
    </div>
  )
}

function useDashboard(branchId: string) {
  return useLoad(useCallback(() => api<Dashboard>('/dashboard', { query: branchId ? { branch_id: branchId } : {} }), [branchId]))
}

function useBranchRows(multi: boolean) {
  return useLoad(useCallback(() => (multi ? api<BranchRow[]>('/dashboard/branches') : Promise.resolve([] as BranchRow[])), [multi]))
}
