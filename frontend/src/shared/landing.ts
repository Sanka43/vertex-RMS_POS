import { matchPath } from 'react-router-dom'
import type { Me } from './types'

/** Router state on /login: where the visitor was going, and whose session it was (null when nobody was signed in). */
export type LoginFrom = { from?: string; userId?: string | null } | null

/**
 * What each page needs, matching the guards in app/App.tsx. First match wins.
 * A page missing here is never returned to after login: the user gets their first allowed page instead.
 */
const PAGES: [path: string, permission: string, module?: string][] = [
  ['/admin/dashboard', 'dashboard.view', 'reports'],
  ['/admin/branches', 'branches.view'],
  ['/admin/tax', 'branches.view'],
  ['/admin/menu/*', 'menu.view'],
  ['/admin/branch-menu', 'menu.view'],
  ['/admin/tables', 'tables.view'],
  ['/admin/users', 'users.view'],
  ['/admin/orders/*', 'orders.view'],
  ['/admin/kitchen/*', 'kds.stations.manage'],
  ['/admin/inventory/adjust', 'inventory.adjust', 'inventory'],
  ['/admin/inventory/*', 'inventory.view', 'inventory'],
  ['/admin/sync-conflicts', 'sync.conflicts.manage'],
  ['/admin/audit', 'audit.view'],
  ['/admin/customers/*', 'customers.view', 'customers'],
  ['/admin/reports/*', 'reports.view', 'reports'],
  ['/pos/*', 'orders.view'],
  ['/kds/*', 'kds.view'],
]

/** /admin opens the user's first allowed page (AdminHome), and /kds for kitchen logins. */
const HOME = '/admin'

/** Where to go after login: the saved page if it was this user's (or nobody's) and they may open it, otherwise home. */
export function landingPath(me: Me, state: LoginFrom): string {
  const from = state?.from
  if (!from || (state.userId && state.userId !== me.user.id)) return HOME
  const page = PAGES.find(([path]) => matchPath(path, from))
  if (!page) return HOME
  const [, permission, module] = page
  const modules = Array.isArray(me.modules) ? (me.modules as unknown[]) : []
  return me.permissions.includes(permission) && (!module || modules.includes(module)) ? from : HOME
}
