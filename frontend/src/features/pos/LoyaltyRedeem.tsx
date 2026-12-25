import { useCallback, useState } from 'react'
import { api, ApiError } from '../../shared/api'
import { formatRs } from '../../shared/format'
import { useLoad } from '../../shared/hooks'
import type { Order } from '../../shared/types'
import { Button, Field, FormError, Input, Modal } from '../../shared/ui'
import type { LoyaltyLedger, LoyaltyProgram } from '../customers/customersShared'
import { usePosSubmit } from './posShared'

/** POS redeem dialog (m12-spec §a decision 2): points → LKR discount, capped by the server. */
export default function LoyaltyRedeemModal({ branchId, order, onDone, onClose, onConflict }: {
  branchId: string; order: Order; onDone: (o: Order) => void; onClose: () => void; onConflict: () => void
}) {
  const info = useLoad(useCallback(async () => {
    const [ledger, program] = await Promise.all([
      api<LoyaltyLedger>(`/customers/${order.customer_id}/loyalty`, { query: { per_page: 1 } }),
      api<LoyaltyProgram>('/loyalty/program').catch(() => null),
    ])
    return { ledger, program }
  }, [order.customer_id]))
  const [points, setPoints] = useState(order.loyalty ? String(order.loyalty.points) : '')
  const { busy, error, run } = usePosSubmit()
  const [hint, setHint] = useState<string | null>(null)
  const value = info.data?.program ? Math.floor(Number(points || 0) * Number(info.data.program.point_value_lkr) * 100) / 100 : null

  async function send(method: 'PUT' | 'DELETE') {
    setHint(null)
    let res: Order | null = null
    const ok = await run(async () => {
      try {
        res = await api<Order>(`/branches/${branchId}/orders/${order.id}/loyalty-redemption`, { method, body: method === 'PUT' ? { version: order.version, points: Number(points) } : { version: order.version } })
      } catch (e) {
        if (e instanceof ApiError && e.code === 'order_version_conflict') onConflict()
        if (e instanceof ApiError && e.code === 'loyalty_redeem_cap') setHint(`Up to ${e.details.max_points} points (${formatRs(String(e.details.max_value))}) can be used on this bill.`)
        if (e instanceof ApiError && e.code === 'loyalty_insufficient_points' && Number(e.details.min_redeem_points) > 0) setHint(`Balance ${e.details.points_balance} points; at least ${e.details.min_redeem_points} needed to redeem.`)
        throw e
      }
    }, { forbidden: 'You do not have permission to redeem points.' })
    if (ok && res) onDone(res)
  }

  const balance = info.data?.ledger.points_balance
  return (
    <Modal title="Redeem points" onClose={onClose}>
      <div className="space-y-3">
        <FormError error={error} />
        {hint && <p className="text-sm text-slate-700">{hint}</p>}
        {info.error && <p className="text-sm text-slate-500">Couldn't load the balance. You can still enter points.</p>}
        {balance !== undefined && <p className="text-sm">Balance: <strong className="tabular-nums">{balance.toLocaleString()} points</strong>{info.data?.ledger.tier && ` · ${info.data.ledger.tier.name}`}</p>}
        {info.data?.program && !info.data.program.is_enabled && <p className="text-sm text-amber-800">The loyalty programme is turned off.</p>}
        {info.data?.program && <p className="text-xs text-slate-500">1 point = {formatRs(info.data.program.point_value_lkr)} · up to {Number(info.data.program.max_redeem_percent)}% of the bill{info.data.program.min_redeem_points > 0 && ` · needs at least ${info.data.program.min_redeem_points} points`}</p>}
        <Field label="Points to use"><Input inputMode="numeric" autoFocus value={points} onChange={(e) => setPoints(e.target.value.replace(/\D/g, ''))} /></Field>
        {value !== null && Number(points) > 0 && <p className="text-sm">Discount: <strong className="tabular-nums">{formatRs(value)}</strong></p>}
        <div className="flex flex-wrap justify-end gap-2 pt-2">
          {order.loyalty && <Button variant="danger" size="lg" disabled={busy} onClick={() => void send('DELETE')}>Remove</Button>}
          <Button variant="secondary" size="lg" onClick={onClose}>Cancel</Button>
          <Button size="lg" disabled={busy || !(Number(points) > 0)} onClick={() => void send('PUT')}>{busy ? 'Saving…' : 'Apply'}</Button>
        </div>
      </div>
    </Modal>
  )
}
