import { useCallback, useState, type FormEvent } from 'react'
import { api } from '../../shared/api'
import { useLoad, useSubmit } from '../../shared/hooks'
import { Button, FormError, Input, Modal, Select, Status } from '../../shared/ui'
import type { StockItem, Unit } from './inventoryShared'

export type ItemUnit = { unit_id: string; abbreviation: string; name: string; factor_to_base: string }
export type ItemUnits = { inventory_item_id: string; base_unit: { unit_id: string; abbreviation: string; name: string }; units: ItemUnit[]; conversions: ItemUnit[] }

/** Units an item can be entered in (m11-spec §a, decision 4): base unit is 1; each extra unit = N base units. */
export function UnitsModal({ branchId, item, units, canEdit, onClose }: { branchId: string; item: StockItem; units: Unit[]; canEdit: boolean; onClose: () => void }) {
  const data = useLoad(useCallback(() => api<ItemUnits>(`/inventory/items/${item.id}/units`, { query: { branch_id: branchId } }), [branchId, item.id]))
  return (
    <Modal title={`Units: ${item.name}`} onClose={onClose}>
      <Status loading={data.loading} error={data.error} onRetry={data.reload} />
      {data.data && <UnitsForm branchId={branchId} key={data.data.units.map((u) => u.unit_id + u.factor_to_base).join()} data={data.data} units={units} canEdit={canEdit} onSaved={data.reload} onClose={onClose} />}
    </Modal>
  )
}

function UnitsForm({ branchId, data, units, canEdit, onSaved, onClose }: { branchId: string; data: ItemUnits; units: Unit[]; canEdit: boolean; onSaved: () => void; onClose: () => void }) {
  const [rows, setRows] = useState(data.units.map((u) => ({ unit_id: u.unit_id, factor: String(Number(u.factor_to_base)) })))
  const [saved, setSaved] = useState(false)
  const { busy, error, fields, run, setError } = useSubmit()
  const base = data.base_unit
  const choices = units.filter((u) => u.id !== base.unit_id)

  const submit = async (e: FormEvent) => {
    e.preventDefault()
    setSaved(false)
    if (rows.some((r) => !r.unit_id || !/^\d+(\.\d{1,6})?$/.test(r.factor.trim()) || Number(r.factor) <= 0)) { setError('Pick a unit and a number above 0 (up to 6 decimals) for each row.'); return }
    if (new Set(rows.map((r) => r.unit_id)).size !== rows.length) { setError('Each unit can be listed once.'); return }
    const ok = await run(() => api(`/inventory/items/${data.inventory_item_id}/units`, { method: 'PUT', query: { branch_id: branchId }, body: { units: rows.map((r) => ({ unit_id: r.unit_id, factor_to_base: r.factor.trim() })) } }))
    if (ok) { setSaved(true); onSaved() }
  }

  return (
    <form onSubmit={(e) => void submit(e)} className="space-y-3 text-sm">
      <p>Stock is kept in <span className="font-medium">{base.name} ({base.abbreviation})</span>. Counts and wastage can also be entered in the units below.</p>
      {!!data.conversions.length && (
        <p className="text-xs text-slate-500">Always available: {data.conversions.map((c) => `1 ${c.abbreviation} = ${Number(c.factor_to_base)} ${base.abbreviation}`).join(' · ')}</p>
      )}
      {rows.length === 0 && <p className="text-slate-500">No extra units for this item.</p>}
      {rows.map((r, i) => (
        <div key={i} className="flex items-center gap-2">
          <span>1</span>
          <div className="w-40">
            <Select aria-label="Unit" value={r.unit_id} disabled={!canEdit} onChange={(e) => setRows(rows.map((x, j) => (j === i ? { ...x, unit_id: e.target.value } : x)))}>
              <option value="">Choose…</option>
              {choices.map((u) => <option key={u.id} value={u.id}>{u.name} ({u.abbreviation})</option>)}
            </Select>
          </div>
          <span>=</span>
          <div className="w-28"><Input aria-label="Base units per this unit" inputMode="decimal" value={r.factor} disabled={!canEdit} onChange={(e) => setRows(rows.map((x, j) => (j === i ? { ...x, factor: e.target.value } : x)))} /></div>
          <span>{base.abbreviation}</span>
          {canEdit && <Button variant="secondary" aria-label="Remove unit" onClick={() => setRows(rows.filter((_, j) => j !== i))}>✕</Button>}
          {fields[`units.${i}.factor_to_base`]?.[0] && <span className="text-xs text-red-700">{fields[`units.${i}.factor_to_base`][0]}</span>}
        </div>
      ))}
      <FormError error={error} />
      {saved && <p className="text-emerald-700">Units saved.</p>}
      <div className="flex justify-between gap-2 pt-2">
        {canEdit ? <Button variant="secondary" disabled={rows.length >= 20} onClick={() => setRows([...rows, { unit_id: '', factor: '' }])}>Add unit</Button> : <span />}
        <div className="flex gap-2">
          <Button variant="secondary" onClick={onClose}>Close</Button>
          {canEdit && <Button type="submit" disabled={busy}>{busy ? 'Saving…' : 'Save units'}</Button>}
        </div>
      </div>
    </form>
  )
}
