/** m13-spec §b staff API shapes. Money is a 2-decimal string; times are ISO UTC. */
export type OnlineSettings = {
  branch_id: string; configured: boolean; public_slug: string | null; enabled: boolean; accepting_orders: boolean
  pickup_enabled: boolean; delivery_enabled: boolean; minimum_order: string; pickup_prep_minutes: number; delivery_minutes: number
  open: boolean; updated_at: string | null
}
export type Zone = {
  id: string; name: string; delivery_fee: string; minimum_order: string | null; boundary_description: string | null
  status: 'active' | 'archived'; sort_order: number; updated_at: string
}
export type OnlineStatus = 'pending' | 'accepted' | 'preparing' | 'ready' | 'out_for_delivery' | 'completed' | 'delivered' | 'rejected' | 'cancelled'
export type OnlineOrder = {
  id: string; order_id: string; order_number: string; order_status: string; online_status: OnlineStatus; next: OnlineStatus[]
  fulfilment: 'pickup' | 'delivery'; customer_name: string; customer_phone: string; delivery_address: string | null
  zone: { id: string; name: string } | null; note: string | null; eta_at: string | null; reason: string | null
  rider: { employee_id: string; name: string } | null; rider_assigned_at: string | null; grand_total: string; line_count: number
  placed_at: string; updated_at: string
}
export type OnlineOrderDetail = OnlineOrder & {
  lines: { name: string; variant: string | null; qty: number; modifiers: string[]; components: string[]; note: string | null; price: string; promotion: unknown }[]
  totals: { subtotal: string; discount_total: string; service_charge_total: string; tax_total: string; delivery_fee: string; grand_total: string }
  events: { type: 'placed' | 'status' | 'rider'; from: string | null; to: string | null; reason: string | null; rider_employee_id: string | null; user_id: string | null; at: string }[]
}

export const ONLINE_LABEL: Record<OnlineStatus, string> = {
  pending: 'New', accepted: 'Accepted', preparing: 'Preparing', ready: 'Ready', out_for_delivery: 'Out for delivery',
  completed: 'Picked up', delivered: 'Delivered', rejected: 'Rejected', cancelled: 'Cancelled',
}
/** Button text for moving to a status. */
export const ACTION_LABEL: Record<OnlineStatus, string> = {
  pending: 'Pending', accepted: 'Accept', preparing: 'Start preparing', ready: 'Mark ready', out_for_delivery: 'Out for delivery',
  completed: 'Picked up', delivered: 'Delivered', rejected: 'Reject', cancelled: 'Cancel',
}
export const ONLINE_TONE = {
  pending: 'amber', accepted: 'blue', preparing: 'blue', ready: 'green', out_for_delivery: 'blue',
  completed: 'grey', delivered: 'grey', rejected: 'red', cancelled: 'red',
} as const
export const NEEDS_REASON = (s: OnlineStatus) => s === 'rejected' || s === 'cancelled'
