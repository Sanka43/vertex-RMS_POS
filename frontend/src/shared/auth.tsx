import { useCallback, useEffect, useMemo, useState, type ReactNode } from 'react'
import { Navigate, useLocation } from 'react-router-dom'
import { api, readSession, setUnauthorizedHandler, writeSession } from './api'
import { AuthContext, type AuthState } from './auth-context'
import type { Me } from './types'
import { useAuth } from './use-auth'

export function AuthProvider({ children }: { children: ReactNode }) {
  const [me, setMe] = useState<Me | null>(null)
  const [loading, setLoading] = useState(() => readSession() !== null)
  const [error, setError] = useState<string | null>(null)

  const clear = useCallback(() => {
    writeSession(null)
    setMe(null)
  }, [])

  const loadMe = useCallback(async () => {
    try {
      setMe(await api<Me>('/auth/me'))
    } catch (e) {
      if (readSession()) setError((e as Error).message)
    } finally {
      setLoading(false)
    }
  }, [])

  useEffect(() => {
    setUnauthorizedHandler(clear)
    if (readSession()) {
      api<Me>('/auth/me')
        .then(setMe)
        .catch((e: Error) => { if (readSession()) setError(e.message) })
        .finally(() => setLoading(false))
    }
    return () => setUnauthorizedHandler(null)
  }, [clear])

  const login = useCallback(async (tenant: string, email: string, password: string) => {
    const result = await api<{ token: string; expires_at: string }>('/auth/login', {
      method: 'POST',
      tenant,
      body: { email, password, device_name: 'web' },
    })
    writeSession({ tenant, token: result.token, expiresAt: result.expires_at })
    setError(null)
    setLoading(true)
    await loadMe()
  }, [loadMe])

  const logout = useCallback(async () => {
    await api('/auth/logout', { method: 'POST' }).catch(() => undefined)
    clear()
  }, [clear])

  const value = useMemo<AuthState>(() => ({
    me,
    loading,
    error,
    login,
    logout,
    can: (permission) => me?.permissions.includes(permission) ?? false,
  }), [me, loading, error, login, logout])

  return <AuthContext.Provider value={value}>{children}</AuthContext.Provider>
}

/** Sends signed-out visitors to the login page and remembers where they were going. */
export function RequireAuth({ children }: { children: ReactNode }) {
  const { me, loading, error, logout } = useAuth()
  const location = useLocation()

  if (loading) return <p className="p-8 text-sm text-slate-500" role="status">Loading your account…</p>
  if (error) {
    return (
      <div className="p-8" role="alert">
        <p className="text-sm text-red-700">{error}</p>
        <button className="mt-3 text-sm underline" onClick={() => void logout()}>Sign in again</button>
      </div>
    )
  }
  if (!me) return <Navigate to="/login" replace state={{ from: location.pathname }} />
  return children
}
