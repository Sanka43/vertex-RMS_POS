import { useCallback, useEffect, useMemo, useState, type ReactNode } from 'react'
import { api, readPlatformSession, setPlatformUnauthorizedHandler, writePlatformSession } from '../../shared/api'

import { PlatformContext as Ctx, type PlatformMe, type PlatformState as State } from './platformContext'

/** Platform operators sign in separately from tenant staff; the token lives under its own storage key. */
export function PlatformAuthProvider({ children }: { children: ReactNode }) {
  const [me, setMe] = useState<PlatformMe | null>(null)
  const [loading, setLoading] = useState(() => readPlatformSession() !== null)
  const [error, setError] = useState<string | null>(null)

  const clear = useCallback(() => { writePlatformSession(null); setMe(null) }, [])
  const loadMe = useCallback(async () => {
    try { setMe(await api<PlatformMe>('/auth/me', { platform: true })); setError(null) }
    catch (e) { if (readPlatformSession()) setError((e as Error).message) }
    finally { setLoading(false) }
  }, [])

  useEffect(() => {
    setPlatformUnauthorizedHandler(clear)
    if (readPlatformSession()) {
      api<PlatformMe>('/auth/me', { platform: true })
        .then(setMe)
        .catch((e: Error) => { if (readPlatformSession()) setError(e.message) })
        .finally(() => setLoading(false))
    }
    return () => setPlatformUnauthorizedHandler(null)
  }, [clear])

  const login = useCallback(async (email: string, password: string) => {
    const r = await api<{ token: string; expires_at: string }>('/auth/login', { platform: true, method: 'POST', body: { email, password } })
    writePlatformSession({ token: r.token, expiresAt: r.expires_at })
    setLoading(true)
    await loadMe()
  }, [loadMe])

  const logout = useCallback(async () => {
    await api('/auth/logout', { platform: true, method: 'POST' }).catch(() => undefined)
    clear()
  }, [clear])

  const value = useMemo<State>(() => ({ me, loading, error, login, logout, can: (code) => me?.permissions.includes(code) ?? false }), [me, loading, error, login, logout])
  return <Ctx.Provider value={value}>{children}</Ctx.Provider>
}
