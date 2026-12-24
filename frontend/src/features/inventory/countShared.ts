import type { BadgeTone } from '../../shared/ui'

/** Shapes of the M11a stock count API (StockOpsController::presentCount). */
export type CountStatus = 'draft' | 'submitted' | 'posted' | 'cancelled'
export type CountLine = {
  inventory_item_id: string; name: string; item_code: string; base_unit: string; system_qty: string
  counted_quantity: string | null; unit_id: string | null; counted_qty: string | null; variance: string | null
}
export type StockCount = {
  id: string; count_number: string; location_id: string; status: CountStatus; note: string | null; variance_value: string | null
  created_at: string; submitted_at: string | null; posted_at: string | null; lines?: CountLine[]
}
export const COUNT_STATUS: Record<CountStatus, [string, BadgeTone]> = { draft: ['Counting', 'blue'], submitted: ['Submitted', 'amber'], posted: ['Posted', 'green'], cancelled: ['Cancelled', 'grey'] }
