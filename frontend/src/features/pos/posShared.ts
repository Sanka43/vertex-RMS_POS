import { useCallback, useState } from 'react'
import { useSearchParams } from 'react-router-dom'
import { api, ApiError, type FieldErrors } from '../../shared/api'
import { isRuleCode, ruleMessage } from '../../shared/rules'
import type { BadgeTone } from '../../shared/ui'
import type { Order, OrderStatus, TableStatus, UserRef } from '../../shared/types'
import { useAuth } from '../../shared/use-auth'

export const BRANCH_KEY = 'rms.pos.branch'

/** The POS branch: ?branch= in the URL, else the last one used, else the first allowed. */
export function usePosBranch() {
  const { branchesFor } = useAuth()
  const branches = branchesFor('orders.view')
  const [params] = useSearchParams()
  const wanted = params.get('branch') ?? localStorage.getItem(BRANCH_KEY)
  const branch = branches.find((b) => b.id === wanted) ?? branches[0]
  const branchId = branch?.id ?? ''
  return { branchId, branch, branches, q: branchId ? `?branch=${branchId}` : '' }
}

/** Holds the permission at this branch (hide what can never be allowed; the server decides the rest). */
export function useBranchCan(branchId: string) {
  const { branchesFor } = useAuth()
  return useCallback((code: string) => branchesFor(code).some((b) => b.id === branchId), [branchesFor, branchId])
}

// Money: show server totals; the only client maths is in integer cents.
export const cents = (x: string | number | null | undefined) => Math.round(Number(x || 0) * 100)
export const fromCents = (c: number) => (c / 100).toFixed(2)

export const ORDER_STATUS: Record<OrderStatus, { label: string; tone: BadgeTone }> = {
  open: { label: 'Open', tone: 'blue' },
  billed: { label: 'Billed', tone: 'amber' },
  paid: { label: 'Paid', tone: 'green' },
  partially_refunded: { label: 'Part refunded', tone: 'amber' },
  refunded: { label: 'Refunded', tone: 'grey' },
  cancelled: { label: 'Cancelled', tone: 'grey' },
}

export const TABLE_BORDER: Record<TableStatus, string> = {
  available: 'border-l-emerald-500',
  occupied: 'border-l-red-500',
  reserved: 'border-l-sky-500',
  out_of_service: 'border-l-slate-400',
}

/** "#0042" from "20261207-0042". */
export const shortNo = (n: string) => `#${n.split('-').pop()}`

export const ORDER_TYPE_LABEL = { dine_in: 'Dine-in', takeaway: 'Takeaway', pickup: 'Pickup', delivery: 'Delivery' } as const

export function orderTypeText(o: Pick<Order, 'order_type' | 'table' | 'guest_count' | 'customer_name'> & { pickup_at?: string | null }) {
  if (o.order_type === 'pickup') return ['Pickup', o.pickup_at ? formatTime(o.pickup_at) : null, o.customer_name].filter(Boolean).join(' · ')
  if (o.order_type !== 'dine_in') return [ORDER_TYPE_LABEL[o.order_type], o.customer_name].filter(Boolean).join(' · ')
  return ['Dine-in', o.table?.code, o.guest_count ? `${o.guest_count} ${o.guest_count === 1 ? 'guest' : 'guests'}` : null].filter(Boolean).join(' · ')
}

export const minutesSince = (iso: string) => Math.max(0, Math.round((Date.now() - new Date(iso).getTime()) / 60000))

const time = new Intl.DateTimeFormat('en-GB', { hour: '2-digit', minute: '2-digit', timeZone: 'Asia/Colombo' })
export const formatTime = (iso: string) => time.format(new Date(iso))

export const newKey = () => crypto.randomUUID()

/** Like useSubmit, with POS wording: a custom 403 text and the item name in item errors. */
export function usePosSubmit() {
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [fields, setFields] = useState<FieldErrors>({})
  const [code, setCode] = useState<string | null>(null)

  const run = useCallback(async (action: () => Promise<unknown>, opts: { forbidden?: string; item?: string } = {}) => {
    setBusy(true); setError(null); setFields({}); setCode(null)
    try {
      await action()
      return true
    } catch (e) {
      if (e instanceof ApiError) {
        setFields(e.fields); setCode(e.code)
        setError(posErrorText(e, opts))
      } else setError('Something went wrong.')
      return false
    } finally {
      setBusy(false)
    }
  }, [])

  const clear = useCallback(() => { setError(null); setFields({}); setCode(null) }, [])
  return { busy, error, fields, code, run, clear, setError }
}

export function posErrorText(e: ApiError, opts: { forbidden?: string; item?: string } = {}) {
  if (e.status === 403) return opts.forbidden ?? 'You do not have permission to do this.'
  if (e.code === 'item_unavailable' && opts.item) return `${opts.item} is not available at this branch right now.`
  if (e.code === 'item_not_on_channel' && opts.item) return `${opts.item} is not sold on the POS (QR menu only).`
  if (e.code === 'item_not_scheduled' && opts.item) return `${opts.item} is not available at this time (scheduled menu).`
  if (e.code === 'combo_selection_invalid' && opts.item) return `Check the combo choices for ${opts.item}: a group has too few or too many picks, or a choice isn't available now.`
  if (e.code === 'modifier_selection_invalid' && opts.item) return `Check the choices for ${opts.item}: some required options are missing or too many are picked.`
  if (e.code === 'validation_failed') {
    const first = Object.values(e.fields)[0]?.[0]
    return first ? `Check the form: ${first}` : e.message
  }
  return isRuleCode(e.code) ? ruleMessage(e) : e.message
}

/** First error for a row of an array field, e.g. rowError(fields, 'payments', 1). */
export function rowError(fields: FieldErrors, key: string, i: number) {
  const hit = Object.entries(fields).find(([k]) => k.startsWith(`${key}.${i}.`))
  return hit?.[1][0]
}

/** Plain message for an order that can't be opened: 404/403 are final, no retry. */
export function orderGoneMessage(status: number | null): string | null {
  if (status === 404) return 'This order was not found at this branch.'
  if (status === 403) return 'You don’t have access to this order.'
  return null
}

/** M10c c1: active staff who can be assigned in this branch (GET branches/{id}/waiters, orders.view). */
export const loadWaiters = (branchId: string) => api<UserRef[]>(`/branches/${branchId}/waiters`)

/** m11-spec decision 1: a combo part as printed under its combo line, no price: "- 1 x Chicken Kottu (Large)". */
export function comboPartText(c: { name: string; variant_name: string | null }, quantity: number | string): string {
  return `- ${Number(quantity)} x ${c.name}${c.variant_name && c.variant_name !== 'Regular' ? ` (${c.variant_name})` : ''}`
}
