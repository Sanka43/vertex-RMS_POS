import { createContext, useContext } from 'react'

/** GET /platform/auth/me (backend/app/Core/Platform/PlatformAuthController.php). */
export type PlatformMe = { user: { id: string; name: string; email: string }; roles: string[]; permissions: string[] }
export type PlatformState = {
  me: PlatformMe | null; loading: boolean; error: string | null
  login: (email: string, password: string) => Promise<void>; logout: () => Promise<void>; can: (code: string) => boolean
}

export const PlatformContext = createContext<PlatformState | null>(null)

export function usePlatform() {
  const s = useContext(PlatformContext)
  if (!s) throw new Error('usePlatform outside PlatformAuthProvider')
  return s
}
