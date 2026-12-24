import { PurchaseCostPanel } from './PurchaseCostPanel'
import { usePurchasingCan } from './purchasingShared'
import { useCallback, useState, type FormEvent } from 'react'
import { Link } from 'react-router-dom'
import { api, apiPage } from '../../shared/api'
import { formatDateTime, formatRs } from '../../shared/format'
import { useLoad, useSubmit } from '../../shared/hooks'
import { Badge, Button, Field, FormError, Input, Modal, PageHeader, Select, Status } from '../../shared/ui'
import {
  isQty, ITEM_TYPES, locQuery, MOVEMENT_LABELS, qty, useInvCategories, useInventoryBranch, useInventoryCan, useLocationPick, useUnits,
  type InvCategory, type ItemType, type Movement, type StockItem, type Unit,
} from './inventoryShared'
import { LocationSelect } from './LocationSelect'
import { UnitsModal } from './UnitsModal'

/** Stock list per branch (m7-spec Frontend 2): on-hand, unit, threshold, low badge, search, "low only", item form, movements. */
export default function StockPage({ lowOnly = false }: { lowOnly?: boolean }) {
  const allowed = useInventoryCan()
  const { branches, branchId, setBranchId } = useInventoryBranch()
  const [q, setQ] = useState('')
  const [search, setSearch] = useState('')
  const [onlyLow, setOnlyLow] = useState(lowOnly)
  const [editing, setEditing] = useState<StockItem | 'new' | null>(null)
  const [history, setHistory] = useState<StockItem | null>(null)
  const [unitsFor, setUnitsFor] = useState<StockItem | null>(null)
  const [type, setType] = useState<ItemType | ''>('')
  const { locations, locationId, setLocationId } = useLocationPick(branchId)
  const units = useUnits(branchId)
  const categories = useInvCategories(branchId)
  const items = useLoad(useCallback(() => (branchId
    ? (onlyLow ? api<StockItem[]>(`/branches/${branchId}/stock/low`, { query: locQuery(locationId) })
      : api<StockItem[]>('/inventory/items', { query: { branch_id: branchId, q: search || undefined, item_type: type || undefined, ...locQuery(locationId) } }))
    : Promise.resolve([])), [branchId, onlyLow, search, type, locationId]))
  const rows = (items.data ?? []).filter((i) => (!onlyLow || !search || `${i.name} ${i.item_code}`.toLowerCase().includes(search.toLowerCase())) && (!onlyLow || !type || i.item_type === type))

  if (!branches.length) return <><PageHeader title="Stock" /><p className="text-slate-500">You have no branch with inventory access.</p></>

  return (
    <>
      <PageHeader title={lowOnly ? 'Low stock' : 'Stock'}>
        {allowed('inventory.adjust') && <Link to="/admin/inventory/adjust" className="rounded-md border border-slate-300 bg-white px-3 py-1.5 text-sm font-medium hover:bg-slate-100">Adjust stock</Link>}
        {allowed('inventory.manage') && <Button onClick={() => setEditing('new')}>Add stock item</Button>}
      </PageHeader>
      <div className="mb-4 flex flex-wrap items-end gap-3">
        {branches.length > 1 && (
          <div className="w-48"><Field label="Branch"><Select value={branchId} onChange={(e) => setBranchId(e.target.value)}>{branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</Select></Field></div>
        )}
        <LocationSelect locations={locations} value={locationId} onChange={setLocationId} />
        <div className="w-44"><Field label="Type"><Select value={type} onChange={(e) => setType(e.target.value as ItemType | '')}><option value="">All types</option>{Object.entries(ITEM_TYPES).map(([k, v]) => <option key={k} value={k}>{v}</option>)}</Select></Field></div>
        <form className="flex items-end gap-2" onSubmit={(e) => { e.preventDefault(); setSearch(q.trim()) }}>
          <div className="w-56"><Field label="Search"><Input type="search" placeholder="Name or code" value={q} onChange={(e) => { setQ(e.target.value); if (!e.target.value) setSearch('') }} /></Field></div>
          <Button type="submit" variant="secondary">Search</Button>
        </form>
        <label className="flex items-center gap-2 pb-2 text-sm"><input type="checkbox" checked={onlyLow} onChange={(e) => setOnlyLow(e.target.checked)} /> Low stock only</label>
      </div>
      <Status loading={items.loading} error={items.error} empty={!items.loading && !items.error && rows.length === 0} onRetry={items.reload} />
      {!items.loading && !!rows.length && (
        <div className="overflow-x-auto rounded-lg border border-slate-200 bg-white">
          <table className="w-full text-left text-sm">
            <thead className="bg-slate-50 text-slate-600">
              <tr><th className="p-3">Item</th><th className="p-3">Code</th><th className="p-3 text-right">On hand</th><th className="p-3 text-right">Avg cost</th><th className="p-3 text-right">Low at</th><th className="p-3">Status</th><th className="p-3"><span className="sr-only">Actions</span></th></tr>
            </thead>
            <tbody>
              {rows.map((i) => (
                <tr key={i.id} className="border-t border-slate-100">
                  <td className="p-3 font-medium">{i.name}{i.item_type && <span className="block text-xs font-normal text-slate-500">{ITEM_TYPES[i.item_type]}</span>}</td>
                  <td className="p-3 text-slate-600">{i.item_code}</td>
                  <td className={`p-3 text-right tabular-nums ${Number(i.on_hand) < 0 ? 'text-red-700' : ''}`}>{qty(i.on_hand)} <span className="text-slate-500">{i.unit}</span></td>
                  <td className="p-3 text-right tabular-nums">{i.avg_unit_cost != null ? formatRs(i.avg_unit_cost) : i.standard_cost != null ? <span title="No average yet: standard cost">{formatRs(i.standard_cost)}<span className="block text-xs text-slate-500">standard</span></span> : '—'}</td>
                  <td className="p-3 text-right tabular-nums">{qty(i.reorder_level)}</td>
                  <td className="p-3 space-x-1">
                    {i.is_low && <Badge tone="amber">Low</Badge>}
                    {i.status === 'inactive' && <Badge tone="grey">Inactive</Badge>}
                    {!i.is_low && i.status === 'active' && <Badge tone="green">OK</Badge>}
                  </td>
                  <td className="p-3 text-right whitespace-nowrap space-x-2">
                    <Button variant="secondary" onClick={() => setHistory(i)}>History</Button>
                    <Button variant="secondary" onClick={() => setUnitsFor(i)}>Units</Button>
                    {allowed('inventory.manage') && <Button variant="secondary" onClick={() => setEditing(i)}>Edit</Button>}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
      <p className="mt-3 text-xs text-slate-500">Stock can go below zero: a sale is never refused for lack of stock. Negative numbers show in red.</p>
      {editing && (
        <ItemForm branchId={branchId} item={editing === 'new' ? null : editing} units={units.data ?? []} categories={categories.data ?? []}
          onClose={() => setEditing(null)} onSaved={() => { setEditing(null); items.reload() }} />
      )}
      {history && <MovementsModal branchId={branchId} locationId={locationId} item={history} onClose={() => setHistory(null)} />}
      {unitsFor && <UnitsModal branchId={branchId} item={unitsFor} units={units.data ?? []} canEdit={allowed('inventory.manage')} onClose={() => setUnitsFor(null)} />}
    </>
  )
}

function ItemForm({ branchId, item, units, categories, onClose, onSaved }: {
  branchId: string; item: StockItem | null; units: Unit[]; categories: InvCategory[]; onClose: () => void; onSaved: () => void
}) {
  const [form, setForm] = useState({
    item_code: item?.item_code ?? '', name: item?.name ?? '', base_unit_id: item?.base_unit_id ?? units[0]?.id ?? '',
    category_id: item?.category_id ?? '', minimum_stock: item ? String(Number(item.minimum_stock)) : '0', status: item?.status ?? 'active',
    item_type: item?.item_type ?? 'ingredient', standard_cost: item?.standard_cost != null ? String(Number(item.standard_cost)) : '',
  })
  const [level, setLevel] = useState(item ? String(Number(item.reorder_level)) : '')
  const { busy, error, fields, run, setError } = useSubmit()
  // Units may load after the form opens: fall back to the first one.
  const unitId = form.base_unit_id || units[0]?.id || ''

  const submit = async (e: FormEvent) => {
    e.preventDefault()
    if (!isQty(form.minimum_stock) || (level && !isQty(level))) { setError('Quantities need a number with up to 3 decimal places.'); return }
    if (form.standard_cost && !/^\d+(\.\d{1,4})?$/.test(form.standard_cost.trim())) { setError('Standard cost needs a number with up to 4 decimal places.'); return }
    const body: Record<string, unknown> = { ...form, base_unit_id: unitId, branch_id: branchId, category_id: form.category_id || null, standard_cost: form.standard_cost.trim() || null }
    if (!item) delete body.status
    const ok = await run(async () => {
      const saved = await api<StockItem>(item ? `/inventory/items/${item.id}` : '/inventory/items', { method: item ? 'PUT' : 'POST', body })
      // The branch threshold is separate from the business-wide minimum; only send it when it was set or changed.
      if (level !== '' && (!item || Number(level) !== Number(item.reorder_level))) {
        await api(`/inventory/items/${saved.id}/branches/${branchId}`, { method: 'PUT', body: { reorder_level: level } })
      }
    })
    if (ok) onSaved()
  }

  return (
    <Modal title={item ? `Edit ${item.name}` : 'Add stock item'} onClose={onClose}>
      <form onSubmit={(e) => void submit(e)} className="space-y-3">
        <FormError error={error} />
        <div className="grid gap-3 sm:grid-cols-[8rem_1fr]">
          <Field label="Code" error={fields.item_code}><Input value={form.item_code} onChange={(e) => setForm({ ...form, item_code: e.target.value })} required maxLength={40} placeholder="COLA500" /></Field>
          <Field label="Name" error={fields.name}><Input value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} required maxLength={150} placeholder="Cola 500ml" /></Field>
        </div>
        <div className="grid gap-3 sm:grid-cols-2">
          <Field label="Unit" error={fields.base_unit_id}>
            <Select value={unitId} onChange={(e) => setForm({ ...form, base_unit_id: e.target.value })} required>
              {!units.length && <option value="">No units</option>}
              {units.map((u) => <option key={u.id} value={u.id}>{u.name} ({u.abbreviation})</option>)}
            </Select>
          </Field>
          <Field label="Category" error={fields.category_id}>
            <Select value={form.category_id} onChange={(e) => setForm({ ...form, category_id: e.target.value })}>
              <option value="">None</option>
              {categories.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
            </Select>
          </Field>
        </div>
        <div className="grid gap-3 sm:grid-cols-2">
          <Field label="Minimum stock (all branches)" error={fields.minimum_stock}><Input inputMode="decimal" value={form.minimum_stock} onChange={(e) => setForm({ ...form, minimum_stock: e.target.value })} required /></Field>
          <Field label="Low-stock level (this branch)" error={fields.reorder_level}><Input inputMode="decimal" value={level} onChange={(e) => setLevel(e.target.value)} placeholder="Uses minimum" /></Field>
        </div>
        <div className="grid gap-3 sm:grid-cols-2">
          <Field label="Type" error={fields.item_type}>
            <Select value={form.item_type} onChange={(e) => setForm({ ...form, item_type: e.target.value as ItemType })}>{Object.entries(ITEM_TYPES).map(([k, v]) => <option key={k} value={k}>{v}</option>)}</Select>
          </Field>
          <Field label="Standard cost per unit (Rs)" error={fields.standard_cost}><Input inputMode="decimal" value={form.standard_cost} onChange={(e) => setForm({ ...form, standard_cost: e.target.value })} placeholder="Optional" /></Field>
        </div>
        {item && (
          <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={form.status === 'active'} onChange={(e) => setForm({ ...form, status: e.target.checked ? 'active' : 'inactive' })} /> Active</label>
        )}
        <p className="text-xs text-slate-500">An item shows as low when on hand is at or below the branch level (or the minimum when no branch level is set).</p>
        <div className="flex justify-end gap-2 pt-2">
          <Button variant="secondary" onClick={onClose}>Cancel</Button>
          <Button type="submit" disabled={busy}>{busy ? 'Saving…' : 'Save'}</Button>
        </div>
      </form>
    </Modal>
  )
}

function MovementsModal({ branchId, locationId, item, onClose }: { branchId: string; locationId: string; item: StockItem; onClose: () => void }) {
  const [page, setPage] = useState(1)
  const list = useLoad(useCallback(() => apiPage<Movement>(`/branches/${branchId}/stock/movements`, { query: { item_id: item.id, per_page: 20, page, ...locQuery(locationId) } }), [branchId, locationId, item.id, page]))
  const canPurchasing = usePurchasingCan()
  const meta = list.data?.meta as unknown as { current_page?: number; last_page?: number } | undefined

  return (
    <Modal title={`History: ${item.name}`} onClose={onClose} wide>
      <p className="mb-3 text-sm text-slate-600">On hand now: <span className="font-medium tabular-nums">{qty(item.on_hand)} {item.unit}</span></p>
      {canPurchasing('purchasing.view') && <PurchaseCostPanel branchId={branchId} itemId={item.id} unit={item.unit} />}
      <Status loading={list.loading} error={list.error} empty={list.data?.items.length === 0} onRetry={list.reload} />
      {!!list.data?.items.length && (
        <ul className="divide-y divide-slate-100 text-sm">
          {list.data.items.map((m) => (
            <li key={m.id} className="flex items-start justify-between gap-3 py-2">
              <span>
                <span className="font-medium">{MOVEMENT_LABELS[m.movement_type] ?? m.movement_type}</span>
                {m.reason && <span className="block text-xs text-slate-600">{m.reason}</span>}
                <span className="block text-xs text-slate-500">{formatDateTime(m.created_at)}{m.reference_type && ` · ${m.reference_type} ${m.reference_id?.slice(0, 8)}`}</span>
              </span>
              <span className={`tabular-nums ${Number(m.quantity) < 0 ? 'text-red-700' : 'text-emerald-700'}`}>{Number(m.quantity) > 0 ? '+' : ''}{qty(m.quantity)}</span>
            </li>
          ))}
        </ul>
      )}
      {meta?.last_page && meta.last_page > 1 && (
        <div className="mt-3 flex items-center gap-3 text-sm">
          <Button variant="secondary" disabled={page <= 1} onClick={() => setPage(page - 1)}>Newer</Button>
          <span>Page {page} of {meta.last_page}</span>
          <Button variant="secondary" disabled={page >= meta.last_page} onClick={() => setPage(page + 1)}>Older</Button>
        </div>
      )}
    </Modal>
  )
}
