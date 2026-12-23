import { useState, type FormEvent } from 'react'
import { api } from '../../shared/api'
import { formatRs } from '../../shared/format'
import type { Bill, Order, Payment } from '../../shared/types'
import { Badge, Button, Field, FormError, Input, Modal, MoneyInput } from '../../shared/ui'
import { ReasonField } from './ReasonField'
import { cents, fromCents, newKey, useBranchCan, usePosBranch, usePosSubmit } from './posShared'
import { OpenShiftModal } from './shift/ShiftModals'
import { useCurrentShift } from './shift/useShift'

type Row = { tmp: string; method: 'cash' | 'card'; amountC: number; tenderedC: number | null; reference: string }
type PayResponse = { bill: Bill; payments: Payment[]; order_status: string }

export default function PayModal({ branchId, order, splitId, canVoid, onClose, onTaken, onPaid }: {
  branchId: string; order: Order; splitId?: string; canVoid: boolean; onClose: () => void; onTaken?: () => void; onPaid: () => void
}) {
  const { q } = usePosBranch()
  const [fullBill, setBill] = useState<Bill>(order.bill!)
  // M10c c2: paying one part of a split bill shows that part's money and takes payments against split_id.
  const part = splitId ? fullBill.splits?.find((s) => s.id === splitId) : undefined
  const bill: Bill = part ? {
    ...fullBill, bill_number: `${fullBill.bill_number} · ${part.label ?? `Part ${part.part_no}`}`, taxes: [],
    subtotal: part.subtotal, discount_total: part.discount_total, service_charge_total: part.service_charge_total, tax_total: part.tax_total,
    grand_total: part.grand_total, paid_total: part.paid_total, balance_due: part.balance_due,
    lines: (fullBill.lines ?? []).flatMap((l) => { const pl = part.lines.find((x) => x.bill_line_id === l.id); return pl ? [{ ...l, quantity: pl.quantity, total_amount: pl.total_amount }] : [] }),
  } : fullBill
  const [version, setVersion] = useState(order.version)
  const [taken, setTaken] = useState<Payment[]>((order.payments ?? []).filter((p) => p.status !== 'void' && (!splitId || p.bill_split_id === splitId)))
  const [rows, setRows] = useState<Row[]>([])
  const [key, setKey] = useState(newKey)
  const [done, setDone] = useState<{ changeC: number } | null>(null)
  const [voiding, setVoiding] = useState<Payment | null>(null)

  const balanceC = cents(bill.balance_due)
  const queuedC = rows.reduce((n, r) => n + r.amountC, 0)
  const remainingC = Math.max(0, balanceC - queuedC)

  const [method, setMethod] = useState<'cash' | 'card'>('cash')
  const [amount, setAmount] = useState(fromCents(balanceC))
  const [tendered, setTendered] = useState('')
  const [reference, setReference] = useState('')
  const [localError, setLocalError] = useState<string | null>(null)
  const { busy, error, code, run, clear } = usePosSubmit()

  // M10a §2.7: cash needs the user's open shift; card never does. Ask before the API refuses.
  const can = useBranchCan(branchId)
  const needsShift = can('pos.shift')
  const { shift, loading: shiftLoading, refresh: refreshShift } = useCurrentShift(branchId, needsShift)
  const noShift = needsShift && !shiftLoading && !shift
  const [askShift, setAskShift] = useState(false)
  const cashBlockedOffline = noShift && !navigator.onLine
  // The API refused cash (stale cached shift): ask for a shift, keeping the payment rows.
  if (code === 'shift_required' && !askShift) { clear(); setAskShift(true); void refreshShift() }

  const amountC = cents(amount)
  const tenderedC = tendered ? cents(tendered) : amountC
  const changeC = method === 'cash' ? Math.max(0, tenderedC - amountC) : 0

  const addRow = (e?: FormEvent) => {
    e?.preventDefault(); setLocalError(null)
    if (method === 'cash' && noShift) { setAskShift(true); return }
    if (amountC <= 0) return setLocalError('Enter an amount.')
    if (amountC > remainingC) return setLocalError(method === 'card' ? 'Card amount can’t be more than the balance' : 'Amount can’t be more than the balance')
    if (method === 'card' && !navigator.onLine) return setLocalError('Card payments need a connection.')
    if (method === 'card' && !reference.trim()) return setLocalError('Enter the card reference.')
    if (method === 'cash' && tenderedC < amountC) return setLocalError('Tendered can’t be less than the amount.')
    setRows((r) => [...r, { tmp: newKey(), method, amountC, tenderedC: method === 'cash' ? tenderedC : null, reference: reference.trim() }])
    const left = remainingC - amountC
    setAmount(fromCents(left)); setTendered(''); setReference('')
  }

  const take = async () => {
    let res: PayResponse | undefined
    const ok = await run(async () => {
      res = await api<PayResponse>(`/branches/${branchId}/bills/${bill.id}/payments`, {
        method: 'POST', headers: { 'Idempotency-Key': key },
        body: {
          version, ...(splitId ? { split_id: splitId } : {}), payments: rows.map((r) => r.method === 'cash'
            ? { method: 'cash', amount: fromCents(r.amountC), tendered: fromCents(r.tenderedC ?? r.amountC) }
            : { method: 'card', amount: fromCents(r.amountC), reference: r.reference }),
        },
      })
    })
    if (!ok || !res) return
    setKey(newKey())
    onTaken?.()
    const change = res.payments.reduce((n, p) => n + cents(p.change_due), 0)
    const partDone = splitId && cents(res.bill.splits?.find((s) => s.id === splitId)?.balance_due ?? '0') === 0
    if (res.order_status === 'paid' || res.bill.status === 'paid' || partDone) { setDone({ changeC: change }); return }
    setBill(res.bill); setTaken((t) => [...t, ...res!.payments]); setRows([]); setVersion((v) => v + 1)
    setAmount(splitId ? (res.bill.splits?.find((s) => s.id === splitId)?.balance_due ?? '0') : res.bill.balance_due)
  }

  if (done) {
    return (
      <Modal title="Paid" onClose={onPaid}>
        <div className="space-y-4 py-4 text-center">
          <p className="text-5xl text-emerald-600" aria-hidden>✓</p>
          <p className="text-xl font-semibold">Paid</p>
          {done.changeC > 0 && <p className="text-3xl font-semibold tabular-nums text-emerald-700">Change due {formatRs(fromCents(done.changeC))}</p>}
          <div className="flex justify-center gap-2 pt-2">
            <Button size="lg" onClick={() => window.open(`/pos/receipt/${bill.id}${q}`, '_blank')}>Print receipt</Button>
            <Button size="lg" variant="secondary" onClick={onPaid}>Done</Button>
          </div>
        </div>
      </Modal>
    )
  }

  const partial = rows.length > 0 && queuedC < balanceC
  return (
    <Modal title={`Pay bill ${bill.bill_number}`} onClose={onClose} wide>
      <div className="grid gap-5 md:grid-cols-2">
        <div className="space-y-2 text-sm">
          <ul className="max-h-40 space-y-0.5 overflow-y-auto text-slate-600">
            {(bill.lines ?? []).map((l) => <li key={l.id} className="flex justify-between gap-2"><span>{Number(l.quantity)} × {l.description}{l.promotion_name && <span className="block text-xs text-emerald-700">{l.promotion_name}</span>}</span><span className="tabular-nums">{formatRs(l.total_amount)}</span></li>)}
          </ul>
          <dl className="space-y-1 border-t border-slate-200 pt-2">
            {cents(bill.discount_total) > 0 && <div className="flex justify-between"><dt>Discount</dt><dd className="tabular-nums">− {formatRs(bill.discount_total)}</dd></div>}
            {cents(bill.service_charge_total) > 0 && <div className="flex justify-between"><dt>Service charge</dt><dd className="tabular-nums">{formatRs(bill.service_charge_total)}</dd></div>}
            {part && cents(bill.tax_total) > 0 && <div className="flex justify-between"><dt>Tax</dt><dd className="tabular-nums">{formatRs(bill.tax_total)}</dd></div>}
            {part && cents(part.delivery_fee) > 0 && <div className="flex justify-between"><dt>Delivery fee</dt><dd className="tabular-nums">{formatRs(part.delivery_fee)}</dd></div>}
            {(bill.taxes ?? []).map((t) => <div key={t.tax_profile_id} className="flex justify-between"><dt>{t.tax_name}{t.is_inclusive && ' (incl.)'}</dt><dd className="tabular-nums">{formatRs(t.tax_amount)}</dd></div>)}
            <div className="flex justify-between font-semibold"><dt>Total</dt><dd className="tabular-nums">{formatRs(bill.grand_total)}</dd></div>
            {cents(bill.paid_total) > 0 && <div className="flex justify-between"><dt>Already paid</dt><dd className="tabular-nums">{formatRs(bill.paid_total)}</dd></div>}
            <div className="flex justify-between pt-1 text-2xl font-semibold"><dt>Balance due</dt><dd className="tabular-nums">{formatRs(bill.balance_due)}</dd></div>
          </dl>
          {taken.length > 0 && (
            <ul className="space-y-1 border-t border-slate-200 pt-2">
              {taken.map((p) => (
                <li key={p.id} className="flex items-center justify-between gap-2">
                  <span><span className="text-emerald-600">✓</span> {p.method === 'cash' ? 'Cash' : `Card ${p.reference ?? ''}`}</span>
                  <span className="flex items-center gap-2 tabular-nums">{formatRs(p.amount)}
                    {canVoid && <button className="text-xs text-red-700 underline" onClick={() => setVoiding(p)}>Void</button>}</span>
                </li>
              ))}
            </ul>
          )}
        </div>

        <div className="space-y-3">
          <form onSubmit={addRow} className="space-y-3">
            <div className="flex gap-1" role="group" aria-label="Method">
              {(['cash', 'card'] as const).map((m) => (
                <button type="button" key={m} aria-pressed={method === m} onClick={() => { setMethod(m); if (m === 'cash' && noShift && !cashBlockedOffline) setAskShift(true) }}
                  disabled={(m === 'card' && !navigator.onLine) || (m === 'cash' && cashBlockedOffline)}
                  title={m === 'card' && !navigator.onLine ? 'Card payments need a connection' : m === 'cash' && cashBlockedOffline ? 'Open a shift before going offline to take cash.' : undefined}
                  className={`flex-1 rounded-md border px-4 py-3 text-sm font-medium ${method === m ? 'border-slate-900 bg-slate-900 text-white' : 'border-slate-300 bg-white'}`}>{m === 'cash' ? 'Cash' : 'Card'}</button>
              ))}
            </div>
            {method === 'cash' && noShift && (
              <p className="rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-900" role="status">
                Cash needs an open shift. {!cashBlockedOffline && <button type="button" className="font-medium underline" onClick={() => setAskShift(true)}>Open shift</button>}
              </p>
            )}
            <Field label="Amount"><MoneyInput value={amount} onChange={(e) => setAmount(e.target.value)} /></Field>
            <div className="flex flex-wrap gap-2">
              <Button type="button" variant="secondary" onClick={() => setAmount(fromCents(remainingC))}>Full balance</Button>
              {method === 'cash' && [500, 1000, 2000, 5000].map((n) => (
                <Button type="button" key={n} variant="secondary" onClick={() => setTendered(String(n))}>{formatRs(n)}</Button>
              ))}
            </div>
            {method === 'cash' ? (
              <>
                <Field label="Tendered (optional)"><MoneyInput value={tendered} placeholder={amount} onChange={(e) => setTendered(e.target.value)} /></Field>
                {changeC > 0 && <p className="text-2xl font-semibold tabular-nums text-emerald-700">Change: {formatRs(fromCents(changeC))}</p>}
              </>
            ) : (
              <Field label="Card reference"><Input maxLength={40} placeholder="Last 4 digits or slip no." value={reference} onChange={(e) => setReference(e.target.value)} /></Field>
            )}
            <FormError error={localError} />
            <Button type="submit" variant="secondary" size="lg" className="w-full" disabled={remainingC <= 0}>Add payment</Button>
          </form>

          {rows.length > 0 && (
            <ul className="space-y-1 rounded-md border border-slate-200 p-2 text-sm">
              {rows.map((r) => (
                <li key={r.tmp} className="flex items-center justify-between gap-2">
                  <span>{r.method === 'cash' ? `Cash${r.tenderedC && r.tenderedC > r.amountC ? ` · tendered ${formatRs(fromCents(r.tenderedC))}, change ${formatRs(fromCents(r.tenderedC - r.amountC))}` : ''}` : `Card · ${r.reference}`}</span>
                  <span className="flex items-center gap-2 tabular-nums">{formatRs(fromCents(r.amountC))}
                    <button aria-label="Remove payment" className="px-1 text-slate-500" onClick={() => { setRows((x) => x.filter((y) => y.tmp !== r.tmp)); setAmount(fromCents(remainingC + r.amountC)) }}>×</button></span>
                </li>
              ))}
            </ul>
          )}
          <p className="text-sm">Remaining: <strong className="tabular-nums">{formatRs(fromCents(remainingC))}</strong></p>
        </div>
      </div>

      <FormError error={error} />
      {code === 'order_version_conflict' && <p className="text-sm">Close and reopen the pay screen to load the latest bill.</p>}
      <div className="mt-4 flex flex-wrap items-center justify-end gap-2 border-t border-slate-200 pt-4">
        {rows.length > 0 && partial && <span className="mr-auto text-sm text-amber-700">{formatRs(fromCents(balanceC - queuedC))} will still be due</span>}
        <Button variant="secondary" size="lg" onClick={onClose}>Cancel</Button>
        <Button size="lg" disabled={busy || !rows.length} onClick={() => void take()}>
          {busy ? 'Saving…' : `${partial ? 'Take part payment' : 'Take payment'} ${formatRs(fromCents(queuedC || balanceC))}`}
        </Button>
      </div>

      {askShift && (
        <OpenShiftModal branchId={branchId} onClose={() => setAskShift(false)}
          onOpened={() => { setAskShift(false); setMethod('cash') }} />
      )}
      {voiding && (
        <VoidPaymentModal branchId={branchId} payment={voiding} onClose={() => setVoiding(null)}
          onDone={(res) => { setVoiding(null); setBill((b) => ({ ...b, ...res.bill })); setTaken((t) => t.filter((p) => p.id !== voiding.id)); setAmount(splitId ? (res.bill.splits?.find((x) => x.id === splitId)?.balance_due ?? '0') : res.bill.balance_due); setVersion((v) => v + 1) }} />
      )}
    </Modal>
  )
}

function VoidPaymentModal({ branchId, payment, onClose, onDone }: { branchId: string; payment: Payment; onClose: () => void; onDone: (res: { payment: Payment; bill: Bill }) => void }) {
  const [reason, setReason] = useState('')
  const { busy, error, fields, run } = usePosSubmit()
  const submit = async (e: FormEvent) => {
    e.preventDefault()
    let res: { payment: Payment; bill: Bill } | undefined
    if (await run(async () => { res = await api(`/branches/${branchId}/payments/${payment.id}/void`, { method: 'POST', body: { reason: reason.trim() } }) }) && res) onDone(res)
  }
  return (
    <Modal title="Void payment" onClose={onClose}>
      <form onSubmit={(e) => void submit(e)} className="space-y-4">
        <p className="text-sm">{payment.method === 'cash' ? 'Cash' : 'Card'} · {formatRs(payment.amount)} <Badge tone="grey">{payment.received_by?.name ?? ''}</Badge></p>
        <ReasonField value={reason} onChange={setReason} chips={['Wrong amount keyed', 'Wrong method']} error={fields.reason} />
        <FormError error={error} />
        <div className="flex justify-end gap-2">
          <Button variant="secondary" size="lg" onClick={onClose}>Back</Button>
          <Button type="submit" variant="danger" size="lg" disabled={busy || reason.trim().length < 3}>{busy ? 'Saving…' : 'Void payment'}</Button>
        </div>
      </form>
    </Modal>
  )
}
