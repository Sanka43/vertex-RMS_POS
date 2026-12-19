import { useCallback, useState } from 'react'
import { api } from '../../shared/api'
import { useLoad } from '../../shared/hooks'
import type { Branch } from '../../shared/types'
import { useAuth } from '../../shared/use-auth'

/** Shapes of the M7 inventory API (backend/app/Modules/Inventory/InventoryController.php). Quantities are decimal strings. */
export type StockItem = {
  id: string; item_code: string; name: string; category_id: string | null; base_unit_id: string; unit: string | null
  status: 'active' | 'inactive'; minimum_stock: string; on_hand: string; reorder_level: string; reorder_quantity: string | null; is_low: boolean
}
export type Unit = { id: string; name: string; abbreviation: string; unit_type: 'weight' | 'volume' | 'count' }
export type InvCategory = { id: string; name: string; parent_id: string | null }
export type StockLink = { inventory_item_id: string; name: string; item_code: string; status: string; unit: string | null; quantity_per_sale: string }
export type Movement = {
  id: string; inventory_item_id: string; movement_type: 'sale' | 'sale_reversal' | 'adjustment' | 'opening'; quantity: string
  reference_type: string | null; reference_id: string | null; reason: string | null; created_by: string | null; created_at: string
}
export type StockSummary = { branch_id: string; item_count: number; low_stock_count: number }

export const MOVEMENT_LABELS: Record<Movement['movement_type'], string> = { sale: 'Sale', sale_reversal: 'Returned (refund)', adjustment: 'Adjustment', opening: 'Opening stock' }

/** True when the tenant's licence includes the inventory module (GET /auth/me `modules`). */
export function useInventoryModule() {
  const { me } = useAuth()
  return Array.isArray(me?.modules) && (me.modules as unknown[]).includes('inventory')
}

/** Can the user use this inventory permission, and is the module on? */
export function useInventoryCan() {
  const { can } = useAuth()
  const on = useInventoryModule()
  return (code: 'inventory.view' | 'inventory.manage' | 'inventory.adjust') => on && can(code)
}

const BRANCH_KEY = 'rms.inventory.branch'

/** Branch picker state limited to branches where the user holds inventory.view. */
export function useInventoryBranch(): { branches: Branch[]; branchId: string; setBranchId: (id: string) => void } {
  const { branchesFor } = useAuth()
  const branches = branchesFor('inventory.view')
  const saved = localStorage.getItem(BRANCH_KEY)
  const [picked, setPicked] = useState(() => (branches.some((b) => b.id === saved) ? saved! : branches[0]?.id ?? ''))
  const branchId = branches.some((b) => b.id === picked) ? picked : branches[0]?.id ?? ''
  const setBranchId = useCallback((id: string) => { localStorage.setItem(BRANCH_KEY, id); setPicked(id) }, [])
  return { branches, branchId, setBranchId }
}

export function useUnits(branchId: string) {
  return useLoad(useCallback(() => (branchId ? api<Unit[]>('/inventory/units', { query: { branch_id: branchId } }) : Promise.resolve([])), [branchId]))
}

export function useInvCategories(branchId: string) {
  return useLoad(useCallback(() => (branchId ? api<InvCategory[]>('/inventory/categories', { query: { branch_id: branchId } }) : Promise.resolve([])), [branchId]))
}

/** "12.5" from "12.500"; keeps sign. */
export function qty(value: string | number | null | undefined): string {
  const n = Number(value ?? 0)
  if (!Number.isFinite(n)) return '0'
  return n.toLocaleString('en-LK', { maximumFractionDigits: 3 })
}

/** Accepts up to 3 decimal places, optional sign when signed. */
export const isQty = (v: string, signed = false) => (signed ? /^-?\d+(\.\d{1,3})?$/ : /^\d+(\.\d{1,3})?$/).test(v.trim())
