import { useCallback, useState, type FormEvent } from 'react'
import { api, apiPage } from '../../shared/api'
import { useAuth } from '../../shared/use-auth'
import { formatRs } from '../../shared/format'
import { useLoad, useSubmit } from '../../shared/hooks'
import type { MenuCategory, MenuItem, Promotion } from '../../shared/types'
import { Badge, Button, ConfirmModal, Field, FormError, Input, Modal, PageHeader, Select, Status, Toggle } from '../../shared/ui'
import { MENU_BUSINESS_KEY, useMenuBusinesses } from '../menu/menuShared'

/** M10c c3 (docs/m10c-spec.md §c3): promotions, item/category targets, date + weekday + time window. */
const WEEKDAYS = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'] as const

function promoValueText(p: Pick<Promotion, 'type' | 'value'>) {
  return p.type === 'percent' ? `${Number(p.value)}% off` : `${formatRs(p.value)} off each`
}

function promoWhenText(p: Promotion) {
  const parts: string[] = []
  if (p.starts_at || p.ends_at) parts.push(`${p.starts_at ?? '…'} to ${p.ends_at ?? '…'}`)
  if (p.weekdays?.length && p.weekdays.length < 7) parts.push(p.weekdays.map((d) => WEEKDAYS[d - 1]).join(', '))
  if (p.time_from && p.time_to) parts.push(`${p.time_from.slice(0, 5)}–${p.time_to.slice(0, 5)}`)
  return parts.join(' · ') || 'Always'
}

export default function PromotionsPage() {
  const { me, can } = useAuth()
  const { options } = useMenuBusinesses()
  const chosen = sessionStorage.getItem(MENU_BUSINESS_KEY) ?? ''
  const businessId = options.some((o) => o.id === chosen) ? chosen : options[0]?.id ?? ''
  const canManage = can('menu.manage')
  const list = useLoad(useCallback(() => businessId ? apiPage<Promotion>('/promotions', { query: { business_id: businessId, per_page: 50 } }).then((r) => r.items) : Promise.resolve([] as Promotion[]), [businessId]))
  const names = useLoad(useCallback(() => businessId ? Promise.all([
    apiPage<MenuCategory>('/menu-categories', { query: { business_id: businessId, per_page: 100 } }),
    apiPage<MenuItem>('/menu-items', { query: { business_id: businessId, per_page: 100 } }),
  ]).then(([c, i]) => new Map([...c.items.map((x) => [x.id, `${x.name} (category)`] as const), ...i.items.map((x) => [x.id, x.name] as const)])) : Promise.resolve(new Map<string, string>()), [businessId]))
  const [editing, setEditing] = useState<Promotion | 'new' | null>(null)
  const [deleting, setDeleting] = useState<Promotion | null>(null)
  const toggle = useSubmit()
  const del = useSubmit()
  const branches = me?.branches ?? []

  return (
    <>
      <PageHeader title="Promotions">
        {canManage && <Button onClick={() => setEditing('new')}>Add promotion</Button>}
      </PageHeader>
      <p className="mb-4 max-w-2xl text-sm text-slate-600">The till applies the best single promotion to each item when it is added. Changing a promotion doesn’t change items already on orders.</p>
      <FormError error={toggle.error} />
      <Status loading={list.loading} error={list.error} empty={list.data?.length === 0} onRetry={list.reload} />
      {!!list.data?.length && (
        <div className="overflow-x-auto rounded-lg border border-slate-200 bg-white">
          <table className="w-full text-left text-sm">
            <thead className="bg-slate-50 text-slate-600">
              <tr><th className="p-3">Name</th><th className="p-3">Discount</th><th className="p-3">Applies to</th><th className="p-3">When</th><th className="p-3">Branch</th><th className="p-3">Active</th><th className="p-3"><span className="sr-only">Actions</span></th></tr>
            </thead>
            <tbody>
              {list.data.map((p) => (
                <tr key={p.id} className="border-t border-slate-100">
                  <td className="p-3 font-medium">{p.name}</td>
                  <td className="p-3 tabular-nums">{promoValueText(p)}</td>
                  <td className="p-3">{targetText(p, names.data)}</td>
                  <td className="p-3">{promoWhenText(p)}</td>
                  <td className="p-3">{p.branch_id ? branches.find((b) => b.id === p.branch_id)?.name ?? 'One branch' : 'All branches'}</td>
                  <td className="p-3">
                    {canManage
                      ? <Toggle srOnlyLabel label={`Active: ${p.name}`} checked={p.active} disabled={toggle.busy}
                          onChange={(v) => void toggle.run(() => api(`/promotions/${p.id}`, { method: 'PATCH', body: { active: v } })).then((ok) => ok && list.reload())} />
                      : <Badge tone={p.active ? 'green' : 'grey'}>{p.active ? 'Active' : 'Off'}</Badge>}
                  </td>
                  <td className="p-3 text-right whitespace-nowrap">
                    {canManage && <>
                      <Button variant="secondary" onClick={() => setEditing(p)}>Edit</Button>{' '}
                      <Button variant="secondary" aria-label={`Delete ${p.name}`} onClick={() => setDeleting(p)}>Delete</Button>
                    </>}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
      {editing && <PromotionForm businessId={businessId} promo={editing === 'new' ? null : editing} onClose={() => setEditing(null)} onSaved={() => { setEditing(null); list.reload() }} />}
      {deleting && (
        <ConfirmModal title="Delete promotion" confirmLabel="Delete" danger busy={del.busy} error={del.error}
          body={`Delete “${deleting.name}”? Items already on orders keep their discount.`}
          onClose={() => setDeleting(null)}
          onConfirm={async () => { if (await del.run(() => api(`/promotions/${deleting.id}`, { method: 'DELETE' }))) { setDeleting(null); list.reload() } }} />
      )}
    </>
  )
}

function targetText(p: Promotion, lookup: Map<string, string> | null | undefined) {
  const names = [...p.category_ids, ...p.item_ids].map((id) => lookup?.get(id) ?? '…')
  if (!names.length) return '—'
  return names.length > 3 ? `${names.slice(0, 3).join(', ')} +${names.length - 3}` : names.join(', ')
}

function PromotionForm({ businessId, promo, onClose, onSaved }: { businessId: string; promo: Promotion | null; onClose: () => void; onSaved: () => void }) {
  const { me } = useAuth()
  const branches = me?.branches ?? []
  const cats = useLoad(useCallback(() => apiPage<MenuCategory>('/menu-categories', { query: { business_id: businessId, per_page: 100 } }).then((r) => r.items), [businessId]))
  const items = useLoad(useCallback(() => apiPage<MenuItem>('/menu-items', { query: { business_id: businessId, per_page: 100 } }).then((r) => r.items), [businessId]))
  const [form, setForm] = useState({
    name: promo?.name ?? '',
    type: promo?.type ?? 'percent',
    value: promo ? String(Number(promo.value)) : '',
    branch_id: promo?.branch_id ?? '',
    starts_at: promo?.starts_at ?? '',
    ends_at: promo?.ends_at ?? '',
    weekdays: promo?.weekdays ?? [],
    time_from: promo?.time_from?.slice(0, 5) ?? '',
    time_to: promo?.time_to?.slice(0, 5) ?? '',
    active: promo?.active ?? true,
    item_ids: promo?.item_ids ?? [],
    category_ids: promo?.category_ids ?? [],
  })
  const [search, setSearch] = useState('')
  const [localError, setLocalError] = useState<string | null>(null)
  const { busy, error, fields, run } = useSubmit()
  const set = <K extends keyof typeof form>(k: K, v: (typeof form)[K]) => setForm((f) => ({ ...f, [k]: v }))
  const flip = (k: 'item_ids' | 'category_ids' | 'weekdays', id: string | number) =>
    setForm((f) => ({ ...f, [k]: (f[k] as (string | number)[]).includes(id) ? (f[k] as (string | number)[]).filter((x) => x !== id) : [...(f[k] as (string | number)[]), id] }))

  const submit = async (e: FormEvent) => {
    e.preventDefault(); setLocalError(null)
    if (!form.item_ids.length && !form.category_ids.length) return setLocalError('Pick at least one item or category.')
    if (!!form.time_from !== !!form.time_to) return setLocalError('Set both the start and end time, or neither.')
    const body = {
      name: form.name.trim(), type: form.type, value: form.value, active: form.active,
      branch_id: form.branch_id || null, starts_at: form.starts_at || null, ends_at: form.ends_at || null,
      weekdays: form.weekdays.length ? [...form.weekdays].sort() : null,
      time_from: form.time_from || null, time_to: form.time_to || null,
      item_ids: form.item_ids, category_ids: form.category_ids,
      ...(promo ? {} : { business_id: businessId }),
    }
    if (await run(() => api(promo ? `/promotions/${promo.id}` : '/promotions', { method: promo ? 'PATCH' : 'POST', body }))) onSaved()
  }

  const shown = (items.data ?? []).filter((i) => !i.archived_at && (!search || i.name.toLowerCase().includes(search.toLowerCase())))
  const pastMidnight = form.time_from && form.time_to && form.time_to < form.time_from

  return (
    <Modal title={promo ? 'Edit promotion' : 'Add promotion'} onClose={onClose} wide>
      <form onSubmit={submit} className="grid gap-4">
        <Field label="Name" error={fields.name}><Input value={form.name} maxLength={80} required onChange={(e) => set('name', e.target.value)} placeholder="Happy hour drinks" /></Field>
        <div className="grid gap-4 sm:grid-cols-2">
          <Field label="Discount type" error={fields.type}>
            <Select value={form.type} onChange={(e) => set('type', e.target.value as 'percent' | 'fixed')}>
              <option value="percent">Percent off</option>
              <option value="fixed">Rupees off each item</option>
            </Select>
          </Field>
          <Field label={form.type === 'percent' ? 'Percent' : 'Amount (Rs)'} error={fields.value}>
            <Input inputMode="decimal" required value={form.value} onChange={(e) => set('value', e.target.value)} placeholder={form.type === 'percent' ? '10' : '50.00'} />
          </Field>
        </div>
        {form.type === 'fixed' && <p className="-mt-2 text-xs text-slate-500">Never more than the item’s price: an item can’t go below Rs 0.</p>}

        <fieldset className="grid gap-2">
          <legend className="mb-1 text-sm font-medium">Applies to</legend>
          <Status loading={cats.loading || items.loading} error={cats.error ?? items.error} onRetry={() => { cats.reload(); items.reload() }} />
          {cats.data && (
            <div className="flex flex-wrap gap-2" aria-label="Categories">
              {cats.data.filter((c) => !c.archived_at).map((c) => (
                <label key={c.id} className={`cursor-pointer rounded-full border px-3 py-1 text-sm ${form.category_ids.includes(c.id) ? 'border-slate-900 bg-slate-900 text-white' : 'border-slate-300'}`}>
                  <input type="checkbox" className="sr-only" checked={form.category_ids.includes(c.id)} onChange={() => flip('category_ids', c.id)} />
                  {c.name} (all items)
                </label>
              ))}
            </div>
          )}
          {items.data && (
            <>
              <Input aria-label="Search items" placeholder="Search items" value={search} onChange={(e) => setSearch(e.target.value)} />
              <ul className="max-h-48 overflow-y-auto rounded-md border border-slate-200 text-sm" aria-label="Items">
                {shown.map((i) => (
                  <li key={i.id}><label className="flex cursor-pointer items-center gap-2 px-3 py-1.5 hover:bg-slate-50">
                    <input type="checkbox" checked={form.item_ids.includes(i.id)} onChange={() => flip('item_ids', i.id)} />
                    <span>{i.name}</span><span className="text-xs text-slate-500">{i.category_name}</span>
                  </label></li>
                ))}
                {!shown.length && <li className="px-3 py-2 text-slate-500">No items match.</li>}
              </ul>
            </>
          )}
          {(fields.item_ids || fields.category_ids) && <p className="text-sm text-red-700">{(fields.item_ids ?? fields.category_ids)?.[0]}</p>}
        </fieldset>

        <Field label="Branch" error={fields.branch_id}>
          <Select value={form.branch_id} onChange={(e) => set('branch_id', e.target.value)}>
            <option value="">All branches</option>
            {branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
          </Select>
        </Field>
        <div className="grid gap-4 sm:grid-cols-2">
          <Field label="Starts (optional)" error={fields.starts_at}><Input type="date" value={form.starts_at} onChange={(e) => set('starts_at', e.target.value)} /></Field>
          <Field label="Ends (optional)" error={fields.ends_at}><Input type="date" value={form.ends_at} min={form.starts_at || undefined} onChange={(e) => set('ends_at', e.target.value)} /></Field>
        </div>
        <fieldset>
          <legend className="mb-1 text-sm font-medium">Days (none picked = every day)</legend>
          <div className="flex flex-wrap gap-1">
            {WEEKDAYS.map((d, i) => (
              <label key={d} className={`cursor-pointer rounded border px-3 py-1.5 text-sm ${form.weekdays.includes(i + 1) ? 'border-slate-900 bg-slate-900 text-white' : 'border-slate-300'}`}>
                <input type="checkbox" className="sr-only" checked={form.weekdays.includes(i + 1)} onChange={() => flip('weekdays', i + 1)} />{d}
              </label>
            ))}
          </div>
          {fields.weekdays && <p className="mt-1 text-sm text-red-700">{fields.weekdays[0]}</p>}
        </fieldset>
        <div className="grid gap-4 sm:grid-cols-2">
          <Field label="From time (optional)" error={fields.time_from}><Input type="time" value={form.time_from} onChange={(e) => set('time_from', e.target.value)} /></Field>
          <Field label="To time (optional)" error={fields.time_to}><Input type="time" value={form.time_to} onChange={(e) => set('time_to', e.target.value)} /></Field>
        </div>
        <p className="-mt-2 text-xs text-slate-500">{pastMidnight ? 'Runs past midnight into the next day. ' : ''}Times are Sri Lanka time.</p>
        <Toggle label="Active" checked={form.active} onChange={(v) => set('active', v)} />
        <FormError error={localError ?? error} />
        <div className="flex justify-end gap-2">
          <Button type="button" variant="secondary" onClick={onClose}>Cancel</Button>
          <Button type="submit" disabled={busy}>{busy ? 'Saving…' : 'Save'}</Button>
        </div>
      </form>
    </Modal>
  )
}
