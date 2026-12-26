/** M14b admin screens (docs/m14-spec.md "b. API"). Lists use meta {page, total}. */
export type NotificationRow = { id: string; event: string; title: string; body: string | null; data: unknown; branch_id: string | null; read_at: string | null; created_at: string }
export type Preference = { event: string; label: string; in_app: boolean; email: boolean; sms: boolean }
export type Webhook = { id: string; name: string; url: string; events: string[]; is_active: boolean; consecutive_failures: number; last_success_at: string | null; created_at: string; secret?: string }
export type Delivery = { id: string; event: string; status: 'pending' | 'succeeded' | 'failed'; attempts: number; response_code: number | null; last_error: string | null; next_attempt_at: string | null; delivered_at: string | null; replay_of: string | null; payload: unknown; created_at: string }
export type ApiKeyRow = { id: string; name: string; prefix: string; scopes: string[]; status: 'active' | 'revoked'; last_used_at: string | null; revoked_at: string | null; created_at: string; key?: string }
export type HealthRow = { integration: string; target: string; name: string | null; status: 'ok' | 'degraded' | 'failing'; last_success_at: string | null; last_failure_at: string | null; consecutive_failures: number; failures_24h: number; alerted_at: string | null }
export type LogRow = { id: string; integration: string; target: string; action: string; ok: boolean; detail: string | null; created_at: string }

export const eventLabels: Record<string, string> = {
  'order.paid': 'Order paid', 'online_order.status_changed': 'Online order status changed', 'reservation.confirmed': 'Reservation confirmed',
  'stock.low': 'Stock low', 'shift.closed': 'Shift closed', ping: 'Test (ping)',
}
export const scopeLabels: Record<string, string> = { 'orders.read': 'Read orders', 'menu.read': 'Read menu', 'sales.read': 'Read sales' }
export const integrationLabels: Record<string, string> = { webhook: 'Webhook', email: 'Email', sms: 'SMS', public_api: 'Public API' }

