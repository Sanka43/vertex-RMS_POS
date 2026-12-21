import { useCallback, useEffect, useMemo, useState, type ReactNode } from 'react'
import { Navigate, useLocation } from 'react-router-dom'
import { api, ApiError, readSession, setUnauthorizedHandler, writeSession } from './api'
import { AuthContext, type AuthState } from './auth-context'
import type { Me } from './types'
import { useAuth } from './use-auth'
import { pendingCount, setSyncUser, syncNow } from '../features/pos/offline/sync'

const ME_KEY = 'rms.me'

function cachedUserId(): string | null {
  try {
    return (JSON.parse(localStorage.getItem(ME_KEY) ?? 'null') as Me | null)?.user.id ?? null
  } catch {
    return null
  }
}

export function AuthProvider({ children }: { children: ReactNode }) {
  const [me, setMe] = useState<Me | null>(null)
  const [loading, setLoading] = useState(() => readSession() !== null)
  const [error, setError] = useState<string | null>(null)

  const [signedOut, setSignedOut] = useState(false)
  const [lastUserId, setLastUserId] = useState(cachedUserId)

  const clear = useCallback(() => {
    writeSession(null)
    localStorage.removeItem(ME_KEY)
    setError(null)
    setMe(null)
  }, [])

  const loadMe = useCallback(async () => {
    try {
      const m = await api<Me>('/auth/me')
      localStorage.setItem(ME_KEY, JSON.stringify(m))
      setLastUserId(m.user.id)
      setMe(m)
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
        .then((m) => { localStorage.setItem(ME_KEY, JSON.stringify(m)); setLastUserId(m.user.id); setMe(m) })
        .catch((e: Error) => {
          // Offline (m6-spec): keep working with the last account loaded on this device.
          const cached = localStorage.getItem(ME_KEY)
          if (e instanceof ApiError && e.code === 'network_error' && cached) setMe(JSON.parse(cached) as Me)
          else if (readSession()) setError(e.message)
        })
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
    setSignedOut(false)
    setLoading(true)
    await loadMe()
  }, [loadMe])

  // Offline events belong to the cashier who made them: only that user counts, pushes or registers devices.
  useEffect(() => { setSyncUser(me?.user.id ?? null) }, [me])

  /**
   * Signs out. Unsynced offline sales get one sync attempt first; any left stay on this device
   * for the same cashier's next sign-in, after a warning. Resolves false when the user stays.
   */
  const logout = useCallback(async () => {
    if (me) {
      try {
        if (await pendingCount()) await syncNow()
        const left = await pendingCount()
        if (left && !window.confirm(`${left} offline sale${left === 1 ? '' : 's'} not yet synced. Log out anyway?`)) return false
      } catch { /* IndexedDB unavailable: nothing queued to protect */ }
    }
    // Before the request: a 401 here must not count as an expired session.
    setSignedOut(true)
    await api('/auth/logout', { method: 'POST' }).catch(() => undefined)
    clear()
    return true
  }, [clear, me])

  const value = useMemo<AuthState>(() => ({
    me,
    loading,
    error,
    signedOut,
    lastUserId,
    login,
    logout,
    can: (permission) => me?.permissions.includes(permission) ?? false,
    canBusiness: (permission, businessId) => {
      const scope = me?.scopes?.[permission]
      return scope ? scope.business_ids.includes(businessId) : (me?.permissions.includes(permission) ?? false)
    },
    branchesFor: (permission) => {
      const scope = me?.scopes?.[permission]
      if (scope?.branches) return scope.branches
      if (scope) return (me?.branches ?? []).filter((b) => scope.branch_ids.includes(b.id))
      return me?.permissions.includes(permission) ? (me?.branches ?? []) : []
    },
  }), [me, loading, error, signedOut, lastUserId, login, logout])

  return <AuthContext.Provider value={value}>{children}</AuthContext.Provider>
}

/** Sends signed-out visitors to the login page and remembers where they were going, unless they signed out on purpose. */
export function RequireAuth({ children }: { children: ReactNode }) {
  const { me, loading, error, signedOut, lastUserId, logout } = useAuth()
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
  if (!me) return <Navigate to="/login" replace state={signedOut ? null : { from: location.pathname, userId: lastUserId }} />
  return children
}
