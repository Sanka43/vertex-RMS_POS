import { api } from '../../shared/api'
import { useSubmit } from '../../shared/hooks'
import type { BadgeTone } from '../../shared/ui'

/** Shapes of the M11b recipe API (backend/app/Modules/Inventory/RecipeController.php, m11-spec §b). Quantities are decimal strings. */
export type RecipeStatus = 'draft' | 'active' | 'archived'
export type RecipeLine = {
  id: string; inventory_item_id: string | null; item_name: string | null; item_status: string | null; sub_family_id: string | null
  sub_recipe_name: string | null; sub_recipe_active: boolean | null; quantity: string; unit_id: string | null; unit: string | null
  base_quantity: string; loss_percent: string; note: string | null
}
export type Recipe = {
  id: string; family_id: string; kind: 'menu' | 'prep'; menu_item_id: string | null; item_variant_id: string | null; name: string | null
  version: number; status: RecipeStatus; yield_quantity: string; notes: string | null; output_item_id?: string | null; activated_at: string | null; created_at: string; updated_at?: string; lines?: RecipeLine[]
}
export type PriceRow = { item_variant_id: string; variant_name: string; price: string; gross_profit: string; food_cost_percent: string | null; gross_margin_percent: string | null }
export type RecipeCost = {
  recipe_id: string; yield_quantity: string; batch_cost: string; cost_per_portion: string; missing_costs: string[]
  lines: { id: string; name: string; quantity: string; unit: string | null; loss_percent: string; gross_base_quantity: string; unit_cost: string | null; line_cost: string }[]
  prices?: PriceRow[]
}

export const STATUS_TONE: Record<RecipeStatus, BadgeTone> = { draft: 'amber', active: 'green', archived: 'grey' }
export const STATUS_LABEL: Record<RecipeStatus, string> = { draft: 'Draft', active: 'Active', archived: 'Archived' }
export const pct = (v: string | null) => (v === null ? '—' : `${Number(v).toLocaleString('en-LK', { maximumFractionDigits: 2 })}%`)

export function useNewDraft() {
  const s = useSubmit()
  const create = async (path: string, body: Record<string, unknown>) => {
    let made: Recipe | null = null
    await s.run(async () => { made = await api<Recipe>(path, { method: 'POST', body }) })
    return made as Recipe | null
  }
  return { ...s, create }
}

/** Copy of the newest version's lines, for "New draft" from an active/archived version. */
export const linesOf = (r?: Recipe) => (r?.lines ?? []).map((l) => ({
  inventory_item_id: l.inventory_item_id, sub_family_id: l.sub_family_id, quantity: String(Number(l.quantity)), unit_id: l.unit_id, loss_percent: String(Number(l.loss_percent)), note: l.note,
}))
