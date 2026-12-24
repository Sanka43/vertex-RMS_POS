import { useCallback, useState, type FormEvent } from 'react'
import { Link, useLocation, useParams } from 'react-router-dom'
import { api } from '../../shared/api'
import { formatDateTime, formatRs } from '../../shared/format'
import { useLoad } from '../../shared/hooks'
import type { BillLine, Order } from '../../shared/types'
import { Badge, Button, Card, Field, FormError, Input, Modal, MoneyInput, Notice, PageHeader, Status } from '../../shared/ui'
import { ReasonField } from './ReasonField'
import { cents, comboPartText, orderGoneMessage, fromCents, newKey, ORDER_STATUS, orderTypeText, useBranchCan, usePosBranch, usePosSubmit } from './posShared'
import { useInventoryModule } from '../inventory/inventoryShared'
import { OpenShiftModal } from './shift/ShiftModals'
import { useCurrentShift } from './shift/useShift'

const row = (label: string, value: string, strong = false) => (
  <div className={`flex justify-between gap-2 ${strong ? 'font-semibold' : ''}`}><dt>{label}</dt><dd className="tabular-nums">{value}</dd></div>
)

export default function OrderDetailPage() {
  const { orderId = '' } = useParams()
  const admin = useLocation().pathname.startsWith('/admin')
  const { branchId, q } = usePosBranch()
  const can = useBranchCan(branchId)
  const load = useLoad(useCallback(() => api<Order>(`/branches/${branchId}/orders/${orderId}`), [branchId, orderId]))
  const [refunding, setRefunding] = useState(false)
  const [notice, setNotice] = useState<string | null>(null)

  const back = admin ? `/admin/orders${q}` : `/pos/orders${q}`
  const o = load.data
  const gone = orderGoneMessage(load.status)
  if (!o) return <div><Link to={back} className="text-sm underline">← Orders</Link><Status loading={load.loading} error={gone ?? load.error} onRetry={gone ? undefined : load.reload} /></div>

  const bill = o.bill
  const refundable = can('pos.refund') && (o.status === 'paid' || o.status === 'partially_refunded')
  const st = ORDER_STATUS[o.status]
  const voided = (o.lines ?? []).filter((l) => l.voided_at)

  return (
    <div className={admin ? '' : 'mx-auto max-w-4xl'}>
      <Link to={back} className="text-sm underline">← Orders</Link>
      <PageHeader title={`Order #${o.order_number}`}>
        <Badge tone={st.tone}>{st.label}</Badge>
        {bill && bill.status !== 'void' && <Button variant="secondary" onClick={() => window.open(`/pos/receipt/${bill.id}${q}`, '_blank')}>{bill.print_count > 0 ? 'Reprint' : 'Print receipt'}</Button>}
        {refundable && <Button variant="danger" disabled={!navigator.onLine} title={navigator.onLine ? undefined : 'Refunds need a connection'} onClick={() => { setNotice(null); setRefunding(true) }}>Refund</Button>}
        {(o.status === 'open' || o.status === 'billed') && can('orders.manage') && <Link to={`/pos/orders/${o.id}${q}`} className="rounded-md bg-slate-900 px-3 py-2 text-sm font-medium text-white">Open in POS</Link>}
      </PageHeader>
      {notice && <div className="mb-4"><Notice tone="success">{notice}</Notice></div>}

      <div className="grid gap-4 md:grid-cols-2">
        <Card title="Summary">
          <dl className="space-y-1 text-sm">
            <p>{orderTypeText(o)}{o.customer_phone && ` · ${o.customer_phone}`}</p>
            <p>Opened {formatDateTime(o.opened_at)}{o.opened_by && ` by ${o.opened_by.name}`}</p>
            {o.closed_at && <p>Closed {formatDateTime(o.closed_at)}</p>}
            {bill && <p>Bill <span className="font-mono">{bill.bill_number}</span>{bill.status === 'void' && ' (void)'}</p>}
            {o.note && <p className="italic">{o.note}</p>}
            {o.cancel_reason && <p className="text-red-700">Cancelled: {o.cancel_reason}</p>}
          </dl>
        </Card>

        <Card title="Totals">
          <dl className="space-y-1 text-sm">
            {row('Subtotal', formatRs(o.subtotal))}
            {cents(o.discount_total) > 0 && row(`Discount${o.discount?.reason ? ` (${o.discount.reason})` : ''}`, `− ${formatRs(o.discount_total)}`)}
            {cents(o.service_charge_total) > 0 && row('Service charge', formatRs(o.service_charge_total))}
            {bill?.taxes?.length ? bill.taxes.map((t) => <div key={t.tax_profile_id}>{row(`${t.tax_name}${t.is_inclusive ? ' (incl.)' : ''}`, formatRs(t.tax_amount))}</div>)
              : cents(o.tax_total) > 0 && row('Tax', formatRs(o.tax_total))}
            {row('Total', formatRs(o.grand_total), true)}
            {row('Paid', formatRs(o.paid_total))}
            {cents(o.refunded_total) > 0 && row('Refunded', `− ${formatRs(o.refunded_total)}`)}
            {row('Net received', formatRs(fromCents(cents(o.paid_total) - cents(o.refunded_total))), true)}
          </dl>
        </Card>

        <div className="md:col-span-2"><Card title="Items">
          <ul className="divide-y divide-slate-100 text-sm">
            {bill && bill.status !== 'void' && bill.lines ? bill.lines.map((l) => (
              <li key={l.id} className="flex justify-between gap-2 py-2">
                <span>{Number(l.quantity)} × {l.description} <span className="text-slate-500">@ {formatRs(l.unit_price)}</span>
                  {(o.lines ?? []).find((x) => x.id === l.order_line_id)?.components?.map((c, j) => <span key={j} className="block pl-3 text-xs text-slate-500">{comboPartText(c, Number(c.quantity ?? 1) * Number(l.quantity))}</span>)}
                  {cents(l.discount_amount) > 0 && <span className="block text-xs text-amber-700">Discount − {formatRs(l.discount_amount)}</span>}
                  {Number(l.refunded_quantity ?? 0) > 0 && <span className="block text-xs text-slate-500">Refunded {Number(l.refunded_quantity)}</span>}</span>
                <span className="tabular-nums">{formatRs(l.total_amount)}</span>
              </li>
            )) : (o.lines ?? []).filter((l) => !l.voided_at).map((l) => (
              <li key={l.id} className="flex justify-between gap-2 py-2">
                <span>{Number(l.quantity)} × {l.item_name}{l.variant_name !== 'Regular' && ` (${l.variant_name})`}
                  {l.components?.map((c, j) => <span key={j} className="block pl-3 text-xs text-slate-500">{comboPartText(c, Number(c.quantity ?? 1) * Number(l.quantity))}</span>)}{l.modifiers.length > 0 && <span className="block text-xs text-slate-500">{l.modifiers.map((m) => `+ ${m.option_name}`).join(', ')}</span>}</span>
                <span className="tabular-nums">{formatRs(l.line_subtotal)}</span>
              </li>
            ))}
            {voided.map((l) => (
              <li key={l.id} className="flex justify-between gap-2 py-2 text-slate-400">
                <span><span className="line-through">{Number(l.quantity)} × {l.item_name}</span><span className="block text-xs">Voided: {l.void_reason}</span></span>
                <span className="tabular-nums line-through">{formatRs(l.line_subtotal)}</span>
              </li>
            ))}
          </ul>
        </Card></div>

        <Card title="Payments">
          {!o.payments?.length ? <p className="text-sm text-slate-500">No payments.</p> : (
            <ul className="space-y-2 text-sm">
              {o.payments.map((p) => (
                <li key={p.id} className={p.status === 'void' ? 'text-slate-400' : ''}>
                  <div className="flex justify-between gap-2">
                    <span>{p.method === 'cash' ? 'Cash' : `Card ${p.reference ?? ''}`} {p.status === 'void' && <Badge tone="grey">Void</Badge>}</span>
                    <span className="tabular-nums">{formatRs(p.amount)}</span>
                  </div>
                  <p className="text-xs text-slate-500">
                    {formatDateTime(p.received_at)}{p.received_by && ` · ${p.received_by.name}`}
                    {p.tendered && ` · Tendered ${formatRs(p.tendered)}, change ${formatRs(p.change_due ?? '0')}`}
                    {p.void_reason && ` · Voided: ${p.void_reason}`}
                  </p>
                </li>
              ))}
            </ul>
          )}
        </Card>

        <Card title="Refunds">
          {!o.refunds?.length ? <p className="text-sm text-slate-500">No refunds.</p> : (
            <ul className="space-y-2 text-sm">
              {o.refunds.map((r) => (
                <li key={r.id}>
                  <div className="flex justify-between gap-2"><span>{r.method === 'cash' ? 'Cash' : `Card ${r.reference ?? ''}`} · {r.reason}</span><span className="tabular-nums">− {formatRs(r.amount)}</span></div>
                  <p className="text-xs text-slate-500">{formatDateTime(r.refunded_at)}{r.refunded_by && ` · ${r.refunded_by.name}`}
                    {r.lines.length > 0 && ` · ${r.lines.map((l) => `${Number(l.quantity)} × ${l.description ?? bill?.lines?.find((b) => b.id === l.bill_line_id)?.description ?? 'item'}`).join(', ')}`}</p>
                </li>
              ))}
            </ul>
          )}
        </Card>
      </div>

      {refunding && bill && (
        <RefundModal branchId={branchId} order={o} lines={bill.lines ?? []} onClose={() => setRefunding(false)}
          onDone={() => { setRefunding(false); setNotice('Refund recorded'); load.reload() }} />
      )}
    </div>
  )
}

function RefundModal({ branchId, order, lines, onClose, onDone }: { branchId: string; order: Order; lines: BillLine[]; onClose: () => void; onDone: () => void }) {
  const [mode, setMode] = useState<'items' | 'amount'>('items')
  const [qty, setQty] = useState<Record<string, number>>({})
  const [restock, setRestock] = useState<Record<string, boolean>>({})
  const inventoryOn = useInventoryModule()
  const [amount, setAmount] = useState('')
  const [method, setMethod] = useState<'cash' | 'card'>('cash')
  const [reference, setReference] = useState('')
  const [reason, setReason] = useState('')
  const [confirming, setConfirming] = useState(false)
  const [key] = useState(newKey)
  const { busy, error, fields, code, run, clear } = usePosSubmit()
  // M10a §2.7: a cash refund needs the user's open shift.
  const needsShift = useBranchCan(branchId)('pos.shift')
  const { shift, loading: shiftLoading } = useCurrentShift(branchId, needsShift)
  const noShift = needsShift && !shiftLoading && !shift
  const [askShift, setAskShift] = useState(false)

  const maxC = cents(order.paid_total) - cents(order.refunded_total)
  const left = (l: BillLine) => Number(l.quantity) - Number(l.refunded_quantity ?? 0)
  const lineC = (l: BillLine, n: number) => Math.round((cents(l.total_amount) * n) / Number(l.quantity))
  const totalC = mode === 'items' ? lines.reduce((s, l) => s + lineC(l, qty[l.id] ?? 0), 0) : cents(amount)
  const valid = totalC > 0 && totalC <= maxC && reason.trim().length >= 3 && (method === 'cash' || reference.trim())

  const submit = async (e: FormEvent) => {
    e.preventDefault()
    if (method === 'cash' && noShift) { setAskShift(true); return }
    if (!confirming) { setConfirming(true); return }
    const body: Record<string, unknown> = { method, reference: method === 'card' ? reference.trim() : null, reason: reason.trim() }
    if (mode === 'items') body.lines = lines.filter((l) => qty[l.id]).map((l) => ({ bill_line_id: l.id, quantity: qty[l.id], restock: inventoryOn && !!restock[l.id] }))
    else body.amount = fromCents(totalC)
    if (await run(() => api(`/branches/${branchId}/orders/${order.id}/refunds`, { method: 'POST', body, headers: { 'Idempotency-Key': key } }))) onDone()
    else setConfirming(false)
  }
  if (code === 'shift_required' && !askShift) { clear(); setAskShift(true) }

  return (
    <Modal title="Refund" onClose={onClose} wide>
      <form onSubmit={(e) => void submit(e)} className="space-y-4">
        <div className="flex gap-1" role="group" aria-label="Refund by">
          {(['items', 'amount'] as const).map((m) => (
            <button type="button" key={m} aria-pressed={mode === m} onClick={() => { setMode(m); setConfirming(false) }}
              className={`flex-1 rounded-md border px-4 py-3 text-sm ${mode === m ? 'border-slate-900 bg-slate-900 text-white' : 'border-slate-300 bg-white'}`}>{m === 'items' ? 'By item' : 'By amount'}</button>
          ))}
        </div>
        {mode === 'items' ? (
          <ul className="divide-y divide-slate-100 text-sm">
            {lines.map((l) => {
              const n = qty[l.id] ?? 0
              const set = (v: number) => { setConfirming(false); setQty((x) => ({ ...x, [l.id]: Math.max(0, Math.min(left(l), v)) })) }
              return (
                <li key={l.id} className="flex flex-wrap items-center justify-between gap-2 py-2">
                  <span>{l.description}<span className="block text-xs text-slate-500">Billed {Number(l.quantity)} · Refunded {Number(l.refunded_quantity ?? 0)}</span></span>
                  <span className="flex items-center gap-2">
                    <Button type="button" variant="secondary" aria-label={`Less ${l.description}`} disabled={!n} onClick={() => set(n - 1)}>−</Button>
                    <span className="w-6 text-center tabular-nums">{n}</span>
                    <Button type="button" variant="secondary" aria-label={`More ${l.description}`} disabled={n >= left(l)} onClick={() => set(n + 1)}>+</Button>
                    <span className="w-24 text-right tabular-nums">{formatRs(fromCents(lineC(l, n)))}</span>
                  </span>
                  {inventoryOn && n > 0 && (
                    <label className="flex w-full items-center gap-2 text-xs text-slate-600">
                      <input type="checkbox" checked={!!restock[l.id]} onChange={(e) => { setConfirming(false); setRestock((x) => ({ ...x, [l.id]: e.target.checked })) }} />
                      Return to stock <span className="text-slate-400">(only if unused, e.g. a sealed drink)</span>
                    </label>
                  )}
                </li>
              )
            })}
          </ul>
        ) : (
          <Field label="Amount" error={fields.amount}>
            <MoneyInput value={amount} onChange={(e) => { setConfirming(false); setAmount(e.target.value) }} />
            <span className="mt-1 block text-xs text-slate-500">Up to {formatRs(fromCents(maxC))}</span>
          </Field>
        )}
        <div className="flex gap-1" role="group" aria-label="Refund method">
          {(['cash', 'card'] as const).map((m) => (
            <button type="button" key={m} aria-pressed={method === m} onClick={() => setMethod(m)}
              className={`flex-1 rounded-md border px-4 py-2.5 text-sm ${method === m ? 'border-slate-900 bg-slate-900 text-white' : 'border-slate-300 bg-white'}`}>{m === 'cash' ? 'Cash' : 'Card'}</button>
          ))}
        </div>
        {method === 'cash' && noShift && <Notice>Cash refunds need an open shift. <button type="button" className="font-medium underline" onClick={() => setAskShift(true)}>Open shift</button></Notice>}
        {method === 'card' && <Field label="Card reference" error={fields.reference}><Input maxLength={40} value={reference} onChange={(e) => setReference(e.target.value)} /></Field>}
        <ReasonField value={reason} onChange={setReason} chips={['Cold food', 'Wrong item', 'Overcharged']} error={fields.reason} />
        {totalC > maxC && <p className="text-sm text-red-700">The refund is more than what’s left to refund ({formatRs(fromCents(maxC))}).</p>}
        {confirming && <Notice>Give back {formatRs(fromCents(totalC))} by {method}?{mode === 'items' && lines.some((l) => qty[l.id] && restock[l.id]) ? ' Ticked items go back to stock.' : ''} This can’t be undone.</Notice>}
        <FormError error={error} />
        <div className="flex justify-end gap-2">
          <Button type="button" variant="secondary" size="lg" onClick={confirming ? () => setConfirming(false) : onClose}>Back</Button>
          <Button type="submit" variant="danger" size="lg" disabled={busy || !valid}>{busy ? 'Saving…' : confirming ? `Confirm refund ${formatRs(fromCents(totalC))}` : `Refund ${formatRs(fromCents(totalC))}`}</Button>
        </div>
      </form>
      {askShift && <OpenShiftModal branchId={branchId} reason="Cash refunds need an open shift. Card refunds work without one." onClose={() => setAskShift(false)} onOpened={() => setAskShift(false)} />}
    </Modal>
  )
}
