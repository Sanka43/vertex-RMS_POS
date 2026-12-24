import { useCallback, useState, type FormEvent } from 'react'
import { api, apiPage } from '../../shared/api'
import { formatDateTime } from '../../shared/format'
import { useLoad, useSubmit } from '../../shared/hooks'
import { Button, Card, Field, FormError, Input, Notice, PageHeader, Select, Status, Textarea } from '../../shared/ui'
import { isQty, locQuery, qty, useInventoryBranch, WASTAGE_REASONS, type Location, type WastageReason } from './inventoryShared'

type OptUnit = { unit_id: string; abbreviation: string; factor_to_base: string }
type OptItem = { id: string; name: string; item_code: string; units: OptUnit[] }
type Options = { locations: Location[]; items: OptItem[] }
type Record_ = {
  id: string; wastage_number: string; location_id: string; reason: WastageReason; note: string | null; created_at: string
  items: { inventory_item_id: string; name: string; quantity: string; unit: string | null; base_quantity: string }[]
}
type Line = { id: string; unit_id: string; quantity: string }

/** Wastage (m11-spec §a): record what was thrown away, and list recent records. Kitchen-friendly: large targets, no stock figures. */
export default function WastagePage() {
  const { branches, branchId, setBranchId } = useInventoryBranch('inventory.wastage')
  const options = useLoad(useCallback(() => (branchId ? api<Options>(`/branches/${branchId}/stock/wastage/options`) : Promise.resolve(null)), [branchId]))
  const [locationId, setLocationId] = useState('')
  const [reason, setReason] = useState<WastageReason | ''>('')
  const [note, setNote] = useState('')
  const [lines, setLines] = useState<Line[]>([])
  const [pick, setPick] = useState('')
  const [key, setKey] = useState(() => crypto.randomUUID())
  const [done, setDone] = useState<Record_ | null>(null)
  const [page, setPage] = useState(1)
  const { busy, error, fields, run, setError } = useSubmit()
  const items = options.data?.items ?? []
  const byId = new Map(items.map((i) => [i.id, i]))
  const locations = options.data?.locations ?? []
  const loc = locations.some((l) => l.id === locationId) ? locationId : ''
  const list = useLoad(useCallback(() => (branchId ? apiPage<Record_>(`/branches/${branchId}/stock/wastage`, { query: { per_page: 10, page } }) : Promise.resolve(null)), [branchId, page]))
  const meta = list.data?.meta as unknown as { last_page?: number } | undefined
  const locName = (id: string) => locations.find((l) => l.id === id)?.name ?? ''

  const reset = () => { setLines([]); setReason(''); setNote(''); setKey(crypto.randomUUID()) }
  const edit = (i: number, patch: Partial<Line>) => setLines(lines.map((l, j) => (j === i ? { ...l, ...patch } : l)))

  const submit = async (e: FormEvent) => {
    e.preventDefault()
    setDone(null)
    if (!lines.length) { setError('Add at least one item.'); return }
    if (!reason) { setError('Pick a reason.'); return }
    if (lines.some((l) => !isQty(l.quantity) || Number(l.quantity) <= 0)) { setError('Each quantity needs a number above 0 with up to 3 decimals.'); return }
    if (reason === 'other' && !note.trim()) { setError('Add a note when the reason is Other.'); return }
    let rec: Record_ | null = null
    const ok = await run(async () => {
      rec = await api<Record_>(`/branches/${branchId}/stock/wastage`, {
        method: 'POST', headers: { 'Idempotency-Key': key },
        body: { ...locQuery(loc), reason, note: note.trim() || null, items: lines.map((l) => ({ inventory_item_id: l.id, quantity: l.quantity.trim(), unit_id: l.unit_id })) },
      })
    })
    if (ok) { setDone(rec); reset(); setPage(1); list.reload() }
  }

  if (!branches.length) return <><PageHeader title="Wastage" /><p className="text-slate-500">You have no branch where you can record wastage.</p></>

  return (
    <>
      <PageHeader title="Wastage" />
      {done && <Notice tone="success">Wastage {done.wastage_number} recorded: {done.items.map((i) => `${i.name} ${qty(i.quantity)} ${i.unit ?? ''}`).join(' · ')}</Notice>}
      <form onSubmit={(e) => void submit(e)}>
        <Card>
          <div className="mb-4 flex flex-wrap items-end gap-3">
            {branches.length > 1 && (
              <div className="w-48"><Field label="Branch"><Select value={branchId} onChange={(e) => { setBranchId(e.target.value); reset(); setDone(null) }}>{branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</Select></Field></div>
            )}
            {locations.length > 1 && (
              <div className="w-48"><Field label="Store"><Select value={loc} onChange={(e) => setLocationId(e.target.value)}>
                <option value="">{locations.find((l) => l.is_default)?.name ?? 'Default'} (default)</option>
                {locations.filter((l) => !l.is_default).map((l) => <option key={l.id} value={l.id}>{l.name}</option>)}
              </Select></Field></div>
            )}
          </div>
          <fieldset className="mb-4">
            <legend className="mb-2 text-sm font-medium">Reason</legend>
            <div className="flex flex-wrap gap-2">
              {(Object.keys(WASTAGE_REASONS) as WastageReason[]).map((r) => (
                <button type="button" key={r} aria-pressed={reason === r} onClick={() => setReason(r)}
                  className={`min-h-11 rounded-md border px-4 py-2 text-sm ${reason === r ? 'border-slate-900 bg-slate-900 text-white' : 'border-slate-300 bg-white hover:bg-slate-50'}`}>{WASTAGE_REASONS[r]}</button>
              ))}
            </div>
            {fields.reason?.[0] && <p className="mt-1 text-xs text-red-700">{fields.reason[0]}</p>}
          </fieldset>
          <Status loading={options.loading} error={options.error} onRetry={options.reload} />
          {!options.loading && options.data && !items.length && <p className="text-sm text-slate-500">No active stock items yet.</p>}
          {!!items.length && (
            <div className="flex items-end gap-2">
              <div className="w-72">
                <Field label="Add item">
                  <Select value={pick} onChange={(e) => setPick(e.target.value)}>
                    <option value="">Choose…</option>
                    {items.filter((i) => !lines.some((l) => l.id === i.id)).map((i) => <option key={i.id} value={i.id}>{i.name} ({i.item_code})</option>)}
                  </Select>
                </Field>
              </div>
              <Button variant="secondary" size="lg" disabled={!pick || lines.length >= 100} onClick={() => { setLines([...lines, { id: pick, unit_id: byId.get(pick)?.units[0]?.unit_id ?? '', quantity: '' }]); setPick('') }}>Add</Button>
            </div>
          )}
          {!!lines.length && (
            <ul className="mt-4 divide-y divide-slate-100">
              {lines.map((l, i) => {
                const it = byId.get(l.id)
                const unit = it?.units.find((u) => u.unit_id === l.unit_id)
                const base = it?.units[0]
                const ok = isQty(l.quantity) && Number(l.quantity) > 0
                return (
                  <li key={l.id} className="flex flex-wrap items-center gap-2 py-2">
                    <span className="min-w-40 flex-1 font-medium">{it?.name}</span>
                    <div className="w-28"><Input aria-label={`Quantity of ${it?.name}`} inputMode="decimal" value={l.quantity} aria-invalid={!!l.quantity && !ok} onChange={(e) => edit(i, { quantity: e.target.value })} placeholder="0" /></div>
                    <div className="w-24">
                      <Select aria-label={`Unit for ${it?.name}`} value={l.unit_id} onChange={(e) => edit(i, { unit_id: e.target.value })}>
                        {it?.units.map((u) => <option key={u.unit_id} value={u.unit_id}>{u.abbreviation}</option>)}
                      </Select>
                    </div>
                    {ok && unit && base && unit.unit_id !== base.unit_id && <span className="text-xs text-slate-500">= {qty(Number(l.quantity) * Number(unit.factor_to_base))} {base.abbreviation}</span>}
                    <Button variant="secondary" aria-label={`Remove ${it?.name}`} onClick={() => setLines(lines.filter((_, j) => j !== i))}>✕</Button>
                    {fields[`items.${i}.quantity`]?.[0] && <span className="w-full text-xs text-red-700">{fields[`items.${i}.quantity`][0]}</span>}
                  </li>
                )
              })}
            </ul>
          )}
          <div className="mt-4"><Field label={reason === 'other' ? 'Note (required)' : 'Note (optional)'} error={fields.note}><Textarea value={note} maxLength={255} onChange={(e) => setNote(e.target.value)} placeholder="e.g. Fridge 2 failed overnight" /></Field></div>
        </Card>
        <FormError error={error} />
        <div className="mt-3 flex justify-end"><Button type="submit" size="lg" disabled={busy || !lines.length}>{busy ? 'Saving…' : 'Record wastage'}</Button></div>
      </form>

      <h2 className="mt-8 mb-2 text-lg font-semibold">Recent wastage</h2>
      <Status loading={list.loading} error={list.error} empty={list.data?.items.length === 0} onRetry={list.reload} />
      {!!list.data?.items.length && (
        <ul className="divide-y divide-slate-100 rounded-lg border border-slate-200 bg-white text-sm">
          {list.data.items.map((r) => (
            <li key={r.id} className="p-3">
              <div className="flex justify-between gap-2"><span className="font-medium">{r.wastage_number} · {WASTAGE_REASONS[r.reason] ?? r.reason}</span><span className="text-xs text-slate-500">{formatDateTime(r.created_at)}{locations.length > 1 && ` · ${locName(r.location_id)}`}</span></div>
              <div className="text-slate-700">{r.items.map((i) => `${i.name} ${qty(i.quantity)} ${i.unit ?? ''}`).join(' · ')}</div>
              {r.note && <div className="text-xs text-slate-500">{r.note}</div>}
            </li>
          ))}
        </ul>
      )}
      {!!meta?.last_page && meta.last_page > 1 && (
        <div className="mt-3 flex items-center gap-3 text-sm">
          <Button variant="secondary" disabled={page <= 1} onClick={() => setPage(page - 1)}>Newer</Button>
          <span>Page {page} of {meta.last_page}</span>
          <Button variant="secondary" disabled={page >= meta.last_page} onClick={() => setPage(page + 1)}>Older</Button>
        </div>
      )}
    </>
  )
}
