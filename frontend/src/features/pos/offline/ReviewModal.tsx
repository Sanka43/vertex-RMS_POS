import { useState } from 'react'
import { ApiError } from '../../../shared/api'
import { formatDateTime } from '../../../shared/format'
import { Button, FormError, Input, Modal, Notice } from '../../../shared/ui'
import type { QueuedEvent } from './db'
import { dismissEvent, problemLabel } from './sync'

const TYPE_LABELS: Record<string, string> = {
  'order.created': 'Order', 'order.item_added': 'Item added', 'order.item_voided': 'Item voided', 'order.sent': 'Sent to kitchen', 'payment.cash': 'Cash payment',
}
const isCash = (e: QueuedEvent) => e.event_type === 'payment.cash'
const message = (err: unknown) => (err instanceof ApiError ? (err.status === 404 ? 'This event was not found on the server, or it is not yours to dismiss.' : err.message) : 'Something went wrong.')

/** Offline events that need review (m7-spec "Dismiss"). Rejected ones can be dismissed; conflicts wait for a manager. */
export default function ReviewModal({ problems, onClose }: { problems: QueuedEvent[]; onClose: () => void }) {
  const [busy, setBusy] = useState<string | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [reasons, setReasons] = useState<Record<string, string>>({})
  const [askAll, setAskAll] = useState(false)
  const [allReason, setAllReason] = useState('')
  const rejected = problems.filter((e) => e.status === 'rejected')
  const cashRejected = rejected.filter(isCash)

  const dismiss = async (e: QueuedEvent) => {
    setBusy(e.event_uuid); setError(null)
    try { await dismissEvent(e, isCash(e) ? reasons[e.event_uuid]?.trim() : undefined) } catch (err) { setError(message(err)) } finally { setBusy(null) }
  }
  const dismissAll = async () => {
    setBusy('all'); setError(null)
    try {
      for (const e of rejected) await dismissEvent(e, isCash(e) ? allReason.trim() : undefined)
      setAskAll(false)
    } catch (err) { setError(message(err)) } finally { setBusy(null) }
  }

  return (
    <Modal title="Offline sales to review" onClose={onClose} wide>
      <FormError error={error} />
      {!problems.length && <p className="text-sm text-slate-500">Nothing left to review.</p>}
      <ul className="divide-y divide-slate-100 text-sm">
        {problems.map((e) => {
          const cash = isCash(e) && e.status === 'rejected'
          const reason = reasons[e.event_uuid] ?? ''
          return (
            <li key={e.event_uuid} className="py-3">
              <div className="flex flex-wrap items-start justify-between gap-2">
                <span>
                  <span className="font-medium">{TYPE_LABELS[e.event_type] ?? e.event_type}</span>
                  <span className={`ml-2 rounded px-1.5 py-0.5 text-xs ${e.status === 'conflict' ? 'bg-amber-100 text-amber-900' : 'bg-red-100 text-red-800'}`}>{e.status === 'conflict' ? 'Conflict' : 'Rejected'}</span>
                  <span className="block text-xs text-slate-600">{problemLabel(e)}{e.message ? ` — ${e.message}` : ''}</span>
                  <span className="block text-xs text-slate-500">{formatDateTime(e.occurred_at)}{isCash(e) && typeof e.payload.amount === 'string' ? ` · Rs ${e.payload.amount}` : ''}</span>
                </span>
                {e.status === 'rejected'
                  ? <Button variant={cash ? 'danger' : 'secondary'} disabled={!!busy || (cash && reason.trim().length < 3)} onClick={() => void dismiss(e)}>{busy === e.event_uuid ? 'Dismissing…' : cash ? 'Dismiss (cash not recorded)' : 'Dismiss'}</Button>
                  : <span className="text-xs text-slate-500">A manager resolves this in Offline conflicts.</span>}
              </div>
              {cash && (
                <div className="mt-2"><Input aria-label="Reason for dismissing this cash payment" placeholder="Reason (required): what happened to this cash?" maxLength={255} value={reason}
                  onChange={(ev) => setReasons((x) => ({ ...x, [e.event_uuid]: ev.target.value }))} /></div>
              )}
            </li>
          )
        })}
      </ul>
      {rejected.length > 1 && !askAll && <div className="mt-3 flex justify-end"><Button variant="secondary" disabled={!!busy} onClick={() => setAskAll(true)}>Dismiss all rejected ({rejected.length})</Button></div>}
      {askAll && (
        <div className="mt-3 space-y-2">
          <Notice>Dismiss {rejected.length} rejected event{rejected.length === 1 ? '' : 's'}? Orders, payments and stock don’t change; they just leave this list.
            {cashRejected.length > 0 && <strong className="block text-red-800">{cashRejected.length} of them {cashRejected.length === 1 ? 'is a cash payment that was' : 'are cash payments that were'} NOT recorded. That money is not in the system.</strong>}</Notice>
          {cashRejected.length > 0 && <Input aria-label="Reason for dismissing cash payments" placeholder="Reason (required for cash payments)" maxLength={255} value={allReason} onChange={(e) => setAllReason(e.target.value)} />}
          <div className="flex justify-end gap-2">
            <Button variant="secondary" onClick={() => setAskAll(false)}>Cancel</Button>
            <Button variant="danger" disabled={!!busy || (cashRejected.length > 0 && allReason.trim().length < 3)} onClick={() => void dismissAll()}>{busy === 'all' ? 'Dismissing…' : `Dismiss ${rejected.length}`}</Button>
          </div>
        </div>
      )}
    </Modal>
  )
}
