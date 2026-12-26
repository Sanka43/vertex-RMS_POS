import { lazy, useCallback } from 'react'
import { Navigate, NavLink, Outlet } from 'react-router-dom'
import { api } from '../../shared/api'
import { useLoad } from '../../shared/hooks'
import { useModule } from '../../shared/modules'
import { useAuth } from '../../shared/use-auth'
import NotificationBell from '../integrations/NotificationBell'
import { useInventoryBranch, useInventoryModule, type StockSummary } from '../inventory/inventoryShared'

const DashboardPage = lazy(() => import('../dashboard/DashboardPage'))

type NavItem = { to: string; label: string; permission: string; module?: string; badge?: 'low_stock' }

const links: NavItem[] = [
  { to: '/admin/dashboard', label: 'Dashboard', permission: 'dashboard.view', module: 'reports' },
  { to: '/admin/reports', label: 'Reports', permission: 'reports.view', module: 'reports' },
  { to: '/admin/customers', label: 'Customers', permission: 'customers.view', module: 'customers' },
  { to: '/admin/feedback', label: 'Feedback', permission: 'customers.feedback', module: 'customers' },
  { to: '/admin/segments', label: 'Segments', permission: 'customers.campaigns', module: 'customers' },
  { to: '/admin/loyalty', label: 'Loyalty', permission: 'loyalty.manage', module: 'customers' },
  { to: '/admin/branches', label: 'Branches', permission: 'branches.view' },
  { to: '/admin/tax', label: 'Taxes & charges', permission: 'branches.view' },
  { to: '/admin/menu', label: 'Menu', permission: 'menu.view' },
  { to: '/admin/promotions', label: 'Promotions', permission: 'menu.view' },
  { to: '/admin/branch-menu', label: 'Branch menu', permission: 'menu.view' },
  { to: '/admin/tables', label: 'Floors & tables', permission: 'tables.view' },
  { to: '/admin/reservations', label: 'Reservations', permission: 'reservations.view', module: 'reservations' },
  { to: '/admin/waitlist', label: 'Waitlist', permission: 'reservations.view', module: 'reservations' },
  { to: '/admin/online/orders', label: 'Online orders', permission: 'online.orders', module: 'online_ordering' },
  { to: '/admin/online', label: 'Online store', permission: 'online.view', module: 'online_ordering' },
  { to: '/admin/kiosks', label: 'Kiosks', permission: 'kiosk.manage', module: 'kiosk' },
  { to: '/admin/qr', label: 'QR codes', permission: 'qr.manage', module: 'qr' },
  { to: '/admin/cash-drawers', label: 'Cash drawers', permission: 'branches.manage' },
  { to: '/admin/users', label: 'Staff', permission: 'users.view' },
  { to: '/admin/employees', label: 'Employees', permission: 'staff.manage' },
  { to: '/admin/rota', label: 'Rota', permission: 'rota.manage' },
  { to: '/admin/timesheets', label: 'Timesheets', permission: 'attendance.manage' },
  { to: '/admin/clock', label: 'Clock in/out', permission: 'attendance.clock' },
  { to: '/admin/finance/reconciliation', label: 'Reconciliation', permission: 'finance.view' },
  { to: '/admin/finance/expenses', label: 'Expenses', permission: 'finance.view' },
  { to: '/admin/finance/tax', label: 'VAT / SSCL', permission: 'finance.view' },
  { to: '/admin/finance/journal', label: 'Accounting export', permission: 'finance.export' },
  { to: '/admin/finance/close', label: 'Day / month close', permission: 'finance.view' },
  { to: '/admin/inventory', label: 'Stock', permission: 'inventory.view', module: 'inventory' },
  { to: '/admin/inventory/low', label: 'Low stock', permission: 'inventory.view', module: 'inventory', badge: 'low_stock' },
  { to: '/admin/inventory/reorder', label: 'Reorder', permission: 'inventory.view', module: 'inventory' },
  { to: '/admin/inventory/recipes', label: 'Prep recipes', permission: 'inventory.view', module: 'inventory' },
  { to: '/admin/inventory/food-cost', label: 'Food cost', permission: 'inventory.view', module: 'inventory' },
  { to: '/admin/inventory/transfers', label: 'Transfers', permission: 'inventory.view', module: 'inventory' },
  { to: '/admin/inventory/production', label: 'Production', permission: 'inventory.view', module: 'inventory' },
  { to: '/admin/inventory/reports', label: 'Stock reports', permission: 'inventory.view', module: 'inventory' },
  { to: '/admin/inventory/counts', label: 'Stock counts', permission: 'inventory.adjust', module: 'inventory' },
  { to: '/admin/inventory/wastage', label: 'Wastage', permission: 'inventory.wastage', module: 'inventory' },
  { to: '/admin/purchasing/orders', label: 'Purchase orders', permission: 'purchasing.view', module: 'inventory' },
  { to: '/admin/purchasing/receipts', label: 'Goods receipts', permission: 'purchasing.view', module: 'inventory' },
  { to: '/admin/purchasing/invoices', label: 'Supplier invoices', permission: 'purchasing.view', module: 'inventory' },
  { to: '/admin/purchasing/returns', label: 'Supplier returns', permission: 'purchasing.view', module: 'inventory' },
  { to: '/admin/purchasing/suppliers', label: 'Suppliers', permission: 'purchasing.view', module: 'inventory' },
  { to: '/admin/inventory/stores', label: 'Stores', permission: 'inventory.view', module: 'inventory' },
  { to: '/admin/sync-conflicts', label: 'Offline conflicts', permission: 'sync.conflicts.manage' },
  { to: '/admin/audit', label: 'Audit log', permission: 'audit.view' },
  { to: '/admin/orders', label: 'Orders', permission: 'orders.view' },
  { to: '/admin/kitchen/stations', label: 'Kitchen stations', permission: 'kds.stations.manage' },
  { to: '/admin/kitchen/routing', label: 'Kitchen routing', permission: 'kds.stations.manage' },
  { to: '/admin/webhooks', label: 'Webhooks', permission: 'integrations.manage' },
  { to: '/admin/api-keys', label: 'API keys', permission: 'apikeys.manage' },
  { to: '/admin/integrations', label: 'Integration health', permission: 'integrations.view' },
]

export default function AdminLayout() {
  const { me, can, logout } = useAuth()
  const modules = useModules()
  const visible = links.filter((l) => can(l.permission) && (!l.module || modules(l.module)))
  const showLow = modules('inventory') && can('inventory.view')
  // Kitchen logins (kitchen display, nothing to sell or manage) land on /kds (m5-ui §1).
  if (me && can('kds.view') && !can('kds.send') && !can('orders.manage') && !can('menu.manage') && !can('users.view')) return <Navigate to="/kds" replace />

  return (
    <div className="flex min-h-screen flex-col md:flex-row">
      <aside className="border-b border-slate-200 bg-white md:w-56 md:border-r md:border-b-0">
        <div className="p-4">
          <div className="flex items-start justify-between gap-2">
            <div><p className="font-semibold">{me?.tenant.name}</p>
            <p className="text-xs text-slate-500">Management</p></div>
            <NotificationBell />
          </div>
        </div>
        <nav aria-label="Management" className="flex gap-1 overflow-x-auto px-2 pb-2 md:flex-col">
          {visible.map((l) => (
            <NavLink key={l.to} end={l.to === '/admin/inventory' || l.to === '/admin/dashboard'} to={l.to} className={({ isActive }) => `whitespace-nowrap rounded-md px-3 py-2 text-sm ${isActive ? 'bg-slate-900 text-white' : 'text-slate-700 hover:bg-slate-100'}`}>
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
      <main className="min-w-0 flex-1 p-4 md:p-8">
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

/** Module check by code; inventory keeps its existing hook. */
function useModules() {
  const { me } = useAuth()
  const inventoryOn = useInventoryModule()
  return (code: string) => (code === 'inventory' ? inventoryOn : Array.isArray(me?.modules) && (me.modules as unknown[]).includes(code))
}

/** /admin home: the dashboard for dashboard.view with the reports module (m8-spec Frontend 4), else the first page. */
export function AdminHome() {
  const { can } = useAuth()
  const modules = useModules()
  if (can('dashboard.view') && modules('reports')) return <DashboardPage />
  const first = links.find((l) => l.to !== '/admin/dashboard' && can(l.permission) && (!l.module || modules(l.module)))
  return first ? <Navigate to={first.to} replace /> : null
}

export const AdminDashboard = DashboardPage

/** Shows the page only when the user holds the permission (and the tenant has the module, when given). */
export function Guard({ permission, module, children }: { permission: string; module?: string; children: React.ReactNode }) {
  const { can } = useAuth()
  const on = useModule(module ?? '')
  if (module && !on) return <p className="text-slate-500">This feature isn’t included in your plan.</p>
  return can(permission) ? children : <p className="text-slate-500">You do not have access to this page.</p>
}
