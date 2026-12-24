import { useState, type FormEvent } from 'react'
import { api } from '../../shared/api'
import { useSubmit } from '../../shared/hooks'
import { Badge, Button, Field, FormError, Input, Modal, PageHeader, Select, Status } from '../../shared/ui'
import { useInventoryBranch, useInventoryCan, useLocations, type Location } from './inventoryShared'

/** Stores per branch (m11-spec §a): list, add, rename, set default, deactivate. */
export default function StoresPage() {
  const allowed = useInventoryCan()
  const { branches, branchId, setBranchId } = useInventoryBranch()
  const list = useLocations(branchId)
  const [editing, setEditing] = useState<Location | 'new' | null>(null)
  const act = useSubmit()
  const canManage = allowed('inventory.manage')

  const patch = async (l: Location, body: Record<string, unknown>) => {
    if (await act.run(() => api(`/branches/${branchId}/inventory/locations/${l.id}`, { method: 'PATCH', body }))) list.reload()
  }

  if (!branches.length) return <><PageHeader title="Stores" /><p className="text-slate-500">You have no branch with inventory access.</p></>

  return (
    <>
      <PageHeader title="Stores">{canManage && <Button onClick={() => setEditing('new')}>Add store</Button>}</PageHeader>
      {branches.length > 1 && (
        <div className="mb-4 w-48"><Field label="Branch"><Select value={branchId} onChange={(e) => setBranchId(e.target.value)}>{branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</Select></Field></div>
      )}
      <p className="mb-3 text-sm text-slate-600">Sales take stock from the default store. Each branch has exactly one default.</p>
      <FormError error={act.error} />
      <Status loading={list.loading} error={list.error} empty={!list.loading && list.data?.length === 0} onRetry={list.reload} />
      {!!list.data?.length && (
        <div className="overflow-x-auto rounded-lg border border-slate-200 bg-white">
          <table className="w-full text-left text-sm">
            <thead className="bg-slate-50 text-slate-600"><tr><th className="p-3">Store</th><th className="p-3">Status</th><th className="p-3"><span className="sr-only">Actions</span></th></tr></thead>
            <tbody>
              {list.data.map((l) => (
                <tr key={l.id} className="border-t border-slate-100">
                  <td className="p-3 font-medium">{l.name}</td>
                  <td className="p-3 space-x-1">
                    {l.is_default && <Badge tone="blue">Default</Badge>}
                    <Badge tone={l.status === 'active' ? 'green' : 'grey'}>{l.status === 'active' ? 'Active' : 'Inactive'}</Badge>
                  </td>
                  <td className="p-3 text-right whitespace-nowrap space-x-2">
                    {canManage && (
                      <>
                        {!l.is_default && l.status === 'active' && <Button variant="secondary" disabled={act.busy} onClick={() => void patch(l, { is_default: true })}>Make default</Button>}
                        {!l.is_default && <Button variant="secondary" disabled={act.busy} onClick={() => void patch(l, { status: l.status === 'active' ? 'inactive' : 'active' })}>{l.status === 'active' ? 'Deactivate' : 'Activate'}</Button>}
                        <Button variant="secondary" onClick={() => setEditing(l)}>Rename</Button>
                      </>
                    )}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
      {editing && <StoreForm branchId={branchId} store={editing === 'new' ? null : editing} onClose={() => setEditing(null)} onSaved={() => { setEditing(null); list.reload() }} />}
    </>
  )
}

function StoreForm({ branchId, store, onClose, onSaved }: { branchId: string; store: Location | null; onClose: () => void; onSaved: () => void }) {
  const [name, setName] = useState(store?.name ?? '')
  const { busy, error, fields, run } = useSubmit()
  const submit = async (e: FormEvent) => {
    e.preventDefault()
    const ok = await run(() => api(store ? `/branches/${branchId}/inventory/locations/${store.id}` : `/branches/${branchId}/inventory/locations`, { method: store ? 'PATCH' : 'POST', body: { name: name.trim() } }))
    if (ok) onSaved()
  }
  return (
    <Modal title={store ? `Rename ${store.name}` : 'Add store'} onClose={onClose}>
      <form onSubmit={(e) => void submit(e)} className="space-y-3">
        <FormError error={error} />
        <Field label="Name" error={fields.name}><Input value={name} onChange={(e) => setName(e.target.value)} required minLength={2} maxLength={80} placeholder="Bar store" /></Field>
        <div className="flex justify-end gap-2 pt-2">
          <Button variant="secondary" onClick={onClose}>Cancel</Button>
          <Button type="submit" disabled={busy}>{busy ? 'Saving…' : 'Save'}</Button>
        </div>
      </form>
    </Modal>
  )
}
