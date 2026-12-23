import { useEffect, useState } from 'react'
import { Link, NavLink, Outlet, useNavigate } from 'react-router-dom'
import { Select } from '../../shared/ui'
import { useAuth } from '../../shared/use-auth'
import { BRANCH_KEY, usePosBranch } from './posShared'
import { useOfflineSync } from './offline/useOfflineSync'
import { problemLabel } from './offline/sync'
import ReviewModal from './offline/ReviewModal'
import ParkedButton from './ParkedDrawer'
import ShiftPill from './shift/ShiftPill'
import QrInboxButton from './qr/QrInbox'
import ReadyButton from './ReadyOrders'
import { useModule } from '../../shared/modules'
import { useBranchCan } from './posShared'

const ADMIN_PERMS = ['branches.view', 'menu.view', 'tables.view', 'users.view', 'audit.view']

export default function PosLayout() {
  const { me, can, logout } = useAuth()
  const { branchId, branches, q } = usePosBranch()
  const navigate = useNavigate()
  const sync = useOfflineSync()
  const [reviewing, setReviewing] = useState(false)
  const canAt = useBranchCan(branchId)
  const qrOn = useModule('qr')

  useEffect(() => { if (branchId) localStorage.setItem(BRANCH_KEY, branchId) }, [branchId])

  const pill = ({ isActive }: { isActive: boolean }) => `rounded-full px-4 py-2 text-sm font-medium ${isActive ? 'bg-slate-900 text-white' : 'text-slate-700 hover:bg-slate-100'}`

  return (
    <div className="flex min-h-screen flex-col">
      <header className="flex h-14 shrink-0 items-center gap-3 border-b border-slate-200 bg-white px-3 sm:px-4">
        <div className="flex min-w-0 items-center gap-3">
          <span className="hidden truncate font-semibold sm:inline">{me?.tenant.name}</span>
          {branches.length > 1 ? (
            <div className="w-36">
              <Select aria-label="Branch" value={branchId} onChange={(e) => navigate(`/pos?branch=${e.target.value}`)}>
                {branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
              </Select>
            </div>
          ) : <span className="truncate text-sm text-slate-600">{branches[0]?.name}</span>}
        </div>
        <nav aria-label="POS" className="mx-auto flex gap-1">
          <NavLink end to={`/pos${q}`} className={pill}>Tables</NavLink>
          <NavLink to={`/pos/orders${q}`} className={pill}>Orders</NavLink>
          <NavLink to={`/pos/offline${q}`} className={pill}>Offline sale</NavLink>
        </nav>
        <div className="flex items-center gap-3 text-sm">
          {branchId && qrOn && canAt('qr.approve') && <QrInboxButton key={`qr-${branchId}`} branchId={branchId} online={sync.online} canApprove />}
          {branchId && canAt('orders.view') && <ReadyButton key={`ready-${branchId}`} branchId={branchId} online={sync.online} allByDefault={canAt('pos.shift')} />}
          {branchId && canAt('orders.manage') && <ParkedButton key={branchId} branchId={branchId} />}
          {branchId && canAt('pos.shift') && <ShiftPill key={branchId} branchId={branchId} online={sync.online} canManageDrawers={canAt('branches.manage')} />}
          <span role="status" aria-live="polite" className="flex items-center gap-2">
            <span className={`rounded-full px-2.5 py-1 text-xs font-medium ${sync.online ? 'bg-emerald-100 text-emerald-800' : 'bg-amber-100 text-amber-900'}`}>{sync.online ? 'Online' : 'Offline'}</span>
            {sync.pending > 0 && <span className="text-xs text-slate-600">{sync.syncing ? 'Syncing' : `${sync.pending} pending`}</span>}
            {sync.problems.length > 0 && <button type="button" onClick={() => setReviewing(true)} className="text-xs font-medium text-red-700 underline" title={sync.problems.map((e) => `${e.event_type}: ${problemLabel(e)}${e.message ? ` — ${e.message}` : ""}`).join('\n')}>{sync.problems.length} need review</button>}
          </span>
          <span className="hidden truncate text-slate-600 md:inline">{me?.user.name}</span>
          {ADMIN_PERMS.some(can) && <Link to="/admin" className="underline">Admin</Link>}
          <button className="underline" onClick={() => void logout()}>Sign out</button>
        </div>
      </header>
      <main className="flex-1 p-3 sm:p-4">
        {!sync.online && <p className="mb-3 rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-900" role="alert">You are offline. Use Offline sale for takeaway cash sales; they sync when the connection returns. Card payments and refunds need a connection.</p>}
        {branchId ? <Outlet /> : <p className="text-slate-500">Your account has no branch with access to orders.</p>}
      </main>
      {reviewing && <ReviewModal problems={sync.problems} onClose={() => setReviewing(false)} />}
    </div>
  )
}
