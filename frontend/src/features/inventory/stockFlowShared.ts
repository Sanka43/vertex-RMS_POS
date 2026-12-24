import { apiPage, type PageMeta } from '../../shared/api'
import { useAuth } from '../../shared/use-auth'
import { useInventoryModule } from './inventoryShared'

/** Shapes of the M11d stock-flow API (backend/app/Modules/Inventory/StockFlowController.php, m11-spec slice d). Decimals are strings. */
export type TransferStatus = 'in_transit' | 'received' | 'cancelled'
export type Transfer = {
  id: string; transfer_number: string; status: TransferStatus; note: string | null; total_cost: string | null
  from_branch_id: string; from_location_id: string; to_branch_id: string; to_location_id: string
  from_branch_name: string | null; to_branch_name: string | null; from_location_name: string | null; to_location_name: string | null
  is_internal: boolean; created_at: string; received_at: string | null; cancelled_at: string | null
  items?: { id: string; inventory_item_id: string; name: string; quantity: string; unit_id: string; unit: string; base_quantity: string; base_unit_cost: string }[]
}
export type Production = {
  id: string; branch_id: string; location_id: string; production_number: string; recipe_id: string; recipe_name: string | null
  output_item_id: string; output_item_name: string | null; output_quantity: string; total_cost: string; output_unit_cost: string; note: string | null; created_at: string
  inputs?: { inventory_item_id: string; name: string; unit: string; base_quantity: string; base_unit_cost: string; line_cost: string }[]
}
export type ExpiringRow = {
  goods_receipt_item_id: string; inventory_item_id: string; name: string; unit: string; batch_number: string | null; expiry_date: string; days_left: number
  expired: boolean; goods_receipt_id: string; receipt_number: string; received_base_quantity: string; estimated_remaining: string
}
export type UsageRow = {
  inventory_item_id: string; item_code: string; name: string; unit: string; theoretical_quantity: string; actual_quantity: string; variance_quantity: string
  wastage_quantity: string; count_variance_quantity: string; adjustment_quantity: string; variance_percent: string | null; unit_cost: string | null
  theoretical_value: string | null; actual_value: string | null; variance_value: string | null
}
export type UsageReport = { rows: UsageRow[]; totals: { theoretical_value: string; actual_value: string; variance_value: string }; from: string; to: string }
export type MovementRow = {
  inventory_item_id: string; item_code: string; name: string; unit: string; opening: string; in: string; out: string; closing: string
  by_type: Record<string, { in: string; out: string }>; unit_cost: string | null; closing_value: string | null
}
export type MovementReport = { rows: MovementRow[]; totals: { closing_value: string }; from: string; to: string }

export const TRANSFER_STATUS: Record<TransferStatus, { label: string; tone: 'green' | 'amber' | 'grey' }> = {
  in_transit: { label: 'In transit', tone: 'amber' }, received: { label: 'Received', tone: 'green' }, cancelled: { label: 'Cancelled', tone: 'grey' },
}

export function useFlowCan() {
  const { can } = useAuth()
  const on = useInventoryModule()
  return (code: 'inventory.view' | 'inventory.transfer' | 'inventory.production') => on && can(code)
}

/** Stock-flow lists return Laravel paginator meta (current_page, per_page, total); map to PageMeta. */
export async function flowPage<T>(path: string, init: Parameters<typeof apiPage>[1] = {}): Promise<{ items: T[]; meta: PageMeta }> {
  const r = await apiPage<T>(path, init)
  const m = r.meta as unknown as { current_page?: number; per_page?: number; total?: number }
  return { items: r.items, meta: { page: m.current_page ?? 1, per_page: m.per_page ?? 25, total: m.total ?? r.items.length } }
}
