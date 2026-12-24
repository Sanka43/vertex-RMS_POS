import { useCallback, useState } from 'react'
import { api } from '../../shared/api'
import { useLoad } from '../../shared/hooks'
import type { ItemVariant } from '../../shared/types'
import { useAuth } from '../../shared/use-auth'
import { Button, Card, FormError, Select, Status } from '../../shared/ui'
import { useInventoryCan } from './inventoryShared'
import { RecipeEditor, VersionList } from './recipeShared'
import { linesOf, useNewDraft, type Recipe } from './recipeTypes'

/**
 * "Recipe" on the menu item screen (m11-spec §b): versions per scope (all sizes, or one size), draft editing, activate / archive /
 * roll back, convert M7 stock links. An item with an active recipe deducts by it; otherwise its stock usage links apply.
 */
export default function RecipePanel({ menuItemId, businessId, variants }: { menuItemId: string; businessId: string; variants: ItemVariant[] }) {
  const { branchesFor } = useAuth()
  const allowed = useInventoryCan()
  const branch = branchesFor('inventory.view').find((b) => b.business_id === businessId)
  const manage = branchesFor('inventory.manage').find((b) => b.business_id === businessId)
  if (!allowed('inventory.view') || !branch) return null
  const canEdit = allowed('inventory.manage') && !!manage
  return <Panel menuItemId={menuItemId} branchId={canEdit ? manage!.id : branch.id} canEdit={canEdit} variants={variants} />
}

function Panel({ menuItemId, branchId, canEdit, variants }: { menuItemId: string; branchId: string; canEdit: boolean; variants: ItemVariant[] }) {
  const list = useLoad(useCallback(() => api<Recipe[]>(`/menu-items/${menuItemId}/recipes`, { query: { branch_id: branchId } }), [menuItemId, branchId]))
  const [scope, setScope] = useState('')
  const [picked, setPicked] = useState('')
  const draft = useNewDraft()
  const versions = (list.data ?? []).filter((r) => (r.item_variant_id ?? '') === scope)
  const selected = versions.find((v) => v.id === picked) ?? versions.find((v) => v.status === 'draft') ?? versions.find((v) => v.status === 'active') ?? versions[0]
  const hasDraft = versions.some((v) => v.status === 'draft')
  const activeScopes = new Set((list.data ?? []).filter((r) => r.status === 'active').map((r) => r.item_variant_id ?? ''))

  const newDraft = async () => {
    const base = versions.find((v) => v.status === 'active') ?? versions[0]
    const r = await draft.create(`/menu-items/${menuItemId}/recipes`, { branch_id: branchId, item_variant_id: scope || null, yield_quantity: base?.yield_quantity ?? '1', notes: base?.notes ?? null, lines: linesOf(base) })
    if (r) { setPicked(r.id); list.reload() }
  }
  const fromLinks = async () => {
    const r = await draft.create(`/menu-items/${menuItemId}/recipes/from-links`, { branch_id: branchId })
    if (r) { setScope(''); setPicked(r.id); list.reload() }
  }

  return (
    <Card title="Recipe">
      <p className="mb-3 text-sm text-slate-600">
        With an active recipe, each sale takes its ingredients off stock when the order is paid, instead of the stock usage below. A size’s own recipe wins over the all-sizes recipe.
      </p>
      <Status loading={list.loading} error={list.error} onRetry={list.reload} />
      <FormError error={draft.error} />
      {list.data && (
        <div className="space-y-4">
          <div className="flex flex-wrap items-end gap-2">
            {variants.length > 1 && (
              <div className="w-56">
                <Select aria-label="Recipe for" value={scope} onChange={(e) => { setScope(e.target.value); setPicked('') }}>
                  <option value="">All sizes{activeScopes.has('') ? ' (active)' : ''}</option>
                  {variants.map((v) => <option key={v.id} value={v.id}>{v.name}{activeScopes.has(v.id) ? ' (active)' : ''}</option>)}
                </Select>
              </div>
            )}
            {canEdit && !hasDraft && <Button variant="secondary" disabled={draft.busy} onClick={() => void newDraft()}>{versions.length ? 'New draft version' : 'Create recipe'}</Button>}
            {canEdit && !scope && !hasDraft && <Button variant="secondary" disabled={draft.busy} onClick={() => void fromLinks()}>Convert stock usage to recipe</Button>}
          </div>
          {!versions.length && <p className="text-sm text-slate-500">No recipe{scope ? ' for this size' : ''}. {scope ? 'The all-sizes recipe or stock usage applies.' : 'Stock usage applies.'}</p>}
          {!!versions.length && <VersionList versions={versions} selected={selected!.id} onSelect={setPicked} />}
          {selected && <RecipeEditor key={selected.id} recipeId={selected.id} branchId={branchId} canEdit={canEdit} onChanged={list.reload} />}
        </div>
      )}
    </Card>
  )
}
