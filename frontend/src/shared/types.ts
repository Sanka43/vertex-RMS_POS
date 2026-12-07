export type Branch = {
  id: string
  business_id: string
  name: string
  branch_code: string
  address?: string | null
  phone?: string | null
  email?: string | null
  timezone?: string
  currency: string
  status?: 'active' | 'inactive'
}

export type Business = { id: string; name: string; business_code: string; base_currency: string; status: string }

export type TaxProfile = {
  id: string
  branch_id: string
  tax_name: string
  rate: string
  tax_type: 'tax' | 'service_charge'
  is_inclusive: boolean
  is_active: boolean
}

export type Role = { id: string; name: string; description: string | null; is_system: boolean; permissions: { id: string; permission_code: string }[] }

export type RoleAssignment = { role_id: string; business_id: string | null; branch_id: string | null; role?: { id: string; name: string } }

export type StaffUser = { id: string; name: string; email: string; phone: string | null; status: 'active' | 'disabled'; assignments: RoleAssignment[] }

export type AuditEntry = {
  id: string
  action: string
  entity_type: string
  entity_id: string | null
  branch_id: string | null
  old_values: unknown
  new_values: unknown
  created_at: string
  user_name: string | null
}

export type Me = {
  user: { id: string; name: string; email: string }
  tenant: { name: string; slug: string }
  modules: unknown
  permissions: string[]
  branches: Branch[]
  scopes?: Record<string, Scope>
}

export type Scope = { business_ids: string[]; branch_ids: string[]; branches?: Branch[] }

export type MenuCategory = {
  id: string; business_id: string; name: string; description: string | null; sort_order: number
  item_count: number; archived_at: string | null
}

export type ItemVariant = { id: string; name: string; base_price: string; sort_order: number; is_active: boolean }

export type ModifierOption = { id: string; name: string; price_delta: string; sort_order: number; is_active: boolean }

export type ModifierGroup = {
  id: string; business_id?: string; name: string; min_select: number; max_select: number; sort_order?: number
  options: ModifierOption[]; archived_at?: string | null; item_count?: number
}

export type ItemType = 'food' | 'beverage' | 'other'

export type MenuItem = {
  id: string; business_id: string; category_id: string; category_name: string; name: string; sku: string | null
  description: string | null; item_type: ItemType; is_kitchen_item: boolean; sort_order: number; archived_at: string | null
  variants: ItemVariant[]; modifier_groups?: ModifierGroup[]
}

export type BranchMenuVariant = { id: string; name: string; base_price: string; price: string; is_overridden: boolean; is_available: boolean }

export type BranchMenuItem = {
  id: string; name: string; item_type: ItemType; is_kitchen_item: boolean; tax_profile_ids: string[]
  variants: BranchMenuVariant[]; modifier_groups: ModifierGroup[]
}

export type BranchMenu = { branch_id: string; currency: string; categories: { id: string; name: string; sort_order: number; items: BranchMenuItem[] }[] }

export type Floor = { id: string; branch_id: string; name: string; sort_order: number; table_count: number; archived_at: string | null }

export type TableStatus = 'available' | 'occupied' | 'reserved' | 'out_of_service'

export type DiningTable = {
  id: string; branch_id: string; floor_id: string; floor_name: string; code: string; seats: number
  status: TableStatus; sort_order: number; archived_at: string | null
}
