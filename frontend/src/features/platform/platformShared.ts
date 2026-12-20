import { useCallback } from 'react'
import { api } from '../../shared/api'
import { useLoad } from '../../shared/hooks'

/** Shapes of the M8 platform API (backend/app/Core/Platform). Never includes tenant DB details. */
export type TenantRow = {
  id: string; code: string; name: string; slug: string; status: string; created_at: string
  provisioning_status: string | null; provisioning_step: string | null; plan_code: string | null; primary_domain: string | null
}
export type AuditRow = { id: string; action: string; metadata: unknown; user_name: string | null; created_at: string }
export type TenantDetail = TenantRow & {
  subscription: { plan_code: string; plan_name: string; status: string; start_date: string | null; end_date: string | null; trial_ends_at: string | null } | null
  module_licenses: { code: string; status: string; starts_at: string | null; expires_at: string | null }[]
  modules: string[]
  status_history: { old_status: string | null; new_status: string; reason: string | null; changed_by: string | null; created_at: string }[]
  audit: AuditRow[]
  provisioning: { plan_code: string; status: string; step: string | null; error_message: string | null; completed_at: string | null } | null
  owner_command: string
  stats?: { businesses: number; branches: number; users: number; orders_30d: number }
}
export type Plan = { id: string; code: string; name: string; billing_cycle: string; base_price: string; currency: string; status: string; modules: string[] }
export type PlatformModule = { id: string; code: string; name: string; description: string | null; version: string | null; status: string; requires: string[] }

export const STATUS_TONE: Record<string, 'green' | 'grey' | 'amber' | 'red' | 'blue'> = { active: 'green', suspended: 'amber', cancelled: 'grey', failed: 'red', pending: 'blue', provisioning: 'blue' }
export const metaText = (m: unknown) => (m === null || m === undefined ? '' : typeof m === 'string' ? m : JSON.stringify(m))

export function usePlans() {
  return useLoad(useCallback(() => api<Plan[]>('/plans', { platform: true }), []))
}
