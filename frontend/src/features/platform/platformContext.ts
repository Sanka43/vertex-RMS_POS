import { createContext, useContext } from 'react'

/** GET /platform/auth/me (backend/app/Core/Platform/PlatformAuthController.php, docs/m9-2fa.md). */
export type PlatformMe = {
  user: { id: string; name: string; email: string }; roles: string[]; permissions: string[]
  two_factor?: { recovery_codes_left: number }
}

/** In-memory sign-in step after a correct password (docs/m9-2fa.md "States"). Never written to storage. */
export type PlatformChallenge = { challenge: string; next: 'verify' | 'enroll'; expiresAt: string }
/** Enrolment confirmed: the token is held back until the operator says they saved the recovery codes. */
export type PendingRecovery = { codes: string[] }

export type PlatformState = {
  me: PlatformMe | null; loading: boolean; error: string | null
  /** The operator signed out on purpose, so the login page must not return to the old page. */
  signedOut: boolean
  challenge: PlatformChallenge | null
  pendingRecovery: PendingRecovery | null
  /** Set when a challenge ended (expired, used up); the password form shows it. */
  challengeEnded: string | null
  /** Low recovery codes after a verify with a recovery code. */
  recoveryLeft: number | null
  login: (email: string, password: string) => Promise<void>
  enroll: () => Promise<{ secret: string; otpauth_uri: string }>
  confirm: (code: string) => Promise<void>
  acknowledgeRecovery: () => Promise<void>
  verify: (input: { code: string } | { recovery_code: string }) => Promise<void>
  /** Back to the password step, e.g. after challenge_invalid. */
  restart: (message?: string) => void
  regenerateRecovery: (password: string, code: string) => Promise<string[]>
  reloadMe: () => Promise<void>
  logout: () => Promise<void>; can: (code: string) => boolean
}

export const PlatformContext = createContext<PlatformState | null>(null)

export function usePlatform() {
  const s = useContext(PlatformContext)
  if (!s) throw new Error('usePlatform outside PlatformAuthProvider')
  return s
}
