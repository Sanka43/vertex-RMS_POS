import { useCallback, useEffect, useState, type FormEvent } from 'react'
import { Link, useNavigate } from 'react-router-dom'
import { api, apiDownload, apiPage } from '../../shared/api'
import { useLoad, useSubmit } from '../../shared/hooks'
import type { MenuCategory, MenuItem } from '../../shared/types'
import { Badge, Button, ConfirmModal, Field, FormError, Input, Modal, PageHeader, Pagination, Select, Status, Textarea } from '../../shared/ui'
import MenuCsvImport from './MenuCsvImport'
import ReadOnlyNote from './ReadOnlyNote'
import { MENU_BUSINESS_KEY, itemTypeLabel, markMenuForbidden, priceRange, useMenuBusinesses, useMenuForbidden } from './menuShared'

export default function MenuPage() {
  const navigate = useNavigate()
  const { options, canBusiness } = useMenuBusinesses()
  const [chosen, setChosen] = useState(() => sessionStorage.getItem(MENU_BUSINESS_KEY) ?? '')
  const businessId = options.some((o) => o.id === chosen) ? chosen : options[0]?.id ?? ''
  const forbidden = useMenuForbidden()
  const canManage = !!businessId && canBusiness('menu.manage', businessId) && !forbidden

  const [showArchived, setShowArchived] = useState(false)
  const [categoryId, setCategoryId] = useState('')
  const [searchText, setSearchText] = useState('')
  const [search, setSearch] = useState('')
  const [page, setPage] = useState(1)
  const [editing, setEditing] = useState<MenuCategory | 'new' | null>(null)
  const [archiving, setArchiving] = useState<MenuCategory | null>(null)
  const [importing, setImporting] = useState(false)
  const exporter = useSubmit(markMenuForbidden)
  const action = useSubmit(markMenuForbidden)

  useEffect(() => {
    const timer = setTimeout(() => { setSearch(searchText.trim()); setPage(1) }, 300)
    return () => clearTimeout(timer)
  }, [searchText])

  const archivedFlag = canManage && showArchived ? 1 : undefined
  const categories = useLoad(useCallback(
    () => (businessId ? apiPage<MenuCategory>('/menu-categories', { query: { business_id: businessId, include_archived: archivedFlag, per_page: 100 } }) : Promise.resolve(null)),
    [businessId, archivedFlag],
  ))
  const items = useLoad(useCallback(
    () => (businessId ? apiPage<MenuItem>('/menu-items', { query: { business_id: businessId, category_id: categoryId || undefined, search: search || undefined, include_archived: archivedFlag, page } }) : Promise.resolve(null)),
    [businessId, categoryId, search, archivedFlag, page],
  ))

  const chooseBusiness = (id: string) => {
    sessionStorage.setItem(MENU_BUSINESS_KEY, id)
    setChosen(id)
    setCategoryId('')
    setPage(1)
  }
  const chooseCategory = (id: string) => { setCategoryId(id); setPage(1) }

  const restore = async (c: MenuCategory) => {
    if (await action.run(() => api(`/menu-categories/${c.id}/restore`, { method: 'POST' }))) categories.reload()
  }
  const archive = async () => {
    if (!archiving) return
    if (await action.run(() => api(`/menu-categories/${archiving.id}/archive`, { method: 'POST' }))) {
      setArchiving(null)
      categories.reload()
    }
  }

  if (!options.length) return <><PageHeader title="Menu" /><Status loading={false} error={null} empty /></>

  const cats = categories.data?.items ?? []
  const selected = cats.find((c) => c.id === categoryId)
  const newItemLink = `/admin/menu/items/new${categoryId ? `?category=${categoryId}` : ''}`

  return (
    <>
      <PageHeader title="Menu">
        {canManage && <Button onClick={() => navigate(newItemLink)} disabled={!cats.some((c) => !c.archived_at)}>Add item</Button>}
        {canManage && <Button variant="secondary" onClick={() => setEditing('new')}>Add category</Button>}
        <Button variant="secondary" disabled={exporter.busy || !businessId}
          onClick={() => void exporter.run(() => apiDownload('/menu-items/export', { query: { business_id: businessId } }, 'menu.csv'))}>{exporter.busy ? 'Exporting…' : 'Export CSV'}</Button>
        {canManage && <Button variant="secondary" onClick={() => setImporting(true)}>Import CSV</Button>}
        <Link to="/admin/menu/modifiers" className="rounded-md border border-slate-300 bg-white px-3 py-1.5 text-sm font-medium hover:bg-slate-100">Modifier groups</Link>
      </PageHeader>
      {!canManage && <ReadOnlyNote />}
      {options.length > 1 && (
        <div className="mb-4 max-w-xs">
          <Field label="Business"><Select value={businessId} onChange={(e) => chooseBusiness(e.target.value)}>
            {options.map((o) => <option key={o.id} value={o.id}>{o.name}</option>)}
          </Select></Field>
        </div>
      )}
      <FormError error={exporter.error} />
      <FormError error={archiving ? null : action.error} />
      <Status loading={categories.loading && !categories.data} error={categories.error} onRetry={categories.reload} />
      {categories.data && !cats.length && (
        <div className="rounded-md border border-dashed border-slate-300 p-6 text-center text-sm text-slate-500">
          No categories yet. Add a category before adding items.
          {canManage && <div className="mt-3"><Button onClick={() => setEditing('new')}>Add category</Button></div>}
        </div>
      )}
      {!!cats.length && (
        <div className="gap-6 md:grid md:grid-cols-[16rem_1fr]">
          <div className="mb-4 md:mb-0">
            <ul className="overflow-hidden rounded-lg border border-slate-200 bg-white text-sm" aria-label="Categories">
              <li>
                <button className={`w-full px-3 py-2 text-left ${categoryId === '' ? 'bg-slate-900 text-white' : 'hover:bg-slate-100'}`} onClick={() => chooseCategory('')}>All items</button>
              </li>
              {cats.map((c) => (
                <li key={c.id} className={`flex items-center border-t border-slate-100 ${categoryId === c.id ? 'bg-slate-900 text-white' : ''} ${c.archived_at && categoryId !== c.id ? 'text-slate-400' : ''}`}>
                  <button className={`min-w-0 flex-1 px-3 py-2 text-left ${categoryId === c.id ? '' : 'hover:bg-slate-100'}`} onClick={() => chooseCategory(c.id)}>
                    <span className="truncate">{c.name}</span>{' '}
                    <span className={categoryId === c.id ? 'text-slate-300' : 'text-slate-500'}>{c.item_count}</span>
                    {c.archived_at && <> <Badge tone="grey">Archived</Badge></>}
                  </button>
                  {canManage && (
                    <span className="flex gap-1 pr-2">
                      {c.archived_at ? (
                        <button className="text-xs underline" disabled={action.busy} onClick={() => void restore(c)}>Restore</button>
                      ) : (
                        <>
                          <button className="text-xs underline" aria-label={`Edit ${c.name}`} onClick={() => setEditing(c)}>Edit</button>
                          <button className="text-xs underline disabled:opacity-40" aria-label={`Archive ${c.name}`} disabled={c.item_count > 0}
                            title={c.item_count > 0 ? 'Move or archive its items first' : undefined} onClick={() => { action.clear(); setArchiving(c) }}>Archive</button>
                        </>
                      )}
                    </span>
                  )}
                </li>
              ))}
            </ul>
            {canManage && (
            <label className="mt-2 flex items-center gap-2 text-sm">
              <input type="checkbox" checked={showArchived} onChange={(e) => { setShowArchived(e.target.checked); setPage(1) }} /> Show archived
            </label>
            )}
          </div>
          <div className="min-w-0">
            <div className="mb-3 max-w-sm"><Input type="search" aria-label="Search items" placeholder="Search items" value={searchText} onChange={(e) => setSearchText(e.target.value)} /></div>
            <Status loading={items.loading && !items.data} error={items.error} onRetry={items.reload} />
            {items.data && !items.data.items.length && (
              <div className="rounded-md border border-dashed border-slate-300 p-6 text-center text-sm text-slate-500">
                {search ? 'No items match this search.' : selected ? 'No items in this category.' : 'No items yet.'}
                {canManage && !search && <div className="mt-3"><Button onClick={() => navigate(newItemLink)}>Add item</Button></div>}
              </div>
            )}
            {!!items.data?.items.length && (
              <div className="overflow-x-auto rounded-lg border border-slate-200 bg-white">
                <table className="w-full text-left text-sm">
                  <thead className="bg-slate-50 text-slate-600">
                    <tr>
                      <th className="p-3">Name</th>{!categoryId && <th className="p-3">Category</th>}<th className="p-3">Type</th>
                      <th className="p-3 text-right">Price</th><th className="p-3">Status</th><th className="p-3"><span className="sr-only">Actions</span></th>
                    </tr>
                  </thead>
                  <tbody>
                    {items.data.items.map((item) => {
                      const price = priceRange(item.variants)
                      return (
                        <tr key={item.id} className={`border-t border-slate-100 ${item.archived_at ? 'text-slate-400' : ''}`}>
                          <td className="p-3"><span className="font-medium">{item.name}</span>{item.sku && <span className="block font-mono text-xs text-slate-500">{item.sku}</span>}</td>
                          {!categoryId && <td className="p-3">{item.category_name}</td>}
                          <td className="p-3">{itemTypeLabel[item.item_type]}</td>
                          <td className="whitespace-nowrap p-3 text-right tabular-nums">{price.text}{price.sizes > 1 && <span className="block text-xs text-slate-500">{price.sizes} sizes</span>}</td>
                          <td className="p-3"><Badge tone={item.archived_at ? 'grey' : 'green'}>{item.archived_at ? 'Archived' : 'Active'}</Badge></td>
                          <td className="p-3 text-right"><Button variant="secondary" onClick={() => navigate(`/admin/menu/items/${item.id}`)}>{canManage ? 'Edit' : 'View'}</Button></td>
                        </tr>
                      )
                    })}
                  </tbody>
                </table>
              </div>
            )}
            {items.data && <Pagination page={page} total={items.data.meta.total} perPage={items.data.meta.per_page} onPage={setPage} />}
          </div>
        </div>
      )}
      {editing && (
        <CategoryForm businessId={businessId} category={editing === 'new' ? null : editing}
          onClose={() => setEditing(null)} onSaved={() => { setEditing(null); categories.reload() }} />
      )}
      {importing && <MenuCsvImport businessId={businessId} onClose={() => setImporting(false)} onApplied={() => { categories.reload(); items.reload() }} />}
      {archiving && (
        <ConfirmModal title={`Archive ${archiving.name}`} danger confirmLabel="Archive" busy={action.busy} error={action.error}
          body={`Archive ${archiving.name}? It is hidden from menus. You can restore it later.`}
          extra={action.code === 'category_has_items' && <button className="text-sm underline" onClick={() => { chooseCategory(archiving.id); setArchiving(null) }}>Show items</button>}
          onConfirm={() => void archive()} onClose={() => setArchiving(null)} />
      )}
    </>
  )
}

function CategoryForm({ businessId, category, onClose, onSaved }: { businessId: string; category: MenuCategory | null; onClose: () => void; onSaved: () => void }) {
  const [form, setForm] = useState({ name: category?.name ?? '', description: category?.description ?? '', sort_order: String(category?.sort_order ?? 0) })
  const { busy, error, fields, run } = useSubmit(markMenuForbidden)

  const submit = async (e: FormEvent) => {
    e.preventDefault()
    const body = { name: form.name, description: form.description || null, sort_order: Number(form.sort_order) }
    const ok = await run(() => category
      ? api(`/menu-categories/${category.id}`, { method: 'PATCH', body })
      : api('/menu-categories', { method: 'POST', body: { ...body, business_id: businessId } }))
    if (ok) onSaved()
  }

  return (
    <Modal title={category ? `Edit ${category.name}` : 'Add category'} onClose={onClose}>
      <form onSubmit={submit} className="space-y-3">
        <FormError error={error} />
        <Field label="Name" error={fields.name}><Input value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} required maxLength={100} /></Field>
        <Field label="Description" error={fields.description}><Textarea value={form.description} onChange={(e) => setForm({ ...form, description: e.target.value })} maxLength={255} /></Field>
        <Field label="Sort order" error={fields.sort_order}>
          <Input type="number" min={0} max={9999} value={form.sort_order} onChange={(e) => setForm({ ...form, sort_order: e.target.value })} />
          <span className="mt-1 block text-xs text-slate-500">Lower numbers show first</span>
        </Field>
        <div className="flex justify-end gap-2 pt-2">
          <Button variant="secondary" onClick={onClose}>Cancel</Button>
          <Button type="submit" disabled={busy}>{busy ? 'Saving…' : 'Save'}</Button>
        </div>
      </form>
    </Modal>
  )
}
