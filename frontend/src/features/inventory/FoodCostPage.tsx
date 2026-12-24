import { useCallback } from 'react'
import { Link } from 'react-router'
import { api } from '../../shared/api'
import { formatRs } from '../../shared/format'
import { useLoad } from '../../shared/hooks'
import { Field, PageHeader, Select, Status } from '../../shared/ui'
import { useInventoryBranch } from './inventoryShared'
import { pct, type PriceRow } from './recipeTypes'

type Row = { recipe_id: string; menu_item_id: string; menu_item_name: string; item_variant_id: string | null; variant_name: string | null; version: number; cost_per_portion: string; prices: PriceRow[]; missing_costs: string[] }

/** Food cost report per branch (GET /branches/{b}/food-cost, m11-spec §b): every menu item with an active recipe, in this branch's prices. */
export default function FoodCostPage() {
  const { branches, branchId, setBranchId } = useInventoryBranch()
  const list = useLoad(useCallback(() => (branchId ? api<Row[]>(`/branches/${branchId}/food-cost`) : Promise.resolve([])), [branchId]))

  if (!branches.length) return <><PageHeader title="Food cost" /><p className="text-slate-500">You have no branch with inventory access.</p></>
  return (
    <>
      <PageHeader title="Food cost" />
      {branches.length > 1 && <div className="mb-4 w-48"><Field label="Branch"><Select value={branchId} onChange={(e) => setBranchId(e.target.value)}>{branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</Select></Field></div>}
      <Status loading={list.loading} error={list.error} onRetry={list.reload} />
      {!list.loading && !list.error && list.data?.length === 0 && <p className="text-slate-500">No menu item has an active recipe yet. Add one on the menu item’s page.</p>}
      {!!list.data?.length && (
        <div className="overflow-x-auto rounded-lg border border-slate-200 bg-white">
          <table className="w-full text-left text-sm">
            <thead className="bg-slate-50 text-slate-600">
              <tr><th className="p-3">Menu item</th><th className="p-3">Size</th><th className="p-3 text-right">Cost / portion</th><th className="p-3 text-right">Price</th><th className="p-3 text-right">Gross profit</th><th className="p-3 text-right">Food cost</th><th className="p-3 text-right">Margin</th></tr>
            </thead>
            <tbody>
              {list.data.flatMap((r) => (r.prices.length ? r.prices : [null]).map((p, i) => (
                <tr key={r.recipe_id + (p?.item_variant_id ?? '')} className="border-t border-slate-100">
                  <td className="p-3">{i === 0 && <><Link className="font-medium underline" to={`/admin/menu/items/${r.menu_item_id}`}>{r.menu_item_name}</Link>
                    <span className="block text-xs text-slate-500">recipe v{r.version}{r.variant_name ? ` · ${r.variant_name} only` : ''}</span>
                    {!!r.missing_costs.length && <span className="block text-xs text-amber-700">No cost for {r.missing_costs.join(', ')}</span>}</>}</td>
                  <td className="p-3">{p?.variant_name ?? '—'}</td>
                  <td className="p-3 text-right tabular-nums">{formatRs(r.cost_per_portion)}</td>
                  <td className="p-3 text-right tabular-nums">{p ? formatRs(p.price) : '—'}</td>
                  <td className="p-3 text-right tabular-nums">{p ? formatRs(p.gross_profit) : '—'}</td>
                  <td className="p-3 text-right tabular-nums">{p ? pct(p.food_cost_percent) : '—'}</td>
                  <td className="p-3 text-right tabular-nums">{p ? pct(p.gross_margin_percent) : '—'}</td>
                </tr>
              )))}
            </tbody>
          </table>
        </div>
      )}
      <p className="mt-3 text-xs text-slate-500">Costs use each stock item’s standard cost. Prices are this branch’s price (or the base price), before any tax is taken out.</p>
    </>
  )
}
