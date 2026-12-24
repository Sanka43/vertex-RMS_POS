import { useCallback } from 'react'
import { api } from '../../shared/api'
import { useLoad } from '../../shared/hooks'
import { Field, PageHeader, Select, Status } from '../../shared/ui'
import { ITEM_TYPES, locQuery, qty, useInventoryBranch, useLocationPick, type StockItem } from './inventoryShared'
import { LocationSelect } from './LocationSelect'

type Suggestion = StockItem & { suggested_quantity: string }

/** Reorder suggestions (m11-spec §a): items at/below their low-stock level and how much to order, in the base unit. */
export default function ReorderPage() {
  const { branches, branchId, setBranchId } = useInventoryBranch()
  const { locations, locationId, setLocationId } = useLocationPick(branchId)
  const list = useLoad(useCallback(() => (branchId ? api<Suggestion[]>(`/branches/${branchId}/stock/reorder-suggestions`, { query: locQuery(locationId) }) : Promise.resolve([])), [branchId, locationId]))

  if (!branches.length) return <><PageHeader title="Reorder suggestions" /><p className="text-slate-500">You have no branch with inventory access.</p></>

  return (
    <>
      <PageHeader title="Reorder suggestions" />
      <div className="mb-4 flex flex-wrap items-end gap-3">
        {branches.length > 1 && (
          <div className="w-48"><Field label="Branch"><Select value={branchId} onChange={(e) => setBranchId(e.target.value)}>{branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</Select></Field></div>
        )}
        <LocationSelect locations={locations} value={locationId} onChange={setLocationId} />
      </div>
      <Status loading={list.loading} error={list.error} onRetry={list.reload} />
      {!list.loading && !list.error && list.data?.length === 0 && <p className="text-slate-500">Nothing to reorder: every item is above its low-stock level.</p>}
      {!!list.data?.length && (
        <div className="overflow-x-auto rounded-lg border border-slate-200 bg-white">
          <table className="w-full text-left text-sm">
            <thead className="bg-slate-50 text-slate-600">
              <tr><th className="p-3">Item</th><th className="p-3 text-right">On hand</th><th className="p-3 text-right">Low at</th><th className="p-3 text-right">Suggested order</th></tr>
            </thead>
            <tbody>
              {list.data.map((i) => (
                <tr key={i.id} className="border-t border-slate-100">
                  <td className="p-3 font-medium">{i.name}<span className="block text-xs font-normal text-slate-500">{i.item_code}{i.item_type && ` · ${ITEM_TYPES[i.item_type]}`}</span></td>
                  <td className={`p-3 text-right tabular-nums ${Number(i.on_hand) < 0 ? 'text-red-700' : ''}`}>{qty(i.on_hand)} {i.unit}</td>
                  <td className="p-3 text-right tabular-nums">{qty(i.reorder_level)}</td>
                  <td className="p-3 text-right font-medium tabular-nums">{qty(i.suggested_quantity)} {i.unit}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
      <p className="mt-3 text-xs text-slate-500">Suggested order is the item’s reorder quantity when set, otherwise twice the low-stock level minus what is on hand.</p>
    </>
  )
}
