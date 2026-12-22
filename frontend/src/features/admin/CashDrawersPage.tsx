import { useCallback, useState, type FormEvent } from 'react'
import { Link, useSearchParams } from 'react-router-dom'
import { api } from '../../shared/api'
import { formatTime } from '../pos/posShared'
import { useLoad, useSubmit } from '../../shared/hooks'
import type { Branch, CashDrawer, Shift } from '../../shared/types'
import { useAuth } from '../../shared/use-auth'
import { Badge, Button, Card, Field, FormError, Input, Modal, MoneyInput, Notice, PageHeader, Select, Status, Toggle } from '../../shared/ui'

/** docs/m10-ui.md §5: cash drawers per branch and the cash-up variance limit. */
export default function CashDrawersPage() {
  const { branchesFor } = useAuth()
  const branches = branchesFor('branches.manage')
  const [params, setParams] = useSearchParams()
  const branchId = branches.find((b) => b.id === params.get('branch'))?.id ?? branches[0]?.id ?? ''
  const [editing, setEditing] = useState<CashDrawer | 'new' | null>(null)

  const data = useDrawerList(branchId)

  if (!branches.length) return <p className="text-slate-500">You can’t manage any branch.</p>
  const drawers = data.data?.drawers ?? []
  const shiftOf = (d: CashDrawer) => data.data?.open.find((s) => s.cash_drawer_id === d.id)

  return (
    <div>
      <PageHeader title="Cash drawers">
        {branches.length > 1 && (
          <div className="w-44">
            <Select aria-label="Branch" value={branchId} onChange={(e) => setParams({ branch: e.target.value })}>
              {branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
            </Select>
          </div>
        )}
        <Button onClick={() => setEditing('new')}>Add drawer</Button>
      </PageHeader>

      <ThresholdCard key={branchId} branchId={branchId} />

      <Status loading={data.loading} error={data.error} onRetry={data.reload} />
      {data.data && !drawers.length && (
        <div className="rounded-md border border-dashed border-slate-300 p-6 text-center text-sm text-slate-600">
          No drawers yet. Add one so cashiers can take cash. <Button className="ml-2" onClick={() => setEditing('new')}>Add drawer</Button>
        </div>
      )}
      {drawers.length > 0 && (
        <div className="overflow-x-auto rounded-lg border border-slate-200 bg-white">
          <table className="w-full text-sm">
            <thead className="bg-slate-50 text-left text-slate-600"><tr><th className="px-4 py-2 font-medium">Name</th><th className="px-4 py-2 font-medium">Status</th><th className="px-4 py-2 font-medium">Current shift</th><th className="px-4 py-2" /></tr></thead>
            <tbody className="divide-y divide-slate-100">
              {drawers.map((d) => {
                const s = shiftOf(d)
                return (
                  <tr key={d.id}>
                    <td className="px-4 py-2 font-medium">{d.name}</td>
                    <td className="px-4 py-2"><Badge tone={d.active ? 'green' : 'grey'}>{d.active ? 'Active' : 'Inactive'}</Badge></td>
                    <td className="px-4 py-2">{s ? `${s.user?.name ?? 'Someone'} since ${formatTime(s.opened_at)}` : d.in_use ? 'In use' : '—'}</td>
                    <td className="px-4 py-2 text-right"><Button variant="secondary" onClick={() => setEditing(d)}>Edit</Button></td>
                  </tr>
                )
              })}
            </tbody>
          </table>
        </div>
      )}
      <p className="mt-4 text-sm"><Link className="underline" to={`/pos?branch=${branchId}`}>Cash-up reports are opened from the POS shift menu.</Link></p>

      {editing && (
        <DrawerModal branchId={branchId} drawer={editing === 'new' ? null : editing} inUse={editing !== 'new' && (!!shiftOf(editing) || !!editing.in_use)}
          onClose={() => setEditing(null)} onSaved={() => { setEditing(null); data.reload() }} />
      )}
    </div>
  )
}

function useDrawerList(branchId: string) {
  return useLoad(useCallback(() => loadDrawers(branchId), [branchId]))
}

async function loadDrawers(branchId: string) {
  if (!branchId) return null
  const noShifts: Shift[] = []
  const [drawers, open] = await Promise.all([
    api<CashDrawer[]>(`/branches/${branchId}/cash-drawers`),
    api<Shift[]>(`/branches/${branchId}/shifts`, { query: { status: 'open' } }).catch(() => noShifts),
  ])
  return { drawers, open }
}

function DrawerModal({ branchId, drawer, inUse, onClose, onSaved }: { branchId: string; drawer: CashDrawer | null; inUse: boolean; onClose: () => void; onSaved: () => void }) {
  const [name, setName] = useState(drawer?.name ?? '')
  const [active, setActive] = useState(drawer?.active ?? true)
  const { busy, error, fields, run } = useSubmit()
  const submit = async (e: FormEvent) => {
    e.preventDefault()
    const body = { name: name.trim(), active }
    const ok = await run(() => drawer
      ? api(`/branches/${branchId}/cash-drawers/${drawer.id}`, { method: 'PATCH', body })
      : api(`/branches/${branchId}/cash-drawers`, { method: 'POST', body }))
    if (ok) onSaved()
  }
  return (
    <Modal title={drawer ? 'Edit drawer' : 'Add drawer'} onClose={onClose}>
      <form className="space-y-4" onSubmit={(e) => void submit(e)}>
        <FormError error={error} />
        <Field label="Name" error={fields.name}><Input autoFocus required maxLength={40} placeholder="Till 1" value={name} onChange={(e) => setName(e.target.value)} /></Field>
        <div>
          <Toggle checked={active} onChange={setActive} label="Active" disabled={inUse && active} />
          {inUse && active && <p className="mt-1 text-xs text-slate-500">Close the open shift first.</p>}
        </div>
        <div className="flex justify-end gap-2">
          <Button variant="secondary" onClick={onClose}>Cancel</Button>
          <Button type="submit" disabled={busy || !name.trim()}>{busy ? 'Saving…' : 'Save'}</Button>
        </div>
      </form>
    </Modal>
  )
}

function ThresholdCard({ branchId }: { branchId: string }) {
  const branch = useLoad(useCallback(() => api<Branch>(`/branches/${branchId}`), [branchId]))
  const [value, setValue] = useState<string | null>(null)
  const [saved, setSaved] = useState(false)
  const { busy, error, fields, run } = useSubmit()
  const current = value ?? branch.data?.cash_variance_threshold ?? '500.00'
  const save = async (e: FormEvent) => {
    e.preventDefault()
    setSaved(false)
    if (await run(() => api(`/branches/${branchId}`, { method: 'PATCH', body: { cash_variance_threshold: current.trim() } }))) setSaved(true)
  }
  return (
    <Card title="Cash-up limit">
      {branch.error ? <Status loading={false} error={branch.error} onRetry={branch.reload} /> : (
        <form className="flex flex-wrap items-end gap-3" onSubmit={(e) => void save(e)}>
          <div className="w-56"><Field label="Variance needing approval (LKR)" error={fields.cash_variance_threshold}>
            <MoneyInput value={current} disabled={branch.loading} onChange={(e) => { setSaved(false); setValue(e.target.value) }} />
          </Field></div>
          <Button type="submit" disabled={busy || branch.loading}>{busy ? 'Saving…' : 'Save'}</Button>
          <p className="basis-full text-xs text-slate-500">A cash difference above this needs a manager to close the shift.</p>
          {saved && <div className="basis-full"><Notice tone="success">Saved.</Notice></div>}
          <div className="basis-full"><FormError error={error} /></div>
        </form>
      )}
    </Card>
  )
}
