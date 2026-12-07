import { createContext } from 'react'
import type { Me } from './types'

export type AuthState = {
  me: Me | null
  loading: boolean
  error: string | null
  login: (tenant: string, email: string, password: string) => Promise<void>
  logout: () => Promise<void>
  can: (permission: string) => boolean
}

export const AuthContext = createContext<AuthState | null>(null)

