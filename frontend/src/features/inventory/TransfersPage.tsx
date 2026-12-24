import { useCallback, useState, type FormEvent } from 'react'
import { api } from '../../shared/api'
import { formatDateTime, formatRs } from '../../shared/format'
import { useLoad, useSubmit } from '../../shared/hooks'
import { useAuth } from '../../shared/use-auth'
import { Badge, Button, ConfirmModal, Field, FormError, Input, Modal, PageHeader, Pagination, Select, Status } from '../../shared/ui'
import { isQty, qty, useInventoryBranch, useLocations, useUnits } from './inventoryShared'
import { useActiveItems } from './purchasingShared'
import { flowPage, TRANSFER_STATUS, useFlowCan, type Transfer, type TransferStatus } from './stockFlowShared'

/**
 * Stock transfers (m11-spec slice d): between stores of a branch (posted at once) or to another branch (in transit until the
 * receiving branch receives it, or the sender cancels). Create sends an Idempotency-Key. Gated by inventory.transfer.
 */
export default function TransfersPage() {
  const can = useFlowCan()
  const { branches, branchId, setBranchId } = useInventoryBranch()
  const [direction, setDirection] = useState<'' | 'in' | 'out'>('')
  const [status, setStatus] = useState<TransferStatus | ''>('')
  const [page, setPage] = useState(1)
  const [creating, setCreating] = useState(false)
  const [open, setOpen] = useState<string | null>(null)
  const list = useLoad(useCallback(() => (branchId
    ? flowPage<Transfer>(`/branches/${branchId}/stock/transfers`, { query: { page, per_page: 25, direction: direction || undefined, status: status || undefined } })
    : Promise.resolve({ items: [], meta: { total: 0, page: 1, per_page: 25 } })), [branchId, page, direction, status]))
  if (!branches.length) return <><PageHeader title="Stock transfers" /><p className="text-slate-500">You have no branch with inventory access.</p></>
  return (
    <>
      <PageHeader title="Stock transfers">{can('inventory.transfer') && <Button onClick={() => setCreating(true)}>New transfer</Button>}</PageHeader>
      <div className="mb-4 flex flex-wrap items-end gap-3">
        {branches.length > 1 && <div className="w-48"><Field label="Branch"><Select value={branchId} onChange={(e) => { setBranchId(e.target.value); setPage(1) }}>{branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</Select></Field></div>}
        <div className="w-44"><Field label="Direction"><Select value={direction} onChange={(e) => { setDirection(e.target.value as '' | 'in' | 'out'); setPage(1) }}>
          <option value="">All</option><option value="out">Sent from here</option><option value="in">Coming in from other branches</option></Select></Field></div>
        <div className="w-40"><Field label="Status"><Select value={status} onChange={(e) => { setStatus(e.target.value as TransferStatus | ''); setPage(1) }}>
          <option value="">All</option>{Object.entries(TRANSFER_STATUS).map(([k, v]) => <option key={k} value={k}>{v.label}</option>)}</Select></Field></div>
      </div>
      <Status loading={list.loading} error={list.error} empty={!list.loading && list.data?.items.length === 0} onRetry={list.reload} />
      {!!list.data?.items.length && (
        <div className="overflow-x-auto rounded-lg border border-slate-200 bg-white">
          <table className="w-full text-left text-sm">
            <thead className="bg-slate-50 text-slate-600"><tr><th className="p-3">Transfer</th><th className="p-3">From</th><th className="p-3">To</th><th className="p-3">Status</th><th className="p-3">Created</th><th className="p-3 text-right">Value</th></tr></thead>
            <tbody>
              {list.data.items.map((t) => (
                <tr key={t.id} className="border-t border-slate-100">
                  <td className="p-3"><button type="button" className="font-medium text-blue-700 underline" onClick={() => setOpen(t.id)}>{t.transfer_number}</button></td>
                  <td className="p-3">{place(t, 'from')}</td><td className="p-3">{place(t, 'to')}</td>
                  <td className="p-3"><Badge tone={TRANSFER_STATUS[t.status].tone}>{TRANSFER_STATUS[t.status].label}</Badge></td>
                  <td className="p-3">{formatDateTime(t.created_at)}</td><td className="p-3 text-right tabular-nums">{formatRs(t.total_cost ?? '0')}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
      {list.data && <Pagination page={page} total={list.data.meta.total} perPage={25} onPage={setPage} />}
      {creating && <TransferForm branchId={branchId} onClose={() => setCreating(false)} onDone={(t) => { setCreating(false); list.reload(); setOpen(t.id) }} />}
      {open && <TransferModal branchId={branchId} transferId={open} onClose={() => setOpen(null)} onChanged={list.reload} />}
    </>
  )
}

const place = (t: Transfer, side: 'from' | 'to') => (t.is_internal ? t[`${side}_location_name`] : `${t[`${side}_branch_name`]} · ${t[`${side}_location_name`]}`) ?? '—'

type Line = { inventory_item_id: string; quantity: string; unit_id: string }

function TransferForm({ branchId, onClose, onDone }: { branchId: string; onClose: () => void; onDone: (t: Transfer) => void }) {
  const { branchesFor } = useAuth()
  const targets = branchesFor('inventory.view')
  const [toBranch, setToBranch] = useState(branchId)
  const [fromLoc, setFromLoc] = useState('')
  const [toLoc, setToLoc] = useState('')
  const [note, setNote] = useState('')
  const [lines, setLines] = useState<Line[]>([])
  const [pick, setPick] = useState('')
  const [key] = useState(() => crypto.randomUUID())
  const fromStores = useLocations(branchId)
  const toStores = useLocations(toBranch)
  const units = useUnits(branchId)
  const { busy, error, fields, run, setError } = useSubmit()
  const internal = toBranch === branchId
  const active = (l: { status: string }) => l.status === 'active'
  const fromList = (fromStores.data ?? []).filter(active)
  const toList = (toStores.data ?? []).filter(active)
  const fromId = fromLoc || fromList.find((l) => l.is_default)?.id || ''
  const items = useActiveItems(branchId, fromId)
  const itemName = (id: string) => items.data?.find((i) => i.id === id)
  const edit = (i: number, patch: Partial<Line>) => setLines(lines.map((l, j) => (j === i ? { ...l, ...patch } : l)))
  const submit = async (e: FormEvent) => {
    e.preventDefault()
    if (internal && (!toLoc || toLoc === fromId)) { setError('Choose a different store to move the stock to.'); return }
    if (!lines.length || lines.some((l) => !isQty(l.quantity) || Number(l.quantity) <= 0)) { setError('Add at least one item, each with a quantity above 0 (up to 3 decimals).'); return }
    let made: Transfer | null = null
    const ok = await run(async () => {
      made = await api<Transfer>(`/branches/${branchId}/stock/transfers`, {
        method: 'POST', headers: { 'Idempotency-Key': key },
        body: { from_location_id: fromId || null, to_branch_id: toBranch, to_location_id: toLoc || null, note: note.trim() || null,
          items: lines.map((l) => ({ inventory_item_id: l.inventory_item_id, quantity: l.quantity.trim(), unit_id: l.unit_id || null })) },
      })
    })
    if (ok && made) onDone(made)
  }
  return (
    <Modal title="New stock transfer" onClose={onClose} wide>
      <form onSubmit={(e) => void submit(e)} className="space-y-3">
        <FormError error={error} />
        <div className="grid gap-3 sm:grid-cols-3">
          <Field label="From store" error={fields.from_location_id}><Select value={fromId} onChange={(e) => setFromLoc(e.target.value)}>{fromList.map((l) => <option key={l.id} value={l.id}>{l.name}</option>)}</Select></Field>
          <Field label="To branch" error={fields.to_branch_id}><Select value={toBranch} onChange={(e) => { setToBranch(e.target.value); setToLoc('') }}>{targets.map((b) => <option key={b.id} value={b.id}>{b.id === branchId ? `${b.name} (this branch)` : b.name}</option>)}</Select></Field>
          <Field label="To store" error={fields.to_location_id}><Select value={toLoc} onChange={(e) => setToLoc(e.target.value)}>
            {internal ? <option value="">Choose a store</option> : <option value="">Default store</option>}
            {toList.filter((l) => !internal || l.id !== fromId).map((l) => <option key={l.id} value={l.id}>{l.name}</option>)}</Select></Field>
        </div>
        <p className="text-sm text-slate-600">{internal ? 'Between stores of this branch, stock moves as soon as you save.' : 'To another branch, stock leaves now and is in transit until that branch receives it.'}</p>
        <table className="w-full text-left text-sm">
          <thead className="text-slate-600"><tr><th className="p-2">Item</th><th className="p-2 w-28">Quantity</th><th className="p-2 w-36">Unit</th><th className="p-2"><span className="sr-only">Remove</span></th></tr></thead>
          <tbody>
            {lines.map((l, i) => (
              <tr key={l.inventory_item_id} className="border-t border-slate-100">
                <td className="p-2">{itemName(l.inventory_item_id)?.name}</td>
                <td className="p-2"><Input aria-label={`Quantity ${itemName(l.inventory_item_id)?.name ?? ''}`} inputMode="decimal" value={l.quantity} onChange={(e) => edit(i, { quantity: e.target.value })} /></td>
                <td className="p-2"><Select aria-label={`Unit ${itemName(l.inventory_item_id)?.name ?? ''}`} value={l.unit_id} onChange={(e) => edit(i, { unit_id: e.target.value })}>
                  <option value="">{itemName(l.inventory_item_id)?.unit ?? 'Base unit'}</option>{(units.data ?? []).map((u) => <option key={u.id} value={u.id}>{u.abbreviation}</option>)}</Select></td>
                <td className="p-2 text-right"><Button variant="secondary" onClick={() => setLines(lines.filter((_, j) => j !== i))}>Remove</Button></td>
              </tr>
            ))}
          </tbody>
        </table>
        <div className="flex items-end gap-2">
          <div className="w-72"><Field label="Add item"><Select value={pick} onChange={(e) => setPick(e.target.value)}><option value="">Choose an item</option>
            {(items.data ?? []).filter((i) => !lines.some((l) => l.inventory_item_id === i.id)).map((i) => <option key={i.id} value={i.id}>{i.name} ({qty(i.on_hand)} {i.unit})</option>)}</Select></Field></div>
          <Button variant="secondary" disabled={!pick} onClick={() => { setLines([...lines, { inventory_item_id: pick, quantity: '1', unit_id: '' }]); setPick('') }}>Add</Button>
        </div>
        <Field label="Note" error={fields.note}><Input value={note} onChange={(e) => setNote(e.target.value)} maxLength={255} /></Field>
        <div className="flex justify-end gap-2"><Button variant="secondary" onClick={onClose}>Cancel</Button><Button type="submit" disabled={busy}>{busy ? 'Saving…' : internal ? 'Move stock' : 'Send transfer'}</Button></div>
      </form>
    </Modal>
  )
}

function TransferModal({ branchId, transferId, onClose, onChanged }: { branchId: string; transferId: string; onClose: () => void; onChanged: () => void }) {
  const can = useFlowCan()
  const t = useLoad(useCallback(() => api<Transfer>(`/branches/${branchId}/stock/transfers/${transferId}`), [branchId, transferId]))
  const [confirm, setConfirm] = useState<'receive' | 'cancel' | null>(null)
  const { busy, error, run } = useSubmit()
  const d = t.data
  const act = (a: 'receive' | 'cancel') => void run(() => api(`/branches/${branchId}/stock/transfers/${transferId}/${a}`, { method: 'POST' })).then((ok) => { if (ok) { setConfirm(null); t.reload(); onChanged() } })
  return (
    <Modal title={d ? `Transfer ${d.transfer_number}` : 'Transfer'} onClose={onClose} wide>
      <Status loading={t.loading} error={t.error} onRetry={t.reload} />
      {d && (
        <div className="space-y-3 text-sm">
          <p className="flex flex-wrap items-center gap-2"><Badge tone={TRANSFER_STATUS[d.status].tone}>{TRANSFER_STATUS[d.status].label}</Badge> {place(d, 'from')} → {place(d, 'to')}</p>
          <p className="text-xs text-slate-500">Created {formatDateTime(d.created_at)}{d.received_at && ` · received ${formatDateTime(d.received_at)}`}{d.cancelled_at && ` · cancelled ${formatDateTime(d.cancelled_at)}`}{d.note && ` · ${d.note}`}</p>
          <table className="w-full text-left">
            <thead className="text-slate-600"><tr><th className="p-2">Item</th><th className="p-2 text-right">Quantity</th><th className="p-2 text-right">Cost per base unit</th></tr></thead>
            <tbody>{d.items?.map((l) => <tr key={l.id} className="border-t border-slate-100"><td className="p-2">{l.name}</td><td className="p-2 text-right tabular-nums">{qty(l.quantity)} {l.unit}</td><td className="p-2 text-right tabular-nums">{formatRs(l.base_unit_cost)}</td></tr>)}</tbody>
          </table>
          <p className="text-right font-semibold tabular-nums">Value {formatRs(d.total_cost ?? '0')}</p>
          {d.status === 'in_transit' && can('inventory.transfer') && (
            <div className="flex justify-end gap-2">
              {d.from_branch_id === branchId && <Button variant="danger" onClick={() => setConfirm('cancel')}>Cancel transfer</Button>}
              {d.to_branch_id === branchId && <Button onClick={() => setConfirm('receive')}>Receive</Button>}
            </div>
          )}
          {d.status === 'in_transit' && d.from_branch_id === branchId && <p className="text-xs text-slate-500">The receiving branch must receive it. Cancelling puts the stock back in {d.from_location_name}.</p>}
        </div>
      )}
      {confirm && d && (
        <ConfirmModal title={confirm === 'receive' ? 'Receive this transfer?' : 'Cancel this transfer?'} danger={confirm === 'cancel'} busy={busy} error={error}
          body={confirm === 'receive' ? `All items are added to ${d.to_location_name}. Partial receiving isn’t supported.` : `The stock goes back to ${d.from_location_name}. This cannot be undone.`}
          confirmLabel={confirm === 'receive' ? 'Receive all' : 'Cancel transfer'} onClose={() => setConfirm(null)} onConfirm={() => act(confirm)} />
      )}
    </Modal>
  )
}
