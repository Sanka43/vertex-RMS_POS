import { useState } from 'react'
import { api } from '../../shared/api'
import { formatRs } from '../../shared/format'
import type { Bill, BillSplit, Order, OrderLine } from '../../shared/types'
import { Badge, Button, ConfirmModal, Field, FormError, Modal, Select } from '../../shared/ui'
import { cents, fromCents, usePosSubmit } from './posShared'

/** M10c c2 (docs/m10c-spec.md §c2.3): seat on an open order's line. PATCH .../lines/{line}/seat. */
export function SeatModal({ branchId, order, line, onClose, onDone }: { branchId: string; order: Order; line: OrderLine; onClose: () => void; onDone: (o: Order) => void }) {
  const [seat, setSeat] = useState(line.seat_no ? String(line.seat_no) : '')
  const { busy, error, run } = usePosSubmit()
  const save = async () => {
    let res: Order | null = null
    const ok = await run(async () => { res = await api<Order>(`/branches/${branchId}/orders/${order.id}/lines/${line.id}/seat`, { method: 'PATCH', body: { seat_no: seat ? Number(seat) : null, version: order.version } }) })
    if (ok && res) onDone(res)
  }
  const max = Math.max(order.guest_count ?? 0, 8, line.seat_no ?? 0)
  return (
    <Modal title={`Seat · ${line.item_name}`} onClose={onClose}>
      <Field label="Seat">
        <Select value={seat} onChange={(e) => setSeat(e.target.value)}>
          <option value="">Shared (no seat)</option>
          {Array.from({ length: max }, (_, i) => i + 1).map((n) => <option key={n} value={n}>Seat {n}</option>)}
        </Select>
      </Field>
      <FormError error={error} />
      <div className="mt-4 flex justify-end gap-2">
        <Button variant="secondary" size="lg" onClick={onClose}>Cancel</Button>
        <Button size="lg" disabled={busy || seat === (line.seat_no ? String(line.seat_no) : '')} onClick={() => void save()}>{busy ? 'Saving…' : 'Save'}</Button>
      </div>
    </Modal>
  )
}

/**
 * M10c c2: split an issued bill with no payments. By item: each bill line goes whole to one part
 * (the API also allows fractional sharing; not offered here). By seat: the server builds the parts.
 * Part totals shown before splitting are line totals only; the server shares every column exactly.
 */
export function SplitBillModal({ branchId, order, onClose, onDone, onConflict }: { branchId: string; order: Order; onClose: () => void; onDone: () => void; onConflict: () => void }) {
  const bill = order.bill!
  const lines = bill.lines ?? []
  const seatOf = new Map((order.lines ?? []).map((l) => [l.id, l.seat_no ?? null]))
  const seats = new Set(lines.map((l) => seatOf.get(l.order_line_id)).filter(Boolean))
  const [mode, setMode] = useState<'item' | 'seat'>(seats.size >= 2 ? 'seat' : 'item')
  const [partCount, setPartCount] = useState(2)
  const [assign, setAssign] = useState<Record<string, number>>(() => Object.fromEntries(lines.map((l, i) => [l.id, i === lines.length - 1 && lines.length > 1 ? 2 : 1])))
  const { busy, error, code, run } = usePosSubmit()
  if (code === 'order_version_conflict' || code === 'version_conflict') onConflict()

  const parts = Array.from({ length: partCount }, (_, i) => lines.filter((l) => assign[l.id] === i + 1))
  const emptyPart = mode === 'item' && parts.some((p) => !p.length)

  const submit = async () => {
    const body = mode === 'seat' ? { mode, version: order.version }
      : { mode, version: order.version, parts: parts.map((p, i) => ({ label: `Part ${i + 1}`, lines: p.map((l) => ({ bill_line_id: l.id, quantity: l.quantity })) })) }
    if (await run(() => api<Bill>(`/branches/${branchId}/bills/${bill.id}/split`, { method: 'POST', body }))) onDone()
  }
  const removePart = () => {
    setAssign((a) => Object.fromEntries(Object.entries(a).map(([k, v]) => [k, v === partCount ? partCount - 1 : v])))
    setPartCount((n) => n - 1)
  }

  return (
    <Modal title={`Split bill ${bill.bill_number}`} onClose={onClose}>
      <div role="radiogroup" aria-label="Split by" className="grid grid-cols-2 gap-1 rounded-md bg-slate-100 p-1 text-sm">
        {([['item', 'By item'], ['seat', 'By seat']] as const).map(([m, label]) => (
          <button key={m} role="radio" aria-checked={mode === m} className={`rounded px-3 py-2 font-medium ${mode === m ? 'bg-white shadow' : 'text-slate-600'}`} onClick={() => setMode(m)}>{label}</button>
        ))}
      </div>

      {mode === 'item' && (
        <div className="mt-3">
          <ul className="divide-y divide-slate-100 rounded-md border border-slate-200">
            {lines.map((l) => (
              <li key={l.id} className="flex items-center justify-between gap-2 px-3 py-2 text-sm">
                <span className="min-w-0">{Number(l.quantity)} × {l.description} <span className="text-slate-500">{formatRs(l.total_amount)}</span></span>
                <span className="w-28 shrink-0">
                  <Select aria-label={`Part for ${l.description}`} value={String(assign[l.id] ?? 1)} onChange={(e) => setAssign((a) => ({ ...a, [l.id]: Number(e.target.value) }))}>
                    {Array.from({ length: partCount }, (_, i) => <option key={i} value={i + 1}>Part {i + 1}</option>)}
                  </Select>
                </span>
              </li>
            ))}
          </ul>
          <div className="mt-2 flex gap-2">
            <Button variant="secondary" disabled={partCount >= Math.min(20, lines.length)} onClick={() => setPartCount((n) => n + 1)}>Add part</Button>
            <Button variant="secondary" disabled={partCount <= 2} onClick={removePart}>Remove part</Button>
          </div>
          <ul className="mt-3 text-sm" aria-label="Parts">
            {parts.map((p, i) => (
              <li key={i} className="flex justify-between py-0.5">
                <span>Part {i + 1} · {p.length} {p.length === 1 ? 'item' : 'items'}</span>
                <span className="tabular-nums">{p.length ? formatRs(fromCents(p.reduce((n, l) => n + cents(l.total_amount), 0))) : 'Empty'}</span>
              </li>
            ))}
          </ul>
          <p className="mt-1 text-xs text-slate-500">Service charge, tax and fees are shared out exactly when the bill is split.</p>
        </div>
      )}
      {mode === 'seat' && (seats.size < 2
        ? <p className="mt-3 text-sm text-amber-800">Fewer than two seats are set. Reopen the bill, set seats on the items, then issue it again.</p>
        : <p className="mt-3 text-sm text-slate-600">One bill per seat ({seats.size} seats). Items without a seat are shared evenly between the seats.</p>)}

      <FormError error={error} />
      <div className="mt-4 flex justify-end gap-2">
        <Button variant="secondary" size="lg" onClick={onClose}>Cancel</Button>
        <Button size="lg" disabled={busy || emptyPart || (mode === 'seat' && seats.size < 2)} onClick={() => void submit()}>
          {busy ? 'Splitting…' : `Split into ${mode === 'seat' ? seats.size : partCount}`}
        </Button>
      </div>
    </Modal>
  )
}

/** M10c c2: parts of a split bill, each paid on its own. */
export function SplitParts({ splits, canPay, canUndo, busy, onPay, onUndo }: {
  splits: BillSplit[]; canPay: boolean; canUndo: boolean; busy: boolean; onPay: (s: BillSplit) => void; onUndo: () => void
}) {
  const anyPaid = splits.some((s) => cents(s.paid_total) > 0)
  return (
    <div className="grid gap-2">
      <ul className="divide-y divide-slate-100 rounded-md border border-slate-200 text-sm" aria-label="Split parts">
        {splits.map((s) => {
          const label = s.label ?? `Part ${s.part_no}`
          const paid = cents(s.balance_due) === 0
          return (
            <li key={s.id} className="flex items-center justify-between gap-2 px-3 py-2">
              <span className="min-w-0">
                <span className="font-medium">{label}</span>
                <span className="block text-xs text-slate-500">{formatRs(s.grand_total)}{cents(s.paid_total) > 0 && !paid && ` · paid ${formatRs(s.paid_total)}`}</span>
              </span>
              {paid ? <Badge tone="green">Paid</Badge>
                : canPay && <Button disabled={busy} aria-label={`Pay ${label}`} onClick={() => onPay(s)}>Pay {formatRs(s.balance_due)}</Button>}
            </li>
          )
        })}
      </ul>
      {canUndo && !anyPaid && <Button variant="secondary" size="lg" disabled={busy} onClick={onUndo}>Undo split</Button>}
    </div>
  )
}

export function UndoSplitModal({ branchId, order, onClose, onDone, onConflict }: { branchId: string; order: Order; onClose: () => void; onDone: () => void; onConflict: () => void }) {
  const { busy, error, code, run } = usePosSubmit()
  if (code === 'order_version_conflict' || code === 'version_conflict') onConflict()
  return (
    <ConfirmModal title="Undo split" confirmLabel="Undo split" busy={busy} error={error}
      body="The parts are removed and the bill can be paid in one go, or split again."
      onClose={onClose}
      onConfirm={async () => {
        if (await run(() => api<Bill>(`/branches/${branchId}/bills/${order.bill!.id}/split`, { method: 'DELETE', body: { version: order.version } }))) onDone()
      }} />
  )
}
