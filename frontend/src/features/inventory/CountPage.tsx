import { useCallback, useState } from 'react'
import { Link, useParams, useSearchParams } from 'react-router-dom'
import { api } from '../../shared/api'
import { formatDateTime, formatRs } from '../../shared/format'
import { useLoad, useSubmit } from '../../shared/hooks'
import { Badge, Button, ConfirmModal, FormError, Input, Notice, PageHeader, Select, Status } from '../../shared/ui'
import { COUNT_STATUS, type CountLine, type StockCount } from './countShared'
import { isQty, qty, useInventoryBranch, useInventoryCan } from './inventoryShared'

type OptUnit = { unit_id: string; abbreviation: string; factor_to_base: string }
type Entry = { quantity: string; unit_id: string }

/** One stock count (m11-spec §a): enter counted quantities (tablet-friendly), submit, then post with the variance table, or cancel. */
export default function CountPage() {
  const { countId = '' } = useParams()
  const [params] = useSearchParams()
  const { branches, branchId: fallback } = useInventoryBranch('inventory.adjust')
  const branchId = branches.some((b) => b.id === params.get('branch')) ? params.get('branch')! : fallback
  const count = useLoad(useCallback(() => api<StockCount>(`/branches/${branchId}/stock/counts/${countId}`), [branchId, countId]))
  const canWaste = useInventoryCan()('inventory.wastage')
  const [notice, setNotice] = useState<string | null>(null)
  // Extra units come from the wastage options list when the user may record wastage; otherwise counts are entered in base units.
  const units = useLoad(useCallback(() => (canWaste
    ? api<{ items: { id: string; units: OptUnit[] }[] }>(`/branches/${branchId}/stock/wastage/options`).then((o) => new Map(o.items.map((i) => [i.id, i.units])))
    : Promise.resolve(new Map<string, OptUnit[]>())), [canWaste, branchId]))

  return (
    <>
      <Link to="/admin/inventory/counts" className="mb-2 inline-block text-sm underline">← Stock counts</Link>
      <Status loading={count.loading} error={count.error} onRetry={count.reload} />
      {count.data && <CountBody key={count.data.status + (count.data.lines ?? []).map((l) => l.counted_quantity).join()} branchId={branchId} count={count.data} units={units.data ?? new Map()} notice={notice} setNotice={setNotice} onChanged={count.reload} />}
    </>
  )
}

function CountBody({ branchId, count, units, notice, setNotice, onChanged }: { branchId: string; count: StockCount; units: Map<string, OptUnit[]>; notice: string | null; setNotice: (n: string | null) => void; onChanged: () => void }) {
  const lines = count.lines ?? []
  const [entries, setEntries] = useState<Record<string, Entry>>(() => Object.fromEntries(lines.map((l) => [l.inventory_item_id, { quantity: l.counted_quantity == null ? '' : String(Number(l.counted_quantity)), unit_id: l.unit_id ?? '' }])))
  const [dirty, setDirty] = useState(false)
  const [filter, setFilter] = useState('')
  const [confirm, setConfirm] = useState<'post' | 'cancel' | null>(null)
  const { busy, error, run, setError } = useSubmit()
  const draft = count.status === 'draft'
  const [label, tone] = COUNT_STATUS[count.status]
  const counted = lines.filter((l) => l.counted_qty != null).length
  const shown = lines.filter((l) => !filter || `${l.name} ${l.item_code}`.toLowerCase().includes(filter.toLowerCase()))

  const save = async () => {
    const bad = lines.find((l) => entries[l.inventory_item_id]?.quantity && !isQty(entries[l.inventory_item_id].quantity))
    if (bad) { setError(`${bad.name}: enter a number with up to 3 decimals, or leave it empty.`); return false }
    const ok = await run(() => api(`/branches/${branchId}/stock/counts/${count.id}/lines`, {
      method: 'PUT',
      body: { lines: lines.map((l) => { const e = entries[l.inventory_item_id]; return { inventory_item_id: l.inventory_item_id, counted_quantity: e?.quantity.trim() || null, unit_id: e?.unit_id || null } }) },
    }))
    if (ok) setDirty(false)
    return ok
  }
  const step = async (action: 'submit' | 'post' | 'cancel') => {
    if (action === 'submit' && dirty && !(await save())) return
    const ok = await run(() => api(`/branches/${branchId}/stock/counts/${count.id}/${action}`, { method: 'POST' }))
    setConfirm(null)
    if (ok) { setNotice(action === 'submit' ? 'Count submitted. Review the variances, then post it.' : action === 'post' ? 'Count posted. Stock now matches what was counted.' : 'Count cancelled.'); onChanged() }
  }

  return (
    <>
      <PageHeader title={`Stock count ${count.count_number}`}><Badge tone={tone}>{label}</Badge></PageHeader>
      <p className="mb-3 text-sm text-slate-600">
        Started {formatDateTime(count.created_at)}{count.submitted_at && ` · submitted ${formatDateTime(count.submitted_at)}`}{count.posted_at && ` · posted ${formatDateTime(count.posted_at)}`}
        {count.note && ` · ${count.note}`} · {counted} of {lines.length} counted
        {count.variance_value != null && <> · variance value <span className="font-medium">{formatRs(count.variance_value)}</span></>}
      </p>
      {notice && <Notice tone="success">{notice}</Notice>}
      {draft && <p className="mb-3 text-xs text-slate-500">Leave an item empty if you did not count it; it will not change. Save as you go.</p>}
      <div className="mb-3 w-64"><Input type="search" aria-label="Find item" placeholder="Find item" value={filter} onChange={(e) => setFilter(e.target.value)} /></div>
      <div className="overflow-x-auto rounded-lg border border-slate-200 bg-white">
        <table className="w-full text-left text-sm">
          <thead className="bg-slate-50 text-slate-600">
            <tr><th className="p-3">Item</th><th className="p-3 text-right">System</th><th className="p-3">Counted</th><th className="p-3 text-right">Variance</th></tr>
          </thead>
          <tbody>
            {shown.map((l) => <Row key={l.inventory_item_id} line={l} draft={draft} entry={entries[l.inventory_item_id]} units={units.get(l.inventory_item_id)}
              onChange={(e) => { setEntries({ ...entries, [l.inventory_item_id]: e }); setDirty(true); setNotice(null) }} />)}
          </tbody>
        </table>
      </div>
      <FormError error={error} />
      <div className="mt-3 flex flex-wrap justify-end gap-2">
        {(draft || count.status === 'submitted') && <Button variant="danger" disabled={busy} onClick={() => setConfirm('cancel')}>Cancel count</Button>}
        {draft && <Button variant="secondary" size="lg" disabled={busy || !dirty} onClick={() => void save().then((ok) => ok && onChanged())}>{busy ? 'Saving…' : dirty ? 'Save' : 'Saved'}</Button>}
        {draft && <Button size="lg" disabled={busy} onClick={() => void step('submit')}>Submit count</Button>}
        {count.status === 'submitted' && <Button size="lg" disabled={busy} onClick={() => setConfirm('post')}>Post count</Button>}
      </div>
      {confirm && (
        <ConfirmModal title={confirm === 'post' ? 'Post this count?' : 'Cancel this count?'} danger={confirm === 'cancel'} busy={busy} error={error}
          body={confirm === 'post' ? 'Each item with a variance gets a stock-count movement, allowing for sales since the count started. Posted counts cannot be changed.' : 'Nothing will change in stock. A cancelled count is kept for the record.'}
          confirmLabel={confirm === 'post' ? 'Post count' : 'Cancel count'} onConfirm={() => void step(confirm)} onClose={() => setConfirm(null)} />
      )}
    </>
  )
}

function Row({ line: l, draft, entry, units, onChange }: { line: CountLine; draft: boolean; entry?: Entry; units?: OptUnit[]; onChange: (e: Entry) => void }) {
  const e = entry ?? { quantity: '', unit_id: '' }
  const ok = !e.quantity || isQty(e.quantity)
  const factor = Number(units?.find((u) => u.unit_id === e.unit_id)?.factor_to_base ?? 1)
  // Live variance while typing; the server's figure once saved.
  const live = draft && e.quantity && ok ? Number(e.quantity) * factor - Number(l.system_qty) : null
  const variance = live ?? (l.variance == null ? null : Number(l.variance))
  return (
    <tr className="border-t border-slate-100">
      <td className="p-3 font-medium">{l.name}<span className="block text-xs font-normal text-slate-500">{l.item_code}</span></td>
      <td className="p-3 text-right tabular-nums">{qty(l.system_qty)} {l.base_unit}</td>
      <td className="p-3">
        {draft ? (
          <div className="flex gap-2">
            <div className="w-28"><Input aria-label={`Counted ${l.name}`} inputMode="decimal" className="py-2.5" value={e.quantity} aria-invalid={!ok} onChange={(x) => onChange({ ...e, quantity: x.target.value })} /></div>
            {units && units.length > 1 ? (
              <div className="w-24"><Select aria-label={`Unit for ${l.name}`} value={e.unit_id || units[0].unit_id} onChange={(x) => onChange({ ...e, unit_id: x.target.value === units[0].unit_id ? '' : x.target.value })}>
                {units.map((u) => <option key={u.unit_id} value={u.unit_id}>{u.abbreviation}</option>)}
              </Select></div>
            ) : <span className="self-center text-slate-500">{l.base_unit}</span>}
          </div>
        ) : l.counted_qty == null ? <span className="text-slate-400">Not counted</span> : <span className="tabular-nums">{qty(l.counted_qty)} {l.base_unit}</span>}
      </td>
      <td className={`p-3 text-right tabular-nums ${variance == null ? 'text-slate-400' : variance < 0 ? 'text-red-700' : variance > 0 ? 'text-emerald-700' : ''}`}>
        {variance == null ? '—' : `${variance > 0 ? '+' : ''}${qty(variance)}`}
      </td>
    </tr>
  )
}
