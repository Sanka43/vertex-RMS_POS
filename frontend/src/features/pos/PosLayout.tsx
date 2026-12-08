import { useEffect } from 'react'
import { Link, NavLink, Outlet, useNavigate } from 'react-router-dom'
import { Select } from '../../shared/ui'
import { useAuth } from '../../shared/use-auth'
import { BRANCH_KEY, usePosBranch } from './posShared'

const ADMIN_PERMS = ['branches.view', 'menu.view', 'tables.view', 'users.view', 'audit.view']

export default function PosLayout() {
  const { me, can, logout } = useAuth()
  const { branchId, branches, q } = usePosBranch()
  const navigate = useNavigate()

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
        </nav>
        <div className="flex items-center gap-3 text-sm">
          <span className="hidden truncate text-slate-600 md:inline">{me?.user.name}</span>
          {ADMIN_PERMS.some(can) && <Link to="/admin" className="underline">Admin</Link>}
          <button className="underline" onClick={() => void logout()}>Sign out</button>
        </div>
      </header>
      <main className="flex-1 p-3 sm:p-4">
        {branchId ? <Outlet /> : <p className="text-slate-500">Your account has no branch with access to orders.</p>}
      </main>
    </div>
  )
}
