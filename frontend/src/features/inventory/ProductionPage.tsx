import { useCallback, useState, type FormEvent } from 'react'
import { api } from '../../shared/api'
import { formatDateTime, formatRs } from '../../shared/format'
import { useLoad, useSubmit } from '../../shared/hooks'
import { Button, Field, FormError, Input, Modal, PageHeader, Pagination, Select, Status } from '../../shared/ui'
import { isQty, qty, useInventoryBranch, useLocationPick } from './inventoryShared'
import { LocationSelect } from './LocationSelect'
import { useActiveItems } from './purchasingShared'
import type { Recipe } from './recipeTypes'
import { flowPage, useFlowCan, type Production } from './stockFlowShared'

/**
 * Production (m11-spec slice d): make a prep recipe that has an output stock item. Inputs leave the store, the output item
 * comes in at the batch cost. Create sends an Idempotency-Key. Gated by inventory.production.
 */
export default function ProductionPage() {
  const can = useFlowCan()
  const { branches, branchId, setBranchId } = useInventoryBranch()
  const [page, setPage] = useState(1)
  const [creating, setCreating] = useState(false)
  const [open, setOpen] = useState<string | null>(null)
  const list = useLoad(useCallback(() => (branchId ? flowPage<Production>(`/branches/${branchId}/stock/production`, { query: { page, per_page: 25 } })
    : Promise.resolve({ items: [], meta: { total: 0, page: 1, per_page: 25 } })), [branchId, page]))
  if (!branches.length) return <><PageHeader title="Production" /><p className="text-slate-500">You have no branch with inventory access.</p></>
  return (
    <>
      <PageHeader title="Production">{can('inventory.production') && <Button onClick={() => setCreating(true)}>Record production</Button>}</PageHeader>
      {branches.length > 1 && <div className="mb-4 w-48"><Field label="Branch"><Select value={branchId} onChange={(e) => { setBranchId(e.target.value); setPage(1) }}>{branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</Select></Field></div>}
      <Status loading={list.loading} error={list.error} empty={!list.loading && list.data?.items.length === 0} onRetry={list.reload} />
      {!!list.data?.items.length && (
        <div className="overflow-x-auto rounded-lg border border-slate-200 bg-white">
          <table className="w-full text-left text-sm">
            <thead className="bg-slate-50 text-slate-600"><tr><th className="p-3">Record</th><th className="p-3">Recipe</th><th className="p-3">Made</th><th className="p-3">When</th><th className="p-3 text-right">Cost</th></tr></thead>
            <tbody>
              {list.data.items.map((p) => (
                <tr key={p.id} className="border-t border-slate-100">
                  <td className="p-3"><button type="button" className="font-medium text-blue-700 underline" onClick={() => setOpen(p.id)}>{p.production_number}</button></td>
                  <td className="p-3">{p.recipe_name}</td><td className="p-3 tabular-nums">{qty(p.output_quantity)} × {p.output_item_name}</td>
                  <td className="p-3">{formatDateTime(p.created_at)}</td><td className="p-3 text-right tabular-nums">{formatRs(p.total_cost)}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
      {list.data && <Pagination page={page} total={list.data.meta.total} perPage={25} onPage={setPage} />}
      {creating && <ProductionForm branchId={branchId} onClose={() => setCreating(false)} onDone={(p) => { setCreating(false); list.reload(); setOpen(p.id) }} />}
      {open && <ProductionModal branchId={branchId} recordId={open} onClose={() => setOpen(null)} />}
    </>
  )
}

function ProductionForm({ branchId, onClose, onDone }: { branchId: string; onClose: () => void; onDone: (p: Production) => void }) {
  const recipes = useLoad(useCallback(() => api<Recipe[]>('/recipes', { query: { branch_id: branchId } }), [branchId]))
  const items = useActiveItems(branchId)
  const { locations, locationId, setLocationId } = useLocationPick(branchId)
  const usable = (recipes.data ?? []).filter((r) => r.kind === 'prep' && r.status === 'active' && r.output_item_id)
  const [recipeId, setRecipeId] = useState('')
  const [quantity, setQuantity] = useState('1')
  const [note, setNote] = useState('')
  const [key] = useState(() => crypto.randomUUID())
  const { busy, error, fields, run, setError } = useSubmit()
  const recipe = usable.find((r) => r.id === recipeId)
  const output = items.data?.find((i) => i.id === recipe?.output_item_id)
  const submit = async (e: FormEvent) => {
    e.preventDefault()
    if (!recipe) { setError('Choose a prep recipe.'); return }
    if (!isQty(quantity) || Number(quantity) <= 0) { setError('Enter a quantity above 0, up to 3 decimals.'); return }
    let made: Production | null = null
    const ok = await run(async () => {
      made = await api<Production>(`/branches/${branchId}/stock/production`, { method: 'POST', headers: { 'Idempotency-Key': key },
        body: { recipe_id: recipe.id, quantity: quantity.trim(), location_id: locationId || null, note: note.trim() || null } })
    })
    if (ok && made) onDone(made)
  }
  return (
    <Modal title="Record production" onClose={onClose}>
      <form onSubmit={(e) => void submit(e)} className="space-y-3">
        <FormError error={error} />
        <Status loading={recipes.loading} error={recipes.error} onRetry={recipes.reload} />
        {!recipes.loading && !usable.length && <p className="text-sm text-slate-600">No active prep recipe has an output stock item yet. Set one in Prep recipes first.</p>}
        <Field label="Prep recipe" error={fields.recipe_id}><Select value={recipeId} onChange={(e) => setRecipeId(e.target.value)} required>
          <option value="">Choose a recipe</option>{usable.map((r) => <option key={r.id} value={r.id}>{r.name} (v{r.version})</option>)}</Select></Field>
        {recipe && <p className="text-sm text-slate-600">Makes <span className="font-medium">{output?.name ?? 'its output item'}</span>. Recipe yield: {qty(recipe.yield_quantity)}.</p>}
        <Field label={`Quantity made${output?.unit ? ` (${output.unit})` : ''}`} error={fields.quantity}><Input inputMode="decimal" value={quantity} onChange={(e) => setQuantity(e.target.value)} required /></Field>
        <LocationSelect locations={locations} value={locationId} onChange={setLocationId} />
        <Field label="Note" error={fields.note}><Input value={note} onChange={(e) => setNote(e.target.value)} maxLength={255} /></Field>
        <div className="flex justify-end gap-2"><Button variant="secondary" onClick={onClose}>Cancel</Button><Button type="submit" disabled={busy || !recipe}>{busy ? 'Saving…' : 'Record'}</Button></div>
      </form>
    </Modal>
  )
}

function ProductionModal({ branchId, recordId, onClose }: { branchId: string; recordId: string; onClose: () => void }) {
  const p = useLoad(useCallback(() => api<Production>(`/branches/${branchId}/stock/production/${recordId}`), [branchId, recordId]))
  const d = p.data
  return (
    <Modal title={d ? `Production ${d.production_number}` : 'Production'} onClose={onClose} wide>
      <Status loading={p.loading} error={p.error} onRetry={p.reload} />
      {d && (
        <div className="space-y-3 text-sm">
          <p>{d.recipe_name} → <span className="font-medium">{qty(d.output_quantity)} × {d.output_item_name}</span> at {formatRs(d.output_unit_cost)} each</p>
          <p className="text-xs text-slate-500">Recorded {formatDateTime(d.created_at)}{d.note && ` · ${d.note}`}</p>
          <table className="w-full text-left">
            <thead className="text-slate-600"><tr><th className="p-2">Input used</th><th className="p-2 text-right">Quantity</th><th className="p-2 text-right">Unit cost</th><th className="p-2 text-right">Cost</th></tr></thead>
            <tbody>{d.inputs?.map((l) => <tr key={l.inventory_item_id} className="border-t border-slate-100"><td className="p-2">{l.name}</td><td className="p-2 text-right tabular-nums">{qty(l.base_quantity)} {l.unit}</td><td className="p-2 text-right tabular-nums">{formatRs(l.base_unit_cost)}</td><td className="p-2 text-right tabular-nums">{formatRs(l.line_cost)}</td></tr>)}</tbody>
          </table>
          <p className="text-right font-semibold tabular-nums">Total {formatRs(d.total_cost)}</p>
        </div>
      )}
    </Modal>
  )
}
