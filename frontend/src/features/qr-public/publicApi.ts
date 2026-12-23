/**
 * M10b public QR client (docs/m10b-ui.md §0). The one allowed direct fetch: the public bundle must not pull in
 * shared/api.ts. Credentials are the table token (kept in memory) and the HttpOnly session cookie only.
 */
export class QrError extends Error {
  readonly code: string
  readonly status: number
  readonly details: Record<string, unknown>
  readonly retryAfter: number

  constructor(code: string, message: string, status: number, details: Record<string, unknown> = {}, retryAfter = 0) {
    super(message)
    this.code = code
    this.status = status
    this.details = details
    this.retryAfter = retryAfter
  }
}

export type QrVariant = { id: string; name: string; price: string; available: boolean; promotion?: { name: string; price: string } | null }
export type QrOption = { id: string; name: string; price: string }
export type QrGroup = { id: string; name: string; min_select: number; max_select: number; options: QrOption[] }
export type QrComboChoice = { item_variant_id: string; name: string; variant_name: string; price: string; is_default: boolean }
export type QrComboGroup = { id: string; name: string; min_select: number; max_select: number; choices: QrComboChoice[] }
export type QrItem = { kind?: 'item' | 'combo'; combo_groups?: QrComboGroup[]; id: string; name: string; description: string | null; photo_url: string | null; thumb_url?: string | null; available: boolean; variants: QrVariant[]; modifier_groups: QrGroup[] }
export type QrCategory = { id: string; name: string; items: QrItem[] }
export type QrMenu = { branch: { name: string; currency: string; open: boolean }; table: { name: string }; categories: QrCategory[] }
export type QrLineStatus = 'pending' | 'approved' | 'preparing' | 'served' | 'rejected'
export type QrLine = { id: string; name: string; variant: string | null; qty: number; modifiers: string[]; components?: string[]; note: string | null; price: string; promotion?: { name: string; discount: string } | null; status: QrLineStatus; reason: string | null }
export type QrSubmitted = { submit_id: string; status: 'approved' | 'pending'; lines: QrLine[]; total: string }
export type QrStatus = { table: { name: string }; session: { open: boolean }; lines: QrLine[]; approved_total: string }
export type QrServiceRequest = { id: string; type: 'waiter' | 'bill'; status: string; created_at: string }
export type QrSubmitLine = { menu_item_id: string; variant_id: string | null; modifier_ids: string[]; components?: { group_id: string; item_variant_id: string }[]; qty: number; note: string | null }

/** Dev tokens look like `slug.secret` (§3); the slug becomes X-Tenant. Production tokens resolve by domain. */
function tenantOf(token: string): string | null {
  const dot = token.lastIndexOf('.')
  return dot > 0 ? token.slice(0, dot) : null
}

export function createClient(token: string) {
  const tenant = tenantOf(token)
  const base = '/api/public/qr'

  async function call<T>(path: string, method: 'GET' | 'POST', body?: unknown): Promise<T> {
    const headers: Record<string, string> = { Accept: 'application/json' }
    if (tenant) headers['X-Tenant'] = tenant
    if (body !== undefined) headers['Content-Type'] = 'application/json'
    let response: Response
    try {
      response = await fetch(`${base}${path}`, { method, headers, credentials: 'same-origin', cache: 'no-store', body: body === undefined ? undefined : JSON.stringify(body) })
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
    scan: () => call<QrMenu>(`/${encodeURIComponent(token)}`, 'GET'),
    submit: (body: { submit_id: string; note: string | null; lines: QrSubmitLine[] }) => call<QrSubmitted>(`/${encodeURIComponent(token)}/orders`, 'POST', body),
    status: () => call<QrStatus>('/session/orders', 'GET'),
    request: (type: 'waiter' | 'bill') => call<QrServiceRequest>('/session/requests', 'POST', { type }),
  }
}

export type QrClient = ReturnType<typeof createClient>

/** submit_id: one per cart (§6). randomUUID needs a secure context, so fall back to getRandomValues. */
export function newSubmitId(): string {
  if (typeof crypto.randomUUID === 'function') return crypto.randomUUID()
  const b = crypto.getRandomValues(new Uint8Array(16))
  b[6] = (b[6] & 0x0f) | 0x40
  b[8] = (b[8] & 0x3f) | 0x80
  const h = [...b].map((x) => x.toString(16).padStart(2, '0')).join('')
  return `${h.slice(0, 8)}-${h.slice(8, 12)}-${h.slice(12, 16)}-${h.slice(16, 20)}-${h.slice(20)}`
}

export const toCents = (x: string | number) => Math.round(Number(x || 0) * 100)
const lkr = new Intl.NumberFormat('en-LK', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
export const money = (cents: number) => `LKR ${lkr.format(cents / 100)}`
