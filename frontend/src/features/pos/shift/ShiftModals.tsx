import { useState, type FormEvent } from 'react'
import { Link } from 'react-router-dom'
import { api } from '../../../shared/api'
import { formatRs } from '../../../shared/format'
import type { CashMovement, Shift } from '../../../shared/types'
import { Button, Field, FormError, Modal, MoneyInput, Notice, Select } from '../../../shared/ui'
import { cents, fromCents, usePosSubmit } from '../posShared'
import { ReasonField } from '../ReasonField'
import { setShift, useDrawers } from './useShift'

const MONEY = /^\d+(\.\d{1,2})?$/

/** docs/m10-ui.md §2.2: pick a free drawer and count the float. */
export function OpenShiftModal({ branchId, reason, canManageDrawers, onClose, onOpened }: {
  branchId: string; reason?: string; canManageDrawers?: boolean; onClose: () => void; onOpened?: (s: Shift) => void
}) {
  const { drawers, error: loadError, loading, reload } = useDrawers(branchId)
  const [drawerId, setDrawerId] = useState('')
  const [float, setFloat] = useState('')
  const [tried, setTried] = useState(false)
  const { busy, error, fields, run } = usePosSubmit()
  const online = navigator.onLine

  const active = (drawers ?? []).filter((d) => d.active)
  const free = active.filter((d) => !d.in_use)
  const chosen = drawerId || (free.length === 1 ? free[0].id : '')
  const floatBad = !MONEY.test(float.trim())

  const submit = async (e: FormEvent) => {
    e.preventDefault()
    setTried(true)
    if (!chosen || floatBad) return
    let shift: Shift | null = null
    const ok = await run(async () => {
      shift = await api<Shift>(`/branches/${branchId}/shifts`, { method: 'POST', body: { cash_drawer_id: chosen, opening_float: float.trim() } })
    })
    if (ok && shift) { setShift(branchId, shift); onOpened?.(shift) }
    else if (!ok) reload()
  }

  return (
    <Modal title="Open your shift" onClose={() => !busy && onClose()}>
      <form className="space-y-4" onSubmit={(e) => void submit(e)}>
        <p className="text-sm text-slate-600">{reason ?? 'Cash payments need an open shift. Card payments work without one.'}</p>
        {!online && <Notice>Opening a shift needs a connection.</Notice>}
        <FormError error={error ?? loadError} />
        {loading ? <div className="h-10 animate-pulse rounded-md bg-slate-100" aria-label="Loading drawers" /> : drawers && !active.length ? (
          <Notice>
            No cash drawer is set up for this branch. Ask a manager to add one in Admin → Cash drawers.
            {canManageDrawers && <> <Link className="underline" to={`/admin/cash-drawers?branch=${branchId}`}>Add a drawer</Link></>}
          </Notice>
        ) : drawers && (
          <>
            {!free.length && <Notice>All drawers are in use. Ask the other cashier to close their shift, or pay by card.</Notice>}
            <Field label="Cash drawer" error={tried && !chosen ? ['Pick a drawer.'] : fields.cash_drawer_id}>
              <Select value={chosen} onChange={(e) => setDrawerId(e.target.value)} required autoFocus>
                <option value="">Pick a drawer…</option>
                {active.map((d) => <option key={d.id} value={d.id} disabled={d.in_use}>{d.name}{d.in_use ? ' — in use' : ''}</option>)}
              </Select>
            </Field>
            <Field label="Opening float (LKR)" error={tried && floatBad ? ['Enter the cash in the drawer, like 5000 or 5000.00.'] : fields.opening_float}>
              <MoneyInput value={float} onChange={(e) => setFloat(e.target.value)} onBlur={() => MONEY.test(float.trim()) && setFloat(fromCents(cents(float)))} invalid={tried && floatBad} required />
            </Field>
          </>
        )}
        <div className="flex justify-end gap-2 pt-2">
          <Button variant="secondary" size="lg" onClick={onClose} disabled={busy}>Cancel</Button>
          {!!active.length && <Button type="submit" size="lg" disabled={busy || !online || !free.length}>{busy ? 'Opening…' : 'Open shift'}</Button>}
        </div>
      </form>
    </Modal>
  )
}

const CHIPS = { out: ['Petty cash', 'Supplier payment', 'Bank deposit'], in: ['Float top-up', 'Change from bank'] }

/** docs/m10-ui.md §2.3: cash in / cash out. Movements can't be edited. */
export function CashMovementModal({ branchId, shift, initial = 'out', onClose, onDone }: {
  branchId: string; shift: Shift; initial?: 'in' | 'out'; onClose: () => void; onDone: (m: CashMovement) => void
}) {
  const [type, setType] = useState<'in' | 'out'>(initial)
  const [amount, setAmount] = useState('')
  const [reason, setReason] = useState('')
  const [tried, setTried] = useState(false)
  const { busy, error, fields, run } = usePosSubmit()
  const online = navigator.onLine
  const amountBad = !MONEY.test(amount.trim()) || cents(amount) <= 0
  const reasonBad = reason.trim().length < 3

  const submit = async (e: FormEvent) => {
    e.preventDefault()
    setTried(true)
    if (amountBad || reasonBad) return
    let m: CashMovement | null = null
    const ok = await run(async () => {
      m = await api<CashMovement>(`/branches/${branchId}/shifts/${shift.id}/movements`, {
        method: 'POST', body: { type, amount: amount.trim(), reason: reason.trim() },
      })
    })
    if (ok && m) onDone(m)
  }

  return (
    <Modal title="Cash in / out" onClose={() => !busy && onClose()}>
      <form className="space-y-4" onSubmit={(e) => void submit(e)}>
        <div className="flex gap-2" role="group" aria-label="Movement type">
          {(['in', 'out'] as const).map((t) => (
            <button type="button" key={t} aria-pressed={type === t} disabled={busy} onClick={() => setType(t)}
              className={`flex-1 rounded-md border px-4 py-3 text-sm font-medium ${type === t ? 'border-slate-900 bg-slate-900 text-white' : 'border-slate-300 bg-white'}`}>
              {t === 'in' ? 'Cash in' : 'Cash out'}
            </button>
          ))}
        </div>
        {!online && <Notice>Needs a connection.</Notice>}
        <FormError error={error} />
        <Field label="Amount (LKR)" error={tried && amountBad ? ['Enter an amount above zero.'] : fields.amount}>
          <MoneyInput autoFocus value={amount} disabled={busy} onChange={(e) => setAmount(e.target.value)} onBlur={() => MONEY.test(amount.trim()) && setAmount(fromCents(cents(amount)))} invalid={tried && amountBad} required />
        </Field>
        <ReasonField value={reason} onChange={setReason} chips={CHIPS[type]} error={tried && reasonBad ? ['Give a reason (at least 3 letters).'] : fields.reason} />
        <p className="text-xs text-slate-500">Movements cannot be edited. To correct one, add an opposite movement.</p>
        <div className="flex justify-end gap-2 pt-2">
          <Button variant="secondary" size="lg" onClick={onClose} disabled={busy}>Cancel</Button>
          <Button type="submit" size="lg" disabled={busy || !online}>
            {busy ? 'Saving…' : `Record cash ${type}${amountBad ? '' : ` ${formatRs(amount)}`}`}
          </Button>
        </div>
      </form>
    </Modal>
  )
}
