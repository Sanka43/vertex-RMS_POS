import { useCallback, useState } from 'react'
import { Link } from 'react-router-dom'
import { api, apiPage } from '../../shared/api'
import { formatDateTime } from '../../shared/format'
import { useLoad, useSubmit } from '../../shared/hooks'
import { Badge, Button, Card, Field, FormError, Input, Modal, Notice, PageHeader, Pagination, Select, Status, Textarea } from '../../shared/ui'
import { useAuth } from '../../shared/use-auth'

/** customer_feedback row (FeedbackController::present). */
export type Feedback = {
  id: string; branch_id: string; customer_id: string | null; customer_name: string | null; order_id: string | null
  rating: number; channel: string; comment: string | null; status: 'open' | 'resolved'
  recovery_action: string | null; goodwill_points: number | null; voucher_code: string | null; resolved_at: string | null; created_at: string | null
}
const CHANNELS = ['pos', 'qr', 'phone', 'online', 'other'] as const
const CHANNEL_LABEL: Record<string, string> = { pos: 'POS', qr: 'QR', phone: 'Phone', online: 'Online', other: 'Other' }
const stars = (n: number) => '★'.repeat(n) + '☆'.repeat(5 - n)

/** /admin/feedback (m12-spec §a decision 3). Also embedded on the customer profile with a fixed customer. */
export default function FeedbackPage() {
  return (
    <div>
      <FeedbackList />
    </div>
  )
}

export function FeedbackList({ customerId }: { customerId?: string }) {
  const { branchesFor } = useAuth()
  const branches = branchesFor('customers.feedback')
  const [branchId, setBranchId] = useState('')
  const [status, setStatus] = useState<'' | 'open' | 'resolved'>(customerId ? '' : 'open')
  const [ratingMax, setRatingMax] = useState('')
  const [page, setPage] = useState(1)
  const [modal, setModal] = useState<null | 'new' | Feedback>(null)
  const [notice, setNotice] = useState<string | null>(null)
  const loaded = useLoad(useCallback(() => apiPage<Feedback>('/customer-feedback', { query: { branch_id: branchId || undefined, status: status || undefined, customer_id: customerId, rating_max: ratingMax || undefined, page } }), [branchId, status, customerId, ratingMax, page]))
  const branchName = (id: string) => branches.find((b) => b.id === id)?.name ?? ''
  const canWrite = branches.length > 0

  const list = (
    <>
      {notice && <Notice tone="success">{notice}</Notice>}
      <div className="mb-3 flex flex-wrap gap-2">
        {branches.length > 1 && <div className="w-44"><Select aria-label="Branch" value={branchId} onChange={(e) => { setBranchId(e.target.value); setPage(1) }}><option value="">All branches</option>{branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</Select></div>}
        <div className="w-36"><Select aria-label="Status" value={status} onChange={(e) => { setStatus(e.target.value as typeof status); setPage(1) }}><option value="">Any status</option><option value="open">Open</option><option value="resolved">Resolved</option></Select></div>
        <div className="w-40"><Select aria-label="Rating" value={ratingMax} onChange={(e) => { setRatingMax(e.target.value); setPage(1) }}><option value="">Any rating</option>{[1, 2, 3, 4].map((n) => <option key={n} value={n}>{n} stars or less</option>)}</Select></div>
      </div>
      <Status loading={loaded.loading} error={loaded.error} empty={loaded.data?.items.length === 0} onRetry={loaded.reload} />
      {!loaded.loading && loaded.data && loaded.data.items.length > 0 && (
        <ul className="divide-y divide-slate-100 rounded-lg border border-slate-200 bg-white">
          {loaded.data.items.map((f) => (
            <li key={f.id} className="flex flex-wrap items-start justify-between gap-3 p-3 text-sm">
              <div className="min-w-0 flex-1">
                <p><span className="text-amber-600" aria-label={`${f.rating} of 5`}>{stars(f.rating)}</span> <Badge tone={f.status === 'open' ? 'amber' : 'green'}>{f.status}</Badge> <span className="text-slate-500">{CHANNEL_LABEL[f.channel] ?? f.channel} · {branchName(f.branch_id)} · {f.created_at ? formatDateTime(f.created_at) : ''}</span></p>
                {!customerId && f.customer_id && <p className="mt-0.5"><Link className="underline" to={`/admin/customers/${f.customer_id}`}>{f.customer_name ?? 'Customer'}</Link></p>}
                {f.comment && <p className="mt-1 whitespace-pre-wrap">{f.comment}</p>}
                {f.status === 'resolved' && <p className="mt-1 text-slate-600">Resolved: {f.recovery_action}{f.goodwill_points ? ` · ${f.goodwill_points} goodwill points` : ''}{f.voucher_code ? ` · voucher ${f.voucher_code}` : ''}</p>}
              </div>
              {f.status === 'open' && canWrite && <Button variant="secondary" onClick={() => setModal(f)}>Resolve</Button>}
            </li>
          ))}
        </ul>
      )}
      {loaded.data && <Pagination page={page} total={loaded.data.meta.total} perPage={loaded.data.meta.per_page} onPage={setPage} />}
      {modal === 'new' && <NewFeedbackModal customerId={customerId} onClose={() => setModal(null)} onDone={() => { setModal(null); setNotice('Feedback recorded.'); loaded.reload() }} />}
      {modal && modal !== 'new' && <ResolveModal feedback={modal} onClose={() => setModal(null)} onDone={() => { setModal(null); setNotice('Feedback resolved.'); loaded.reload() }} />}
    </>
  )

  if (customerId) return <Card title="Feedback">{canWrite && <div className="mb-2"><Button variant="secondary" onClick={() => setModal('new')}>Add feedback</Button></div>}{list}</Card>
  return (
    <>
      <PageHeader title="Customer feedback">{canWrite && <Button onClick={() => setModal('new')}>Add feedback</Button>}</PageHeader>
      {list}
    </>
  )
}

function NewFeedbackModal({ customerId, onClose, onDone }: { customerId?: string; onClose: () => void; onDone: () => void }) {
  const branches = useAuth().branchesFor('customers.feedback')
  const [branchId, setBranchId] = useState(branches[0]?.id ?? '')
  const [rating, setRating] = useState(0)
  const [channel, setChannel] = useState<string>('pos')
  const [comment, setComment] = useState('')
  const { busy, error, fields, run } = useSubmit()
  return (
    <Modal title="Add feedback" onClose={onClose}>
      <div className="space-y-3">
        <FormError error={error} />
        {branches.length > 1 && <Field label="Branch" error={fields.branch_id}><Select value={branchId} onChange={(e) => setBranchId(e.target.value)}>{branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</Select></Field>}
        <Field label="Rating" error={fields.rating}>
          <span className="flex gap-1" role="radiogroup" aria-label="Rating">
            {[1, 2, 3, 4, 5].map((n) => <button key={n} type="button" role="radio" aria-checked={rating === n} aria-label={`${n} stars`} className={`text-2xl ${n <= rating ? 'text-amber-500' : 'text-slate-300'}`} onClick={() => setRating(n)}>★</button>)}
          </span>
        </Field>
        <Field label="Channel" error={fields.channel}><Select value={channel} onChange={(e) => setChannel(e.target.value)}>{CHANNELS.map((c) => <option key={c} value={c}>{CHANNEL_LABEL[c]}</option>)}</Select></Field>
        <Field label="Comment" error={fields.comment}><Textarea maxLength={2000} value={comment} onChange={(e) => setComment(e.target.value)} /></Field>
        <div className="flex justify-end gap-2 pt-2">
          <Button variant="secondary" onClick={onClose}>Cancel</Button>
          <Button disabled={busy || !rating || !branchId} onClick={async () => { if (await run(() => api('/customer-feedback', { method: 'POST', body: { branch_id: branchId, customer_id: customerId ?? null, rating, channel, comment: comment.trim() || null } }))) onDone() }}>{busy ? 'Saving…' : 'Save'}</Button>
        </div>
      </div>
    </Modal>
  )
}

function ResolveModal({ feedback, onClose, onDone }: { feedback: Feedback; onClose: () => void; onDone: () => void }) {
  const [action, setAction] = useState('')
  const [points, setPoints] = useState('')
  const [voucher, setVoucher] = useState('')
  const { busy, error, fields, run } = useSubmit()
  return (
    <Modal title="Resolve feedback" onClose={onClose}>
      <div className="space-y-3">
        <FormError error={error} />
        {feedback.comment && <p className="rounded bg-slate-50 p-2 text-sm italic text-slate-700">{feedback.comment}</p>}
        <Field label="What was done" error={fields.recovery_action}><Textarea maxLength={1000} value={action} onChange={(e) => setAction(e.target.value)} /></Field>
        {feedback.customer_id && <Field label="Goodwill points (optional)" error={fields.goodwill_points}><Input inputMode="numeric" value={points} onChange={(e) => setPoints(e.target.value.replace(/\D/g, ''))} /></Field>}
        <Field label="Voucher code (optional)" error={fields.voucher_code}><Input maxLength={40} value={voucher} onChange={(e) => setVoucher(e.target.value)} /></Field>
        <div className="flex justify-end gap-2 pt-2">
          <Button variant="secondary" onClick={onClose}>Cancel</Button>
          <Button disabled={busy || action.trim().length < 3} onClick={async () => { if (await run(() => api(`/customer-feedback/${feedback.id}/resolve`, { method: 'POST', body: { recovery_action: action.trim(), goodwill_points: points ? Number(points) : null, voucher_code: voucher.trim() || null } }))) onDone() }}>{busy ? 'Saving…' : 'Resolve'}</Button>
        </div>
      </div>
    </Modal>
  )
}
