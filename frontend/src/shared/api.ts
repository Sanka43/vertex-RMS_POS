export type FieldErrors = Record<string, string[]>

export class ApiError extends Error {
  readonly code: string
  readonly status: number
  readonly fields: FieldErrors

  constructor(code: string, message: string, status: number, fields: FieldErrors = {}) {
    super(message)
    this.code = code
    this.status = status
    this.fields = fields
  }
}

export type PageMeta = { total: number; page: number; per_page: number }

const SESSION_KEY = 'rms.session'

export type Session = { tenant: string; token: string; expiresAt: string }

export function readSession(): Session | null {
  try {
    const session = JSON.parse(localStorage.getItem(SESSION_KEY) ?? 'null') as Session | null
    if (!session || new Date(session.expiresAt).getTime() <= Date.now()) return null
    return session
  } catch {
    return null
  }
}

export function writeSession(session: Session | null) {
  if (session) localStorage.setItem(SESSION_KEY, JSON.stringify(session))
  else localStorage.removeItem(SESSION_KEY)
}

let onUnauthorized: (() => void) | null = null

/** Called when the server rejects the saved token, so the app can return to the login page. */
export function setUnauthorizedHandler(handler: (() => void) | null) {
  onUnauthorized = handler
}

type ApiInit = Omit<RequestInit, 'body'> & { tenant?: string; body?: unknown; query?: Record<string, string | number | undefined> }

async function request<T>(path: string, init: ApiInit): Promise<{ data: T; meta: Record<string, unknown> }> {
  const session = readSession()
  const headers = new Headers(init.headers)
  headers.set('Accept', 'application/json')
  if (init.body !== undefined) headers.set('Content-Type', 'application/json')
  const tenant = init.tenant ?? session?.tenant
  if (tenant) headers.set('X-Tenant', tenant)
  if (session && !init.tenant) headers.set('Authorization', `Bearer ${session.token}`)

  const params = new URLSearchParams()
  for (const [key, value] of Object.entries(init.query ?? {})) {
    if (value !== undefined && value !== '') params.set(key, String(value))
  }
  const url = `/api/v1${path}${params.size ? `?${params}` : ''}`

  let response: Response
  try {
    response = await fetch(url, { ...init, headers, body: init.body === undefined ? undefined : JSON.stringify(init.body) })
  } catch {
    throw new ApiError('network_error', 'The server could not be reached. Check your connection and try again.', 0)
  }
  const body = await response.json().catch(() => null)

  if (!response.ok || !body?.success) {
    if (response.status === 401 && session && !init.tenant) onUnauthorized?.()
    const fields = body?.error?.code === 'validation_failed' ? (body.error.details ?? {}) : {}
    throw new ApiError(body?.error?.code ?? 'network_error', body?.message ?? 'The server could not be reached.', response.status, fields)
  }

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
