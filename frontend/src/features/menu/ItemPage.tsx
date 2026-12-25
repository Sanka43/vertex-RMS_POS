import { useCallback, useRef, useState, type ChangeEvent, type FormEvent } from 'react'
import { Link, useNavigate, useParams, useSearchParams } from 'react-router-dom'
import { ApiError, api, apiPage } from '../../shared/api'
import { formatRs } from '../../shared/format'
import { useLoad, useSubmit } from '../../shared/hooks'
import type { ItemType, MenuChannel, ItemVariant, MenuCategory, MenuItem, ModifierGroup } from '../../shared/types'
import { Badge, Button, Card, ConfirmModal, Field, FormError, Input, MoneyInput, PageHeader, Select, Status, Textarea, Toggle } from '../../shared/ui'
import ReadOnlyNote from './ReadOnlyNote'
import ScheduleEditor from './ScheduleEditor'
import ComboEditor from './ComboEditor'
import StockUsagePanel from '../inventory/StockUsagePanel'
import RecipePanel from '../inventory/RecipePanel'
import { MENU_BUSINESS_KEY, markMenuForbidden, ruleText, useMenuBusinesses, useMenuForbidden } from './menuShared'

type Details = { name: string; category_id: string; sku: string; description: string; item_type: ItemType; is_kitchen_item: boolean; sort_order: string; prep_minutes: string }

const toDetails = (item?: MenuItem, categoryId = ''): Details => ({
  name: item?.name ?? '',
  category_id: item?.category_id ?? categoryId,
  sku: item?.sku ?? '',
  description: item?.description ?? '',
  item_type: item?.item_type ?? 'food',
  is_kitchen_item: item?.is_kitchen_item ?? true,
  sort_order: String(item?.sort_order ?? 0),
  prep_minutes: item?.prep_minutes ? String(item.prep_minutes) : '',
})

const detailsBody = (d: Details) => ({ ...d, sku: d.sku || null, description: d.description || null, sort_order: Number(d.sort_order), prep_minutes: d.prep_minutes ? Number(d.prep_minutes) : null })

export default function ItemPage() {
  const { itemId = 'new' } = useParams()
  const isNew = itemId === 'new'
  const item = useLoad(useCallback(() => (isNew ? Promise.resolve(null) : api<MenuItem>(`/menu-items/${itemId}`)), [isNew, itemId]))
  const { options } = useMenuBusinesses()
  const chosen = sessionStorage.getItem(MENU_BUSINESS_KEY) ?? ''
  const businessId = item.data?.business_id ?? (options.some((o) => o.id === chosen) ? chosen : options[0]?.id ?? '')

  const back = <Link to="/admin/menu" className="mb-2 inline-block text-sm underline">← Menu</Link>

  if (!isNew && item.error) {
    const notFound = item.error.toLowerCase().includes('not found')
    return <>{back}{notFound ? <p className="text-slate-600">This item was not found. <Link className="underline" to="/admin/menu">Back to Menu</Link></p> : <Status loading={false} error={item.error} onRetry={item.reload} />}</>
  }
  if (!isNew && !item.data) return <>{back}<Status loading error={null} /></>
  if (!businessId) return <>{back}<Status loading={false} error={null} empty /></>

  return (
    <>
      {back}
      {isNew ? <NewItem businessId={businessId} /> : <ExistingItem key={item.data!.id} item={item.data!} reload={item.reload} />}
    </>
  )
}

function useCategories(businessId: string) {
  return useLoad(useCallback(() => apiPage<MenuCategory>('/menu-categories', { query: { business_id: businessId } }).then((r) => r.items), [businessId]))
}

function useGroups(businessId: string) {
  return useLoad(useCallback(() => apiPage<ModifierGroup>('/modifier-groups', { query: { business_id: businessId } }).then((r) => r.items), [businessId]))
}

function useCanEdit(businessId: string) {
  const { canBusiness } = useMenuBusinesses()
  const forbidden = useMenuForbidden()
  return canBusiness('menu.manage', businessId) && !forbidden
}

function DetailsFields({ value, onChange, categories, fields, readOnly }: { value: Details; onChange: (d: Details) => void; categories: MenuCategory[]; fields: Record<string, string[]>; readOnly: boolean }) {
  if (readOnly) {
    const rows: [string, string][] = [
      ['Category', categories.find((c) => c.id === value.category_id)?.name ?? '—'],
      ['SKU', value.sku || '—'],
      ['Description', value.description || '—'],
      ['Type', { food: 'Food', beverage: 'Beverage', other: 'Other' }[value.item_type]],
      ['Sent to kitchen', value.is_kitchen_item ? 'Yes' : 'No'],
      ['Sort order', value.sort_order],
      ['Prep time', value.prep_minutes ? `${value.prep_minutes} min` : '—'],
    ]
    return <dl className="grid gap-x-6 gap-y-2 text-sm sm:grid-cols-[10rem_1fr]">{rows.map(([k, v]) => <div key={k} className="contents"><dt className="text-slate-500">{k}</dt><dd>{v}</dd></div>)}</dl>
  }
  const set = <K extends keyof Details>(key: K, v: Details[K]) => onChange({ ...value, [key]: v })
  return (
    <div className="grid gap-3 sm:grid-cols-2">
      <Field label="Name" error={fields.name}><Input value={value.name} onChange={(e) => set('name', e.target.value)} required maxLength={150} /></Field>
      <Field label="Category" error={fields.category_id}>
        <Select value={value.category_id} onChange={(e) => set('category_id', e.target.value)} required>
          <option value="" disabled>Choose a category</option>
          {categories.filter((c) => !c.archived_at || c.id === value.category_id).map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
        </Select>
      </Field>
      <Field label="SKU (optional)" error={fields.sku}><Input value={value.sku} onChange={(e) => set('sku', e.target.value)} maxLength={40} pattern="[A-Za-z0-9_\-]+" title="Letters, numbers, dashes and underscores" /></Field>
      <Field label="Type" error={fields.item_type}>
        <Select value={value.item_type} onChange={(e) => set('item_type', e.target.value as ItemType)}>
          <option value="food">Food</option><option value="beverage">Beverage</option><option value="other">Other</option>
        </Select>
      </Field>
      <div className="sm:col-span-2"><Field label="Description" error={fields.description}><Textarea value={value.description} onChange={(e) => set('description', e.target.value)} maxLength={1000} /></Field></div>
      <Field label="Sort order" error={fields.sort_order}><Input type="number" min={0} max={9999} value={value.sort_order} onChange={(e) => set('sort_order', e.target.value)} /></Field>
      <Field label="Prep time, minutes (optional)" error={fields.prep_minutes}><Input type="number" min={1} max={240} value={value.prep_minutes} onChange={(e) => set('prep_minutes', e.target.value)} placeholder="Branch late time" /></Field>
      <div className="flex items-end pb-2"><Toggle label="Sent to kitchen" checked={value.is_kitchen_item} onChange={(v) => set('is_kitchen_item', v)} /></div>
    </div>
  )
}

/** Ordered list of linked modifier groups with add / move / remove. */
function GroupPicker({ linked, setLinked, groups, readOnly }: { linked: string[]; setLinked: (ids: string[]) => void; groups: ModifierGroup[]; readOnly: boolean }) {
  const byId = new Map(groups.map((g) => [g.id, g]))
  const available = groups.filter((g) => !g.archived_at && !linked.includes(g.id))
  const move = (i: number, d: number) => {
    const next = [...linked]
    ;[next[i], next[i + d]] = [next[i + d], next[i]]
    setLinked(next)
  }
  return (
    <>
      {!linked.length && <p className="text-sm text-slate-500">No modifier groups. Add one for choices like spice level or extras.</p>}
      <ol className="space-y-2">
        {linked.map((id, i) => {
          const g = byId.get(id)
          return (
            <li key={id} className="flex flex-wrap items-center gap-2 rounded-md border border-slate-200 p-2 text-sm">
              <span className="font-medium">{g?.name ?? 'Unknown group'}</span>
              {g && <span className="text-slate-500">{ruleText(g)}</span>}
              {!readOnly && (
                <span className="ml-auto flex gap-1">
                  <Button variant="secondary" aria-label="Move up" disabled={i === 0} onClick={() => move(i, -1)}>↑</Button>
                  <Button variant="secondary" aria-label="Move down" disabled={i === linked.length - 1} onClick={() => move(i, 1)}>↓</Button>
                  <Button variant="secondary" onClick={() => setLinked(linked.filter((x) => x !== id))}>Remove</Button>
                </span>
              )}
            </li>
          )
        })}
      </ol>
      {!readOnly && !!available.length && (
        <div className="mt-3 max-w-xs">
          <Select aria-label="Add group" value="" onChange={(e) => e.target.value && setLinked([...linked, e.target.value])}>
            <option value="">Add group…</option>
            {available.map((g) => <option key={g.id} value={g.id}>{g.name}</option>)}
          </Select>
        </div>
      )}
    </>
  )
}

function NewItem({ businessId }: { businessId: string }) {
  const navigate = useNavigate()
  const [params] = useSearchParams()
  const categories = useCategories(businessId)
  const groups = useGroups(businessId)
  const canEdit = useCanEdit(businessId)
  const [details, setDetails] = useState(() => toDetails(undefined, params.get('category') ?? ''))
  const [variants, setVariants] = useState([{ name: 'Regular', base_price: '', sort_order: '0' }])
  const [linked, setLinked] = useState<string[]>([])
  const { busy, error, fields, run } = useSubmit(markMenuForbidden)

  if (!canEdit) return <><PageHeader title="New item" /><ReadOnlyNote /></>

  const submit = async (e: FormEvent) => {
    e.preventDefault()
    let id = ''
    const ok = await run(async () => {
      const created = await api<MenuItem>('/menu-items', {
        method: 'POST',
        body: { ...detailsBody(details), business_id: businessId, variants: variants.map((v) => ({ ...v, sort_order: Number(v.sort_order) })), modifier_group_ids: linked },
      })
      id = created.id
    })
    if (ok) navigate(`/admin/menu/items/${id}`, { replace: true })
  }

  const setVariant = (i: number, patch: Partial<(typeof variants)[number]>) => setVariants(variants.map((v, j) => (j === i ? { ...v, ...patch } : v)))

  return (
    <form onSubmit={submit}>
      <PageHeader title="New item" />
      <FormError error={error} />
      <Card title="Details">
        <Status loading={categories.loading} error={categories.error} onRetry={categories.reload} />
        <DetailsFields value={details} onChange={setDetails} categories={categories.data ?? []} fields={fields} readOnly={false} />
      </Card>
      <Card title="Sizes and prices">
        <div className="space-y-2">
          {variants.map((v, i) => (
            <div key={i} className="grid grid-cols-[1fr_9rem_5rem_auto] items-start gap-2">
              <Field label={i === 0 ? 'Name' : ''} error={fields[`variants.${i}.name`]}><Input aria-label="Size name" value={v.name} onChange={(e) => setVariant(i, { name: e.target.value })} required maxLength={60} /></Field>
              <Field label={i === 0 ? 'Base price' : ''} error={fields[`variants.${i}.base_price`]}><MoneyInput aria-label="Base price" value={v.base_price} onChange={(e) => setVariant(i, { base_price: e.target.value })} required invalid={!!fields[`variants.${i}.base_price`]} /></Field>
              <Field label={i === 0 ? 'Sort' : ''}><Input aria-label="Sort order" type="number" min={0} max={9999} value={v.sort_order} onChange={(e) => setVariant(i, { sort_order: e.target.value })} /></Field>
              <div className={i === 0 ? 'pt-6' : ''}><Button variant="secondary" aria-label="Remove size" disabled={variants.length === 1} onClick={() => setVariants(variants.filter((_, j) => j !== i))}>✕</Button></div>
            </div>
          ))}
        </div>
        <Button variant="secondary" className="mt-3" onClick={() => setVariants([...variants, { name: '', base_price: '', sort_order: String(variants.length) }])}>Add size</Button>
        <p className="mt-2 text-xs text-slate-500">A single-price item has one size called Regular.</p>
      </Card>
      <Card title="Modifier groups">
        <GroupPicker linked={linked} setLinked={setLinked} groups={groups.data ?? []} readOnly={false} />
      </Card>
      <div className="flex justify-end"><Button type="submit" disabled={busy}>{busy ? 'Saving…' : 'Create item'}</Button></div>
    </form>
  )
}

function ExistingItem({ item, reload }: { item: MenuItem; reload: () => void }) {
  const categories = useCategories(item.business_id)
  const groups = useGroups(item.business_id)
  const canEdit = useCanEdit(item.business_id) && !item.archived_at
  const canArchive = useCanEdit(item.business_id)
  const [details, setDetails] = useState(() => toDetails(item))
  const [linked, setLinked] = useState(() => (item.modifier_groups ?? []).map((g) => g.id))
  const [confirming, setConfirming] = useState(false)
  const [saved, setSaved] = useState<string | null>(null)
  const detailsSubmit = useSubmit(markMenuForbidden)
  const groupsSubmit = useSubmit(markMenuForbidden)
  const archiveSubmit = useSubmit(markMenuForbidden)
  // Groups the item links to, plus the business list, so archived linked groups still show a name.
  const allGroups = [...(item.modifier_groups ?? []), ...(groups.data ?? []).filter((g) => !item.modifier_groups?.some((x) => x.id === g.id))]

  const saveDetails = async (e: FormEvent) => {
    e.preventDefault()
    if (await detailsSubmit.run(() => api(`/menu-items/${item.id}`, { method: 'PATCH', body: detailsBody(details) }))) { setSaved('details'); reload() }
  }
  const saveGroups = async () => {
    if (await groupsSubmit.run(() => api(`/menu-items/${item.id}/modifier-groups`, { method: 'PUT', body: { modifier_group_ids: linked } }))) { setSaved('groups'); reload() }
  }
  const archive = async () => {
    if (await archiveSubmit.run(() => api(`/menu-items/${item.id}/archive`, { method: 'POST' }))) { setConfirming(false); reload() }
  }
  const restore = async () => {
    if (await archiveSubmit.run(() => api(`/menu-items/${item.id}/restore`, { method: 'POST' }))) reload()
  }

  return (
    <>
      <PageHeader title={item.name}>
        {item.archived_at && <Badge tone="grey">Archived</Badge>}
        {canArchive && (item.archived_at
          ? <Button variant="secondary" disabled={archiveSubmit.busy} onClick={() => void restore()}>Restore</Button>
          : <Button variant="danger" onClick={() => { archiveSubmit.clear(); setConfirming(true) }}>Archive</Button>)}
      </PageHeader>
      {!useCanEdit(item.business_id) && <ReadOnlyNote />}
      {!confirming && <FormError error={archiveSubmit.error} />}
      <form onSubmit={saveDetails}>
        <Card title="Details">
          <FormError error={detailsSubmit.error} />
          {saved === 'details' && !detailsSubmit.error && <p className="mb-3 text-sm text-emerald-700" role="status">Details saved.</p>}
          <DetailsFields value={details} onChange={(d) => { setDetails(d); setSaved(null) }} categories={categories.data ?? []} fields={detailsSubmit.fields} readOnly={!canEdit} />
          {canEdit && <div className="mt-4 flex justify-end"><Button type="submit" disabled={detailsSubmit.busy}>{detailsSubmit.busy ? 'Saving…' : 'Save details'}</Button></div>}
        </Card>
      </form>
      <Card title="Photo and channels">
        <PhotoAndChannels item={item} canEdit={canEdit} reload={reload} />
      </Card>
      <Card title="Sizes and prices">
        <Variants item={item} canEdit={canEdit} reload={reload} />
      </Card>
      <Card title="Combo">
        <ComboEditor key={`${item.kind}-${(item.combo_groups ?? []).map((g) => g.id).join()}`} item={item} canEdit={canEdit} reload={reload} />
      </Card>
      <Card title="Modifier groups">
        <FormError error={groupsSubmit.error} />
        {saved === 'groups' && !groupsSubmit.error && <p className="mb-3 text-sm text-emerald-700" role="status">Groups saved.</p>}
        <GroupPicker linked={linked} setLinked={(ids) => { setLinked(ids); setSaved(null) }} groups={allGroups} readOnly={!canEdit} />
        {canEdit && <div className="mt-4 flex justify-end"><Button disabled={groupsSubmit.busy} onClick={() => void saveGroups()}>{groupsSubmit.busy ? 'Saving…' : 'Save groups'}</Button></div>}
      </Card>
      <Card title="Availability schedule">
        <ScheduleEditor itemId={item.id} businessId={item.business_id} canEdit={canEdit} />
      </Card>
      <RecipePanel menuItemId={item.id} businessId={item.business_id} variants={item.variants} />
      <StockUsagePanel menuItemId={item.id} businessId={item.business_id} />
      <Card title="Tax by branch">
        <p className="text-sm text-slate-600">Taxes are set per branch on the <Link className="underline" to="/admin/branch-menu">Branch menu</Link> page.</p>
      </Card>
      {confirming && (
        <ConfirmModal title={`Archive ${item.name}`} danger confirmLabel="Archive" busy={archiveSubmit.busy} error={archiveSubmit.error}
          body={`Archive ${item.name}? It is hidden from every branch menu.`} onConfirm={() => void archive()} onClose={() => setConfirming(false)} />
      )}
    </>
  )
}

type Draft = { name: string; base_price: string; sort_order: string }

function Variants({ item, canEdit, reload }: { item: MenuItem; canEdit: boolean; reload: () => void }) {
  const [rows, setRows] = useState(item.variants)
  const [editing, setEditing] = useState<string | 'new' | null>(null)
  const [draft, setDraft] = useState<Draft>({ name: '', base_price: '', sort_order: '0' })
  const [toggling, setToggling] = useState<string | null>(null)
  const [toggleError, setToggleError] = useState<string | null>(null)
  const { busy, error, fields, run } = useSubmit(markMenuForbidden)
  const activeCount = rows.filter((v) => v.is_active).length

  const toggle = async (v: ItemVariant, active: boolean) => {
    setToggling(v.id)
    setToggleError(null)
    setRows(rows.map((r) => (r.id === v.id ? { ...r, is_active: active } : r)))
    try {
      await api(`/menu-items/${item.id}/variants/${v.id}`, { method: 'PATCH', body: { is_active: active } })
    } catch (e) {
      setRows((now) => now.map((r) => (r.id === v.id ? { ...r, is_active: !active } : r)))
      if (e instanceof ApiError && e.status === 403) markMenuForbidden()
      setToggleError(e instanceof ApiError && e.code === 'last_active_variant'
        ? 'An item needs at least one active size. Add or turn on another size first.'
        : e instanceof ApiError && e.status === 403 ? 'You do not have permission to do this.' : (e as Error).message)
    } finally {
      setToggling(null)
    }
  }

  const startEdit = (v: ItemVariant | null) => {
    setEditing(v?.id ?? 'new')
    setDraft(v ? { name: v.name, base_price: v.base_price, sort_order: String(v.sort_order) } : { name: '', base_price: '', sort_order: String(rows.length) })
  }

  const save = async (e: FormEvent) => {
    e.preventDefault()
    const body = { ...draft, sort_order: Number(draft.sort_order) }
    const ok = await run(async () => {
      if (editing === 'new') {
        const created = await api<ItemVariant>(`/menu-items/${item.id}/variants`, { method: 'POST', body })
        setRows((now) => [...now, created])
      } else {
        const updated = await api<ItemVariant>(`/menu-items/${item.id}/variants/${editing}`, { method: 'PATCH', body })
        setRows((now) => now.map((r) => (r.id === updated.id ? updated : r)))
      }
    })
    if (ok) { setEditing(null); reload() }
  }

  const editRow = (key: string) => (
    <tr key={key} className="border-t border-slate-100 align-top">
      <td className="p-2"><Input aria-label="Size name" value={draft.name} onChange={(e) => setDraft({ ...draft, name: e.target.value })} required maxLength={60} autoFocus />{fields.name && <span className="text-xs text-red-700">{fields.name[0]}</span>}</td>
      <td className="p-2"><MoneyInput aria-label="Base price" value={draft.base_price} onChange={(e) => setDraft({ ...draft, base_price: e.target.value })} required invalid={!!fields.base_price} />{fields.base_price && <span className="text-xs text-red-700">{fields.base_price[0]}</span>}</td>
      <td className="p-2"><Input aria-label="Sort order" type="number" min={0} max={9999} value={draft.sort_order} onChange={(e) => setDraft({ ...draft, sort_order: e.target.value })} /></td>
      <td className="p-2" />
      <td className="space-x-1 whitespace-nowrap p-2 text-right">
        <Button type="submit" disabled={busy}>{busy ? 'Saving…' : 'Save'}</Button>
        <Button variant="secondary" onClick={() => setEditing(null)}>Cancel</Button>
      </td>
    </tr>
  )

  return (
    <form onSubmit={save}>
      <FormError error={error} />
      <div className="overflow-x-auto">
        <table className="w-full text-left text-sm">
          <thead className="text-slate-600">
            <tr><th className="p-2">Name</th><th className="p-2 text-right">Base price</th><th className="p-2">Sort</th><th className="p-2">Active</th><th className="p-2"><span className="sr-only">Actions</span></th></tr>
          </thead>
          <tbody>
            {rows.map((v) => editing === v.id ? editRow(v.id) : (
              <tr key={v.id} className={`border-t border-slate-100 ${v.is_active ? '' : 'text-slate-400'}`}>
                <td className="p-2">{v.name} {!v.is_active && <Badge tone="grey">Off</Badge>}</td>
                <td className="p-2 text-right tabular-nums">{formatRs(v.base_price)}</td>
                <td className="p-2">{v.sort_order}</td>
                <td className="p-2">
                  {canEdit ? (
                    <span title={v.is_active && activeCount === 1 ? 'An item needs at least one active size' : undefined}>
                      <Toggle label={`Active: ${item.name} ${v.name}`} srOnlyLabel checked={v.is_active} disabled={toggling === v.id || (v.is_active && activeCount === 1)} onChange={(on) => void toggle(v, on)} />
                    </span>
                  ) : <Badge tone={v.is_active ? 'green' : 'grey'}>{v.is_active ? 'Active' : 'Off'}</Badge>}
                </td>
                <td className="p-2 text-right">{canEdit && <Button variant="secondary" disabled={editing !== null} onClick={() => startEdit(v)}>Edit</Button>}</td>
              </tr>
            ))}
            {editing === 'new' && editRow('new')}
          </tbody>
        </table>
      </div>
      {toggleError && <p className="mt-2 text-sm text-red-700" role="alert">{toggleError}</p>}
      {canEdit && editing === null && <Button variant="secondary" className="mt-3" onClick={() => startEdit(null)}>Add size</Button>}
      <p className="mt-2 text-xs text-slate-500">A single-price item has one size called Regular.</p>
    </form>
  )
}

const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/webp']
const MAX_IMAGE_BYTES = 2 * 1024 * 1024
const CHANNELS: { id: MenuChannel; label: string }[] = [{ id: 'pos', label: 'POS' }, { id: 'qr', label: 'QR menu' }, { id: 'online', label: 'Online store' }, { id: 'kiosk', label: 'Kiosk' }]

/** M10d d3: one photo per item (upload / replace / remove) and where the item is sold. */
function PhotoAndChannels({ item, canEdit, reload }: { item: MenuItem; canEdit: boolean; reload: () => void }) {
  const fileRef = useRef<HTMLInputElement>(null)
  const [preview, setPreview] = useState<{ url: string; file: File } | null>(null)
  const [localError, setLocalError] = useState<string | null>(null)
  const [confirmRemove, setConfirmRemove] = useState(false)
  const [channels, setChannels] = useState<MenuChannel[]>(item.channels ?? ['pos', 'qr'])
  const [saved, setSaved] = useState<string | null>(null)
  const imageSubmit = useSubmit(markMenuForbidden)
  const channelSubmit = useSubmit(markMenuForbidden)
  const current = item.image_url ?? null

  const clearPreview = () => {
    if (preview) URL.revokeObjectURL(preview.url)
    setPreview(null)
    if (fileRef.current) fileRef.current.value = ''
  }

  const pick = (e: ChangeEvent<HTMLInputElement>) => {
    const file = e.target.files?.[0]
    setLocalError(null); setSaved(null); imageSubmit.clear()
    if (!file) return
    if (!IMAGE_TYPES.includes(file.type)) { setLocalError('Choose a JPG, PNG or WebP image.'); e.target.value = ''; return }
    if (file.size > MAX_IMAGE_BYTES) { setLocalError('The image is larger than 2 MB. Choose a smaller one.'); e.target.value = ''; return }
    if (preview) URL.revokeObjectURL(preview.url)
    setPreview({ url: URL.createObjectURL(file), file })
  }

  const upload = async () => {
    if (!preview) return
    const body = new FormData()
    body.append('image', preview.file)
    if (await imageSubmit.run(() => api(`/menu-items/${item.id}/image`, { method: 'POST', body }))) { clearPreview(); setSaved('image'); reload() }
  }

  const remove = async () => {
    if (await imageSubmit.run(() => api(`/menu-items/${item.id}/image`, { method: 'DELETE' }))) { setConfirmRemove(false); setSaved('removed'); reload() }
  }

  const toggleChannel = (id: MenuChannel, on: boolean) => {
    setSaved(null)
    setChannels(on ? CHANNELS.map((c) => c.id).filter((c) => c === id || channels.includes(c)) : channels.filter((c) => c !== id))
  }

  const saveChannels = async () => {
    if (await channelSubmit.run(() => api(`/menu-items/${item.id}`, { method: 'PATCH', body: { channels } }))) { setSaved('channels'); reload() }
  }

  const shown = preview?.url ?? current
  const imageError = localError ?? imageSubmit.fields.image?.[0] ?? null
  const channelsChanged = [...channels].sort().join() !== [...(item.channels ?? ['pos', 'qr'])].sort().join()

  return (
    <div className="grid gap-6 sm:grid-cols-[12rem_1fr]">
      <div>
        {shown
          ? <img src={shown} alt={preview ? 'New photo preview' : `Photo of ${item.name}`} width={192} height={192} className="h-48 w-48 rounded-lg border border-slate-200 object-cover" />
          : <div className="flex h-48 w-48 items-center justify-center rounded-lg border border-dashed border-slate-300 bg-slate-50 text-sm text-slate-500">No photo</div>}
        {preview && <p className="mt-1 text-xs text-slate-500">Preview, not saved yet.</p>}
      </div>
      <div className="space-y-5">
        <div>
          <h3 className="mb-2 text-sm font-medium">Photo</h3>
          {!imageError && <FormError error={imageSubmit.fields.image ? null : imageSubmit.error} />}
          {imageError && <p className="mb-2 text-sm text-red-700" role="alert">{imageError}</p>}
          {saved === 'image' && <p className="mb-2 text-sm text-emerald-700" role="status">Photo saved.</p>}
          {saved === 'removed' && <p className="mb-2 text-sm text-emerald-700" role="status">Photo removed.</p>}
          {canEdit ? (
            <>
              <input ref={fileRef} type="file" accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp" aria-label="Choose photo" onChange={pick}
                className="block text-sm file:mr-3 file:rounded-md file:border-0 file:bg-slate-100 file:px-3 file:py-2 file:text-sm hover:file:bg-slate-200" />
              <p className="mt-1 text-xs text-slate-500">JPG, PNG or WebP, up to 2 MB. Shown on POS tiles and the QR menu.</p>
              <div className="mt-3 flex flex-wrap gap-2">
                {preview && <Button disabled={imageSubmit.busy} onClick={() => void upload()}>{imageSubmit.busy ? 'Uploading…' : current ? 'Replace photo' : 'Upload photo'}</Button>}
                {preview && <Button variant="secondary" disabled={imageSubmit.busy} onClick={clearPreview}>Cancel</Button>}
                {!preview && current && <Button variant="danger" disabled={imageSubmit.busy} onClick={() => { imageSubmit.clear(); setConfirmRemove(true) }}>Remove photo</Button>}
              </div>
            </>
          ) : <p className="text-sm text-slate-600">{current ? 'This item has a photo.' : 'No photo.'}</p>}
        </div>
        <div>
          <h3 className="mb-2 text-sm font-medium">Sold on</h3>
          <FormError error={channelSubmit.error} />
          {saved === 'channels' && <p className="mb-2 text-sm text-emerald-700" role="status">Channels saved.</p>}
          {canEdit ? (
            <>
              <div className="flex gap-6">
                {CHANNELS.map((c) => {
                  const on = channels.includes(c.id)
                  const last = on && channels.length === 1
                  return (
                    <label key={c.id} className="flex items-center gap-2 text-sm" title={last ? 'An item must be sold on at least one channel' : undefined}>
                      <input type="checkbox" checked={on} disabled={last} onChange={(e) => toggleChannel(c.id, e.target.checked)} className="h-4 w-4" />
                      {c.label}
                    </label>
                  )
                })}
              </div>
              {channelSubmit.fields.channels && <p className="mt-1 text-sm text-red-700">{channelSubmit.fields.channels[0]}</p>}
              <p className="mt-1 text-xs text-slate-500">At least one. A POS-only item is hidden from the QR menu; a QR-only item is hidden from the POS.</p>
              <div className="mt-3"><Button variant="secondary" disabled={!channelsChanged || channelSubmit.busy} onClick={() => void saveChannels()}>{channelSubmit.busy ? 'Saving…' : 'Save channels'}</Button></div>
            </>
          ) : <p className="text-sm">{CHANNELS.filter((c) => channels.includes(c.id)).map((c) => c.label).join(' and ')}</p>}
        </div>
      </div>
      {confirmRemove && (
        <ConfirmModal title="Remove photo" danger confirmLabel="Remove" busy={imageSubmit.busy} error={imageSubmit.error}
          body={`Remove the photo of ${item.name}? POS tiles and the QR menu will show no picture.`} onConfirm={() => void remove()} onClose={() => setConfirmRemove(false)} />
      )}
    </div>
  )
}
