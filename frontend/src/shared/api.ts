export type FieldErrors = Record<string, string[]>

export class ApiError extends Error {
  readonly code: string
  readonly status: number
  readonly fields: FieldErrors
  /** `error.details` of a rule refusal (e.g. phone_taken carries customer_id). */
  readonly details: Record<string, unknown>

  constructor(code: string, message: string, status: number, fields: FieldErrors = {}, details: Record<string, unknown> = {}) {
    super(message)
    this.code = code
    this.status = status
    this.fields = fields
    this.details = details
  }
}

export type PageMeta = { total: number; page: number; per_page: number }

const SESSION_KEY = 'rms.session'

export type Session = { tenant: string; token: string; expiresAt: string }

function stored<T>(key: string): T | null {
  try {
    return JSON.parse(localStorage.getItem(key) ?? 'null') as T | null
  } catch {
    return null
  }
}

const live = <T extends { expiresAt: string }>(session: T | null) => (session && new Date(session.expiresAt).getTime() > Date.now() ? session : null)

export const readSession = (): Session | null => live(stored<Session>(SESSION_KEY))

export function writeSession(session: Session | null) {
  if (session) localStorage.setItem(SESSION_KEY, JSON.stringify(session))
  else localStorage.removeItem(SESSION_KEY)
}

const PLATFORM_KEY = 'rms.platform.session'

/** Platform console token (m8-spec Frontend 5/6): own storage key, never sent to tenant routes. */
export type PlatformSession = { token: string; expiresAt: string }

export const readPlatformSession = (): PlatformSession | null => live(stored<PlatformSession>(PLATFORM_KEY))

export function writePlatformSession(session: PlatformSession | null) {
  if (session) localStorage.setItem(PLATFORM_KEY, JSON.stringify(session))
  else localStorage.removeItem(PLATFORM_KEY)
}

let onUnauthorized: (() => void) | null = null
let onPlatformUnauthorized: (() => void) | null = null

export function setPlatformUnauthorizedHandler(handler: (() => void) | null) {
  onPlatformUnauthorized = handler
}

/** Called when the server rejects the saved token, so the app can return to the login page. */
export function setUnauthorizedHandler(handler: (() => void) | null) {
  onUnauthorized = handler
}

type QueryValue = string | number | undefined | string[]
type ApiInit = Omit<RequestInit, 'body'> & {
  tenant?: string; body?: unknown; query?: Record<string, QueryValue>
  /** Platform console call: /api/v1/platform, platform token, no X-Tenant. */
  platform?: boolean
}

function prepare(path: string, init: ApiInit) {
  const headers = new Headers(init.headers)
  headers.set('Accept', 'application/json')
  if (init.body !== undefined && !(init.body instanceof FormData)) headers.set('Content-Type', 'application/json')
  // Expired tokens are still sent: the server's 401 is what returns the user to login. Offline, nothing is cleared.
  let unauthorized: (() => void) | null = null
  if (init.platform) {
    const platform = stored<PlatformSession>(PLATFORM_KEY)
    if (platform) { headers.set('Authorization', `Bearer ${platform.token}`); unauthorized = onPlatformUnauthorized }
  } else {
    const session = stored<Session>(SESSION_KEY)
    const tenant = init.tenant ?? session?.tenant
    if (tenant) headers.set('X-Tenant', tenant)
    if (session && !init.tenant) { headers.set('Authorization', `Bearer ${session.token}`); unauthorized = onUnauthorized }
  }

  const params = new URLSearchParams()
  for (const [key, value] of Object.entries(init.query ?? {})) {
    if (Array.isArray(value)) value.forEach((v) => params.append(`${key}[]`, v))
    else if (value !== undefined && value !== '') params.set(key, String(value))
  }
  const url = `/api/v1${init.platform ? '/platform' : ''}${path}${params.size ? `?${params}` : ''}`
  return { url, headers, unauthorized }
}

async function send(url: string, headers: Headers, init: ApiInit): Promise<Response> {
  const { platform: _platform, tenant: _tenant, query: _query, ...rest } = init
  try {
    return await fetch(url, { ...rest, headers, body: init.body === undefined ? undefined : init.body instanceof FormData ? init.body : JSON.stringify(init.body) })
  } catch {
    throw new ApiError('network_error', 'The server could not be reached. Check your connection and try again.', 0)
  }
}

function fail(response: Response, body: { message?: string; error?: { code?: string; details?: Record<string, unknown> } } | null, unauthorized: (() => void) | null): never {
  if (response.status === 401) unauthorized?.()
  const code = body?.error?.code ?? 'network_error'
  const details: Record<string, unknown> = { ...(body?.error?.details ?? {}) }
  const retryAfter = Number(response.headers.get('Retry-After'))
  if (response.status === 429 && retryAfter > 0) details.retry_after = retryAfter
  const fields = code === 'validation_failed' ? (details as FieldErrors) : {}
  throw new ApiError(code, body?.message ?? 'The server could not be reached.', response.status, fields, code === 'validation_failed' ? {} : details)
}

async function request<T>(path: string, init: ApiInit): Promise<{ data: T; meta: Record<string, unknown> }> {
  const { url, headers, unauthorized } = prepare(path, init)
  const response = await send(url, headers, init)
  const body = await response.json().catch(() => null)
  if (!response.ok || !body?.success) fail(response, body, unauthorized)

  return { data: body.data as T, meta: body.meta ?? {} }
}

/** Calls the versioned API and unwraps the standard response envelope. */
export async function api<T>(path: string, init: ApiInit = {}): Promise<T> {
  return (await request<T>(path, init)).data
}

/** Same as api(), for paginated lists. */
export async function apiPage<T>(path: string, init: ApiInit = {}): Promise<{ items: T[]; meta: PageMeta }> {
  const { data, meta } = await request<T[]>(path, init)
  return { items: data, meta: meta as unknown as PageMeta }
}

/** Downloads a file response (e.g. report CSV) through the same auth headers, then saves it in the browser. */
export async function apiDownload(path: string, init: ApiInit = {}, fallbackName = 'download.csv'): Promise<void> {
  const { url, headers, unauthorized } = prepare(path, init)
  headers.set('Accept', 'text/csv, application/json')
  const response = await send(url, headers, init)
  if (!response.ok) fail(response, await response.json().catch(() => null), unauthorized)
  const name = /filename="?([^";]+)"?/.exec(response.headers.get('Content-Disposition') ?? '')?.[1] ?? fallbackName
  const href = URL.createObjectURL(await response.blob())
  const a = document.createElement('a')
  a.href = href
  a.download = name
  document.body.appendChild(a)
  a.click()
  a.remove()
  setTimeout(() => URL.revokeObjectURL(href), 1000)
}

/** Same as api(), also returning the envelope meta (reports: definition, timezone, filters). */
export async function apiWithMeta<T>(path: string, init: ApiInit = {}): Promise<{ data: T; meta: Record<string, unknown> }> {
  return request<T>(path, init)
}
