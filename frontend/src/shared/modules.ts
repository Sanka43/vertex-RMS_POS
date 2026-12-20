import { useAuth } from './use-auth'

/** True when the tenant's licence includes the module (GET /auth/me `modules`), as InventoryGate checks. */
export function useModule(code: string) {
  const { me } = useAuth()
  return Array.isArray(me?.modules) && (me.modules as unknown[]).includes(code)
}
