import { useCallback, useState, type FormEvent } from 'react'
import { Link } from 'react-router-dom'
import { api } from '../../shared/api'
import { useLoad, useSubmit } from '../../shared/hooks'
import type { KitchenStation } from '../../shared/types'
import { Badge, Button, ConfirmModal, Field, FormError, Input, Modal, PageHeader, Select, Status, Toggle } from '../../shared/ui'
import { useKitchenAdminBranch } from './kdsShared'

export function BranchSelect({ branches, value, onChange }: { branches: { id: string; name: string }[]; value: string; onChange: (id: string) => void }) {
  if (branches.length < 2) return null
  return (
    <div className="w-56"><Select aria-label="Branch" value={value} onChange={(e) => onChange(e.target.value)}>
      {branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
    </Select></div>
  )
}

const FIELD_TEXT: Record<string, string> = { name: 'A station with this name already exists in this branch.', station_code: 'This code is already used.' }
const fieldMessage = (key: string, msgs?: string[]) => {
  if (!msgs?.length) return undefined
  const m = msgs[0]
  if (/taken|already/i.test(m)) return [FIELD_TEXT[key] ?? m]
  if (key === 'station_code' && /alpha|format|dash/i.test(m)) return ['Use capital letters, numbers, - or _ only.']
  return msgs
}

/** /admin/kitchen/stations (m5-ui §4.1). */
export default function StationsPage() {
  const { branches, branch, branchId, setBranch } = useKitchenAdminBranch()
  const [showArchived, setShowArchived] = useState(false)
  const [modal, setModal] = useState<KitchenStation | 'new' | null>(null)
  const [confirm, setConfirm] = useState<{ kind: 'archive' | 'restore' | 'default'; station: KitchenStation } | null>(null)
  const { busy, error, run, clear } = useSubmit()

  const load = useLoad(useCallback(() => (branchId ? api<KitchenStation[]>(`/branches/${branchId}/kitchen/stations`, { query: { include_archived: showArchived ? 1 : 0 } }) : Promise.resolve([])), [branchId, showArchived]))
  const list = [...(load.data ?? [])].sort((a, b) => Number(b.is_default) - Number(a.is_default) || a.sort_order - b.sort_order || a.name.localeCompare(b.name))
  const defaultStation = list.find((s) => s.is_default)

  if (!branches.length) return <><PageHeader title="Kitchen stations" /><Status loading={false} error="You don't have permission to manage kitchen stations." /></>

  const doConfirm = async () => {
    if (!confirm) return
    const { kind, station } = confirm
    const ok = await run(() => (kind === 'default'
      ? api(`/branches/${branchId}/kitchen/stations/${station.id}`, { method: 'PATCH', body: { is_default: true } })
      : api(`/branches/${branchId}/kitchen/stations/${station.id}/${kind}`, { method: 'POST' })))
    if (ok) { setConfirm(null); load.reload() }
  }

  return (
    <>
      <PageHeader title="Kitchen stations">
        <BranchSelect branches={branches} value={branchId} onChange={setBranch} />
        <Button onClick={() => setModal('new')}>New station</Button>
      </PageHeader>
      {branches.length === 1 && <p className="-mt-4 mb-4 text-sm text-slate-500">{branch?.name}</p>}
      <label className="mb-4 flex items-center gap-2 text-sm"><input type="checkbox" checked={showArchived} onChange={(e) => setShowArchived(e.target.checked)} /> Show archived</label>
      <Status loading={load.loading && !load.data} error={load.error} onRetry={load.reload} />
      {load.data && list.filter((s) => !s.archived_at).length === 1 && (
        <p className="mb-3 rounded-md bg-slate-100 p-3 text-sm text-slate-700">Add stations like Grill or Bar to split the work.</p>
      )}
      {!!list.length && (
        <div className="overflow-x-auto rounded-lg border border-slate-200 bg-white">
          <table className="w-full text-sm">
            <thead className="bg-slate-50 text-left text-slate-600">
              <tr><th className="p-3">Name</th><th className="p-3">Code</th><th className="p-3">Default</th><th className="p-3">Items</th><th className="p-3">Active tickets</th><th className="p-3">Order</th><th className="p-3 text-right">Actions</th></tr>
            </thead>
            <tbody className="divide-y divide-slate-100">
              {list.map((s) => (
                <tr key={s.id} className={s.archived_at ? 'text-slate-400' : ''}>
                  <td className="p-3 font-medium">{s.name}{s.archived_at && <span className="ml-2"><Badge tone="grey">Archived</Badge></span>}</td>
                  <td className="p-3 font-mono">{s.station_code}</td>
                  <td className="p-3">{s.is_default && <Badge tone="blue">Default</Badge>}</td>
                  <td className="p-3">{s.is_default ? s.item_count : <Link className="underline" to={`/admin/kitchen/routing?branch=${branchId}&station=${s.id}`}>{s.item_count}</Link>}</td>
                  <td className="p-3">{s.active_ticket_count}</td>
                  <td className="p-3">{s.sort_order}</td>
                  <td className="p-3">
                    <div className="flex justify-end gap-2">
                      {s.archived_at ? (
                        <Button variant="secondary" onClick={() => { clear(); setConfirm({ kind: 'restore', station: s }) }}>Restore</Button>
                      ) : (
                        <>
                          <Button variant="secondary" onClick={() => setModal(s)}>Edit</Button>
                          {!s.is_default && <Button variant="secondary" onClick={() => { clear(); setConfirm({ kind: 'default', station: s }) }}>Make default</Button>}
                          {s.is_default
                            ? <span className="px-2 py-1.5 text-xs text-slate-500" title="The default station gets every unrouted item. Make another station default first.">Can't archive</span>
                            : <Button variant="danger" onClick={() => { clear(); setConfirm({ kind: 'archive', station: s }) }}>Archive</Button>}
                        </>
                      )}
                    </div>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}

      {modal && <StationModal branchId={branchId} station={modal === 'new' ? null : modal} defaultName={defaultStation?.name ?? 'Kitchen'} onClose={() => setModal(null)} onSaved={() => { setModal(null); load.reload() }} />}
      {confirm && (
        <ConfirmModal busy={busy} error={error} onClose={() => setConfirm(null)} onConfirm={() => void doConfirm()} danger={confirm.kind === 'archive'}
          title={confirm.kind === 'archive' ? `Archive ${confirm.station.name}?` : confirm.kind === 'restore' ? `Restore ${confirm.station.name}?` : `Make ${confirm.station.name} the default?`}
          confirmLabel={confirm.kind === 'archive' ? 'Archive' : confirm.kind === 'restore' ? 'Restore' : 'Make default'}
          body={confirm.kind === 'archive'
            ? `Its ${confirm.station.item_count} items will go to ${defaultStation?.name ?? 'Kitchen'} (default) from the next send. Tickets already on screen stay.`
            : confirm.kind === 'restore' ? 'It will be available for routing again.'
            : `Unrouted items will go here instead of ${defaultStation?.name ?? 'Kitchen'}.`} />
      )}
    </>
  )
}

function StationModal({ branchId, station, defaultName, onClose, onSaved }: { branchId: string; station: KitchenStation | null; defaultName: string; onClose: () => void; onSaved: () => void }) {
  const [name, setName] = useState(station?.name ?? '')
  const [code, setCode] = useState(station?.station_code ?? '')
  const [sort, setSort] = useState(String(station?.sort_order ?? 0))
  const [makeDefault, setMakeDefault] = useState(station?.is_default ?? false)
  const { busy, error, fields, run } = useSubmit()
  const submit = async (e: FormEvent) => {
    e.preventDefault()
    const body = { name: name.trim(), station_code: code.trim(), sort_order: Number(sort) || 0, is_default: makeDefault }
    if (await run(() => api(station ? `/branches/${branchId}/kitchen/stations/${station.id}` : `/branches/${branchId}/kitchen/stations`, { method: station ? 'PATCH' : 'POST', body }))) onSaved()
  }
  return (
    <Modal title={station ? `Edit ${station.name}` : 'New station'} onClose={onClose}>
      <form className="space-y-3" onSubmit={submit}>
        <FormError error={Object.keys(fields).length ? null : error} />
        <Field label="Name" error={fieldMessage('name', fields.name)}><Input required maxLength={60} value={name} onChange={(e) => setName(e.target.value)} autoFocus /></Field>
        <Field label="Code" error={fieldMessage('station_code', fields.station_code)}>
          <Input required maxLength={20} value={code} onChange={(e) => setCode(e.target.value.toUpperCase().replace(/[^A-Z0-9_-]/g, ''))} placeholder="GRILL" />
        </Field>
        <Field label="Sort order" error={fields.sort_order}><Input type="number" min={0} max={9999} value={sort} onChange={(e) => setSort(e.target.value)} /></Field>
        {!station?.is_default && <Toggle checked={makeDefault} onChange={setMakeDefault} label={`Make default (instead of ${defaultName})`} />}
        <div className="flex justify-end gap-2 pt-2">
          <Button variant="secondary" onClick={onClose}>Cancel</Button>
          <Button type="submit" disabled={busy || !name.trim() || !code.trim()}>{busy ? 'Saving…' : 'Save'}</Button>
        </div>
      </form>
    </Modal>
  )
}
