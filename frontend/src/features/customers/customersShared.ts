/** Shapes of the M8 customers API (backend/app/Modules/Customers/CustomerController.php). Money is a decimal string. */
export type Customer = {
  id: string; business_id: string; customer_code: string; first_name: string; last_name: string | null
  phone: string | null; email: string | null; status: 'active' | 'inactive' | 'anonymised'; marketing_consent: boolean
  visit_count: number; total_spend: string; last_visit_on: string | null
}
export type CustomerDetail = Customer & {
  date_of_birth: string | null; notes: string | null; consent_updated_at: string | null; anonymised_at: string | null; created_at: string | null
  /** Needs customers.erase for the whole business, not one branch. */
  can_anonymise: boolean
  recent_orders: { id: string; order_number: string; business_date: string; status: string; branch_id: string; branch_name: string; total: string; refunded: string }[]
}

export const customerName = (c: Pick<Customer, 'first_name' | 'last_name' | 'status'>) =>
  c.status === 'anonymised' ? 'Anonymised customer' : [c.first_name, c.last_name].filter(Boolean).join(' ')

export const STATUS_TONE = { active: 'green', inactive: 'grey', anonymised: 'amber' } as const
