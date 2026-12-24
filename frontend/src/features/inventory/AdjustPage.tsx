import { useCallback, useState, type FormEvent } from 'react'
import { Link, useNavigate } from 'react-router-dom'
import { api } from '../../shared/api'
import { useLoad, useSubmit } from '../../shared/hooks'
import { Button, Card, Field, FormError, Input, Notice, PageHeader, Select, Status, Textarea } from '../../shared/ui'
import { isQty, locQuery, qty, useInventoryBranch, useLocationPick, type StockItem } from './inventoryShared'
import { LocationSelect } from './LocationSelect'

type Line = { id: string; mode: 'set' | 'delta'; value: string }
type Posted = { adjustment_number: string; items: { inventory_item_id: string; quantity_before: string; quantity_after: string }[] }

/** Stock adjustment (m7-spec Frontend 3): pick items, new quantity or ± change, mandatory reason, confirm summary. */
export default function AdjustPage() {
  const { branches, branchId, setBranchId } = useInventoryBranch()
  const navigate = useNavigate()
  const { locations, locationId, setLocationId } = useLocationPick(branchId)
  const items = useLoad(useCallback(() => (branchId ? api<StockItem[]>('/inventory/items', { query: { branch_id: branchId, status: 'active', ...locQuery(locationId) } }) : Promise.resolve([])), [branchId, locationId]))
  const [type, setType] = useState<'adjustment' | 'opening'>('adjustment')
  const [lines, setLines] = useState<Line[]>([])
  const [pick, setPick] = useState('')
  const [reason, setReason] = useState('')
  const [confirming, setConfirming] = useState(false)
  const [key, setKey] = useState(() => crypto.randomUUID())
  const [posted, setPosted] = useState<Posted | null>(null)
  const { busy, error, fields, run, setError } = useSubmit()
  const byId = new Map((items.data ?? []).map((i) => [i.id, i]))

  const after = (l: Line) => {
    const on = Number(byId.get(l.id)?.on_hand ?? 0)
    return l.mode === 'set' ? Number(l.value) : on + Number(l.value)
  }
  const valid = lines.length > 0 && reason.trim().length >= 3 && lines.every((l) => isQty(l.value, l.mode === 'delta') && !(l.mode === 'delta' && Number(l.value) === 0))
  const edit = (i: number, patch: Partial<Line>) => { setConfirming(false); setLines(lines.map((l, j) => (j === i ? { ...l, ...patch } : l))) }

  const submit = async (e: FormEvent) => {
    e.preventDefault()
    if (!valid) { setError('Add at least one item with a valid quantity, and a reason of 3 or more characters.'); return }
    if (!confirming) { setConfirming(true); return }
    let result: Posted | null = null
    const ok = await run(async () => {
      result = await api<Posted>(`/branches/${branchId}/stock/${type === 'opening' ? 'opening' : 'adjustments'}`, {
        method: 'POST', headers: { 'Idempotency-Key': key },
        body: { ...locQuery(locationId), reason: reason.trim(), items: lines.map((l) => (l.mode === 'set' ? { inventory_item_id: l.id, quantity_after: l.value.trim() } : { inventory_item_id: l.id, delta: l.value.trim() })) },
      })
    })
    setConfirming(false)
    if (ok) { setPosted(result); setLines([]); setReason(''); setKey(crypto.randomUUID()); items.reload() }
  }

  if (!branches.length) return <><PageHeader title="Adjust stock" /><p className="text-slate-500">You have no branch with inventory access.</p></>

  return (
    <>
      <Link to="/admin/inventory" className="mb-2 inline-block text-sm underline">← Stock</Link>
      <PageHeader title="Adjust stock" />
      {posted && (
        <Notice tone="success">
          {type === 'opening' ? 'Opening stock' : 'Adjustment'} {posted.adjustment_number} posted.{' '}
          {posted.items.map((i) => `${byId.get(i.inventory_item_id)?.name ?? 'Item'}: ${qty(i.quantity_before)} → ${qty(i.quantity_after)}`).join(' · ')}
          <button className="ml-2 underline" onClick={() => navigate('/admin/inventory')}>Back to stock</button>
        </Notice>
      )}
      <form onSubmit={(e) => void submit(e)}>
        <Card>
          <div className="mb-4 flex flex-wrap items-end gap-3">
            {branches.length > 1 && (
              <div className="w-48"><Field label="Branch"><Select value={branchId} onChange={(e) => { setBranchId(e.target.value); setLines([]); setConfirming(false) }}>{branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</Select></Field></div>
            )}
            <LocationSelect locations={locations} value={locationId} onChange={(id) => { setLocationId(id); setLines([]); setConfirming(false) }} />
            <div className="flex gap-1" role="group" aria-label="Type">
              {(['adjustment', 'opening'] as const).map((t) => (
                <button type="button" key={t} aria-pressed={type === t} onClick={() => { setType(t); setConfirming(false); setPosted(null) }}
                  className={`rounded-md border px-3 py-2 text-sm ${type === t ? 'border-slate-900 bg-slate-900 text-white' : 'border-slate-300 bg-white'}`}>{t === 'opening' ? 'Opening stock' : 'Adjustment'}</button>
              ))}
            </div>
          </div>
          {type === 'opening' && <p className="mb-3 text-xs text-slate-500">Opening stock is only for items with no stock history yet in this store.</p>}
          <Status loading={items.loading} error={items.error} onRetry={items.reload} />
          {!items.loading && items.data?.length === 0 && <p className="text-sm text-slate-500">No active stock items. <Link className="underline" to="/admin/inventory">Add one first.</Link></p>}
          {!!items.data?.length && (
            <div className="flex items-end gap-2">
              <div className="w-72">
                <Field label="Add item">
                  <Select value={pick} onChange={(e) => setPick(e.target.value)}>
                    <option value="">Choose…</option>
                    {items.data.filter((i) => !lines.some((l) => l.id === i.id)).map((i) => <option key={i.id} value={i.id}>{i.name} ({i.item_code})</option>)}
                  </Select>
                </Field>
              </div>
              <Button variant="secondary" disabled={!pick || lines.length >= 100} onClick={() => { setLines([...lines, { id: pick, mode: type === 'opening' ? 'set' : 'delta', value: '' }]); setPick(''); setConfirming(false); setPosted(null) }}>Add</Button>
            </div>
          )}
          {!!lines.length && (
            <table className="mt-4 w-full text-left text-sm">
              <thead className="text-slate-600"><tr><th className="py-2">Item</th><th className="py-2 text-right">On hand</th><th className="py-2">Change</th><th className="py-2 text-right">After</th><th /></tr></thead>
              <tbody>
                {lines.map((l, i) => {
                  const it = byId.get(l.id)
                  const ok = isQty(l.value, l.mode === 'delta')
                  return (
                    <tr key={l.id} className="border-t border-slate-100">
                      <td className="py-2 font-medium">{it?.name}</td>
                      <td className="py-2 text-right tabular-nums">{qty(it?.on_hand)} {it?.unit}</td>
                      <td className="py-2">
                        <div className="flex gap-2">
                          {type === 'adjustment' && (
                            <Select aria-label={`How to change ${it?.name}`} value={l.mode} onChange={(e) => edit(i, { mode: e.target.value as Line['mode'] })}>
                              <option value="delta">Add / remove (±)</option><option value="set">Set count to</option>
                            </Select>
                          )}
                          <Input aria-label={`Quantity for ${it?.name}`} inputMode="decimal" value={l.value} placeholder={l.mode === 'delta' ? '-2 or 5' : '24'}
                            aria-invalid={!!l.value && !ok} onChange={(e) => edit(i, { value: e.target.value })} />
                        </div>
                        {fields[`items.${i}.quantity_after`]?.[0] && <span className="text-xs text-red-700">{fields[`items.${i}.quantity_after`][0]}</span>}
                        {fields[`items.${i}.delta`]?.[0] && <span className="text-xs text-red-700">{fields[`items.${i}.delta`][0]}</span>}
                      </td>
                      <td className={`py-2 text-right tabular-nums ${ok && after(l) < 0 ? 'text-red-700' : ''}`}>{ok ? qty(after(l)) : '—'}</td>
                      <td className="py-2 text-right"><Button variant="secondary" aria-label={`Remove ${it?.name}`} onClick={() => { setLines(lines.filter((_, j) => j !== i)); setConfirming(false) }}>✕</Button></td>
                    </tr>
                  )
                })}
              </tbody>
            </table>
          )}
          <div className="mt-4"><Field label="Reason (required)" error={fields.reason}><Textarea value={reason} maxLength={255} onChange={(e) => { setReason(e.target.value); setConfirming(false) }} placeholder="e.g. Weekly count, breakage, expired" /></Field></div>
        </Card>
        {confirming && (
          <Notice>Post {type === 'opening' ? 'opening stock' : 'this adjustment'} for {lines.length} item{lines.length === 1 ? '' : 's'}? {lines.map((l) => `${byId.get(l.id)?.name}: ${qty(byId.get(l.id)?.on_hand)} → ${qty(after(l))}`).join(' · ')}. Posted adjustments can’t be edited.</Notice>
        )}
        <FormError error={error} />
        <div className="mt-3 flex justify-end gap-2">
          {confirming && <Button variant="secondary" onClick={() => setConfirming(false)}>Back</Button>}
          <Button type="submit" disabled={busy || !lines.length}>{busy ? 'Posting…' : confirming ? 'Confirm and post' : 'Review'}</Button>
        </div>
      </form>
    </>
  )
}
