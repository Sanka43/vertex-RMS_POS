import { useCallback, useEffect, useState } from 'react'
import { useLocation, useNavigate, useSearchParams } from 'react-router-dom'
import { apiPage } from '../../shared/api'
import { formatRs } from '../../shared/format'
import { useLoad } from '../../shared/hooks'
import { useFohOrderEvents, type FohOrderEventName } from '../../shared/realtime'
import type { Order, UserRef } from '../../shared/types'
import { Badge, Field, Input, PageHeader, Pagination, Select, Status } from '../../shared/ui'
import { cents, fromCents, formatTime, loadWaiters, ORDER_STATUS, orderTypeText, usePosBranch } from './posShared'

const PILLS = [
  { key: 'open', label: 'Open', value: ['open'] },
  { key: 'billed', label: 'Billed', value: ['billed'] },
  { key: 'paid', label: 'Paid', value: ['paid'] },
  { key: 'refunded', label: 'Refunded', value: ['refunded', 'partially_refunded'] },
  { key: 'cancelled', label: 'Cancelled', value: ['cancelled'] },
]

const today = () => new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Colombo' }).format(new Date())

const FOH_EVENTS: readonly FohOrderEventName[] = ['kiosk.order.created', 'online.order.created']

export default function OrdersPage() {
  const admin = useLocation().pathname.startsWith('/admin')
  const { branchId, branches } = usePosBranch()
  const [params, setParams] = useSearchParams()
  const navigate = useNavigate()

  const date = params.get('date') ?? today()
  const pills = (params.get('status') ?? '').split(',').filter(Boolean)
  const type = params.get('type') ?? ''
  const waiter = params.get('waiter') ?? ''
  const mine = params.get('mine') === '1'
  // M10c c1: the waiter filter lists branch staff; without that list, "My orders" still works.
  const waiters = useLoad(useCallback(() => loadWaiters(branchId).catch(() => [] as UserRef[]), [branchId]))
  const search = params.get('search') ?? ''
  const page = Number(params.get('page') ?? 1)

  const set = (patch: Record<string, string | null>, resetPage = true) => setParams((p) => {
    const n = new URLSearchParams(p)
    for (const [k, v] of Object.entries(patch)) if (v) n.set(k, v); else n.delete(k)
    if (resetPage) n.delete('page')
    return n
  }, { replace: 'search' in patch })

  const [term, setTerm] = useState(search)
  useEffect(() => {
    if (term === search) return
    const t = setTimeout(() => set({ search: term.trim() || null }), 300)
    return () => clearTimeout(t)
  })

  const search_ = params.toString()
  const list = useLoad(useCallback(() => {
    const p = new URLSearchParams(search_)
    const keys = (p.get('status') ?? '').split(',')
    const status = PILLS.filter((x) => keys.includes(x.key)).flatMap((x) => x.value).join(',')
    return apiPage<Order>(`/branches/${branchId}/orders`, { query: {
      business_date: p.get('date') ?? today(), status: status || undefined, order_type: p.get('type') || undefined,
      mine: p.get('mine') === '1' ? 1 : undefined, assigned_user_id: p.get('mine') === '1' ? undefined : p.get('waiter') || undefined,
      search: p.get('search') || undefined, page: Number(p.get('page') ?? 1), per_page: 50,
    } })
  }, [branchId, search_]))
  // M13: new kiosk / online orders refresh the list live.
  const { reload: reloadList } = list
  useFohOrderEvents(branchId, FOH_EVENTS, () => reloadList())

  const open = (o: Order) => navigate(!admin && (o.status === 'open' || o.status === 'billed')
    ? `/pos/orders/${o.id}?branch=${branchId}`
    : admin ? `/admin/orders/${o.id}?branch=${branchId}` : `/pos/history/${o.id}?branch=${branchId}`)
  const items = list.data?.items ?? []
  const paidC = items.reduce((n, o) => n + cents(o.paid_total), 0)

  return (
    <div className={admin ? '' : 'mx-auto max-w-6xl'}>
      <PageHeader title="Orders" />
      <div className="mb-4 flex flex-wrap items-end gap-3">
        {admin && branches.length > 1 && (
          <Field label="Branch"><Select value={branchId} onChange={(e) => set({ branch: e.target.value })}>{branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</Select></Field>
        )}
        <Field label="Date"><Input type="date" value={date} onChange={(e) => set({ date: e.target.value || null })} /></Field>
        <div>
          <span className="mb-1 block text-sm font-medium">Status</span>
          <div className="flex flex-wrap gap-1">
            <button aria-pressed={!pills.length} onClick={() => set({ status: null })} className={`rounded-full px-3 py-2 text-sm ${!pills.length ? 'bg-slate-900 text-white' : 'bg-white hover:bg-slate-100'}`}>All</button>
            {PILLS.map((p) => {
              const on = pills.includes(p.key)
              return <button key={p.key} aria-pressed={on} onClick={() => set({ status: (on ? pills.filter((x) => x !== p.key) : [...pills, p.key]).join(',') || null })}
                className={`rounded-full px-3 py-2 text-sm ${on ? 'bg-slate-900 text-white' : 'bg-white hover:bg-slate-100'}`}>{p.label}</button>
            })}
          </div>
        </div>
        <Field label="Type">
          <Select value={type} onChange={(e) => set({ type: e.target.value || null })}>
            <option value="">All</option><option value="dine_in">Dine-in</option><option value="takeaway">Takeaway</option>
            <option value="pickup">Pickup</option><option value="delivery">Delivery</option>
          </Select>
        </Field>
        {!!waiters.data?.length && (
          <Field label="Waiter">
            <Select value={waiter} disabled={mine} onChange={(e) => set({ waiter: e.target.value || null })}>
              <option value="">All</option>
              {waiters.data.map((w) => <option key={w.id} value={w.id}>{w.name}</option>)}
            </Select>
          </Field>
        )}
        <button type="button" aria-pressed={mine} onClick={() => set({ mine: mine ? null : '1', waiter: null })}
          className={`min-h-10 rounded-full px-4 py-2 text-sm font-medium ${mine ? 'bg-slate-900 text-white' : 'border border-slate-300 bg-white hover:bg-slate-100'}`}>My orders</button>
        <Field label="Search"><Input type="search" placeholder="Order no. or customer" value={term} onChange={(e) => setTerm(e.target.value)} /></Field>
      </div>

      {list.loading || list.error ? <Status loading={list.loading} error={list.error} onRetry={list.reload} />
        : !items.length ? <p className="rounded-md border border-dashed border-slate-300 p-8 text-center text-sm text-slate-500">No orders for this day.</p> : (
          <>
            <div className="overflow-x-auto rounded-lg border border-slate-200 bg-white">
              <table className="w-full text-sm">
                <thead className="bg-slate-50 text-left text-slate-600">
                  <tr><th className="px-3 py-2">Order no.</th><th className="px-3 py-2">Time</th><th className="px-3 py-2">Type</th><th className="px-3 py-2">Waiter</th><th className="px-3 py-2">Status</th><th className="px-3 py-2 text-right">Total</th></tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {items.map((o) => (
                    <tr key={o.id} className="cursor-pointer hover:bg-slate-50" onClick={() => open(o)}>
                      <td className="px-3 py-3"><button className={`font-mono underline-offset-2 hover:underline ${o.status === 'cancelled' ? 'line-through' : ''}`} onClick={(e) => { e.stopPropagation(); open(o) }}>{o.order_number}</button></td>
                      <td className="px-3 py-3 tabular-nums">{formatTime(o.opened_at)}</td>
                      <td className="px-3 py-3">{orderTypeText(o)}</td>
                      <td className="px-3 py-3 text-slate-600">{o.assigned_user?.name ?? '–'}</td>
                      <td className="px-3 py-3"><Badge tone={ORDER_STATUS[o.status].tone}>{ORDER_STATUS[o.status].label}</Badge>{o.source === 'kiosk' && <> <Badge tone="blue">Kiosk</Badge></>}{o.awaiting_payment && <> <Badge tone="amber">Awaiting payment</Badge></>}</td>
                      <td className="px-3 py-3 text-right tabular-nums">{formatRs(o.grand_total)}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
            <p className="mt-2 text-sm text-slate-600">{items.length} orders · Paid total {formatRs(fromCents(paidC))} (this page)</p>
            {list.data && <Pagination page={page} total={list.data.meta.total} perPage={list.data.meta.per_page} onPage={(n) => set({ page: String(n) }, false)} />}
          </>
        )}
    </div>
  )
}
