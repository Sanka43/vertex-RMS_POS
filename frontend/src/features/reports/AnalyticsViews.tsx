import { useCallback } from 'react'
import { useNavigate } from 'react-router-dom'
import { api } from '../../shared/api'
import { formatRs } from '../../shared/format'
import { useLoad } from '../../shared/hooks'
import { Badge, Status } from '../../shared/ui'
import { DASHBOARD_BRANCH_KEY } from './reportsShared'

/** M14a analytics views (docs/m14-spec.md "a. UI"). Money arrives as decimal strings; Number() is used only to size bars and cells. */
export type Channel = 'pos' | 'qr' | 'online' | 'kiosk'
const CHANNELS: Channel[] = ['pos', 'qr', 'online', 'kiosk']
const CHANNEL_LABEL: Record<string, string> = { pos: 'POS', qr: 'QR', online: 'Online', kiosk: 'Kiosk' }
/** Fixed colour per channel, so filtering never repaints the others. */
const CHANNEL_COLOUR: Record<string, string> = { pos: 'bg-slate-700', qr: 'bg-sky-500', online: 'bg-amber-500', kiosk: 'bg-emerald-600' }
const DAYS = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun']

type ChannelRow = { channel: string; orders: number; gross: string; discounts: string; net: string; tax: string; avg_order_value: string | null; share_pct: string | null }
export type ChannelData = { rows: ChannelRow[]; totals: ChannelRow; series?: { date: string; channel: string; orders: number; net: string }[] }
type Cell = { weekday: number; hour: number; orders: number; net: string }
export type PeakData = { grid: Cell[]; top_hours: Cell[]; busiest_weekday: number | null; channel: string | null }
type Trend = { estimate: true; method: string; points: number; direction: 'up' | 'down' | 'flat' | null; slope_per_day: string | null; change_pct: string | null }
export type AovData = { granularity: string; series: { date: string; orders: number; net: string; avg_order_value: string | null }[]; estimate: { trend: Trend } }
type Anomaly = { date: string; value: string; expected: string; deviation_pct: string }
type Forecast = { estimate: true; method: string; days: { date: string; value: string | null; low: string | null; high: string | null; samples: number }[] }
type Estimates = { metric: string; trend: Trend; anomalies: { estimate: true; method: string; days: Anomaly[] }; forecast: Forecast }
export type CompareData = { rows: { rank: number; branch_id: string; name: string; orders: number; net: string; avg_order_value: string | null; discount_pct: string | null; void_pct: string | null; top_channel: string | null }[] }

const money = (v: string | null | undefined) => (v === null || v === undefined ? '—' : formatRs(v))
const pct = (v: string | null | undefined) => (v === null || v === undefined ? '—' : `${v}%`)
const shortDate = (d: string) => new Date(`${d}T00:00:00`).toLocaleDateString('en-LK', { day: 'numeric', month: 'short' })
const th = 'whitespace-nowrap px-3 py-2'
const td = 'whitespace-nowrap px-3 py-1.5'

export function EstimateBadge() {
  return <Badge tone="amber">Estimate</Badge>
}

export function EstimateNote({ method }: { method: string }) {
  return <p className="mt-1 text-xs text-slate-500"><span className="font-medium">How this is estimated:</span> {method}</p>
}

function trendText(t: Trend | undefined) {
  if (!t || t.direction === null) return 'Not enough days to show a trend (needs 7 days with sales).'
  if (t.direction === 'flat') return 'Holding steady.'
  const n = Math.abs(Number(t.change_pct ?? 0)).toLocaleString('en-LK', { maximumFractionDigits: 1 })
  return t.direction === 'up' ? `▲ Trending up about ${n}%.` : `▼ Trending down about ${n}%.`
}

function Table({ children }: { children: React.ReactNode }) {
  return <div className="mb-4 overflow-x-auto rounded-lg border border-slate-200 bg-white"><table className="w-full text-sm">{children}</table></div>
}

function Figure({ title, label, children, extra }: { title: string; label: string; children: React.ReactNode; extra?: React.ReactNode }) {
  return (
    <figure className="mb-4 rounded-lg border border-slate-200 bg-white p-4" aria-label={label}>
      <figcaption className="mb-3 flex flex-wrap items-center gap-2 text-sm font-medium">{title}{extra}</figcaption>
      {children}
    </figure>
  )
}

export function Legend() {
  return (
    <ul className="mb-2 flex flex-wrap gap-3 text-xs text-slate-600">
      {CHANNELS.map((c) => <li key={c} className="flex items-center gap-1"><span className={`inline-block h-2.5 w-2.5 rounded-sm ${CHANNEL_COLOUR[c]}`} />{CHANNEL_LABEL[c]}</li>)}
    </ul>
  )
}

/** By channel: stacked bar per day + table with share %. */
export function ChannelView({ data }: { data: ChannelData }) {
  const days = new Map<string, Record<string, number>>()
  for (const s of data.series ?? []) days.set(s.date, { ...(days.get(s.date) ?? {}), [s.channel]: Number(s.net) })
  const dates = [...days.keys()].sort()
  const max = Math.max(0, ...dates.map((d) => Object.values(days.get(d) ?? {}).reduce((a, b) => a + b, 0)))
  const top = [...data.rows].sort((a, b) => Number(b.net) - Number(a.net))[0]
  return (
    <>
      {dates.length > 0 && (
        <Figure title="Net sales per day by channel" label={`Net sales per day by channel. Most sales came through ${CHANNEL_LABEL[top?.channel ?? ''] ?? '—'}.`}>
          <Legend />
          <div className="flex h-40 items-end gap-1 overflow-x-auto" aria-hidden>
            {dates.map((d) => {
              const v = days.get(d) ?? {}
              const total = Object.values(v).reduce((a, b) => a + b, 0)
              return (
                <div key={d} className="flex h-full min-w-6 flex-1 flex-col items-center" title={`${shortDate(d)}: ${CHANNELS.filter((c) => v[c]).map((c) => `${CHANNEL_LABEL[c]} ${formatRs(v[c])}`).join(', ')}`}>
                  <div className="flex min-h-0 w-full flex-1 flex-col justify-end">
                    <div className="flex w-full flex-col-reverse overflow-hidden rounded-t" style={{ height: `${max ? (total / max) * 100 : 0}%` }}>
                      {CHANNELS.map((c) => (v[c] ? <div key={c} className={CHANNEL_COLOUR[c]} style={{ height: `${(v[c] / total) * 100}%` }} /> : null))}
                    </div>
                  </div>
                  <span className="mt-1 text-[10px] text-slate-500">{shortDate(d)}</span>
                </div>
              )
            })}
          </div>
        </Figure>
      )}
      <Table>
        <thead className="bg-slate-50 text-xs text-slate-500">
          <tr><th scope="col" className={`${th} text-left`}>Channel</th>{['Orders', 'Gross', 'Discounts', 'Net', 'Tax', 'Avg order', 'Share'].map((h) => <th key={h} scope="col" className={`${th} text-right`}>{h}</th>)}</tr>
        </thead>
        <tbody>
          {data.rows.map((r) => (
            <tr key={r.channel} className="border-t border-slate-100">
              <td className={td}><span className={`mr-2 inline-block h-2.5 w-2.5 rounded-sm ${CHANNEL_COLOUR[r.channel]}`} />{CHANNEL_LABEL[r.channel] ?? r.channel}</td>
              <td className={`${td} text-right tabular-nums`}>{r.orders}</td>
              <td className={`${td} text-right tabular-nums`}>{money(r.gross)}</td>
              <td className={`${td} text-right tabular-nums`}>{money(r.discounts)}</td>
              <td className={`${td} text-right tabular-nums`}>{money(r.net)}</td>
              <td className={`${td} text-right tabular-nums`}>{money(r.tax)}</td>
              <td className={`${td} text-right tabular-nums`}>{money(r.avg_order_value)}</td>
              <td className={`${td} text-right tabular-nums`}>{pct(r.share_pct)}</td>
            </tr>
          ))}
        </tbody>
        <tfoot className="border-t-2 border-slate-300 font-semibold">
          <tr>
            <td className={td}>Total</td>
            <td className={`${td} text-right tabular-nums`}>{data.totals.orders}</td>
            {[data.totals.gross, data.totals.discounts, data.totals.net, data.totals.tax, data.totals.avg_order_value].map((v, i) => <td key={i} className={`${td} text-right tabular-nums`}>{money(v)}</td>)}
            <td className={`${td} text-right tabular-nums`}>{pct(data.totals.share_pct)}</td>
          </tr>
        </tfoot>
      </Table>
    </>
  )
}

const HEAT = ['bg-slate-50', 'bg-sky-100', 'bg-sky-200', 'bg-sky-400', 'bg-sky-600', 'bg-sky-800']
const hourLabel = (h: number) => `${String(h).padStart(2, '0')}:00`

/** Peak hours: weekday × hour heat grid (one hue) and the top 5 hours. */
export function PeakView({ data }: { data: PeakData }) {
  const max = Math.max(0, ...data.grid.map((c) => c.orders))
  const at = (w: number, h: number) => data.grid.find((c) => c.weekday === w && c.hour === h)
  const best = data.top_hours[0]
  return (
    <>
      <Figure title="Orders by weekday and hour" label={best ? `Orders by weekday and hour. Busiest: ${DAYS[best.weekday]} ${hourLabel(best.hour)}, ${best.orders} orders.` : 'Orders by weekday and hour. No orders.'}>
        <div className="overflow-x-auto">
          <table className="border-separate border-spacing-0.5 text-[10px]">
            <thead><tr><th />{Array.from({ length: 24 }, (_, h) => <th key={h} scope="col" className="w-6 font-normal text-slate-500">{String(h).padStart(2, '0')}</th>)}</tr></thead>
            <tbody>
              {DAYS.map((d, w) => (
                <tr key={d}>
                  <th scope="row" className="pr-1 text-left font-normal text-slate-600">{d}</th>
                  {Array.from({ length: 24 }, (_, h) => {
                    const c = at(w, h)
                    const n = c?.orders ?? 0
                    const shade = n && max ? HEAT[Math.max(1, Math.ceil((n / max) * (HEAT.length - 1)))] : HEAT[0]
                    return <td key={h} className={`h-6 w-6 rounded-sm ${shade}`} title={`${d} ${hourLabel(h)}: ${n} orders, ${formatRs(c?.net ?? '0')}`}><span className="sr-only">{`${d} ${hourLabel(h)}: ${n} orders`}</span></td>
                  })}
                </tr>
              ))}
            </tbody>
          </table>
        </div>
        <p className="mt-2 text-xs text-slate-500">Darker = more orders. {data.busiest_weekday !== null ? `Busiest weekday: ${DAYS[data.busiest_weekday]}.` : ''}</p>
      </Figure>
      <h2 className="mb-2 text-sm font-medium">Top 5 hours</h2>
      {data.top_hours.length === 0 ? <p className="text-sm text-slate-500">No sales in this range.</p> : (
        <Table>
          <thead className="bg-slate-50 text-xs text-slate-500"><tr><th scope="col" className={`${th} text-left`}>When</th><th scope="col" className={`${th} text-right`}>Orders</th><th scope="col" className={`${th} text-right`}>Net</th></tr></thead>
          <tbody>{data.top_hours.map((c) => <tr key={`${c.weekday}-${c.hour}`} className="border-t border-slate-100"><td className={td}>{DAYS[c.weekday]} {hourLabel(c.hour)}</td><td className={`${td} text-right tabular-nums`}>{c.orders}</td><td className={`${td} text-right tabular-nums`}>{money(c.net)}</td></tr>)}</tbody>
        </Table>
      )}
    </>
  )
}

/** AOV trend: line (SVG) with anomaly days marked, Estimate badge with trend text. */
export function AovView({ data, query }: { data: AovData; query: Record<string, string | string[] | undefined> }) {
  const est = useLoad(useCallback(() => api<Estimates>('/reports/estimates', { query: { ...query, granularity: undefined, metric: 'aov' } }), [query]))
  const anomalies = new Set(data.granularity === 'day' ? (est.data?.anomalies.days ?? []).map((a) => a.date) : [])
  const pts = data.series.map((s, i) => ({ ...s, i, v: s.avg_order_value === null ? null : Number(s.avg_order_value) }))
  const vals = pts.flatMap((p) => (p.v === null ? [] : [p.v]))
  const max = Math.max(0, ...vals)
  const W = 600, H = 160, n = Math.max(pts.length - 1, 1)
  const x = (i: number) => (i / n) * (W - 20) + 10
  const y = (v: number) => H - 10 - (max ? (v / max) * (H - 30) : 0)
  // Break the line on days without sales (null), never draw them as 0.
  const segments: string[] = []
  let cur = ''
  for (const p of pts) { if (p.v === null) { if (cur) segments.push(cur); cur = '' } else cur += `${cur ? 'L' : 'M'}${x(p.i).toFixed(1)},${y(p.v).toFixed(1)}` }
  if (cur) segments.push(cur)
  const trend = data.estimate?.trend
  return (
    <>
      <Figure title="Average order value" label={`Average order value over time. ${trendText(trend)} Estimate.`} extra={<><EstimateBadge /><span className="font-normal text-slate-600">{trendText(trend)}</span></>}>
        {vals.length === 0 ? <p className="text-sm text-slate-500">No sales in this range.</p> : (
          <svg viewBox={`0 0 ${W} ${H}`} className="h-40 w-full" aria-hidden preserveAspectRatio="none">
            <line x1="10" x2={W - 10} y1={H - 10} y2={H - 10} className="stroke-slate-200" />
            {segments.map((d, i) => <path key={i} d={d} fill="none" className="stroke-slate-800" strokeWidth="2" vectorEffect="non-scaling-stroke" />)}
            {pts.map((p) => p.v !== null && <circle key={p.i} cx={x(p.i)} cy={y(p.v)} r={anomalies.has(p.date) ? 5 : 2.5} className={anomalies.has(p.date) ? 'fill-amber-500' : 'fill-slate-800'}><title>{`${shortDate(p.date)}: ${formatRs(p.v)}${anomalies.has(p.date) ? ' (unusual)' : ''}`}</title></circle>)}
          </svg>
        )}
        {trend && <EstimateNote method={trend.method} />}
        {anomalies.size > 0 && <p className="mt-1 text-xs text-amber-800">● Unusual days (estimate): {[...anomalies].map(shortDate).join(', ')}</p>}
      </Figure>
      <EstimatesCard est={est.data} loading={est.loading} error={est.error} />
      <Table>
        <thead className="bg-slate-50 text-xs text-slate-500"><tr><th scope="col" className={`${th} text-left`}>{data.granularity === 'week' ? 'Week of' : data.granularity === 'month' ? 'Month' : 'Date'}</th><th scope="col" className={`${th} text-right`}>Orders</th><th scope="col" className={`${th} text-right`}>Net</th><th scope="col" className={`${th} text-right`}>Avg order</th></tr></thead>
        <tbody>{data.series.map((s) => <tr key={s.date} className="border-t border-slate-100"><td className={td}>{s.date}</td><td className={`${td} text-right tabular-nums`}>{s.orders}</td><td className={`${td} text-right tabular-nums`}>{money(s.net)}</td><td className={`${td} text-right tabular-nums`}>{money(s.avg_order_value)}</td></tr>)}</tbody>
      </Table>
    </>
  )
}

function EstimatesCard({ est, loading, error }: { est: Estimates | null; loading: boolean; error: string | null }) {
  if (!est) return <Status loading={loading} error={error} />
  return (
    <section className="mb-4 rounded-lg border border-amber-200 bg-amber-50/40 p-4" aria-label="Estimates for average order value">
      <h2 className="mb-2 flex items-center gap-2 text-sm font-medium">Next 7 days, average order value <EstimateBadge /></h2>
      <ForecastStrip forecast={est.forecast} />
      {est.anomalies.days.length > 0 && (
        <ul className="mt-2 text-xs text-slate-700">
          {est.anomalies.days.map((a) => <li key={a.date}>{shortDate(a.date)}: {formatRs(a.value)}, expected about {formatRs(a.expected)} ({Number(a.deviation_pct) > 0 ? '▲' : '▼'} {Math.abs(Number(a.deviation_pct))}%)</li>)}
        </ul>
      )}
      <EstimateNote method={est.anomalies.method} />
    </section>
  )
}

export function ForecastStrip({ forecast }: { forecast: Forecast }) {
  return (
    <>
      <ol className="grid grid-cols-2 gap-2 sm:grid-cols-7">
        {forecast.days.map((d) => (
          <li key={d.date} className="rounded border border-slate-200 bg-white p-2 text-xs">
            <p className="text-slate-500">{new Date(`${d.date}T00:00:00`).toLocaleDateString('en-LK', { weekday: 'short', day: 'numeric', month: 'short' })}</p>
            <p className="font-semibold tabular-nums">{d.value === null ? '—' : formatRs(d.value)}</p>
            <p className="text-slate-500">{d.value === null ? `Not enough data (${d.samples})` : `${formatRs(d.low ?? '0')}–${formatRs(d.high ?? '0')}`}</p>
          </li>
        ))}
      </ol>
      <EstimateNote method={forecast.method} />
    </>
  )
}

/** Branches: ranked table with inline net bars; a row opens that branch's dashboard. */
export function BranchesView({ data }: { data: CompareData }) {
  const nav = useNavigate()
  const max = Math.max(0, ...data.rows.map((r) => Number(r.net)))
  const open = (id: string) => { localStorage.setItem(DASHBOARD_BRANCH_KEY, id); nav('/admin/dashboard') }
  return (
    <Table>
      <thead className="bg-slate-50 text-xs text-slate-500">
        <tr><th scope="col" className={`${th} text-right`}>#</th><th scope="col" className={`${th} text-left`}>Branch</th><th scope="col" className={`${th} text-left`}>Net</th>{['Orders', 'Avg order', 'Discount', 'Voids', 'Top channel'].map((h) => <th key={h} scope="col" className={`${th} text-right`}>{h}</th>)}</tr>
      </thead>
      <tbody>
        {data.rows.map((r) => (
          <tr key={r.branch_id} className="cursor-pointer border-t border-slate-100 hover:bg-slate-50" onClick={() => open(r.branch_id)}>
            <td className={`${td} text-right tabular-nums`}>{r.rank}</td>
            <td className={td}><button type="button" className="underline-offset-2 hover:underline" onClick={(e) => { e.stopPropagation(); open(r.branch_id) }}>{r.name}</button></td>
            <td className={`${td} min-w-48`}>
              <div className="flex items-center gap-2"><div className="h-2 flex-1 rounded bg-slate-100"><div className="h-2 rounded bg-slate-800" style={{ width: `${max ? (Number(r.net) / max) * 100 : 0}%` }} /></div><span className="tabular-nums">{money(r.net)}</span></div>
            </td>
            <td className={`${td} text-right tabular-nums`}>{r.orders}</td>
            <td className={`${td} text-right tabular-nums`}>{money(r.avg_order_value)}</td>
            <td className={`${td} text-right tabular-nums`}>{pct(r.discount_pct)}</td>
            <td className={`${td} text-right tabular-nums`}>{pct(r.void_pct)}</td>
            <td className={`${td} text-right`}>{r.top_channel ? CHANNEL_LABEL[r.top_channel] : '—'}</td>
          </tr>
        ))}
      </tbody>
    </Table>
  )
}

type Period = { net: string; orders: number; avg_order_value: string | null; by_channel: { channel: string; orders: number; net: string }[]; by_branch: { branch_id: string; name: string; business_date: string; orders: number; net: string; avg_order_value: string | null }[] }
type Consolidated = { today: Period; yesterday: Period; last_week: Period; open_orders: number; low_stock_count: number | null }

/** ▲▼ with words; compares two decimal strings for direction only. */
function Versus({ now, then, against, isMoney = true }: { now: string | number | null; then: string | number | null; against: string; isMoney?: boolean }) {
  if (now === null || then === null || Number(then) === 0) return <p className="text-xs text-slate-500">No sales {against} to compare</p>
  const diff = ((Number(now) - Number(then)) / Number(then)) * 100
  if (Math.abs(diff) < 0.05) return <p className="text-xs text-slate-500">Same as {against}</p>
  const p = Math.abs(diff).toLocaleString('en-LK', { maximumFractionDigits: 1 })
  return <p className={`text-xs ${diff > 0 ? 'text-emerald-700' : 'text-red-700'}`}>{diff > 0 ? '▲' : '▼'} {p}% {diff > 0 ? 'up' : 'down'} on {against} ({isMoney ? formatRs(then) : then})</p>
}

/** Consolidated dashboard (all branches in scope): needs reports.compare + dashboard.view. */
export function ConsolidatedPanel() {
  const dash = useLoad(useCallback(() => api<Consolidated>('/dashboard/consolidated'), []))
  const fc = useLoad(useCallback(() => api<Estimates>('/reports/estimates', { query: { metric: 'net', from: daysAgo(55), to: daysAgo(0) } }), []))
  const d = dash.data
  return (
    <section className="mt-8" aria-labelledby="all-branches">
      <h2 id="all-branches" className="mb-3 text-lg font-semibold tracking-tight">All branches</h2>
      {!d && <Status loading={dash.loading} error={dash.error} onRetry={dash.reload} />}
      {d && (
        <>
          <div className="mb-4 grid gap-3 sm:grid-cols-4">
            <Kpi label="Net sales today" value={formatRs(d.today.net)}><Versus now={d.today.net} then={d.yesterday.net} against="yesterday" /></Kpi>
            <Kpi label="Paid orders today" value={String(d.today.orders)}><Versus now={d.today.orders} then={d.yesterday.orders} against="yesterday" isMoney={false} /></Kpi>
            <Kpi label="Average order" value={money(d.today.avg_order_value)}><Versus now={d.today.avg_order_value} then={d.yesterday.avg_order_value} against="yesterday" /></Kpi>
            <Kpi label="Open orders now" value={String(d.open_orders)}>{d.low_stock_count !== null && <p className="text-xs text-slate-500">{d.low_stock_count} low-stock item{d.low_stock_count === 1 ? "" : "s"}</p>}</Kpi>
          </div>
          {d.today.orders === 0 && <p className="mb-4 rounded-md border border-dashed border-slate-300 p-4 text-center text-sm text-slate-500">No sales today yet.</p>}
          <div className="mb-4 grid gap-4 lg:grid-cols-2">
            <section className="rounded-lg border border-slate-200 bg-white p-4" aria-label="Net sales by channel today">
              <h3 className="mb-2 text-sm font-medium">By channel today</h3>
              <ChannelSplit rows={d.today.by_channel} />
            </section>
            <section className="rounded-lg border border-slate-200 bg-white p-4">
              <h3 className="mb-2 text-sm font-medium">By branch</h3>
              <div className="overflow-x-auto">
                <table className="w-full text-sm">
                  <thead className="text-xs text-slate-500"><tr><th scope="col" className="py-1 text-left">Branch</th><th scope="col" className="py-1 text-right">Today</th><th scope="col" className="py-1 text-right">Yesterday</th><th scope="col" className="py-1 text-right">Same day last week</th></tr></thead>
                  <tbody>
                    {d.today.by_branch.map((b) => (
                      <tr key={b.branch_id} className="border-t border-slate-100">
                        <td className="py-1.5">{b.name}</td>
                        <td className="py-1.5 text-right tabular-nums">{formatRs(b.net)} <span className="text-xs text-slate-500">({b.orders})</span></td>
                        <td className="py-1.5 text-right tabular-nums">{formatRs(d.yesterday.by_branch.find((x) => x.branch_id === b.branch_id)?.net ?? '0')}</td>
                        <td className="py-1.5 text-right tabular-nums">{formatRs(d.last_week.by_branch.find((x) => x.branch_id === b.branch_id)?.net ?? '0')}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            </section>
          </div>
        </>
      )}
      <section className="rounded-lg border border-amber-200 bg-amber-50/40 p-4" aria-label="Seven day net sales forecast, estimate">
        <h3 className="mb-2 flex items-center gap-2 text-sm font-medium">Next 7 days, net sales <EstimateBadge /></h3>
        {fc.data ? <ForecastStrip forecast={fc.data.forecast} /> : <Status loading={fc.loading} error={fc.error} onRetry={fc.reload} />}
      </section>
    </section>
  )
}

const daysAgo = (n: number) => { const t = new Date(); t.setDate(t.getDate() - n); return `${t.getFullYear()}-${String(t.getMonth() + 1).padStart(2, '0')}-${String(t.getDate()).padStart(2, '0')}` }

function Kpi({ label, value, children }: { label: string; value: string; children?: React.ReactNode }) {
  return <div className="rounded-lg border border-slate-200 bg-white p-4"><p className="text-xs text-slate-500">{label}</p><p className="mt-1 text-2xl font-semibold">{value}</p>{children}</div>
}

function ChannelSplit({ rows }: { rows: { channel: string; orders: number; net: string }[] }) {
  const total = rows.reduce((a, r) => a + Number(r.net), 0)
  return (
    <>
      <div className="mb-2 flex h-3 overflow-hidden rounded bg-slate-100" aria-hidden>
        {rows.map((r) => (Number(r.net) > 0 ? <div key={r.channel} className={CHANNEL_COLOUR[r.channel]} style={{ width: `${(Number(r.net) / total) * 100}%` }} /> : null))}
      </div>
      <ul className="grid grid-cols-2 gap-1 text-sm">
        {rows.map((r) => <li key={r.channel} className="flex items-center gap-2"><span className={`inline-block h-2.5 w-2.5 rounded-sm ${CHANNEL_COLOUR[r.channel]}`} />{CHANNEL_LABEL[r.channel]}: <span className="tabular-nums">{formatRs(r.net)}</span> <span className="text-xs text-slate-500">({r.orders})</span></li>)}
      </ul>
    </>
  )
}
