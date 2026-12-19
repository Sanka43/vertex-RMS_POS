import { useCallback } from 'react'
import { Navigate, NavLink, Outlet } from 'react-router-dom'
import { api } from '../../shared/api'
import { useLoad } from '../../shared/hooks'
import { useAuth } from '../../shared/use-auth'
import { useInventoryBranch, useInventoryModule, type StockSummary } from '../inventory/inventoryShared'

type NavItem = { to: string; label: string; permission: string; module?: string; badge?: 'low_stock' }

const links: NavItem[] = [
  { to: '/admin/branches', label: 'Branches', permission: 'branches.view' },
  { to: '/admin/tax', label: 'Taxes & charges', permission: 'branches.view' },
  { to: '/admin/menu', label: 'Menu', permission: 'menu.view' },
  { to: '/admin/branch-menu', label: 'Branch menu', permission: 'menu.view' },
  { to: '/admin/tables', label: 'Floors & tables', permission: 'tables.view' },
  { to: '/admin/users', label: 'Staff', permission: 'users.view' },
  { to: '/admin/inventory', label: 'Stock', permission: 'inventory.view', module: 'inventory' },
  { to: '/admin/inventory/low', label: 'Low stock', permission: 'inventory.view', module: 'inventory', badge: 'low_stock' },
  { to: '/admin/sync-conflicts', label: 'Offline conflicts', permission: 'sync.conflicts.manage' },
  { to: '/admin/audit', label: 'Audit log', permission: 'audit.view' },
  { to: '/admin/orders', label: 'Orders', permission: 'orders.view' },
  { to: '/admin/kitchen/stations', label: 'Kitchen stations', permission: 'kds.stations.manage' },
  { to: '/admin/kitchen/routing', label: 'Kitchen routing', permission: 'kds.stations.manage' },
]

export default function AdminLayout() {
  const { me, can, logout } = useAuth()
  const inventoryOn = useInventoryModule()
  const visible = links.filter((l) => can(l.permission) && (!l.module || inventoryOn))
  const showLow = inventoryOn && can('inventory.view')
  // Kitchen logins (kitchen display, nothing to sell or manage) land on /kds (m5-ui §1).
  if (me && can('kds.view') && !can('kds.send') && !can('orders.manage') && !can('menu.manage') && !can('users.view')) return <Navigate to="/kds" replace />

  return (
    <div className="flex min-h-screen flex-col md:flex-row">
      <aside className="border-b border-slate-200 bg-white md:w-56 md:border-r md:border-b-0">
        <div className="p-4">
          <p className="font-semibold">{me?.tenant.name}</p>
          <p className="text-xs text-slate-500">Management</p>
        </div>
        <nav aria-label="Management" className="flex gap-1 overflow-x-auto px-2 pb-2 md:flex-col">
          {visible.map((l) => (
            <NavLink key={l.to} end={l.to === '/admin/inventory'} to={l.to} className={({ isActive }) => `whitespace-nowrap rounded-md px-3 py-2 text-sm ${isActive ? 'bg-slate-900 text-white' : 'text-slate-700 hover:bg-slate-100'}`}>
              {l.label}
              {l.badge === 'low_stock' && showLow && <LowStockBadge />}
            </NavLink>
          ))}
        </nav>
        <div className="hidden border-t border-slate-200 p-4 text-sm md:block">
          <p className="truncate">{me?.user.name}</p>
          <p className="truncate text-xs text-slate-500">{me?.user.email}</p>
          <button className="mt-2 text-sm underline" onClick={() => void logout()}>Sign out</button>
        </div>
      </aside>
      <main className="flex-1 p-4 md:p-8">
        <div className="mb-4 flex justify-end md:hidden">
          <button className="text-sm underline" onClick={() => void logout()}>Sign out</button>
        </div>
        {visible.length ? <Outlet /> : <p className="text-slate-500">Your account has no management access. Ask an owner or manager.</p>}
      </main>
    </div>
  )
}

/** Count of low-stock items in the user's current inventory branch (m7-spec Frontend 5). */
function LowStockBadge() {
  const { branchId } = useInventoryBranch()
  const summary = useLoad(useCallback(() => (branchId ? api<StockSummary>(`/branches/${branchId}/stock/summary`) : Promise.resolve(null)), [branchId]))
  const n = summary.data?.low_stock_count ?? 0
  return n > 0 ? <span className="ml-2 rounded-full bg-amber-500 px-1.5 py-0.5 text-xs font-semibold text-white" aria-label={`${n} low`}>{n}</span> : null
}

export function AdminHome() {
  const { can } = useAuth()
  const inventoryOn = useInventoryModule()
  const first = links.find((l) => can(l.permission) && (!l.module || inventoryOn))
  return first ? <Navigate to={first.to} replace /> : null
}

/** Shows the page only when the user holds the permission. */
export function Guard({ permission, children }: { permission: string; children: React.ReactNode }) {
  const { can } = useAuth()
  return can(permission) ? children : <p className="text-slate-500">You do not have access to this page.</p>
}
