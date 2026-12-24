import { useCallback } from 'react'
import { api } from '../../shared/api'
import { useLoad } from '../../shared/hooks'
import { formatRs } from '../../shared/format'
import { Status } from '../../shared/ui'
import type { CostHistory } from './purchasingShared'

/** Purchase cost history for one stock item in a branch (m11-spec §c): last, lowest and weighted average per supplier, per base unit. */
export function PurchaseCostPanel({ branchId, itemId, unit }: { branchId: string; itemId: string; unit: string | null }) {
  const h = useLoad(useCallback(() => api<CostHistory>(`/inventory/items/${itemId}/purchase-costs`, { query: { branch_id: branchId } }), [branchId, itemId]))
  return (
    <section className="mb-4 rounded-lg border border-slate-200 p-3">
      <h3 className="mb-2 font-semibold">Purchase costs{unit && <span className="font-normal text-slate-500"> per {unit}</span>}</h3>
      <Status loading={h.loading} error={h.error} onRetry={h.reload} />
      {h.data && (!h.data.suppliers.length ? <p className="text-sm text-slate-500">Not bought through a purchase order in this branch yet.</p> : (
        <table className="w-full text-left text-sm">
          <thead className="text-slate-600"><tr><th className="p-1">Supplier</th><th className="p-1 text-right">Last</th><th className="p-1 text-right">Lowest</th><th className="p-1 text-right">Average</th><th className="p-1 text-right">Receipts</th></tr></thead>
          <tbody>
            {h.data.suppliers.map((s, i) => (
              <tr key={s.supplier_id} className="border-t border-slate-100">
                <td className="p-1">{s.supplier_name}{i === 0 && h.data!.suppliers.length > 1 && <span className="ml-1 text-xs text-emerald-700">cheapest last</span>}</td>
                <td className="p-1 text-right tabular-nums">{formatRs(s.last_unit_cost)}</td><td className="p-1 text-right tabular-nums">{formatRs(s.min_unit_cost)}</td>
                <td className="p-1 text-right tabular-nums">{formatRs(s.avg_unit_cost)}</td><td className="p-1 text-right">{s.receipts}</td>
              </tr>
            ))}
          </tbody>
        </table>
      ))}
      {h.data?.standard_cost != null && <p className="mt-2 text-xs text-slate-500">Standard cost now: {formatRs(h.data.standard_cost)} (set from the last receipt).</p>}
    </section>
  )
}
