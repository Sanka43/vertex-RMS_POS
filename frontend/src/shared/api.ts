export class ApiError extends Error {
  readonly code: string
  readonly status: number

  constructor(code: string, message: string, status: number) {
    super(message)
    this.code = code
    this.status = status
  }
}

/** Calls the versioned API and unwraps the standard response envelope. */
export async function api<T>(path: string, init: RequestInit & { tenant?: string } = {}): Promise<T> {
  const headers = new Headers(init.headers)
  headers.set('Accept', 'application/json')
  if (init.body) headers.set('Content-Type', 'application/json')
  if (init.tenant) headers.set('X-Tenant', init.tenant)

  const response = await fetch(`/api/v1${path}`, { ...init, headers })
  const body = await response.json().catch(() => null)

  if (!response.ok || !body?.success) {
    throw new ApiError(body?.error?.code ?? 'network_error', body?.message ?? 'The server could not be reached.', response.status)
  }

  return body.data as T
}
