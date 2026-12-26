import { useCallback, useMemo, useState } from 'react'
import { Navigate, NavLink, useParams } from 'react-router-dom'
import { ApiError, apiDownload, apiWithMeta } from '../../shared/api'
import { formatDateTime, formatRs } from '../../shared/format'
import { useLoad } from '../../shared/hooks'
import { useModule } from '../../shared/modules'
import { ruleMessage } from '../../shared/rules'
import { useAuth } from '../../shared/use-auth'
import { Button, Card, Input, PageHeader, Select, Status } from '../../shared/ui'
import { AovView, BranchesView, ChannelView, PeakView, type AovData, type ChannelData, type CompareData, type PeakData } from './AnalyticsViews'
import { ANALYTICS, columnsOf, label, MONEY, presetRange, REPORTS, SECTIONS, WEEKDAYS, type Preset, type ReportData, type ReportMeta, type Row, ymd } from './reportsShared'

/** Backend ReportScope refuses ranges over 366 days (inclusive), so the pickers stop at 365 days apart. */
const MAX_SPAN = 365
const shift = (d: string, days: number) => { const [y, m, dd] = d.split('-').map(Number); return ymd(new Date(y, m - 1, dd + days)) }
const friendly = (e: unknown) => (e instanceof ApiError && e.code === 'range_too_large' ? new Error(ruleMessage(e)) : e)

/** /admin/reports/:report (m8-spec Frontend 3): one shell, date range, branches, table first, CSV with reports.export. */
export default function ReportsPage() {
  const { report = '' } = useParams()
  const { can, branchesFor } = useAuth()
  const inventoryOn = useModule('inventory')
  const tabs = REPORTS.filter((r) => (!r.module || inventoryOn) && (!r.permission || can(r.permission)))
  const branches = branchesFor('reports.view')
  const [preset, setPreset] = useState<Preset>('last7')
  const [range, setRange] = useState(() => presetRange('last7'))
  const [picked, setPicked] = useState<string[]>([])
  const [group, setGroup] = useState('day')
  const [granularity, setGranularity] = useState('day')
  const [channel, setChannel] = useState('')
  const [downloadError, setDownloadError] = useState<string | null>(null)
  const [downloading, setDownloading] = useState(false)
  const current = tabs.find((t) => t.key === report)

  const query = useReportQuery(report, range, picked, group, granularity, channel)
  const loaded = useReport(current?.key ?? '', query)
  // useLoad keeps the previous data while loading: never show one report's rows under another report's tab.
  const fresh = loaded.data?.key === current?.key ? loaded.data : null
  const state = { data: fresh?.data ?? null, meta: (fresh?.meta ?? {}) as ReportMeta, error: loaded.error, loading: loaded.loading }

  if (!current) return tabs[0] ? <Navigate to={`/admin/reports/${tabs[0].key}`} replace /> : <p className="text-slate-500">No reports available.</p>

  async function download() {
    setDownloadError(null)
    setDownloading(true)
    try { await apiDownload(`/reports/${report}`, { query: { ...query, format: 'csv' } }, `${report}.csv`) }
    catch (e) { setDownloadError((friendly(e) as Error).message) }
    finally { setDownloading(false) }
  }

  const rows = state.data?.rows ?? []
  const analytics = ANALYTICS.has(report)
  // Peak hours has a grid, AOV a series: CSV is allowed once there is something in range.
  const hasData = report === 'peak-hours' ? (state.data?.grid ?? []).some((c) => Number(c.orders) > 0) : report === 'aov-trend' ? (state.data?.series ?? []).some((c) => Number(c.orders) > 0) : report === 'sales-by-channel' ? Number((state.data?.totals as Row | undefined)?.orders ?? 0) > 0 : rows.length > 0
  return (
    <div>
      <PageHeader title="Reports">
        {can('reports.export') && <Button variant="secondary" disabled={downloading || state.loading || !hasData} onClick={() => void download()}>{downloading ? 'Preparing…' : 'Download CSV'}</Button>}
      </PageHeader>
      <nav aria-label="Reports" className="mb-4 flex gap-1 overflow-x-auto border-b border-slate-200">
        {tabs.map((t) => (
          <NavLink key={t.key} to={`/admin/reports/${t.key}`} className={({ isActive }) => `whitespace-nowrap border-b-2 px-3 py-2 text-sm ${isActive ? 'border-slate-900 font-medium' : 'border-transparent text-slate-600 hover:text-slate-900'}`}>{t.label}</NavLink>
        ))}
      </nav>
      <div className="mb-4 flex flex-wrap items-end gap-3">
        <label className="text-sm"><span className="block font-medium text-slate-700">Dates</span>
          <Select value={preset} onChange={(e) => { const p = e.target.value as Preset; setPreset(p); if (p !== 'custom') setRange(presetRange(p)) }}>
            <option value="today">Today</option><option value="yesterday">Yesterday</option><option value="last7">Last 7 days</option><option value="last30">Last 30 days</option><option value="month">This month</option><option value="custom">Custom</option>
          </Select>
        </label>
        {preset === 'custom' && (
          <>
            <label className="text-sm"><span className="block font-medium text-slate-700">From</span><Input type="date" value={range.from} min={shift(range.to, -MAX_SPAN)} max={range.to} onChange={(e) => e.target.value && setRange((r) => ({ ...r, from: e.target.value }))} /></label>
            <label className="text-sm"><span className="block font-medium text-slate-700">To</span><Input type="date" value={range.to} min={range.from} max={shift(range.from, MAX_SPAN)} onChange={(e) => e.target.value && setRange((r) => ({ ...r, to: e.target.value }))} /></label>
          </>
        )}
        {branches.length > 1 && (
          <fieldset className="text-sm">
            <legend className="font-medium text-slate-700">Branches</legend>
            <div className="flex flex-wrap gap-3 pt-2">
              {branches.map((b) => (
                <label key={b.id} className="flex items-center gap-1">
                  <input type="checkbox" checked={picked.includes(b.id)} onChange={(e) => setPicked((p) => (e.target.checked ? [...p, b.id] : p.filter((x) => x !== b.id)))} />{b.name}
                </label>
              ))}
              {picked.length === 0 && <span className="text-slate-500">(all)</span>}
            </div>
          </fieldset>
        )}
        {report === 'aov-trend' && (
          <label className="text-sm"><span className="block font-medium text-slate-700">Group by</span>
            <Select value={granularity} onChange={(e) => setGranularity(e.target.value)}>
              <option value="day">Day</option><option value="week">Week</option><option value="month">Month</option>
            </Select>
          </label>
        )}
        {report === 'peak-hours' && (
          <label className="text-sm"><span className="block font-medium text-slate-700">Channel</span>
            <Select value={channel} onChange={(e) => setChannel(e.target.value)}>
              <option value="">All channels</option><option value="pos">POS</option><option value="qr">QR</option><option value="online">Online</option><option value="kiosk">Kiosk</option>
            </Select>
          </label>
        )}
        {(report === 'sales-summary' || report === 'tax') && (
          <label className="text-sm"><span className="block font-medium text-slate-700">Group by</span>
            <Select value={group} onChange={(e) => setGroup(e.target.value)}>
              <option value="day">Day</option>{report === 'sales-summary' && <option value="week">Week</option>}<option value="month">Month</option>
            </Select>
          </label>
        )}
      </div>
      {downloadError && <p className="mb-3 text-sm text-red-700" role="alert">{downloadError}</p>}
      <p className="mb-3 text-xs text-slate-500">
        Amounts in LKR.{state.meta.timezone ? ` Times in ${state.meta.timezone}.` : ''} {state.meta.definition}
        {report === 'tax' && ' For running the business only; this is not a VAT or SSCL return.'}
      </p>
      {analytics && (
        <>
          {!state.data && <Status loading={state.loading} error={state.error} onRetry={loaded.reload} />}
          {state.data && !hasData && report !== 'branch-comparison' && <p className="mb-4 rounded-md border border-dashed border-slate-300 p-6 text-center text-sm text-slate-500">No sales in this range.</p>}
          {state.data && (
            <div className={state.loading ? 'opacity-60 transition-opacity' : ''}>
              {report === 'sales-by-channel' && <ChannelView data={state.data as unknown as ChannelData} />}
              {report === 'peak-hours' && <PeakView data={state.data as unknown as PeakData} />}
              {report === 'aov-trend' && <AovView data={state.data as unknown as AovData} query={query} />}
              {report === 'branch-comparison' && <BranchesView data={state.data as unknown as CompareData} />}
            </div>
          )}
        </>
      )}
      {!analytics && <Status loading={state.loading && !state.data} error={state.error} empty={!state.loading && !state.error && !rows.length} onRetry={loaded.reload} />}
      {!analytics && rows.length > 0 && (
        <div className={state.loading ? 'opacity-60 transition-opacity' : ''}>
          {report === 'sales-summary' && <SummaryChart rows={rows} />}
          {report === 'sales-by-hour' && <HourChart rows={rows} />}
          {report === 'payments' && state.data?.totals && <PaymentTotals totals={state.data.totals as Record<string, unknown>} />}
          <ReportTable rows={rows} totals={report === 'sales-summary' ? (state.data?.totals as Row | undefined) : undefined} />
          {report === 'payments' && !!state.data?.voided?.length && <Card title="Voided payments"><ReportTable rows={state.data.voided} /></Card>}
        </div>
      )}
    </div>
  )
}

function useReportQuery(report: string, range: { from: string; to: string }, picked: string[], group: string, granularity: string, channel: string) {
  return useMemo(() => ({
    from: range.from, to: range.to, branch_ids: picked.length ? picked : undefined,
    group: report === 'sales-summary' || report === 'tax' ? group : undefined,
    granularity: report === 'sales-by-channel' ? 'day' : report === 'aov-trend' ? granularity : undefined,
    channel: report === 'peak-hours' && channel ? channel : undefined,
  }), [range, picked, group, granularity, channel, report])
}

function useReport(key: string, query: Record<string, string | string[] | undefined>) {
  return useLoad(useCallback(() => (key ? apiWithMeta<ReportData>(`/reports/${key}`, { query }).then((r) => ({ ...r, key }), (e: unknown) => { throw friendly(e) }) : Promise.resolve(null)), [key, query]))
}

function cell(key: string, value: Row[string]) {
  if (value === null || value === undefined) return '—'
  if (typeof value === 'boolean') return value ? 'Yes' : 'No'
  if (MONEY.has(key)) return formatRs(value)
  if (key === 'weekday') return WEEKDAYS[Number(value) % 7] ?? value
  if (key === 'hour') return `${String(value).padStart(2, '0')}:00`
  if (key === 'section') return SECTIONS[String(value)] ?? value
  if ((key === 'at' || key === 'voided_at') && typeof value === 'string') return formatDateTime(value)
  return String(value)
}

const numeric = (key: string, value: unknown) => MONEY.has(key) || typeof value === 'number' || (typeof value === 'string' && /^-?\d+(\.\d+)?$/.test(value) && key !== 'period')

export function ReportTable({ rows, totals }: { rows: Row[]; totals?: Row }) {
  const cols = columnsOf(rows)
  return (
    <div className="mb-4 overflow-x-auto rounded-lg border border-slate-200 bg-white">
      <table className="w-full text-sm">
        <thead className="bg-slate-50 text-xs text-slate-500">
          <tr>{cols.map((c) => <th key={c} scope="col" className={`whitespace-nowrap px-3 py-2 ${numeric(c, rows[0][c]) ? 'text-right' : 'text-left'}`}>{label(c)}</th>)}</tr>
        </thead>
        <tbody>
          {rows.map((r, i) => (
            <tr key={i} className="border-t border-slate-100">
              {cols.map((c) => <td key={c} className={`whitespace-nowrap px-3 py-1.5 ${numeric(c, r[c]) ? 'text-right tabular-nums' : ''}`}>{cell(c, r[c])}</td>)}
            </tr>
          ))}
        </tbody>
        {totals && (
          <tfoot className="border-t-2 border-slate-300 font-semibold">
            <tr>{cols.map((c) => <td key={c} className={`whitespace-nowrap px-3 py-2 ${numeric(c, totals[c]) ? 'text-right tabular-nums' : ''}`}>{c === 'period' ? 'Total' : cell(c, totals[c])}</td>)}</tr>
          </tfoot>
        )}
      </table>
    </div>
  )
}

/** Simple CSS bars (no charting dependency). Values are summed per label. */
export function Bars({ title, data, money = true }: { title: string; data: { label: string; value: number }[]; money?: boolean }) {
  const max = Math.max(...data.map((d) => d.value), 0)
  const top = data.reduce((a, b) => (b.value > a.value ? b : a), data[0] ?? { label: '', value: 0 })
  return (
    <figure className="mb-4 rounded-lg border border-slate-200 bg-white p-4" aria-label={`${title}. Highest: ${top.label}, ${money ? formatRs(top.value) : top.value}.`}>
      <figcaption className="mb-3 text-sm font-medium">{title}</figcaption>
      <div className="flex h-40 items-end gap-1 overflow-x-auto" aria-hidden>
        {data.map((d) => (
          <div key={d.label} className="flex h-full min-w-5 flex-1 flex-col items-center" title={`${d.label}: ${money ? formatRs(d.value) : d.value}`}>
            <div className="flex min-h-0 w-full flex-1 items-end"><div className={`w-full rounded-t ${d.label === top.label && d.value > 0 ? 'bg-slate-900' : 'bg-slate-400'}`} style={{ height: `${max ? Math.max((d.value / max) * 100, d.value ? 2 : 0) : 0}%` }} /></div>
            <span className="mt-1 text-[10px] text-slate-500">{d.label}</span>
          </div>
        ))}
      </div>
    </figure>
  )
}

function sumBy(rows: Row[], key: (r: Row) => string, value: string) {
  const m = new Map<string, number>()
  rows.forEach((r) => m.set(key(r), (m.get(key(r)) ?? 0) + Number(r[value] ?? 0)))
  return [...m].map(([label, value]) => ({ label, value }))
}

function SummaryChart({ rows }: { rows: Row[] }) {
  const data = sumBy(rows, (r) => String(r.period).slice(5) || String(r.period), 'total_billed').sort((a, b) => a.label.localeCompare(b.label))
  return <Bars title="Total billed per period" data={data} />
}

function HourChart({ rows }: { rows: Row[] }) {
  const sums = sumBy(rows, (r) => String(r.hour).padStart(2, '0'), 'total_billed')
  const data = Array.from({ length: 24 }, (_, h) => ({ label: String(h).padStart(2, '0'), value: sums.find((s) => s.label === String(h).padStart(2, '0'))?.value ?? 0 }))
  return <Bars title="Total billed by hour of day (all weekdays)" data={data} />
}

function PaymentTotals({ totals }: { totals: Record<string, unknown> }) {
  const byMethod = (totals.by_method ?? {}) as Record<string, string>
  const tiles: [string, unknown][] = [...Object.entries(byMethod).map(([m, v]) => [m === 'cash' ? 'Cash' : m === 'card' ? 'Card' : m, v] as [string, unknown]), ['Payments', totals.payments], ['Refunds', totals.refunds], ['Net collected', totals.net_collected]]
  return (
    <div className="mb-4 grid grid-cols-2 gap-3 sm:grid-cols-5">
      {tiles.map(([k, v]) => <div key={k} className="rounded-lg border border-slate-200 bg-white p-3"><p className="text-xs text-slate-500">{k}</p><p className="text-lg font-semibold">{formatRs(String(v ?? 0))}</p></div>)}
    </div>
  )
}
