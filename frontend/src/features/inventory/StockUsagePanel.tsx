import { useCallback, useState } from 'react'
import { api } from '../../shared/api'
import { useLoad, useSubmit } from '../../shared/hooks'
import { useAuth } from '../../shared/use-auth'
import { Button, Card, FormError, Input, Select, Status } from '../../shared/ui'
import { isQty, useInventoryCan, type StockItem, type StockLink } from './inventoryShared'

/**
 * "Stock usage" on the menu item screen (m7-spec Frontend 4): which stock items one sale uses, and how much.
 * Links are business-wide; the API needs any branch of that business the user holds the permission in.
 */
export default function StockUsagePanel({ menuItemId, businessId }: { menuItemId: string; businessId: string }) {
  const { branchesFor } = useAuth()
  const allowed = useInventoryCan()
  const branch = branchesFor('inventory.view').find((b) => b.business_id === businessId)
  const manageBranch = branchesFor('inventory.manage').find((b) => b.business_id === businessId)
  if (!allowed('inventory.view') || !branch) return null
  return <Panel menuItemId={menuItemId} branchId={branch.id} manageBranchId={allowed('inventory.manage') ? manageBranch?.id : undefined} />
}

function Panel({ menuItemId, branchId, manageBranchId }: { menuItemId: string; branchId: string; manageBranchId?: string }) {
  const links = useLoad(useCallback(() => api<StockLink[]>(`/menu-items/${menuItemId}/stock-links`, { query: { branch_id: branchId } }), [menuItemId, branchId]))
  const stock = useLoad(useCallback(() => (manageBranchId ? api<StockItem[]>('/inventory/items', { query: { branch_id: manageBranchId, status: 'active' } }) : Promise.resolve([])), [manageBranchId]))
  const [draft, setDraft] = useState<{ inventory_item_id: string; quantity_per_sale: string }[] | null>(null)
  const [pick, setPick] = useState('')
  const [saved, setSaved] = useState(false)
  const { busy, error, run, setError } = useSubmit()
  const names = new Map([...(links.data ?? []).map((l) => [l.inventory_item_id, `${l.name} (${l.unit ?? ''})`] as const), ...(stock.data ?? []).map((s) => [s.id, `${s.name} (${s.unit ?? ''})`] as const)])
  const rows = draft ?? (links.data ?? []).map((l) => ({ inventory_item_id: l.inventory_item_id, quantity_per_sale: String(Number(l.quantity_per_sale)) }))
  const change = (next: typeof rows) => { setSaved(false); setDraft(next) }

  const save = async () => {
    if (!rows.every((r) => isQty(r.quantity_per_sale) && Number(r.quantity_per_sale) > 0)) { setError('Each amount must be more than 0, with up to 3 decimal places.'); return }
    if (await run(() => api(`/menu-items/${menuItemId}/stock-links`, { method: 'PUT', body: { branch_id: manageBranchId, links: rows } }))) { setDraft(null); setSaved(true); links.reload() }
  }

  return (
    <Card title="Stock usage">
      <p className="mb-3 text-sm text-slate-600">Each sale of this item (any size) takes these amounts off stock when the order is paid. Modifiers don’t use stock.</p>
      <Status loading={links.loading} error={links.error} onRetry={links.reload} />
      <FormError error={error} />
      {saved && !error && <p className="mb-3 text-sm text-emerald-700" role="status">Stock usage saved.</p>}
      {!links.loading && !rows.length && <p className="text-sm text-slate-500">Not linked to stock.</p>}
      {!!rows.length && (
        <ul className="divide-y divide-slate-100 text-sm">
          {rows.map((r, i) => (
            <li key={r.inventory_item_id} className="flex items-center justify-between gap-2 py-2">
              <span>{names.get(r.inventory_item_id) ?? 'Stock item'}</span>
              {manageBranchId ? (
                <span className="flex items-center gap-2">
                  <span className="w-24"><Input aria-label={`Amount per sale of ${names.get(r.inventory_item_id)}`} inputMode="decimal" value={r.quantity_per_sale}
                    onChange={(e) => change(rows.map((x, j) => (j === i ? { ...x, quantity_per_sale: e.target.value } : x)))} /></span>
                  <span className="text-xs text-slate-500">per sale</span>
                  <Button variant="secondary" aria-label={`Remove ${names.get(r.inventory_item_id)}`} onClick={() => change(rows.filter((_, j) => j !== i))}>✕</Button>
                </span>
              ) : <span className="tabular-nums">{r.quantity_per_sale} per sale</span>}
            </li>
          ))}
        </ul>
      )}
      {manageBranchId && (
        <div className="mt-3 flex flex-wrap items-center justify-between gap-2">
          <div className="flex items-center gap-2">
            <div className="w-64">
              <Select aria-label="Stock item to link" value={pick} onChange={(e) => setPick(e.target.value)}>
                <option value="">Link a stock item…</option>
                {(stock.data ?? []).filter((s) => !rows.some((r) => r.inventory_item_id === s.id)).map((s) => <option key={s.id} value={s.id}>{s.name} ({s.unit})</option>)}
              </Select>
            </div>
            <Button variant="secondary" disabled={!pick} onClick={() => { change([...rows, { inventory_item_id: pick, quantity_per_sale: '1' }]); setPick('') }}>Add</Button>
          </div>
          <Button disabled={busy || draft === null} onClick={() => void save()}>{busy ? 'Saving…' : 'Save stock usage'}</Button>
        </div>
      )}
    </Card>
  )
}
