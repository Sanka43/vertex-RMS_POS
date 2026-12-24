import { useCallback, useState } from 'react'
import { useParams } from 'react-router-dom'
import { api, ApiError } from '../../shared/api'
import { formatDateTime, formatRs } from '../../shared/format'
import { useLoad } from '../../shared/hooks'
import type { Receipt } from '../../shared/types'
import { Button, FormError, Status } from '../../shared/ui'
import { cents, comboPartText, usePosBranch } from './posShared'

const num = (x: string | number) => new Intl.NumberFormat('en-LK', { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(Number(x))

const CSS = `
@page { size: 80mm auto; margin: 4mm; }
.receipt { width: 72mm; font-family: ui-monospace, monospace; font-size: 12px; line-height: 1.3; color: #000; background: #fff; }
.receipt hr { border: 0; border-top: 1px dashed #000; margin: 4px 0; }
@media print {
  body * { visibility: hidden; }
  .receipt, .receipt * { visibility: visible; }
  .receipt { position: absolute; left: 0; top: 0; box-shadow: none !important; padding: 0 !important; }
  .no-print { display: none !important; }
}`

function R({ l, r, b = false }: { l: string; r: string; b?: boolean }) {
  return <div className={`flex justify-between gap-2 ${b ? 'font-bold' : ''}`}><span className="whitespace-pre-wrap">{l}</span><span className="shrink-0">{r}</span></div>
}

export default function ReceiptPage() {
  const { billId = '' } = useParams()
  const { branchId } = usePosBranch()
  const load = useLoad(useCallback(() => api<Receipt>(`/branches/${branchId}/bills/${billId}/receipt`), [branchId, billId]))
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)

  const print = async () => {
    setBusy(true); setError(null)
    try {
      await api(`/branches/${branchId}/bills/${billId}/receipt/printed`, { method: 'POST' })
      window.print()
      load.reload()
    } catch (e) {
      if (e instanceof ApiError && e.status === 403) setError('Only a manager can reprint a receipt.')
      else if (e instanceof ApiError && e.code === 'bill_void') setError('This bill was voided and can’t be printed.')
      else setError(e instanceof Error ? e.message : 'Something went wrong.')
    } finally { setBusy(false) }
  }

  const r = load.data
  if (!r) return <div className="p-8"><Status loading={load.loading} error={load.error} onRetry={load.reload} /></div>
  const unpaid = r.bill.status === 'issued' && !r.payments.length
  const balance = r.bill.balance_due ?? r.totals.balance_due ?? r.totals.grand_total
  // discount_total already includes promotion_total (M10c c3); show only the manual part here. Integer cents, no float drift.
  const manualDiscount = Math.max(0, cents(r.totals.discount_total) - cents(r.totals.promotion_total ?? '0'))

  return (
    <div className="min-h-screen bg-slate-200 py-6">
      <style>{CSS}</style>
      <div className="no-print mx-auto mb-4 flex w-[80mm] flex-col gap-2">
        <div className="flex gap-2">
          <Button onClick={() => void print()} disabled={busy || r.bill.status === 'void'}>{busy ? 'Printing…' : r.bill.print_count > 0 ? 'Reprint' : 'Print'}</Button>
          <Button variant="secondary" onClick={() => window.close()}>Close</Button>
        </div>
        {r.bill.status === 'void' && <FormError error="This bill was voided and can’t be printed." />}
        <FormError error={error} />
      </div>
      <div className="receipt mx-auto bg-white p-3 shadow">
        <div className="text-center">
          <div className="font-bold">{r.business.name}</div>
          <div>{r.branch.name}</div>
          {r.branch.address && <div>{r.branch.address}</div>}
          {r.branch.phone && <div>Tel {r.branch.phone}</div>}
          {(r.business.registration_no || r.business.tax_no) && <div>{[r.business.registration_no && `Reg. No ${r.business.registration_no}`, r.business.tax_no && `Tax No ${r.business.tax_no}`].filter(Boolean).join(' · ')}</div>}
          {unpaid && <div className="mt-1 font-bold">BILL</div>}
          {r.bill.is_copy && <div className="mt-1">** COPY **</div>}
        </div>
        <hr />
        <div>Bill   {r.bill.bill_number}</div>
        <div>Order  {r.bill.order_number}</div>
        <div>{r.bill.order_type === 'dine_in' ? `Dine-in${r.bill.table_code ? ` · Table ${r.bill.table_code}` : ''}` : 'Takeaway'}</div>
        <div>{formatDateTime(r.bill.issued_at)}</div>
        {r.bill.cashier && <div>Cashier: {r.bill.cashier}</div>}
        <hr />
        {r.lines.map((l, i) => (
          <div key={i}>
            <div>{l.description}</div>
            {(l.components ?? []).map((c, j) => <div key={j}>{`  ${comboPartText(c, c.quantity)}`}</div>)}
            <R l={`  ${Number(l.quantity)} x ${num(l.unit_price)}`} r={num(l.total)} />
            {l.promotion_name && cents(l.promotion_discount ?? '0') > 0 && <R l={`  ${l.promotion_name}`} r={`-${num(l.promotion_discount!)}`} />}
          </div>
        ))}
        <hr />
        <R l="Subtotal" r={num(r.totals.subtotal)} />
        {cents(r.totals.promotion_total ?? '0') > 0 && <R l="Promotions" r={`-${num(r.totals.promotion_total!)}`} />}
        {manualDiscount > 0 && <R l="Discount" r={`-${num(manualDiscount / 100)}`} />}
        {cents(r.totals.service_charge_total) > 0 && <R l="Service charge" r={num(r.totals.service_charge_total)} />}
        {r.taxes.map((t, i) => <R key={i} l={t.name} r={num(t.amount)} />)}
        <div className="text-[14px]"><R l="TOTAL" r={formatRs(r.totals.grand_total)} b /></div>
        <hr />
        {unpaid ? <R l="Balance due" r={formatRs(balance)} b /> : (
          <>
            {r.payments.map((p, i) => (
              <div key={i}>
                <R l={p.method === 'cash' ? 'Cash' : `Card ${p.reference ?? ''}`} r={num(p.amount)} />
                {p.tendered && <R l="  Tendered" r={num(p.tendered)} />}
                {p.change_due && cents(p.change_due) > 0 && <R l="  Change" r={num(p.change_due)} />}
              </div>
            ))}
            {cents(r.bill.balance_due ?? 0) > 0 && <R l="Balance due" r={formatRs(r.bill.balance_due!)} b />}
            {r.refunds.map((x, i) => <R key={i} l={`Refund (${x.method})`} r={`-${num(x.amount)}`} />)}
          </>
        )}
        <hr />
        {r.footer && <div className="text-center">{r.footer}</div>}
      </div>
    </div>
  )
}
