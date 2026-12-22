import { useCallback, useEffect, useRef, useState } from 'react'
import { useLocation, useNavigate } from 'react-router-dom'
import { apiPage } from '../../shared/api'
import { formatRs, formatMinutes } from '../../shared/format'
import { useLoad } from '../../shared/hooks'
import type { Order } from '../../shared/types'
import { Status } from '../../shared/ui'
import { minutesSince, orderTypeText, shortNo } from './posShared'

/** docs/m10-ui.md §4: "Parked (n)" in the POS top bar and a side drawer of today's parked orders. */
export default function ParkedButton({ branchId }: { branchId: string }) {
  const { pathname } = useLocation()
  const navigate = useNavigate()
  const [open, setOpen] = useState(false)
  // Reloaded on every POS page change, so parking or resuming shows up when the cashier moves on.
  const list = useLoad(useCallback(() => navigator.onLine
    ? apiPage<Order>(`/branches/${branchId}/orders`, { query: { status: 'open', held: 1 } }).then((r) => r.items)
    : Promise.resolve<Order[]>([]), [branchId]))
  const first = useRef(true)
  const { reload } = list
  useEffect(() => { if (first.current) first.current = false; else reload() }, [pathname, reload])
  const items = list.data ?? []
  if (!items.length && !open) return null

  return (
    <>
      <button type="button" className="rounded-full bg-amber-100 px-2.5 py-1 text-xs font-medium text-amber-900" onClick={() => setOpen(true)}>Parked ({items.length})</button>
      {open && (
        <div className="fixed inset-0 z-30 flex justify-end bg-slate-900/40" onMouseDown={(e) => e.target === e.currentTarget && setOpen(false)}>
          <aside role="dialog" aria-modal="true" aria-label="Parked orders" className="flex h-full w-full max-w-sm flex-col bg-white shadow-xl">
            <div className="flex items-center justify-between border-b border-slate-200 p-4">
              <h2 className="text-lg font-semibold">Parked orders</h2>
              <button aria-label="Close" className="text-slate-500 hover:text-slate-900" onClick={() => setOpen(false)}>✕</button>
            </div>
            <div className="flex-1 overflow-y-auto p-3">
              <Status loading={list.loading && !list.data} error={list.error} empty={!list.loading && !list.error && !items.length} onRetry={list.reload} />
              <ul className="space-y-2">
                {items.map((o) => (
                  <li key={o.id}>
                    <button type="button" className="w-full rounded-md border border-slate-200 p-3 text-left text-sm hover:bg-slate-50"
                      onClick={() => { setOpen(false); navigate(`/pos/orders/${o.id}?branch=${branchId}`) }}>
                      <span className="flex justify-between gap-2 font-medium"><span>{o.hold_label || orderTypeText(o)}</span><span className="tabular-nums">{formatRs(o.grand_total)}</span></span>
                      <span className="block text-xs text-slate-500">
                        {shortNo(o.order_number)}{o.hold_label ? ` · ${orderTypeText(o)}` : ''}{o.held_at ? ` · ${formatMinutes(minutesSince(o.held_at))}` : ''}{o.held_by ? ` · ${o.held_by.name}` : ''}
                      </span>
                    </button>
                  </li>
                ))}
              </ul>
            </div>
          </aside>
        </div>
      )}
    </>
  )
}
