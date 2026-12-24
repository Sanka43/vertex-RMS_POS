import { useCallback, useState, type FormEvent } from 'react'
import { api } from '../../shared/api'
import { formatRs } from '../../shared/format'
import { useLoad } from '../../shared/hooks'
import { Badge, Button, Field, Input, PageHeader, Select, Status } from '../../shared/ui'
import { locQuery, MOVEMENT_LABELS, qty, useInventoryBranch, useLocationPick } from './inventoryShared'
import { LocationSelect } from './LocationSelect'
import type { ExpiringRow, MovementReport, UsageReport } from './stockFlowShared'

type Tab = 'expiring' | 'usage' | 'movement'
const TABS: Record<Tab, string> = { expiring: 'Expiring batches', usage: 'Usage variance', movement: 'Stock movement' }
const money = (v: string | null) => (v === null ? '—' : formatRs(v))

/** Stock reports (m11-spec slice d): expiring batches (days), theoretical vs actual usage and movement summary (from/to), per store. */
export default function StockReportsPage() {
  const { branches, branchId, setBranchId } = useInventoryBranch()
  const { locations, locationId, setLocationId } = useLocationPick(branchId)
  const [tab, setTab] = useState<Tab>('expiring')
  if (!branches.length) return <><PageHeader title="Stock reports" /><p className="text-slate-500">You have no branch with inventory access.</p></>
  return (
    <>
      <PageHeader title="Stock reports" />
      <div className="mb-4 flex flex-wrap items-end gap-3">
        {branches.length > 1 && <div className="w-48"><Field label="Branch"><Select value={branchId} onChange={(e) => setBranchId(e.target.value)}>{branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</Select></Field></div>}
        <LocationSelect locations={locations} value={locationId} onChange={setLocationId} />
      </div>
      <div role="tablist" aria-label="Report" className="mb-4 flex gap-1 border-b border-slate-200">
        {(Object.keys(TABS) as Tab[]).map((t) => (
          <button key={t} type="button" role="tab" aria-selected={tab === t} onClick={() => setTab(t)}
            className={`-mb-px border-b-2 px-3 py-2 text-sm ${tab === t ? 'border-slate-900 font-medium' : 'border-transparent text-slate-600 hover:text-slate-900'}`}>{TABS[t]}</button>
        ))}
      </div>
      {tab === 'expiring' && <Expiring branchId={branchId} locationId={locationId} />}
      {tab === 'usage' && <Ranged kind="usage" branchId={branchId} locationId={locationId} />}
      {tab === 'movement' && <Ranged kind="movement" branchId={branchId} locationId={locationId} />}
    </>
  )
}

function Expiring({ branchId, locationId }: { branchId: string; locationId: string }) {
  const [days, setDays] = useState('30')
  const [applied, setApplied] = useState(30)
  const r = useLoad(useCallback(() => api<ExpiringRow[]>(`/branches/${branchId}/stock/expiring`, { query: { days: applied, ...locQuery(locationId) } }), [branchId, locationId, applied]))
  const apply = (e: FormEvent) => { e.preventDefault(); const n = Math.min(365, Math.max(0, Math.floor(Number(days) || 0))); setDays(String(n)); setApplied(n) }
  return (
    <>
      <form className="mb-3 flex items-end gap-2" onSubmit={apply}>
        <div className="w-40"><Field label="Expiring within (days)"><Input type="number" min={0} max={365} value={days} onChange={(e) => setDays(e.target.value)} /></Field></div>
        <Button type="submit" variant="secondary">Show</Button>
      </form>
      <p className="mb-3 text-xs text-slate-500">Remaining quantities are estimates: stock on hand is assumed to come from the newest deliveries.</p>
      <Status loading={r.loading} error={r.error} empty={!r.loading && r.data?.length === 0} onRetry={r.reload} />
      {!!r.data?.length && (
        <div className="overflow-x-auto rounded-lg border border-slate-200 bg-white">
          <table className="w-full text-left text-sm">
            <thead className="bg-slate-50 text-slate-600"><tr><th className="p-3">Item</th><th className="p-3">Batch</th><th className="p-3">Receipt</th><th className="p-3">Expires</th><th className="p-3 text-right">Received</th><th className="p-3 text-right">Est. remaining</th></tr></thead>
            <tbody>
              {r.data.map((x) => (
                <tr key={x.goods_receipt_item_id} className="border-t border-slate-100">
                  <td className="p-3 font-medium">{x.name}</td><td className="p-3">{x.batch_number ?? '—'}</td><td className="p-3">{x.receipt_number}</td>
                  <td className="p-3">{x.expiry_date} {x.expired ? <Badge tone="red">Expired</Badge> : <span className="text-xs text-slate-500">({x.days_left} {x.days_left === 1 ? 'day' : 'days'})</span>}</td>
                  <td className="p-3 text-right tabular-nums">{qty(x.received_base_quantity)} {x.unit}</td>
                  <td className="p-3 text-right tabular-nums">{qty(x.estimated_remaining)} {x.unit}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </>
  )
}

const monthStart = () => { const d = new Date(); return new Date(d.getFullYear(), d.getMonth(), 1).toLocaleDateString('en-CA') }

function Ranged({ kind, branchId, locationId }: { kind: 'usage' | 'movement'; branchId: string; locationId: string }) {
  const [from, setFrom] = useState(monthStart)
  const [to, setTo] = useState(() => new Date().toLocaleDateString('en-CA'))
  const [range, setRange] = useState({ from, to })
  const path = kind === 'usage' ? 'usage-variance' : 'movement-report'
  const r = useLoad(useCallback(() => api<UsageReport | MovementReport>(`/branches/${branchId}/stock/${path}`, { query: { ...range, ...locQuery(locationId) } }), [branchId, locationId, range, path]))
  return (
    <>
      <form className="mb-3 flex flex-wrap items-end gap-2" onSubmit={(e) => { e.preventDefault(); setRange({ from, to }) }}>
        <div className="w-44"><Field label="From"><Input type="date" value={from} max={to} onChange={(e) => setFrom(e.target.value)} required /></Field></div>
        <div className="w-44"><Field label="To"><Input type="date" value={to} min={from} onChange={(e) => setTo(e.target.value)} required /></Field></div>
        <Button type="submit" variant="secondary">Show</Button>
      </form>
      <Status loading={r.loading} error={r.error} empty={!r.loading && r.data?.rows.length === 0} onRetry={r.reload} />
      {r.data && !!r.data.rows.length && (kind === 'usage' ? <UsageTable data={r.data as UsageReport} /> : <MovementTable data={r.data as MovementReport} />)}
    </>
  )
}

function UsageTable({ data }: { data: UsageReport }) {
  return (
    <>
      <p className="mb-3 text-xs text-slate-500">{data.from} to {data.to}. Expected use = sales (less restocked refunds) and production. Actual adds wastage, count differences and manual adjustments. Values use today’s cost.</p>
      <div className="overflow-x-auto rounded-lg border border-slate-200 bg-white">
        <table className="w-full text-left text-sm">
          <thead className="bg-slate-50 text-slate-600"><tr><th className="p-3">Item</th><th className="p-3 text-right">Expected</th><th className="p-3 text-right">Wastage</th><th className="p-3 text-right">Count diff.</th><th className="p-3 text-right">Adjusted</th><th className="p-3 text-right">Actual</th><th className="p-3 text-right">Variance</th><th className="p-3 text-right">Variance value</th></tr></thead>
          <tbody>
            {data.rows.map((x) => (
              <tr key={x.inventory_item_id} className="border-t border-slate-100">
                <td className="p-3 font-medium">{x.name} <span className="block text-xs font-normal text-slate-500">{x.item_code}</span></td>
                <td className="p-3 text-right tabular-nums">{qty(x.theoretical_quantity)} {x.unit}</td><td className="p-3 text-right tabular-nums">{qty(x.wastage_quantity)}</td>
                <td className="p-3 text-right tabular-nums">{qty(x.count_variance_quantity)}</td><td className="p-3 text-right tabular-nums">{qty(x.adjustment_quantity)}</td>
                <td className="p-3 text-right tabular-nums">{qty(x.actual_quantity)} {x.unit}</td>
                <td className="p-3 text-right tabular-nums">{qty(x.variance_quantity)}{x.variance_percent !== null && <span className="block text-xs text-slate-500">{Number(x.variance_percent)}%</span>}</td>
                <td className="p-3 text-right tabular-nums">{money(x.variance_value)}</td>
              </tr>
            ))}
          </tbody>
          <tfoot className="border-t border-slate-200 font-semibold"><tr><td className="p-3" colSpan={5}>Totals: expected {formatRs(data.totals.theoretical_value)} · actual {formatRs(data.totals.actual_value)}</td><td className="p-3" colSpan={2} /><td className="p-3 text-right tabular-nums">{formatRs(data.totals.variance_value)}</td></tr></tfoot>
        </table>
      </div>
    </>
  )
}

function MovementTable({ data }: { data: MovementReport }) {
  return (
    <>
      <p className="mb-3 text-xs text-slate-500">{data.from} to {data.to}. Closing value uses today’s cost.</p>
      <div className="overflow-x-auto rounded-lg border border-slate-200 bg-white">
        <table className="w-full text-left text-sm">
          <thead className="bg-slate-50 text-slate-600"><tr><th className="p-3">Item</th><th className="p-3 text-right">Opening</th><th className="p-3 text-right">In</th><th className="p-3 text-right">Out</th><th className="p-3 text-right">Closing</th><th className="p-3">By type</th><th className="p-3 text-right">Closing value</th></tr></thead>
          <tbody>
            {data.rows.map((x) => (
              <tr key={x.inventory_item_id} className="border-t border-slate-100">
                <td className="p-3 font-medium">{x.name} <span className="block text-xs font-normal text-slate-500">{x.item_code}</span></td>
                <td className="p-3 text-right tabular-nums">{qty(x.opening)}</td><td className="p-3 text-right tabular-nums text-emerald-700">{qty(x.in)}</td>
                <td className="p-3 text-right tabular-nums text-red-700">{qty(x.out)}</td><td className="p-3 text-right tabular-nums">{qty(x.closing)} {x.unit}</td>
                <td className="p-3 text-xs text-slate-600">{Object.entries(x.by_type).map(([t, v]) => `${MOVEMENT_LABELS[t] ?? t}: ${Number(v.in) ? `+${qty(v.in)}` : ''}${Number(v.out) ? ` −${qty(v.out)}` : ''}`).join(' · ')}</td>
                <td className="p-3 text-right tabular-nums">{money(x.closing_value)}</td>
              </tr>
            ))}
          </tbody>
          <tfoot className="border-t border-slate-200 font-semibold"><tr><td className="p-3" colSpan={6}>Total closing value</td><td className="p-3 text-right tabular-nums">{formatRs(data.totals.closing_value)}</td></tr></tfoot>
        </table>
      </div>
    </>
  )
}
