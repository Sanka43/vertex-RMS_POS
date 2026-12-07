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
}
