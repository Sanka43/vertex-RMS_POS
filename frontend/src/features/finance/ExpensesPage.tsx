import { useCallback, useState } from 'react'
import { api, apiDownload } from '../../shared/api'
import { formatDateTime, formatRs } from '../../shared/format'
import { useLoad, useSubmit } from '../../shared/hooks'
import { Badge, Button, Card, ConfirmModal, Field, FormError, Input, Modal, MoneyInput, Notice, PageHeader, Select, Status, Textarea } from '../../shared/ui'
import { useAuth } from '../../shared/use-auth'
import { useInventoryBranch } from '../inventory/inventoryShared'
import { SOURCES, STATUS_TONE, today, type Category, type Expense, type PettyMovement } from './financeShared'

type OpenShift = { id: string; status: string; opened_at: string | null; user: { name?: string } | null }

/** /admin/finance/expenses (m12-spec §c): expenses with receipts, approve/reject/void, categories, petty cash. */
export default function ExpensesPage() {
  const { can } = useAuth()
  const { branches, branchId, setBranchId } = useInventoryBranch('finance.view')
  const [from, setFrom] = useState(() => today().slice(0, 8) + '01')
  const [to, setTo] = useState(today)
  const [status, setStatus] = useState('')
  const loaded = useLoad(useCallback(() => (branchId ? api<{ rows: Expense[]; total_approved: string }>(`/branches/${branchId}/expenses`, { query: { from, to, status: status || undefined } }) : Promise.resolve(null)), [branchId, from, to, status]))
  const cats = useLoad(useCallback(() => api<Category[]>('/finance/expense-categories'), []))
  const [modal, setModal] = useState<null | 'new' | 'cats' | { decide: Expense } | { void: Expense }>(null)
  const [notice, setNotice] = useState<string | null>(null)
  const [dlErr, setDlErr] = useState<string | null>(null)
  const rows = loaded.data?.rows ?? []
  const catName = (id: string) => cats.data?.find((c) => c.id === id)?.name ?? '—'
  const done = (m: string) => { setModal(null); setNotice(m); loaded.reload(); setPettyKey((k) => k + 1) }
  const [pettyKey, setPettyKey] = useState(0)

  async function receipt(e: Expense) {
    setDlErr(null)
    try { await apiDownload(`/branches/${branchId}/expenses/${e.id}/receipt`, {}, `receipt-${e.id}`) } catch (x) { setDlErr((x as Error).message) }
  }

  return (
    <div>
      <PageHeader title="Expenses">
        {can('expenses.manage') && <Button variant="secondary" onClick={() => setModal('cats')}>Categories</Button>}
        {can('expenses.manage') && <Button onClick={() => setModal('new')} disabled={!branchId}>Add expense</Button>}
      </PageHeader>
      {notice && <Notice tone="success">{notice}</Notice>}
      <FormError error={dlErr} />
      <div className="mb-3 flex flex-wrap items-end gap-2">
        {branches.length > 1 && <div className="w-44"><Field label="Branch"><Select value={branchId} onChange={(e) => setBranchId(e.target.value)}>{branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</Select></Field></div>}
        <div className="w-40"><Field label="From"><Input type="date" value={from} onChange={(e) => setFrom(e.target.value)} /></Field></div>
        <div className="w-40"><Field label="To"><Input type="date" value={to} onChange={(e) => setTo(e.target.value)} /></Field></div>
        <div className="w-36"><Field label="Status"><Select value={status} onChange={(e) => setStatus(e.target.value)}><option value="">All</option>{Object.keys(STATUS_TONE).map((k) => <option key={k} value={k}>{k}</option>)}</Select></Field></div>
        {loaded.data && <p className="pb-2 text-sm">Approved total: <strong>{formatRs(loaded.data.total_approved)}</strong></p>}
      </div>
      <Status loading={loaded.loading && !loaded.data} error={loaded.error} empty={!loaded.loading && !loaded.error && rows.length === 0} onRetry={loaded.reload} />
      {rows.length > 0 && (
        <div className="mb-6 overflow-x-auto rounded-lg border border-slate-200 bg-white">
          <table className="w-full text-sm">
            <thead className="bg-slate-50 text-left text-xs text-slate-500"><tr><th className="px-3 py-2">Date</th><th>Category</th><th>Description</th><th>Paid from</th><th className="text-right">Amount</th><th className="text-right">Input VAT</th><th>Status</th><th /></tr></thead>
            <tbody>
              {rows.map((e) => (
                <tr key={e.id} className="border-t border-slate-100 align-top">
                  <td className="px-3 py-2 whitespace-nowrap">{e.business_date}</td>
                  <td>{catName(e.category_id)}</td>
                  <td>{e.description}{e.supplier && <div className="text-xs text-slate-500">{e.supplier}</div>}{e.void_reason && <div className="text-xs text-red-700">{e.void_reason}</div>}</td>
                  <td>{SOURCES[e.payment_source]}</td>
                  <td className="text-right tabular-nums">{formatRs(e.amount)}</td>
                  <td className="text-right tabular-nums">{formatRs(e.input_vat)}</td>
                  <td><Badge tone={STATUS_TONE[e.status]}>{e.status}</Badge></td>
                  <td className="space-x-2 px-3 text-right whitespace-nowrap">
                    {e.has_receipt && <button className="underline" onClick={() => void receipt(e)}>Receipt</button>}
                    {e.status === 'pending' && can('expenses.approve') && <button className="underline" onClick={() => setModal({ decide: e })}>Decide</button>}
                    {(e.status === 'pending' || e.status === 'approved') && e.payment_source !== 'drawer' && can('expenses.manage') && <button className="text-red-700 underline" onClick={() => setModal({ void: e })}>Void</button>}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
      {branchId && <PettyCash key={`${branchId}-${pettyKey}`} branchId={branchId} />}
      {can('finance.close') && branchId && <ThresholdForm key={branchId} branchId={branchId} current={branches.find((b) => b.id === branchId)?.expense_approval_threshold ?? null} />}
      {modal === 'new' && <ExpenseModal branchId={branchId} cats={(cats.data ?? []).filter((c) => c.active)} onClose={() => setModal(null)} onDone={done} />}
      {modal === 'cats' && <CategoriesModal cats={cats.data ?? []} reload={cats.reload} onClose={() => setModal(null)} />}
      {modal && typeof modal === 'object' && 'decide' in modal && <DecideModal branchId={branchId} e={modal.decide} onClose={() => setModal(null)} onDone={done} />}
      {modal && typeof modal === 'object' && 'void' in modal && <VoidModal branchId={branchId} e={modal.void} onClose={() => setModal(null)} onDone={done} />}
    </div>
  )
}

function ExpenseModal({ branchId, cats, onClose, onDone }: { branchId: string; cats: Category[]; onClose: () => void; onDone: (m: string) => void }) {
  const [f, setF] = useState({ business_date: today(), category_id: cats[0]?.id ?? '', description: '', supplier: '', amount: '', input_vat: '', payment_source: 'petty_cash', shift_id: '' })
  const [file, setFile] = useState<File | null>(null)
  const shifts = useLoad(useCallback(() => (f.payment_source === 'drawer' ? api<OpenShift[]>(`/branches/${branchId}/shifts`, { query: { status: 'open' } }).catch(() => []) : Promise.resolve([])), [branchId, f.payment_source]))
  const s = useSubmit()
  const set = (k: keyof typeof f) => (e: { target: { value: string } }) => setF((p) => ({ ...p, [k]: e.target.value }))
  const save = () => s.run(async () => {
    const body = new FormData()
    for (const [k, v] of Object.entries(f)) if (v !== '' && !(k === 'shift_id' && f.payment_source !== 'drawer')) body.append(k, v)
    if (file) body.append('receipt', file)
    const r = await api<Expense>(`/branches/${branchId}/expenses`, { method: 'POST', body })
    onDone(r.status === 'pending' ? 'Expense saved and waiting for approval.' : 'Expense recorded.')
  })
  return (
    <Modal title="Add expense" onClose={onClose} wide>
      <div className="grid gap-3 sm:grid-cols-2">
        <Field label="Date" error={s.fields.business_date}><Input type="date" max={today()} value={f.business_date} onChange={set('business_date')} /></Field>
        <Field label="Category" error={s.fields.category_id}><Select value={f.category_id} onChange={set('category_id')}>{cats.length === 0 && <option value="">Add a category first</option>}{cats.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}</Select></Field>
        <div className="sm:col-span-2"><Field label="Description" error={s.fields.description}><Input value={f.description} onChange={set('description')} /></Field></div>
        <Field label="Supplier (optional)" error={s.fields.supplier}><Input value={f.supplier} onChange={set('supplier')} /></Field>
        <Field label="Paid from" error={s.fields.payment_source}><Select value={f.payment_source} onChange={set('payment_source')}>{Object.entries(SOURCES).map(([k, v]) => <option key={k} value={k}>{v}</option>)}</Select></Field>
        <Field label="Amount (incl. VAT)" error={s.fields.amount}><MoneyInput value={f.amount} onChange={set('amount')} /></Field>
        <Field label="Input VAT (optional)" error={s.fields.input_vat}><MoneyInput value={f.input_vat} onChange={set('input_vat')} /></Field>
        {f.payment_source === 'drawer' && <Field label="Open shift" error={s.fields.shift_id}><Select value={f.shift_id} onChange={set('shift_id')}><option value="">Choose a shift</option>{(shifts.data ?? []).map((x) => <option key={x.id} value={x.id}>{x.user?.name ?? 'Shift'} · {x.opened_at ? formatDateTime(x.opened_at) : ''}</option>)}</Select></Field>}
        <Field label="Receipt (jpg, png, webp or pdf, max 5 MB)" error={s.fields.receipt}><input type="file" accept=".jpg,.jpeg,.png,.webp,.pdf" className="block w-full text-sm" onChange={(e) => setFile(e.target.files?.[0] ?? null)} /></Field>
      </div>
      {f.payment_source === 'drawer' && <p className="mt-2 text-xs text-slate-500">A drawer payout is dated today, takes cash out of the shift and cannot be voided later.</p>}
      <div className="mt-3"><FormError error={s.error} /></div>
      <div className="mt-3 flex justify-end gap-2"><Button variant="secondary" onClick={onClose}>Cancel</Button><Button disabled={s.busy || !f.category_id} onClick={() => void save()}>Save</Button></div>
    </Modal>
  )
}

function DecideModal({ branchId, e, onClose, onDone }: { branchId: string; e: Expense; onClose: () => void; onDone: (m: string) => void }) {
  const [reason, setReason] = useState('')
  const s = useSubmit()
  const go = (approve: boolean) => s.run(async () => {
    await api(`/branches/${branchId}/expenses/${e.id}/decision`, { method: 'POST', body: { approve, reason: reason || null } })
    onDone(approve ? 'Expense approved.' : 'Expense rejected.')
  })
  return (
    <Modal title="Approve or reject expense" onClose={onClose}>
      <div className="space-y-3">
        <p className="text-sm">{e.description} · <strong>{formatRs(e.amount)}</strong> · {SOURCES[e.payment_source]}</p>
        <Field label="Reason (needed to reject)" error={s.fields.reason}><Textarea value={reason} onChange={(x) => setReason(x.target.value)} /></Field>
        <FormError error={s.error} />
        <div className="flex justify-end gap-2"><Button variant="danger" disabled={s.busy} onClick={() => void go(false)}>Reject</Button><Button disabled={s.busy} onClick={() => void go(true)}>Approve</Button></div>
      </div>
    </Modal>
  )
}

function VoidModal({ branchId, e, onClose, onDone }: { branchId: string; e: Expense; onClose: () => void; onDone: (m: string) => void }) {
  const [reason, setReason] = useState('')
  const s = useSubmit()
  return (
    <ConfirmModal title="Void expense" danger confirmLabel="Void" busy={s.busy} error={s.error} onClose={onClose}
      body={<p>{e.description} · {formatRs(e.amount)}. Petty cash paid out is returned to the float.</p>}
      extra={<Field label="Reason" error={s.fields.reason}><Textarea value={reason} onChange={(x) => setReason(x.target.value)} /></Field>}
      onConfirm={() => void s.run(async () => { await api(`/branches/${branchId}/expenses/${e.id}/void`, { method: 'POST', body: { reason } }); onDone('Expense voided.') })} />
  )
}

function CategoriesModal({ cats, reload, onClose }: { cats: Category[]; reload: () => void; onClose: () => void }) {
  const [name, setName] = useState('')
  const s = useSubmit()
  const add = () => s.run(async () => { await api('/finance/expense-categories', { method: 'POST', body: { name } }); setName(''); reload() })
  const toggle = (c: Category) => s.run(async () => { await api(`/finance/expense-categories/${c.id}`, { method: 'PATCH', body: { active: !c.active } }); reload() })
  return (
    <Modal title="Expense categories" onClose={onClose}>
      <ul className="mb-3 divide-y divide-slate-100 text-sm">
        {cats.map((c) => <li key={c.id} className="flex items-center justify-between py-2"><span className={c.active ? '' : 'text-slate-400 line-through'}>{c.name}</span><button className="underline" disabled={s.busy} onClick={() => void toggle(c)}>{c.active ? 'Deactivate' : 'Activate'}</button></li>)}
        {cats.length === 0 && <li className="py-2 text-slate-500">No categories yet.</li>}
      </ul>
      <div className="flex items-end gap-2"><div className="flex-1"><Field label="New category" error={s.fields.name}><Input value={name} onChange={(e) => setName(e.target.value)} /></Field></div><Button disabled={s.busy || name.trim().length < 2} onClick={() => void add()}>Add</Button></div>
      <div className="mt-2"><FormError error={s.error} /></div>
    </Modal>
  )
}

function PettyCash({ branchId }: { branchId: string }) {
  const { can } = useAuth()
  const loaded = useLoad(useCallback(() => api<{ balance: string; movements: PettyMovement[] }>(`/branches/${branchId}/petty-cash`), [branchId]))
  const [type, setType] = useState<'top_up' | 'adjust' | null>(null)
  const [amount, setAmount] = useState('')
  const [reason, setReason] = useState('')
  const s = useSubmit()
  const save = () => s.run(async () => { await api(`/branches/${branchId}/petty-cash`, { method: 'POST', body: { type, amount, reason } }); setType(null); setAmount(''); setReason(''); loaded.reload() })
  return (
    <Card title="Petty cash">
      <div className="mb-3 flex flex-wrap items-center gap-3">
        <p className="text-sm">Balance: <strong className="text-lg">{loaded.data ? formatRs(loaded.data.balance) : '…'}</strong></p>
        {can('expenses.manage') && <Button variant="secondary" onClick={() => setType('top_up')}>Top up</Button>}
        {can('expenses.approve') && <Button variant="secondary" onClick={() => setType('adjust')}>Adjust after count</Button>}
      </div>
      <Status loading={loaded.loading && !loaded.data} error={loaded.error} empty={!!loaded.data && loaded.data.movements.length === 0} onRetry={loaded.reload} />
      {!!loaded.data?.movements.length && (
        <table className="w-full text-sm">
          <thead className="text-left text-xs text-slate-500"><tr><th className="py-1">When</th><th>Type</th><th>Reason</th><th className="text-right">Amount</th><th className="text-right">Balance</th></tr></thead>
          <tbody>{loaded.data.movements.map((m) => <tr key={m.id} className="border-t border-slate-100"><td className="py-1">{formatDateTime(m.created_at)}</td><td>{m.type.replace('_', ' ')}</td><td className="text-slate-600">{m.reason}</td><td className="text-right tabular-nums">{formatRs(m.amount)}</td><td className="text-right tabular-nums">{formatRs(m.balance_after)}</td></tr>)}</tbody>
        </table>
      )}
      {type && (
        <Modal title={type === 'top_up' ? 'Top up petty cash' : 'Adjust petty cash'} onClose={() => setType(null)}>
          <div className="space-y-3">
            <Field label={type === 'adjust' ? 'Amount (negative to reduce)' : 'Amount'} error={s.fields.amount}><MoneyInput value={amount} onChange={(e) => setAmount(e.target.value)} /></Field>
            <Field label="Reason" error={s.fields.reason}><Textarea value={reason} onChange={(e) => setReason(e.target.value)} /></Field>
            <FormError error={s.error} />
            <div className="flex justify-end gap-2"><Button variant="secondary" onClick={() => setType(null)}>Cancel</Button><Button disabled={s.busy} onClick={() => void save()}>Save</Button></div>
          </div>
        </Modal>
      )}
    </Card>
  )
}

function ThresholdForm({ branchId, current: fromAuth }: { branchId: string; current: string | null }) {
  /** m13-spec decision 9: read the live value from GET /branches/{id} (finance.close holders see it), keep it in local state after a save. */
  const live = useLoad(useCallback(() => api<{ expense_approval_threshold?: string | null }>(`/branches/${branchId}`).catch(() => null), [branchId]))
  const [saved, setSaved] = useState<string | null>(null)
  const current = saved ?? live.data?.expense_approval_threshold ?? fromAuth
  const [value, setValue] = useState<string | null>(null)
  const [ok, setOk] = useState<string | null>(null)
  const s = useSubmit()
  const save = () => s.run(async () => {
    const r = await api<{ expense_approval_threshold: string }>(`/branches/${branchId}/finance/settings`, { method: 'PUT', body: { expense_approval_threshold: value ?? current ?? '' } })
    setSaved(r.expense_approval_threshold); setValue(null); setOk(`Approval limit set to ${formatRs(r.expense_approval_threshold)}.`)
  })
  const shown = value ?? current ?? ''
  return (
    <div className="mt-4"><Card title="Approval limit">
      <p className="mb-2 text-xs text-slate-500">{current == null ? 'Current limit not available; saving sets a new one. ' : `Current limit ${formatRs(current)}. `}Expenses above this amount wait for a manager unless the person recording them can approve.</p>
      <div className="flex items-end gap-2"><div className="w-48"><Field label="Limit" error={s.fields.expense_approval_threshold}><MoneyInput value={shown} onChange={(e) => setValue(e.target.value)} /></Field></div><Button disabled={s.busy || !shown} onClick={() => void save()}>Save</Button></div>
      {ok && <p className="mt-2 text-sm text-green-700">{ok}</p>}
      <div className="mt-2"><FormError error={s.error} /></div>
    </Card></div>
  )
}
