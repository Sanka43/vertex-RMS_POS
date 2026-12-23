import { useCallback, useSyncExternalStore } from 'react'
import { api } from '../../shared/api'
import { formatRs } from '../../shared/format'
import { useLoad } from '../../shared/hooks'
import type { Business, ItemVariant, ModifierGroup } from '../../shared/types'
import { useAuth } from '../../shared/use-auth'

// After a 403 on any menu write, the menu pages stay read-only for the rest of the visit.
let forbidden = false
const listeners = new Set<() => void>()
export const markMenuForbidden = () => {
  if (forbidden) return
  forbidden = true
  listeners.forEach((l) => l())
}
const subscribe = (l: () => void) => { listeners.add(l); return () => { listeners.delete(l) } }
export const useMenuForbidden = () => useSyncExternalStore(subscribe, () => forbidden)

export function ruleText(g: Pick<ModifierGroup, 'min_select' | 'max_select'>) {
  if (g.min_select === 0) return g.max_select === 1 ? 'Optional, pick 1' : `Optional, up to ${g.max_select}`
  if (g.min_select === g.max_select) return `Required, pick ${g.max_select}`
  return `Pick ${g.min_select} to ${g.max_select}`
}

export const optionPrice = (delta: string) => (Number(delta) === 0 ? 'Free' : `+ ${formatRs(delta)}`)

export function priceRange(variants: ItemVariant[]) {
  const active = variants.filter((v) => v.is_active)
  if (!active.length) return { text: '—', sizes: 0 }
  const prices = active.map((v) => Number(v.base_price))
  const min = Math.min(...prices)
  const max = Math.max(...prices)
  return { text: min === max ? formatRs(min) : `${formatRs(min)} – ${formatRs(max)}`, sizes: active.length }
}

export const itemTypeLabel = { food: 'Food', beverage: 'Beverage', other: 'Other' } as const

/** Businesses whose menu the user can see, plus whether they can edit the selected one. */
export function useMenuBusinesses() {
  const { me, can, canBusiness, branchesFor } = useAuth()
  // Only users with business.view may list businesses (Cashier would get a 403); others get generic names.
  const canList = can('business.view')
  const ids = [...new Set([...(me?.scopes?.['menu.view']?.business_ids ?? []), ...branchesFor('menu.view').map((b) => b.business_id), ...(me?.branches ?? []).map((b) => b.business_id)])]
  const names = useLoad(useCallback(() => (canList ? api<Business[]>('/businesses').catch(() => [] as Business[]) : Promise.resolve([] as Business[])), [canList]))
  const options = ids.map((id, i) => ({ id, name: names.data?.find((b) => b.id === id)?.name ?? `Business ${i + 1}` }))
  return { options, canBusiness }
}

export const MENU_BUSINESS_KEY = 'rms.menuBusiness'
