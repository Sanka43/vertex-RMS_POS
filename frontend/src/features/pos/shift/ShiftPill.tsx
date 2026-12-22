import { useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { formatTime } from '../posShared'
import { CashMovementModal, OpenShiftModal } from './ShiftModals'
import { useCurrentShift, useDrawers } from './useShift'

/** docs/m10-ui.md §2.1: shift state in the POS top bar. */
export default function ShiftPill({ branchId, online, canManageDrawers }: { branchId: string; online: boolean; canManageDrawers: boolean }) {
  const { shift, loading, error, refresh } = useCurrentShift(branchId)
  const { drawers } = useDrawers(branchId, shift?.id)
  const navigate = useNavigate()
  const [menu, setMenu] = useState(false)
  const [dialog, setDialog] = useState<null | 'open' | 'in' | 'out'>(null)
  const [toast, setToast] = useState<string | null>(null)
  const q = `?branch=${branchId}`

  const base = 'rounded-full px-2.5 py-1 text-xs font-medium whitespace-nowrap'
  let pill
  if (loading && !shift) pill = <span className={`${base} bg-slate-200 text-slate-700`}>Shift …</span>
  else if (error) pill = <button type="button" className={`${base} bg-red-100 text-red-800`} title="Could not check your shift. Click to retry." onClick={() => void refresh()}>Shift ? ↻</button>
  else if (!shift) pill = <button type="button" className={`${base} bg-amber-100 text-amber-900`} onClick={() => setDialog('open')}>No shift{!online && ' ☁︎̸'}</button>
  else {
    const name = drawers?.find((d) => d.id === shift.cash_drawer_id)?.name
    pill = (
      <button type="button" aria-haspopup="menu" aria-expanded={menu} className={`${base} bg-emerald-100 text-emerald-800`} onClick={() => setMenu((m) => !m)}>
        Shift{name ? ` · ${name}` : ''} · since {formatTime(shift.opened_at)}{!online && ' (offline)'}
      </button>
    )
  }

  const item = 'block w-full px-4 py-2.5 text-left hover:bg-slate-100 disabled:text-slate-400 disabled:hover:bg-transparent'
  const offlineTitle = online ? undefined : 'Needs a connection'
  return (
    <span className="relative">
      {pill}
      {menu && shift && (
        <div role="menu" className="absolute right-0 z-20 mt-1 w-44 rounded-md border border-slate-200 bg-white py-1 text-sm shadow-lg" onClick={() => setMenu(false)}>
          <button role="menuitem" className={item} disabled={!online} title={offlineTitle} onClick={() => setDialog('in')}>Cash in</button>
          <button role="menuitem" className={item} disabled={!online} title={offlineTitle} onClick={() => setDialog('out')}>Cash out</button>
          <button role="menuitem" className={item} disabled={!online} title={offlineTitle} onClick={() => navigate(`/pos/shift/close${q}`)}>Close shift</button>
          <button role="menuitem" className={item} disabled={!online} title={offlineTitle} onClick={() => navigate(`/pos/shift/${shift.id}/report${q}`)}>View report</button>
        </div>
      )}
      {toast && <span role="status" className="absolute right-0 top-full z-20 mt-1 whitespace-nowrap rounded-md bg-slate-900 px-3 py-1.5 text-xs text-white">{toast}</span>}
      {dialog === 'open' && <OpenShiftModal branchId={branchId} canManageDrawers={canManageDrawers} onClose={() => setDialog(null)} onOpened={() => { setDialog(null); flash('Shift opened') }} />}
      {(dialog === 'in' || dialog === 'out') && shift && (
        <CashMovementModal branchId={branchId} shift={shift} initial={dialog} onClose={() => setDialog(null)}
          onDone={(m) => { setDialog(null); flash(`Cash ${m.type} recorded`); void refresh() }} />
      )}
    </span>
  )

  function flash(text: string) {
    setToast(text)
    setTimeout(() => setToast(null), 2500)
  }
}
