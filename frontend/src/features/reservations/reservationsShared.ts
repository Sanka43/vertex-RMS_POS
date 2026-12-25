import { useCallback } from 'react'
import { apiPage } from '../../shared/api'
import { formatDateTime } from '../../shared/format'
import { useLoad } from '../../shared/hooks'
import type { DiningTable } from '../../shared/types'

/** m13-spec §a API shapes. Times are ISO; lists are per branch-local day. */
export type ResStatus = 'pending' | 'confirmed' | 'seated' | 'completed' | 'cancelled' | 'no_show'
export type Reservation = {
  id: string; branch_id: string; customer_id: string | null; guest_name: string; guest_phone: string | null; party_size: number
  starts_at: string; ends_at: string; duration_minutes: number; special_requests: string | null; status: ResStatus
  source: 'phone' | 'walk_in' | 'admin'; cancel_reason: string | null; table_id: string | null; table_code: string | null
  order_id: string | null; seated_at: string | null; created_at: string
  customer_notes?: { id: string; kind: string; body: string }[]
}
export type WaitStatus = 'waiting' | 'notified' | 'seated' | 'left'
export type WaitEntry = {
  id: string; branch_id: string; guest_name: string; guest_phone: string | null; party_size: number; quoted_wait_minutes: number | null
  status: WaitStatus; position: number | null; estimated_wait_minutes: number | null; table_id: string | null; table_code: string | null
  notified_at: string | null; seated_at: string | null; left_at: string | null; created_at: string
}

export const RES_LABEL: Record<ResStatus, string> = { pending: 'Pending', confirmed: 'Confirmed', seated: 'Seated', completed: 'Completed', cancelled: 'Cancelled', no_show: 'No-show' }
export const RES_TONE = { pending: 'amber', confirmed: 'blue', seated: 'green', completed: 'grey', cancelled: 'red', no_show: 'red' } as const
export const WAIT_TONE = { waiting: 'amber', notified: 'blue', seated: 'green', left: 'grey' } as const

/** m13-spec §b decision 9: seat responses carry meta.warnings (reservation_soon); never blocking. */
export function seatWarnings(meta: Record<string, unknown>): string[] {
  const list = Array.isArray(meta.warnings) ? (meta.warnings as { code?: string; starts_at?: string; guest_name?: string }[]) : []
  return list.filter((w) => w.code === 'reservation_soon').map((w) => `This table has a reservation for ${w.guest_name ?? 'a guest'} at ${w.starts_at ? formatDateTime(w.starts_at) : 'soon'}.`)
}

/** Active tables of the branch for allocation (first 50, the API page size). */
export function useBranchTables(branchId: string) {
  return useLoad(useCallback(() => (branchId ? apiPage<DiningTable>(`/branches/${branchId}/tables`).then((r) => r.items.filter((t) => !t.archived_at)) : Promise.resolve([] as DiningTable[])), [branchId]))
}
