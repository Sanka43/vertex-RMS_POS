import { createContext } from 'react'
import type { Branch, Me } from './types'

export type AuthState = {
  me: Me | null
  loading: boolean
  error: string | null
  login: (tenant: string, email: string, password: string) => Promise<void>
  /** Resolves false when the user cancels (unsynced offline sales). */
  logout: () => Promise<boolean>
  can: (permission: string) => boolean
  /** Holds the permission at tenant or business level for this business. */
  canBusiness: (permission: string, businessId: string) => boolean
  /** Branches where the permission applies. Falls back to me.branches when /me has no scopes. */
  branchesFor: (permission: string) => Branch[]
}

export const AuthContext = createContext<AuthState | null>(null)

