import { type ReactNode } from 'react'
import { Navigate, NavLink, Outlet, Route, Routes, useLocation } from 'react-router-dom'
import { PlatformAuthProvider } from './platformAuth'
import { usePlatform } from './platformContext'
import PlatformLogin from './PlatformLogin'
import SecurityPage from './SecurityPage'
import { AuditPage, PlansPage } from './CatalogPages'
import BackupsPage from './BackupsPage'
import TenantPage from './TenantPage'
import TenantsPage from './TenantsPage'

/** /platform/* console (m8-spec Frontend 5). Its own provider and token; never touches the tenant session. */
export default function PlatformApp() {
  return (
    <PlatformAuthProvider>
      <Routes>
        <Route path="login" element={<PlatformLogin />} />
        <Route element={<RequirePlatform><PlatformLayout /></RequirePlatform>}>
          <Route index element={<Navigate to="tenants" replace />} />
          <Route path="tenants" element={<Need code="platform.tenants.view"><TenantsPage /></Need>} />
          <Route path="tenants/:tenantId" element={<Need code="platform.tenants.view"><TenantPage /></Need>} />
          <Route path="plans" element={<Need code="platform.plans.view"><PlansPage /></Need>} />
          <Route path="backups" element={<Need code="platform.backups.view"><BackupsPage /></Need>} />
          <Route path="security" element={<SecurityPage />} />
          <Route path="audit" element={<Need code="platform.audit.view"><AuditPage /></Need>} />
          <Route path="*" element={<p className="text-slate-500">Page not found.</p>} />
        </Route>
      </Routes>
    </PlatformAuthProvider>
  )
}

function RequirePlatform({ children }: { children: ReactNode }) {
  const { me, loading, error, signedOut, logout } = usePlatform()
  const location = useLocation()
  if (loading) return <p className="p-8 text-sm text-slate-500" role="status">Loading…</p>
  if (error) return <div className="p-8" role="alert"><p className="text-sm text-red-700">{error}</p><button className="mt-3 text-sm underline" onClick={() => void logout()}>Sign in again</button></div>
  if (!me) return <Navigate to="/platform/login" replace state={signedOut ? null : { from: location.pathname }} />
  return children
}

function Need({ code, children }: { code: string; children: ReactNode }) {
  return usePlatform().can(code) ? children : <p className="text-slate-500">You do not have access to this page.</p>
}

function PlatformLayout() {
  const { me, can, logout, recoveryLeft } = usePlatform()
  const links = [
    { to: '/platform/tenants', label: 'Tenants', code: 'platform.tenants.view' },
    { to: '/platform/plans', label: 'Plans & modules', code: 'platform.plans.view' },
    { to: '/platform/backups', label: 'Backups', code: 'platform.backups.view' },
    { to: '/platform/audit', label: 'Audit', code: 'platform.audit.view' },
  ].filter((l) => can(l.code)).concat({ to: '/platform/security', label: 'Sign-in security', code: '' })
  return (
    <div className="flex min-h-screen flex-col md:flex-row">
      <aside className="bg-slate-900 text-slate-100 md:w-56">
        <div className="p-4"><p className="font-semibold">Platform console</p><p className="text-xs text-slate-400">{me?.roles.join(', ')}</p></div>
        <nav aria-label="Platform" className="flex gap-1 overflow-x-auto px-2 pb-2 md:flex-col">
          {links.map((l) => <NavLink key={l.to} to={l.to} className={({ isActive }) => `whitespace-nowrap rounded-md px-3 py-2 text-sm ${isActive ? 'bg-white text-slate-900' : 'hover:bg-slate-800'}`}>{l.label}</NavLink>)}
        </nav>
        <div className="border-t border-slate-800 p-4 text-sm">
          <p className="truncate">{me?.user.name}</p><p className="truncate text-xs text-slate-400">{me?.user.email}</p>
          <button className="mt-2 underline" onClick={() => void logout()}>Sign out</button>
        </div>
      </aside>
      <main className="min-w-0 flex-1 p-4 md:p-8">
        {recoveryLeft !== null && <p role="status" className="mb-4 rounded-md bg-amber-50 p-3 text-sm text-amber-900">Only {recoveryLeft} recovery {recoveryLeft === 1 ? 'code' : 'codes'} left. <NavLink className="underline" to="/platform/security">Make new codes</NavLink>.</p>}
        <Outlet />
      </main>
    </div>
  )
}
