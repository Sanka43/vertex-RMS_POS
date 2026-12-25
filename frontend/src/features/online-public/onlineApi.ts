/**
 * M13b public online-store client (m13-spec §b public API). Like qr-public/publicApi.ts, the public bundle makes its
 * own fetch so it never pulls in shared/api.ts (auth, admin and POS code). No credentials: X-Tenant from the URL only.
 */
import { QrError, type QrCategory, type QrSubmitLine } from '../qr-public/publicApi'

export type Fulfilment = 'pickup' | 'delivery'
export type StoreZone = { id: string; name: string; delivery_fee: string; minimum_order: string | null; boundary_description: string | null }
export type Store = {
  branch: { name: string; currency: string }; open: boolean; pickup_enabled: boolean; delivery_enabled: boolean; minimum_order: string
  pickup_prep_minutes: number; delivery_minutes: number; zones: StoreZone[]; categories: QrCategory[]
}
export type Totals = { subtotal: string; discount_total?: string; service_charge_total?: string; tax_total?: string; delivery_fee?: string; grand_total: string }
export type QuoteBody = { fulfilment: Fulfilment; zone_id?: string; lines: QrSubmitLine[] }
export type Quote = { lines: { name: string; qty: number; price: string }[]; totals: Totals }
export type Placed = { order_number: string; tracking_token: string; status: string; fulfilment: Fulfilment; totals: Totals; placed_at: string }
export type Tracking = { order_number: string; status: string; fulfilment: Fulfilment; first_name: string; eta_at: string | null; branch_name: string; placed_at: string; updated_at: string }

export function createOnlineClient(tenant: string | null) {
  const base = '/api/public/online'
  async function call<T>(path: string, method: 'GET' | 'POST', body?: unknown): Promise<T> {
    const headers: Record<string, string> = { Accept: 'application/json' }
    if (tenant) headers['X-Tenant'] = tenant
    if (body !== undefined) headers['Content-Type'] = 'application/json'
    let response: Response
    try {
      response = await fetch(`${base}${path}`, { method, headers, credentials: 'omit', cache: 'no-store', body: body === undefined ? undefined : JSON.stringify(body) })
    } catch {
      throw new QrError('network_error', 'No connection.', 0)
    }
    const json = await response.json().catch(() => null) as { success?: boolean; message?: string; data?: T; error?: { code?: string; details?: Record<string, unknown> } } | null
    if (!response.ok || !json?.success) {
      throw new QrError(json?.error?.code ?? (response.status >= 500 ? 'server_error' : 'network_error'), json?.message ?? 'Something went wrong.', response.status,
        json?.error?.details ?? {}, Number(response.headers.get('Retry-After')) || 0)
    }
    return json.data as T
  }
  return {
    store: (slug: string) => call<Store>(`/${encodeURIComponent(slug)}`, 'GET'),
    quote: (slug: string, body: QuoteBody) => call<Quote>(`/${encodeURIComponent(slug)}/quote`, 'POST', body),
    place: (slug: string, body: QuoteBody & { idempotency_key: string; name: string; phone: string; address?: string; notes?: string; website: string }) =>
      call<Placed>(`/${encodeURIComponent(slug)}/orders`, 'POST', body),
    track: (token: string) => call<Tracking>(`/track/${encodeURIComponent(token)}`, 'GET'),
  }
}

/** Customer texts per error code (§b refusals). Plain words, no technical text. */
export function onlineMessage(e: unknown): string {
  if (!(e instanceof QrError)) return 'Something went wrong. Please try again.'
  const d = e.details
  const lkr = (v: unknown) => `LKR ${Number(v ?? 0).toLocaleString('en-LK', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`
  switch (e.code) {
    case 'online_store_not_found': return "We couldn't find this store. Check the link."
    case 'online_not_licensed': return "Online ordering isn't available here."
    case 'online_store_closed': return "We're not taking online orders right now."
    case 'online_pickup_disabled': return "Pickup isn't available right now."
    case 'online_delivery_disabled': return "Delivery isn't available right now."
    case 'online_zone_inactive': return "We no longer deliver to that area. Please pick another."
    case 'online_below_minimum': return `The minimum order is ${lkr(d.minimum)}${d.subtotal !== undefined ? ` (yours is ${lkr(d.subtotal)})` : ''}. Add a little more.`
    case 'online_item_unavailable': return 'Some items just sold out. Remove them and try again.'
    case 'item_not_on_channel': return "Some items can't be ordered online. Remove them and try again."
    case 'online_order_too_large': return 'This order is too large to place online. Please call the restaurant.'
    case 'phone_invalid': return 'Enter a Sri Lankan phone number, like 077 123 4567.'
    case 'online_refused': return "We couldn't place this order. Please call the restaurant."
    case 'rate_limited': return `Too many tries just now. Wait ${e.retryAfter || 60} seconds and try again.`
    case 'online_order_not_found': return "We couldn't find this order. Check the link."
    case 'validation_failed': return 'Please check your details.'
    case 'network_error': return 'No connection. Check your internet and try again.'
    default: return 'Something went wrong. Please try again.'
  }
}
