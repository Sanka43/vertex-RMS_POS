import { useCallback, useEffect, useMemo, useRef, useState, type ReactNode } from 'react'
import { api, ApiError, readPlatformSession, setPlatformUnauthorizedHandler, writePlatformSession } from '../../shared/api'

import { PlatformContext as Ctx, type PendingRecovery, type PlatformChallenge, type PlatformMe, type PlatformState as State } from './platformContext'

type TokenReply = { token: string; expires_at: string }

/**
 * Platform operators sign in separately from tenant staff; the token lives under its own storage key.
 * Sign-in is two steps (docs/m9-2fa.md): the challenge and recovery codes stay in memory only.
 */
export function PlatformAuthProvider({ children }: { children: ReactNode }) {
  const [me, setMe] = useState<PlatformMe | null>(null)
  const [loading, setLoading] = useState(() => readPlatformSession() !== null)
  const [error, setError] = useState<string | null>(null)
  const [signedOut, setSignedOut] = useState(false)
  const [challenge, setChallenge] = useState<PlatformChallenge | null>(null)
  const [pendingRecovery, setPendingRecovery] = useState<PendingRecovery | null>(null)
  const [challengeEnded, setChallengeEnded] = useState<string | null>(null)
  const [recoveryLeft, setRecoveryLeft] = useState<number | null>(null)
  // The token from /2fa/confirm waits here until the operator says they saved the codes.
  const heldToken = useRef<TokenReply | null>(null)

  const clear = useCallback(() => { writePlatformSession(null); setError(null); setMe(null) }, [])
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

  const signIn = useCallback(async (r: TokenReply) => {
    writePlatformSession({ token: r.token, expiresAt: r.expires_at })
    setChallenge(null)
    setSignedOut(false)
    setLoading(true)
    await loadMe()
  }, [loadMe])

  const restart = useCallback((message?: string) => {
    setChallenge(null); setPendingRecovery(null); heldToken.current = null
    setChallengeEnded(message ?? null)
  }, [])

  /** challenge_invalid on any 2FA step sends the operator back to the password. */
  const step = useCallback(async <T,>(fn: () => Promise<T>): Promise<T> => {
    try { return await fn() }
    catch (e) {
      if (e instanceof ApiError && e.code === 'challenge_invalid') restart('Your sign-in step expired or ended. Enter your password again.')
      throw e
    }
  }, [restart])

  const login = useCallback(async (email: string, password: string) => {
    const r = await api<{ challenge: string; next: 'verify' | 'enroll'; expires_at: string }>('/auth/login', { platform: true, method: 'POST', body: { email, password } })
    setChallengeEnded(null); setRecoveryLeft(null)
    setChallenge({ challenge: r.challenge, next: r.next, expiresAt: r.expires_at })
  }, [])

  const enroll = useCallback(() => step(() => {
    if (!challenge) throw new ApiError('challenge_invalid', 'Sign in again.', 401)
    return api<{ secret: string; otpauth_uri: string }>('/auth/2fa/enroll', { platform: true, method: 'POST', body: { challenge: challenge.challenge } })
  }), [challenge, step])

  const confirm = useCallback((code: string) => step(async () => {
    if (!challenge) throw new ApiError('challenge_invalid', 'Sign in again.', 401)
    const r = await api<TokenReply & { recovery_codes: string[] }>('/auth/2fa/confirm', { platform: true, method: 'POST', body: { challenge: challenge.challenge, code } })
    heldToken.current = { token: r.token, expires_at: r.expires_at }
    setChallenge(null)
    setPendingRecovery({ codes: r.recovery_codes })
  }), [challenge, step])

  const acknowledgeRecovery = useCallback(async () => {
    const t = heldToken.current
    heldToken.current = null
    setPendingRecovery(null)
    if (t) await signIn(t)
  }, [signIn])

  const verify = useCallback((input: { code: string } | { recovery_code: string }) => step(async () => {
    if (!challenge) throw new ApiError('challenge_invalid', 'Sign in again.', 401)
    const r = await api<TokenReply & { recovery_codes_left: number }>('/auth/2fa/verify', { platform: true, method: 'POST', body: { challenge: challenge.challenge, ...input } })
    setRecoveryLeft(r.recovery_codes_left <= 3 ? r.recovery_codes_left : null)
    await signIn(r)
  }), [challenge, signIn, step])

  const regenerateRecovery = useCallback(async (password: string, code: string) => {
    const r = await api<{ recovery_codes: string[] }>('/auth/2fa/recovery-codes', { platform: true, method: 'POST', body: { password, code } })
    setRecoveryLeft(null)
    void loadMe()
    return r.recovery_codes
  }, [loadMe])

  const logout = useCallback(async () => {
    setSignedOut(true)
    restart()
    await api('/auth/logout', { platform: true, method: 'POST' }).catch(() => undefined)
    clear()
  }, [clear, restart])

  const value = useMemo<State>(() => ({
    me, loading, error, signedOut, challenge, pendingRecovery, challengeEnded, recoveryLeft,
    login, enroll, confirm, acknowledgeRecovery, verify, restart, regenerateRecovery, reloadMe: loadMe, logout,
    can: (code) => me?.permissions.includes(code) ?? false,
  }), [me, loading, error, signedOut, challenge, pendingRecovery, challengeEnded, recoveryLeft, login, enroll, confirm, acknowledgeRecovery, verify, restart, regenerateRecovery, loadMe, logout])
  return <Ctx.Provider value={value}>{children}</Ctx.Provider>
}
