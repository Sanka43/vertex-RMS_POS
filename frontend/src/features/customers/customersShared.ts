/** Shapes of the M8 customers API (backend/app/Modules/Customers/CustomerController.php). Money is a decimal string. */
export type Customer = {
  id: string; business_id: string; customer_code: string; first_name: string; last_name: string | null
  phone: string | null; email: string | null; status: 'active' | 'inactive' | 'anonymised'; marketing_consent: boolean
  visit_count: number; total_spend: string; last_visit_on: string | null
  points_balance?: number; loyalty_tier_id?: string | null
}
export type CustomerDetail = Customer & {
  date_of_birth: string | null; notes: string | null; consent_updated_at: string | null; anonymised_at: string | null; created_at: string | null
  /** Needs customers.erase for the whole business, not one branch. */
  can_anonymise: boolean
  opt_in_at?: string | null; opt_out_at?: string | null; consent_source?: string | null
  /** m13-spec §a: last 20, branches with reservations.view. */
  recent_reservations?: { id: string; starts_at: string; party_size: number; status: string; branch_id: string; branch_name: string }[]
  recent_orders: { id: string; order_number: string; business_date: string; status: string; branch_id: string; branch_name: string; total: string; refunded: string }[]
}

export const customerName = (c: Pick<Customer, 'first_name' | 'last_name' | 'status'>) =>
  c.status === 'anonymised' ? 'Anonymised customer' : [c.first_name, c.last_name].filter(Boolean).join(' ')

export const STATUS_TONE = { active: 'green', inactive: 'grey', anonymised: 'amber' } as const

/** M12a loyalty shapes (LoyaltyController). */
export type LoyaltyTier = { id?: string; name: string; min_spend: string; multiplier: string }
export type LoyaltyProgram = {
  business_id: string; is_enabled: boolean; earn_per_lkr: string; point_value_lkr: string
  max_redeem_percent: string; min_redeem_points: number; tiers: LoyaltyTier[]
}
export type LoyaltyTx = { id: string; type: 'earn' | 'redeem' | 'adjust' | 'expire' | 'reverse'; points: number; balance_after: number; order_id: string | null; feedback_id: string | null; reason: string | null; created_at: string | null }
export type LoyaltyLedger = { points_balance: number; tier: { id: string; name: string; multiplier: string } | null; rolling_spend: string; transactions: LoyaltyTx[] }
export type CustomerNote = { id: string; kind: 'note' | 'allergy' | 'favourite' | 'seating' | 'tag'; body: string; created_at: string | null }
export const NOTE_KINDS: { value: CustomerNote['kind']; label: string }[] = [
  { value: 'allergy', label: 'Allergy' }, { value: 'favourite', label: 'Favourite item' }, { value: 'seating', label: 'Seating' },
  { value: 'tag', label: 'Tag' }, { value: 'note', label: 'Note' },
]
export const CONSENT_SOURCE: Record<string, string> = { pos: 'POS', qr: 'QR menu', admin: 'Back office', import: 'Import' }
