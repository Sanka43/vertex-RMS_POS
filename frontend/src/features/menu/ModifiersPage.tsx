import { useCallback, useState, type FormEvent } from 'react'
import { Link } from 'react-router-dom'
import { api, apiPage } from '../../shared/api'
import { useLoad, useSubmit } from '../../shared/hooks'
import type { ModifierGroup, ModifierOption } from '../../shared/types'
import { Badge, Button, ConfirmModal, Field, FormError, Input, Modal, MoneyInput, PageHeader, Pagination, Status, Toggle } from '../../shared/ui'
import ReadOnlyNote from './ReadOnlyNote'
import { MENU_BUSINESS_KEY, markMenuForbidden, optionPrice, ruleText, useMenuBusinesses, useMenuForbidden } from './menuShared'

export default function ModifiersPage() {
  const { options, canBusiness } = useMenuBusinesses()
  const chosen = sessionStorage.getItem(MENU_BUSINESS_KEY) ?? ''
  const businessId = options.some((o) => o.id === chosen) ? chosen : options[0]?.id ?? ''
  const forbidden = useMenuForbidden()
  const canManage = !!businessId && canBusiness('menu.manage', businessId) && !forbidden
  const [showArchived, setShowArchived] = useState(false)
  const [page, setPage] = useState(1)
  const [editing, setEditing] = useState<string | 'new' | null>(null)
  const restoreSubmit = useSubmit(markMenuForbidden)
  const archivedFlag = canManage && showArchived ? 1 : undefined
  const groups = useLoad(useCallback(
    () => (businessId ? apiPage<ModifierGroup>('/modifier-groups', { query: { business_id: businessId, include_archived: archivedFlag, page } }) : Promise.resolve(null)),
    [businessId, archivedFlag, page],
  ))

  const restore = async (g: ModifierGroup) => {
    if (await restoreSubmit.run(() => api(`/modifier-groups/${g.id}/restore`, { method: 'POST' }))) groups.reload()
  }

  return (
    <>
      <Link to="/admin/menu" className="mb-2 inline-block text-sm underline">← Menu</Link>
      <PageHeader title="Modifier groups">
        {canManage && <Button onClick={() => setEditing('new')}>Add group</Button>}
      </PageHeader>
      {!canManage && <ReadOnlyNote />}
      {canManage && (
      <label className="mb-3 flex items-center gap-2 text-sm">
        <input type="checkbox" checked={showArchived} onChange={(e) => { setShowArchived(e.target.checked); setPage(1) }} /> Show archived
      </label>
      )}
      <FormError error={restoreSubmit.error} />
      <Status loading={groups.loading && !groups.data} error={groups.error} empty={groups.data?.items.length === 0} onRetry={groups.reload} />
      {!!groups.data?.items.length && (
        <div className="overflow-x-auto rounded-lg border border-slate-200 bg-white">
          <table className="w-full text-left text-sm">
            <thead className="bg-slate-50 text-slate-600">
              <tr><th className="p-3">Name</th><th className="p-3">Rule</th><th className="p-3">Options</th><th className="p-3">Used by</th><th className="p-3">Status</th><th className="p-3"><span className="sr-only">Actions</span></th></tr>
            </thead>
            <tbody>
              {groups.data.items.map((g) => (
                <tr key={g.id} className={`border-t border-slate-100 ${g.archived_at ? 'text-slate-400' : ''}`}>
                  <td className="p-3 font-medium">{g.name}</td>
                  <td className="p-3">{ruleText(g)}</td>
                  <td className="p-3">{g.options.filter((o) => o.is_active).length}</td>
                  <td className="p-3">{g.item_count ?? 0} {g.item_count === 1 ? 'item' : 'items'}</td>
                  <td className="p-3"><Badge tone={g.archived_at ? 'grey' : 'green'}>{g.archived_at ? 'Archived' : 'Active'}</Badge></td>
                  <td className="p-3 text-right">
                    {g.archived_at
                      ? canManage && <Button variant="secondary" disabled={restoreSubmit.busy} onClick={() => void restore(g)}>Restore</Button>
                      : <Button variant="secondary" onClick={() => setEditing(g.id)}>{canManage ? 'Edit' : 'View'}</Button>}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
      {groups.data && <Pagination page={page} total={groups.data.meta.total} perPage={groups.data.meta.per_page} onPage={setPage} />}
      {editing && (
        <GroupModal businessId={businessId} groupId={editing === 'new' ? null : editing} canManage={canManage}
          onClose={() => setEditing(null)} onSaved={() => { setEditing(null); groups.reload() }} />
      )}
    </>
  )
}

type OptionRow = { id?: string; name: string; price_delta: string; sort_order: string; is_active: boolean }
const toRow = (o: ModifierOption): OptionRow => ({ id: o.id, name: o.name, price_delta: o.price_delta, sort_order: String(o.sort_order), is_active: o.is_active })
const optionBody = (r: OptionRow) => ({ name: r.name, price_delta: r.price_delta || '0', sort_order: Number(r.sort_order), is_active: r.is_active })

function GroupModal({ businessId, groupId, canManage, onClose, onSaved }: { businessId: string; groupId: string | null; canManage: boolean; onClose: () => void; onSaved: () => void }) {
  const group = useLoad(useCallback(() => (groupId ? api<ModifierGroup>(`/modifier-groups/${groupId}`) : Promise.resolve(null)), [groupId]))
  const title = groupId ? (group.data ? `${canManage ? 'Edit' : 'View'} ${group.data.name}` : 'Modifier group') : 'Add group'
  return (
    <Modal title={title} onClose={onClose} wide>
      {groupId && !group.data
        ? <Status loading={group.loading} error={group.error} onRetry={group.reload} />
        : <GroupForm key={group.data?.id ?? 'new'} businessId={businessId} group={group.data} canManage={canManage} onClose={onClose} onSaved={onSaved} reload={group.reload} />}
    </Modal>
  )
}

function GroupForm({ businessId, group, canManage, onClose, onSaved, reload }: { businessId: string; group: ModifierGroup | null; canManage: boolean; onClose: () => void; onSaved: () => void; reload: () => void }) {
  const [form, setForm] = useState({ name: group?.name ?? '', min_select: String(group?.min_select ?? 0), max_select: String(group?.max_select ?? 1) })
  const [rows, setRows] = useState<OptionRow[]>(() => group?.options.map(toRow) ?? [{ name: '', price_delta: '0.00', sort_order: '0', is_active: true }])
  const [confirming, setConfirming] = useState(false)
  const { busy, error, fields, code, run, setError } = useSubmit(markMenuForbidden)
  const archiveSubmit = useSubmit(markMenuForbidden)
  const ro = !canManage
  const min = Number(form.min_select)
  const max = Number(form.max_select)
  const activeCount = rows.filter((r) => r.is_active && r.name.trim()).length
  const shownError = code === 'max_select_exceeds_options'
    ? `Max choices (${max}) is more than the number of active options (${activeCount}). Lower max choices or add options.`
    : error

  const submit = async (e: FormEvent) => {
    e.preventDefault()
    const head = { name: form.name, min_select: min, max_select: max }
    if (!group) {
      if (await run(() => api('/modifier-groups', { method: 'POST', body: { ...head, business_id: businessId, options: rows.filter((r) => r.name.trim()).map(optionBody) } }))) onSaved()
      return
    }
    // Group first, then new options, then changed ones; stop at the first error.
    const original = new Map(group.options.map((o) => [o.id, toRow(o)]))
    const changed = rows.filter((r) => r.id && JSON.stringify(r) !== JSON.stringify(original.get(r.id)))
    const added = rows.filter((r) => !r.id && r.name.trim())
    const ok = await run(async () => {
      await api(`/modifier-groups/${group.id}`, { method: 'PATCH', body: head })
      for (const r of added) await api(`/modifier-groups/${group.id}/options`, { method: 'POST', body: optionBody(r) })
      for (const r of changed) await api(`/modifier-groups/${group.id}/options/${r.id}`, { method: 'PATCH', body: optionBody(r) })
    })
    if (ok) onSaved()
    else if (added.length || changed.length) { setError((m) => `${m ?? ''} Rows saved before the error stay saved.`.trim()); reload() }
  }

  const archive = async () => {
    if (group && await archiveSubmit.run(() => api(`/modifier-groups/${group.id}/archive`, { method: 'POST' }))) onSaved()
  }
  const setRow = (i: number, patch: Partial<OptionRow>) => setRows(rows.map((r, j) => (j === i ? { ...r, ...patch } : r)))

  if (ro && group) {
    return (
      <div className="space-y-3 text-sm">
        <p><span className="text-slate-500">Rule:</span> {ruleText(group)}</p>
        <ul className="divide-y divide-slate-100 rounded-md border border-slate-200">
          {group.options.map((o) => <li key={o.id} className={`flex justify-between p-2 ${o.is_active ? '' : 'text-slate-400'}`}><span>{o.name} {!o.is_active && <Badge tone="grey">Off</Badge>}</span><span className="tabular-nums">{optionPrice(o.price_delta)}</span></li>)}
        </ul>
        <div className="flex justify-end"><Button variant="secondary" onClick={onClose}>Close</Button></div>
      </div>
    )
  }

  return (
    <form onSubmit={submit} className="space-y-3">
      <FormError error={shownError} />
      <Field label="Name" error={fields.name}><Input value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} required maxLength={100} /></Field>
      <div className="grid grid-cols-2 gap-3">
        <Field label="Min choices" error={fields.min_select}><Input type="number" min={0} max={20} value={form.min_select} onChange={(e) => setForm({ ...form, min_select: e.target.value })} required /></Field>
        <Field label="Max choices" error={fields.max_select}><Input type="number" min={1} max={20} value={form.max_select} onChange={(e) => setForm({ ...form, max_select: e.target.value })} required /></Field>
      </div>
      {Number.isFinite(min) && Number.isFinite(max) && max >= 1 && <p className="text-xs text-slate-500">{max < min ? 'Max choices must be at least min choices.' : ruleText({ min_select: min, max_select: max })}</p>}
      <fieldset>
        <legend className="mb-1 text-sm font-medium text-slate-700">Options</legend>
        <div className="space-y-2">
          {rows.map((r, i) => (
            <div key={r.id ?? `new-${i}`} className="grid grid-cols-[1fr_8rem_4.5rem_auto] items-start gap-2">
              <div><Input aria-label="Option name" value={r.name} onChange={(e) => setRow(i, { name: e.target.value })} maxLength={100} placeholder="e.g. Extra cheese" />{fields[`options.${i}.name`] && <span className="text-xs text-red-700">{fields[`options.${i}.name`][0]}</span>}</div>
              <div><MoneyInput aria-label="Extra price" value={r.price_delta} onChange={(e) => setRow(i, { price_delta: e.target.value })} invalid={!!fields[`options.${i}.price_delta`] || !!fields.price_delta} /></div>
              <Input aria-label="Sort order" type="number" min={0} max={9999} value={r.sort_order} onChange={(e) => setRow(i, { sort_order: e.target.value })} />
              <div className="pt-2">
                {r.id ? <Toggle label={`Active: ${r.name}`} srOnlyLabel checked={r.is_active} onChange={(on) => setRow(i, { is_active: on })} />
                  : <button type="button" aria-label="Remove option" className="text-slate-500 hover:text-slate-900" onClick={() => setRows(rows.filter((_, j) => j !== i))}>✕</button>}
              </div>
            </div>
          ))}
        </div>
        <Button variant="secondary" className="mt-2" onClick={() => setRows([...rows, { name: '', price_delta: '0.00', sort_order: String(rows.length), is_active: true }])}>Add option</Button>
        <p className="mt-1 text-xs text-slate-500">Rs 0.00 means the option is free. Existing options are turned off, not deleted.</p>
      </fieldset>
      <div className="flex flex-wrap justify-between gap-2 pt-2">
        <div>{group && <Button variant="danger" onClick={() => { archiveSubmit.clear(); setConfirming(true) }}>Archive</Button>}</div>
        <div className="flex gap-2">
          <Button variant="secondary" onClick={onClose}>Cancel</Button>
          <Button type="submit" disabled={busy}>{busy ? 'Saving…' : 'Save'}</Button>
        </div>
      </div>
      {confirming && group && (
        <ConfirmModal title={`Archive ${group.name}`} danger confirmLabel="Archive" busy={archiveSubmit.busy} error={archiveSubmit.error}
          body={`Archive ${group.name}? It is removed from items that use it until restored.`} onConfirm={() => void archive()} onClose={() => setConfirming(false)} />
      )}
    </form>
  )
}
