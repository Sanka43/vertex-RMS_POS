import { useCallback, useState } from 'react'
import { api, apiPage, apiWithMeta, ApiError } from '../../shared/api'
import { formatRs } from '../../shared/format'
import { useLoad } from '../../shared/hooks'
import type { MergeWarning, Order, OrderLine, PosFloor } from '../../shared/types'
import { Badge, Button, ConfirmModal, Field, FormError, Input, Modal, Notice, Select, Status } from '../../shared/ui'
import { cents, fromCents, orderTypeText, posErrorText, shortNo, TABLE_BORDER } from './posShared'

/** docs/m10-ui.md §3–4: hold, transfer, merge and move lines. All send the order version; a stale one is 409. */

type Common = { branchId: string; order: Order; onClose: () => void; onConflict: () => void }

const CONFLICT = 'order_version_conflict'

function useMoveSubmit(onConflict: () => void) {
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const run = async <T,>(action: () => Promise<T>): Promise<T | null> => {
    setBusy(true); setError(null)
    try {
      return await action()
    } catch (e) {
      if (e instanceof ApiError && e.code === CONFLICT) { onConflict(); return null }
      setError(e instanceof ApiError ? posErrorText(e, { forbidden: 'You do not have permission to do this.' }) : 'Something went wrong.')
      return null
    } finally {
      setBusy(false)
    }
  }
  return { busy, error, run }
}

/** Today's open orders of this branch other than this one (for merge and move). */
function useOtherOpenOrders(branchId: string, orderId: string) {
  return useLoad(useCallback(async () => {
    const { items } = await apiPage<Order>(`/branches/${branchId}/orders`, { query: { status: 'open', per_page: 50 } })
    return items.filter((o) => o.id !== orderId)
  }, [branchId, orderId]))
}

const label = (o: Order) => `${shortNo(o.order_number)} · ${o.table ? o.table.code : orderTypeText(o)}`

export function HoldModal({ branchId, order, onClose, onConflict, onDone }: Common & { onDone: (o: Order) => void }) {
  const [text, setText] = useState('')
  const { busy, error, run } = useMoveSubmit(onConflict)
  const park = async () => {
    const res = await run(() => api<Order>(`/branches/${branchId}/orders/${order.id}/hold`, { method: 'POST', body: { version: order.version, label: text.trim() || null } }))
    if (res) onDone(res)
  }
  return (
    <Modal title={`Park order ${shortNo(order.order_number)}`} onClose={() => !busy && onClose()}>
      <form className="space-y-4" onSubmit={(e) => { e.preventDefault(); void park() }}>
        <p className="text-sm text-slate-600">A parked order can’t be sent, billed or paid until it’s resumed. You can still add items.</p>
        <FormError error={error} />
        <Field label="Label (optional)">
          <div className="mb-2 flex flex-wrap gap-2">
            {['Phone order', 'Waiting for friend'].map((c) => <button type="button" key={c} onClick={() => setText(c)} className="rounded-full border border-slate-300 px-3 py-1.5 text-xs hover:bg-slate-100">{c}</button>)}
          </div>
          <Input autoFocus maxLength={60} placeholder="e.g. Blue shirt" value={text} onChange={(e) => setText(e.target.value)} />
        </Field>
        <div className="flex justify-end gap-2">
          <Button variant="secondary" size="lg" onClick={onClose} disabled={busy}>Cancel</Button>
          <Button type="submit" size="lg" disabled={busy}>{busy ? 'Parking…' : 'Park order'}</Button>
        </div>
      </form>
    </Modal>
  )
}

export function TransferModal({ branchId, order, onClose, onConflict, onDone, onMerge }: Common & { onDone: (o: Order) => void; onMerge: () => void }) {
  const tables = useLoad(useCallback(() => api<PosFloor[]>(`/branches/${branchId}/pos/tables`), [branchId]))
  const [pick, setPick] = useState<{ id: string; code: string } | null>(null)
  const { busy, error, run } = useMoveSubmit(onConflict)
  const all = (tables.data ?? []).flatMap((f) => f.tables.map((t) => ({ ...t, floor: f.name })))
  const free = all.filter((t) => t.status === 'available' && t.id !== order.table?.id)

  const move = async () => {
    if (!pick) return
    const res = await run(() => api<Order>(`/branches/${branchId}/orders/${order.id}/transfer`, { method: 'POST', body: { version: order.version, table_id: pick.id } }))
    if (res) onDone(res)
    else { setPick(null); tables.reload() }
  }

  return (
    <Modal title={`Move order ${shortNo(order.order_number)} to another table`} onClose={() => !busy && onClose()} wide>
      <div className="space-y-4">
        <FormError error={error} />
        {tables.loading ? <div className="grid grid-cols-3 gap-2 sm:grid-cols-5">{[1, 2, 3, 4, 5].map((i) => <div key={i} className="h-16 animate-pulse rounded-md bg-slate-100" />)}</div>
          : tables.error ? <Status loading={false} error={tables.error} onRetry={tables.reload} />
          : (
            <>
              {!free.length && <Notice>No free tables. Free a table first, or <button type="button" className="underline" onClick={onMerge}>merge into its order</button> instead.</Notice>}
              <div className="grid max-h-80 grid-cols-3 gap-2 overflow-y-auto sm:grid-cols-5" role="radiogroup" aria-label="Tables">
                {all.filter((t) => t.id !== order.table?.id).map((t) => {
                  const ok = t.status === 'available'
                  return (
                    <button type="button" key={t.id} role="radio" aria-checked={pick?.id === t.id} disabled={!ok || busy} onClick={() => setPick(t)}
                      className={`rounded-md border border-l-4 bg-white p-2 text-left text-sm ${TABLE_BORDER[t.status]} ${pick?.id === t.id ? 'ring-2 ring-slate-900' : ''} disabled:opacity-50`}>
                      <span className="block font-semibold">{t.code}</span>
                      <span className="block text-xs text-slate-500">{ok ? `${t.seats} seats` : t.status.replace(/_/g, ' ')}</span>
                    </button>
                  )
                })}
              </div>
            </>
          )}
        <div className="flex justify-end gap-2">
          <Button variant="secondary" size="lg" onClick={onClose} disabled={busy}>Cancel</Button>
          <Button size="lg" disabled={!pick || busy} onClick={() => void move()}>{busy ? 'Moving…' : pick ? `Move to ${pick.code}` : 'Pick a table'}</Button>
        </div>
      </div>
    </Modal>
  )
}

export function MergeModal({ branchId, order, onClose, onConflict, onDone }: Common & { onDone: (o: Order, warnings: MergeWarning[]) => void }) {
  const others = useOtherOpenOrders(branchId, order.id)
  const [picked, setPicked] = useState<string[]>([])
  const [ack, setAck] = useState(false)
  const [confirm, setConfirm] = useState(false)
  const { busy, error, run } = useMoveSubmit(onConflict)
  const list = others.data ?? []
  const chosen = list.filter((o) => picked.includes(o.id))
  const discounted = chosen.filter((o) => cents(o.discount_total) > 0 || o.discount)
  const subtotalC = cents(order.subtotal) + chosen.reduce((s, o) => s + cents(o.subtotal), 0)
  const target = label(order)

  const merge = async () => {
    const res = await run(() => apiWithMeta<Order>(`/branches/${branchId}/orders/${order.id}/merge`, { method: 'POST', body: { version: order.version, source_order_ids: picked } }))
    setConfirm(false)
    if (res) onDone(res.data, (res.meta.warnings as MergeWarning[] | undefined) ?? [])
    else others.reload()
  }

  return (
    <Modal title={`Merge into order ${target}`} onClose={() => !busy && onClose()} wide>
      <div className="space-y-4">
        <p className="text-sm text-slate-600">Pick the orders to bring into this one. Their items keep their kitchen status.</p>
        <FormError error={error} />
        {others.loading ? <div className="space-y-2">{[1, 2, 3].map((i) => <div key={i} className="h-10 animate-pulse rounded bg-slate-100" />)}</div>
          : others.error ? <Status loading={false} error={others.error} onRetry={others.reload} />
          : !list.length ? <Notice>No other open orders to merge.</Notice>
          : (
            <ul className="max-h-72 divide-y divide-slate-100 overflow-y-auto rounded-md border border-slate-200 text-sm">
              {list.map((o) => {
                const held = !!o.held_at
                return (
                  <li key={o.id}>
                    <label className={`flex items-center gap-3 px-3 py-2.5 ${held ? 'text-slate-400' : ''}`}>
                      <input type="checkbox" disabled={held || picked.length >= 20 && !picked.includes(o.id)} checked={picked.includes(o.id)}
                        onChange={(e) => { setAck(false); setPicked((p) => e.target.checked ? [...p, o.id] : p.filter((x) => x !== o.id)) }} />
                      <span className="flex-1">{label(o)}{held && <span className="ml-2"><Badge tone="amber">Parked</Badge></span>}</span>
                      <span className="tabular-nums">{formatRs(o.grand_total)}</span>
                    </label>
                  </li>
                )
              })}
            </ul>
          )}
        {discounted.length > 0 && (
          <div className="rounded-md border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900" role="alert">
            <p>⚠ Discounts on {discounted.map((o) => `${shortNo(o.order_number)} (${formatRs(o.discount_total)})`).join(' and ')} will be removed. Re-apply them on {shortNo(order.order_number)} after merging.</p>
            <label className="mt-2 flex items-center gap-2 font-medium"><input type="checkbox" checked={ack} onChange={(e) => setAck(e.target.checked)} /> I understand</label>
          </div>
        )}
        {chosen.length > 0 && <p className="text-sm">New total before discounts: <strong className="tabular-nums">{formatRs(fromCents(subtotalC))}</strong></p>}
        <div className="flex justify-end gap-2">
          <Button variant="secondary" size="lg" onClick={onClose} disabled={busy}>Cancel</Button>
          <Button size="lg" disabled={!picked.length || busy || (discounted.length > 0 && !ack)} onClick={() => setConfirm(true)}>
            {`Merge ${picked.length || ''} ${picked.length === 1 ? 'order' : 'orders'}`.replace('  ', ' ')}
          </Button>
        </div>
      </div>
      {confirm && (
        <ConfirmModal title="Merge orders?" body="Merged orders are cancelled and cannot be unmerged. Use Move items to split later." confirmLabel="Merge" busy={busy}
          onConfirm={() => void merge()} onClose={() => setConfirm(false)} />
      )}
    </Modal>
  )
}

export function MoveLinesModal({ branchId, order, onClose, onConflict, onDone }: Common & { onDone: (source: Order, target: Order) => void }) {
  const others = useOtherOpenOrders(branchId, order.id)
  const lines = (order.lines ?? []).filter((l) => !l.voided_at)
  const [picked, setPicked] = useState<string[]>([])
  const [targetId, setTargetId] = useState('')
  const { busy, error, run } = useMoveSubmit(onConflict)
  const targets = (others.data ?? []).filter((o) => !o.held_at)
  const target = targets.find((o) => o.id === targetId)
  const all = picked.length === lines.length
  const count = lines.filter((l) => picked.includes(l.id)).reduce((n, l) => n + Number(l.quantity), 0)

  const move = async () => {
    const res = await run(() => api<{ source: Order; target: Order }>(`/branches/${branchId}/orders/${order.id}/lines/move`, {
      method: 'POST', body: { version: order.version, line_ids: picked, target_order_id: targetId },
    }))
    if (res) onDone(res.source, res.target)
    else others.reload()
  }

  return (
    <Modal title="Move items to another order" onClose={() => !busy && onClose()} wide>
      <div className="space-y-4">
        <p className="text-sm text-slate-600">Items keep their kitchen status.</p>
        <FormError error={error} />
        <ul className="max-h-64 divide-y divide-slate-100 overflow-y-auto rounded-md border border-slate-200 text-sm">
          {lines.map((l: OrderLine) => (
            <li key={l.id}>
              <label className="flex items-center gap-3 px-3 py-2.5">
                <input type="checkbox" checked={picked.includes(l.id)} onChange={(e) => setPicked((p) => e.target.checked ? [...p, l.id] : p.filter((x) => x !== l.id))} />
                <span className="flex-1">
                  {Number(l.quantity)} × {l.item_name}{l.variant_name && l.variant_name !== 'Regular' ? ` (${l.variant_name})` : ''}
                  {!!l.components?.length && <span className="block text-xs text-slate-500">{l.components.map((c) => c.name).join(', ')}</span>}{l.modifiers.length > 0 && <span className="block text-xs text-slate-500">{l.modifiers.map((m) => `+ ${m.option_name}`).join(', ')}</span>}
                </span>
                {l.kitchen_status && <Badge tone="grey">{l.kitchen_status.replace(/_/g, ' ')}</Badge>}
              </label>
            </li>
          ))}
        </ul>
        {others.loading ? <div className="h-10 animate-pulse rounded-md bg-slate-100" />
          : others.error ? <Status loading={false} error={others.error} onRetry={others.reload} />
          : !targets.length ? <Notice>No other open order. Open one on the target table first.</Notice>
          : (
            <Field label="Move to">
              <Select value={targetId} onChange={(e) => setTargetId(e.target.value)}>
                <option value="">Pick an order…</option>
                {targets.map((o) => <option key={o.id} value={o.id}>{label(o)}</option>)}
              </Select>
            </Field>
          )}
        {all && lines.length > 0 && <Notice>You picked every item. Use Merge orders on the other order instead, or leave at least one item here.</Notice>}
        <div className="flex justify-end gap-2">
          <Button variant="secondary" size="lg" onClick={onClose} disabled={busy}>Cancel</Button>
          <Button size="lg" disabled={!picked.length || !target || all || busy} onClick={() => void move()}>
            {busy ? 'Moving…' : target && picked.length ? `Move ${count} ${count === 1 ? 'item' : 'items'} to ${shortNo(target.order_number)}` : 'Move items'}
          </Button>
        </div>
      </div>
    </Modal>
  )
}
