import { useCallback, useState } from 'react'
import { api } from '../../shared/api'
import { useLoad } from '../../shared/hooks'
import { Badge, Button, Field, FormError, Input, Modal, PageHeader, Select, Status } from '../../shared/ui'
import { useInventoryBranch, useInventoryCan } from './inventoryShared'
import { RecipeEditor, VersionList } from './recipeShared'
import { linesOf, STATUS_LABEL, STATUS_TONE, useNewDraft, type Recipe } from './recipeTypes'

/** Prep recipes (sub-recipes such as sauces and doughs), m11-spec §b. Business-wide; versions per family. */
export default function PrepRecipesPage() {
  const allowed = useInventoryCan()
  const { branches, branchId, setBranchId } = useInventoryBranch()
  const canEdit = allowed('inventory.manage')
  const list = useLoad(useCallback(() => (branchId ? api<Recipe[]>('/recipes', { query: { branch_id: branchId } }) : Promise.resolve([])), [branchId]))
  const [open, setOpen] = useState<string | null>(null)
  const [adding, setAdding] = useState(false)
  const [name, setName] = useState('')
  const draft = useNewDraft()

  const families = new Map<string, Recipe[]>()
  for (const r of list.data ?? []) families.set(r.family_id, [...(families.get(r.family_id) ?? []), r])

  const create = async () => {
    const r = await draft.create('/recipes', { branch_id: branchId, name: name.trim(), yield_quantity: '1', lines: [] })
    if (r) { setAdding(false); setName(''); list.reload(); setOpen(r.family_id) }
  }

  if (!branches.length) return <><PageHeader title="Prep recipes" /><p className="text-slate-500">You have no branch with inventory access.</p></>
  return (
    <>
      <PageHeader title="Prep recipes">{canEdit && <Button onClick={() => setAdding(true)}>New prep recipe</Button>}</PageHeader>
      {branches.length > 1 && <div className="mb-4 w-48"><Field label="Branch (for prices and access)"><Select value={branchId} onChange={(e) => setBranchId(e.target.value)}>{branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</Select></Field></div>}
      <p className="mb-4 text-sm text-slate-600">A prep recipe (a sauce, a dough) can be used as an ingredient in menu recipes. Its yield is how many portions one batch makes.</p>
      <Status loading={list.loading} error={list.error} onRetry={list.reload} />
      {!list.loading && !list.error && families.size === 0 && <p className="text-slate-500">No prep recipes yet.</p>}
      {families.size > 0 && (
        <ul className="divide-y divide-slate-100 rounded-lg border border-slate-200 bg-white">
          {[...families].map(([fid, vs]) => {
            const shown = vs.find((v) => v.status === 'active') ?? vs[0]
            return (
              <li key={fid} className="flex items-center justify-between gap-2 p-3">
                <span className="font-medium">{shown.name}</span>
                <span className="flex items-center gap-2">
                  {vs.map((v) => v.status !== 'archived' && <Badge key={v.id} tone={STATUS_TONE[v.status]}>v{v.version} {STATUS_LABEL[v.status]}</Badge>)}
                  <Button variant="secondary" onClick={() => setOpen(fid)}>Open</Button>
                </span>
              </li>
            )
          })}
        </ul>
      )}
      {adding && (
        <Modal title="New prep recipe" onClose={() => setAdding(false)}>
          <FormError error={draft.error} />
          <Field label="Name"><Input value={name} maxLength={120} onChange={(e) => setName(e.target.value)} autoFocus /></Field>
          <div className="mt-4 flex justify-end"><Button disabled={draft.busy || !name.trim()} onClick={() => void create()}>Create draft</Button></div>
        </Modal>
      )}
      {open && <FamilyModal familyId={open} branchId={branchId} canEdit={canEdit} onClose={() => setOpen(null)} onChanged={list.reload} />}
    </>
  )
}

function FamilyModal({ familyId, branchId, canEdit, onClose, onChanged }: { familyId: string; branchId: string; canEdit: boolean; onClose: () => void; onChanged: () => void }) {
  const vs = useLoad(useCallback(() => api<Recipe[]>('/recipes', { query: { branch_id: branchId, family_id: familyId } }), [familyId, branchId]))
  const [picked, setPicked] = useState('')
  const draft = useNewDraft()
  const versions = vs.data ?? []
  const selected = versions.find((v) => v.id === picked) ?? versions.find((v) => v.status === 'draft') ?? versions.find((v) => v.status === 'active') ?? versions[0]
  const reload = () => { vs.reload(); onChanged() }

  const newDraft = async () => {
    const baseId = (versions.find((v) => v.status === 'active') ?? versions[0])?.id
    const base = baseId ? await api<Recipe>(`/recipes/${baseId}`, { query: { branch_id: branchId } }).catch(() => undefined) : undefined
    const r = await draft.create('/recipes', { branch_id: branchId, family_id: familyId, yield_quantity: base?.yield_quantity ?? '1', notes: base?.notes ?? null, lines: linesOf(base) })
    if (r) { setPicked(r.id); reload() }
  }

  return (
    <Modal title={selected?.name ?? 'Prep recipe'} onClose={onClose} wide>
      <Status loading={vs.loading} error={vs.error} onRetry={vs.reload} />
      <FormError error={draft.error} />
      {!!versions.length && (
        <div className="space-y-4">
          <div className="flex flex-wrap items-center justify-between gap-2">
            <VersionList versions={versions} selected={selected!.id} onSelect={setPicked} />
            {canEdit && !versions.some((v) => v.status === 'draft') && <Button variant="secondary" disabled={draft.busy} onClick={() => void newDraft()}>New draft version</Button>}
          </div>
          <RecipeEditor key={selected!.id} recipeId={selected!.id} branchId={branchId} canEdit={canEdit} onChanged={reload} />
        </div>
      )}
    </Modal>
  )
}
