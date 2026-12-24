import { useCallback, useState } from 'react'
import { api } from '../../shared/api'
import { formatRs } from '../../shared/format'
import { useLoad, useSubmit } from '../../shared/hooks'
import { Badge, Button, Card, Field, FormError, Input, Select, Status, Textarea } from '../../shared/ui'
import { isQty, qty, useUnits, type StockItem } from './inventoryShared'
import { pct, STATUS_LABEL, STATUS_TONE, type Recipe, type RecipeCost, type RecipeLine } from './recipeTypes'

type DraftLine = { key: string; source: 'item' | 'sub'; ref: string; quantity: string; unit_id: string; loss_percent: string; note: string }
let seq = 0
const toDraft = (l: RecipeLine): DraftLine => ({
  key: l.id, source: l.sub_family_id ? 'sub' : 'item', ref: l.sub_family_id ?? l.inventory_item_id ?? '', quantity: String(Number(l.quantity)),
  unit_id: l.unit_id ?? '', loss_percent: String(Number(l.loss_percent)), note: l.note ?? '',
})

/** One recipe version: lines, yield, notes, and the draft → active → archived actions; cost panel below. */
export function RecipeEditor({ recipeId, branchId, canEdit, onChanged }: { recipeId: string; branchId: string; canEdit: boolean; onChanged: () => void }) {
  const data = useLoad(useCallback(() => api<Recipe>(`/recipes/${recipeId}`, { query: { branch_id: branchId } }), [recipeId, branchId]))
  return (
    <>
      <Status loading={data.loading} error={data.error} onRetry={data.reload} />
      {data.data && <EditorForm key={data.data.id + data.data.status} recipe={data.data} branchId={branchId} canEdit={canEdit}
        onChanged={() => { data.reload(); onChanged() }} />}
    </>
  )
}

function EditorForm({ recipe, branchId, canEdit, onChanged }: { recipe: Recipe; branchId: string; canEdit: boolean; onChanged: () => void }) {
  const editable = canEdit && recipe.status === 'draft'
  const units = useUnits(editable ? branchId : '')
  const isPrep = recipe.kind === 'prep'
  const stock = useLoad(useCallback(() => (editable || isPrep ? api<StockItem[]>('/inventory/items', { query: { branch_id: branchId, status: editable ? 'active' : undefined } }) : Promise.resolve([])), [editable, isPrep, branchId]))
  const [outputId, setOutputId] = useState(recipe.output_item_id ?? '')
  const preps = useLoad(useCallback(() => (editable ? api<Recipe[]>('/recipes', { query: { branch_id: branchId } }) : Promise.resolve([])), [editable, branchId]))
  const [lines, setLines] = useState<DraftLine[]>((recipe.lines ?? []).map(toDraft))
  const [yieldQty, setYield] = useState(String(Number(recipe.yield_quantity)))
  const [notes, setNotes] = useState(recipe.notes ?? '')
  const [dirty, setDirty] = useState(false)
  const [msg, setMsg] = useState<string | null>(null)
  const [costKey, setCostKey] = useState(0)
  const { busy, error, run, setError } = useSubmit()

  const families = new Map<string, string>()
  for (const p of preps.data ?? []) if (p.family_id !== recipe.family_id && !families.has(p.family_id)) families.set(p.family_id, p.name ?? 'Prep recipe')
  const set = (i: number, patch: Partial<DraftLine>) => { setDirty(true); setMsg(null); setLines(lines.map((l, j) => (j === i ? { ...l, ...patch } : l))) }
  const label = (l: RecipeLine) => (l.sub_family_id ? `${l.sub_recipe_name ?? 'Prep recipe'} (prep)` : l.item_name ?? 'Stock item')

  const save = async () => {
    if (!isQty(yieldQty) || Number(yieldQty) <= 0) { setError('Yield must be more than 0, with up to 3 decimal places.'); return false }
    if (lines.some((l) => !l.ref)) { setError('Pick a stock item or prep recipe on every line.'); return false }
    if (lines.some((l) => !isQty(l.quantity) || Number(l.quantity) <= 0)) { setError('Each quantity must be more than 0, with up to 3 decimal places.'); return false }
    if (lines.some((l) => !/^\d+(\.\d{1,2})?$/.test(l.loss_percent.trim() || '0') || Number(l.loss_percent) >= 100)) { setError('Loss % must be from 0 to below 100.'); return false }
    const body = {
      branch_id: branchId, yield_quantity: yieldQty.trim(), notes: notes.trim() || null, ...(isPrep ? { output_item_id: outputId || null } : {}),
      lines: lines.map((l) => ({ inventory_item_id: l.source === 'item' ? l.ref : null, sub_family_id: l.source === 'sub' ? l.ref : null,
        quantity: l.quantity.trim(), unit_id: l.source === 'item' && l.unit_id ? l.unit_id : null, loss_percent: l.loss_percent.trim() || '0', note: l.note.trim() || null })),
    }
    const ok = await run(() => api(`/recipes/${recipe.id}`, { method: 'PUT', body }))
    if (ok) { setDirty(false); setMsg('Recipe saved.'); setCostKey((k) => k + 1); onChanged() }
    return ok
  }
  const act = async (action: 'activate' | 'archive') => {
    if (dirty && !(await save())) return
    if (await run(() => api(`/recipes/${recipe.id}/${action}`, { method: 'POST', body: { branch_id: branchId } }))) onChanged()
  }

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center gap-2">
        <span className="font-medium">Version {recipe.version}</span>
        <Badge tone={STATUS_TONE[recipe.status]}>{STATUS_LABEL[recipe.status]}</Badge>
        {recipe.status !== 'draft' && canEdit && <span className="text-xs text-slate-500">Only a draft can be edited. Start a new draft to change it.</span>}
      </div>
      <FormError error={error} />
      {msg && !error && <p className="text-sm text-emerald-700" role="status">{msg}</p>}
      <div className="grid gap-3 sm:grid-cols-[10rem_1fr]">
        <Field label="Yield (portions)">{editable ? <Input inputMode="decimal" value={yieldQty} onChange={(e) => { setDirty(true); setYield(e.target.value) }} /> : <p className="py-2 tabular-nums">{qty(recipe.yield_quantity)}</p>}</Field>
        <Field label="Notes">{editable ? <Textarea rows={2} maxLength={2000} value={notes} onChange={(e) => { setDirty(true); setNotes(e.target.value) }} /> : <p className="py-2 text-sm text-slate-700">{recipe.notes || '—'}</p>}</Field>
      </div>

      {isPrep && (
        <div className="sm:w-96">
          <Field label="Output stock item (for production)">{editable
            ? <Select value={outputId} onChange={(e) => { setDirty(true); setOutputId(e.target.value) }}><option value="">None: use the raw ingredients</option>
              {(stock.data ?? []).map((i) => <option key={i.id} value={i.id}>{i.name} ({i.unit})</option>)}</Select>
            : <p className="py-2 text-sm text-slate-700">{(stock.data ?? []).find((i) => i.id === recipe.output_item_id)?.name ?? (recipe.output_item_id ? 'Stock item' : 'None')}</p>}</Field>
          <p className="text-xs text-slate-500">With an output item, you can record production of this recipe, and dishes using it deduct the prepared item instead of its ingredients.</p>
        </div>
      )}
      <div className="overflow-x-auto rounded-lg border border-slate-200">
        <table className="w-full text-left text-sm">
          <thead className="bg-slate-50 text-slate-600">
            <tr><th className="p-2">Ingredient</th><th className="p-2 text-right">Quantity</th><th className="p-2">Unit</th><th className="p-2 text-right">Loss %</th><th className="p-2">Note</th>{editable && <th className="p-2"><span className="sr-only">Remove</span></th>}</tr>
          </thead>
          <tbody>
            {!lines.length && <tr><td colSpan={6} className="p-3 text-slate-500">No ingredients yet.</td></tr>}
            {editable ? lines.map((l, i) => (
              <tr key={l.key} className="border-t border-slate-100 align-top">
                <td className="p-2">
                  <Select aria-label="Ingredient" value={`${l.source}:${l.ref}`} onChange={(e) => { const [s, r] = e.target.value.split(':'); set(i, { source: s as DraftLine['source'], ref: r, unit_id: '' }) }}>
                    <option value="item:">Pick…</option>
                    <optgroup label="Stock items">{(stock.data ?? []).map((s) => <option key={s.id} value={`item:${s.id}`}>{s.name} ({s.unit})</option>)}</optgroup>
                    {families.size > 0 && <optgroup label="Prep recipes">{[...families].map(([id, n]) => <option key={id} value={`sub:${id}`}>{n}</option>)}</optgroup>}
                    {l.ref && l.source === 'item' && !stock.data?.some((s) => s.id === l.ref) && <option value={`item:${l.ref}`}>{recipe.lines?.find((x) => x.inventory_item_id === l.ref)?.item_name ?? 'Inactive item'}</option>}
                    {l.ref && l.source === 'sub' && !families.has(l.ref) && <option value={`sub:${l.ref}`}>{recipe.lines?.find((x) => x.sub_family_id === l.ref)?.sub_recipe_name ?? 'Prep recipe'}</option>}
                  </Select>
                </td>
                <td className="w-28 p-2"><Input aria-label="Quantity" inputMode="decimal" value={l.quantity} onChange={(e) => set(i, { quantity: e.target.value })} /></td>
                <td className="w-32 p-2">
                  {l.source === 'item' ? (
                    <Select aria-label="Unit" value={l.unit_id} onChange={(e) => set(i, { unit_id: e.target.value })}>
                      <option value="">Base ({stock.data?.find((s) => s.id === l.ref)?.unit ?? 'unit'})</option>
                      {(units.data ?? []).map((u) => <option key={u.id} value={u.id}>{u.abbreviation}</option>)}
                    </Select>
                  ) : <span className="text-xs text-slate-500">portions</span>}
                </td>
                <td className="w-24 p-2"><Input aria-label="Loss percent" inputMode="decimal" value={l.loss_percent} onChange={(e) => set(i, { loss_percent: e.target.value })} /></td>
                <td className="p-2"><Input aria-label="Line note" maxLength={120} value={l.note} onChange={(e) => set(i, { note: e.target.value })} /></td>
                <td className="p-2"><Button variant="secondary" aria-label="Remove ingredient" onClick={() => { setDirty(true); setLines(lines.filter((_, j) => j !== i)) }}>✕</Button></td>
              </tr>
            )) : (recipe.lines ?? []).map((l) => (
              <tr key={l.id} className="border-t border-slate-100">
                <td className="p-2">{label(l)}{l.sub_recipe_active === false && <span className="ml-2 text-xs text-amber-700">no active version</span>}{l.item_status === 'inactive' && <span className="ml-2 text-xs text-amber-700">inactive</span>}</td>
                <td className="p-2 text-right tabular-nums">{qty(l.quantity)}</td>
                <td className="p-2">{l.sub_family_id ? 'portions' : l.unit}</td>
                <td className="p-2 text-right tabular-nums">{qty(l.loss_percent)}</td>
                <td className="p-2 text-slate-600">{l.note}</td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
      {editable && (
        <div className="flex flex-wrap items-center justify-between gap-2">
          <Button variant="secondary" onClick={() => { setDirty(true); setLines([...lines, { key: `new${++seq}`, source: 'item', ref: '', quantity: '1', unit_id: '', loss_percent: '0', note: '' }]) }}>Add ingredient</Button>
          <span className="flex gap-2">
            <Button variant="secondary" disabled={busy || !dirty} onClick={() => void save()}>{busy ? 'Saving…' : 'Save draft'}</Button>
            <Button disabled={busy} onClick={() => void act('activate')}>Activate</Button>
          </span>
        </div>
      )}
      {canEdit && recipe.status === 'active' && <div className="flex justify-end"><Button variant="secondary" disabled={busy} onClick={() => void act('archive')}>Archive this version</Button></div>}
      {canEdit && recipe.status === 'archived' && <div className="flex justify-end"><Button variant="secondary" disabled={busy} onClick={() => void act('activate')}>Roll back to this version</Button></div>}
      <CostPanel key={costKey} recipeId={recipe.id} branchId={branchId} />
    </div>
  )
}

/** GET /recipes/{id}/cost: batch and portion cost from standard costs; margin per size for menu recipes. */
export function CostPanel({ recipeId, branchId }: { recipeId: string; branchId: string }) {
  const c = useLoad(useCallback(() => api<RecipeCost>(`/recipes/${recipeId}/cost`, { query: { branch_id: branchId } }), [recipeId, branchId]))
  return (
    <Card title="Cost">
      <Status loading={c.loading} error={c.error} onRetry={c.reload} />
      {c.data && (
        <>
          {!!c.data.missing_costs.length && (
            <p className="mb-3 rounded-md bg-amber-50 p-2 text-sm text-amber-800" role="alert">
              No standard cost for: {c.data.missing_costs.join(', ')}. These count as Rs 0, so the cost below is too low. Set a standard cost on the Stock page.
            </p>
          )}
          <p className="text-sm">Batch cost <span className="font-medium tabular-nums">{formatRs(c.data.batch_cost)}</span> · yield {qty(c.data.yield_quantity)} · cost per portion <span className="font-medium tabular-nums">{formatRs(c.data.cost_per_portion)}</span></p>
          {!!c.data.prices?.length && (
            <table className="mt-3 w-full text-left text-sm">
              <thead className="text-slate-600"><tr><th className="py-1">Size</th><th className="py-1 text-right">Price</th><th className="py-1 text-right">Gross profit</th><th className="py-1 text-right">Food cost</th><th className="py-1 text-right">Margin</th></tr></thead>
              <tbody>{c.data.prices.map((p) => (
                <tr key={p.item_variant_id} className="border-t border-slate-100">
                  <td className="py-1">{p.variant_name}</td><td className="py-1 text-right tabular-nums">{formatRs(p.price)}</td><td className="py-1 text-right tabular-nums">{formatRs(p.gross_profit)}</td>
                  <td className="py-1 text-right tabular-nums">{pct(p.food_cost_percent)}</td><td className="py-1 text-right tabular-nums">{pct(p.gross_margin_percent)}</td>
                </tr>
              ))}</tbody>
            </table>
          )}
          {!!c.data.prices?.length && <p className="mt-2 text-xs text-slate-500">Prices are as entered for this branch, before any tax is taken out.</p>}
        </>
      )}
    </Card>
  )
}

/** Versions list for one family / scope; picking one opens it. */
export function VersionList({ versions, selected, onSelect }: { versions: Recipe[]; selected: string; onSelect: (id: string) => void }) {
  return (
    <ul className="flex flex-wrap gap-2" aria-label="Versions">
      {versions.map((v) => (
        <li key={v.id}>
          <button type="button" onClick={() => onSelect(v.id)} aria-pressed={v.id === selected}
            className={`rounded-md border px-3 py-1 text-sm ${v.id === selected ? 'border-slate-900 bg-slate-900 text-white' : 'border-slate-300 bg-white hover:bg-slate-50'}`}>
            v{v.version} · {STATUS_LABEL[v.status]}
          </button>
        </li>
      ))}
    </ul>
  )
}

