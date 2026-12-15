import { useCallback, useState } from 'react'
import { Link, useBlocker } from 'react-router-dom'
import { api, apiPage } from '../../shared/api'
import { useLoad, useSubmit } from '../../shared/hooks'
import type { KitchenRoutes, KitchenStation, MenuItem } from '../../shared/types'
import { Badge, Button, ConfirmModal, FormError, Input, PageHeader, Status } from '../../shared/ui'
import { useKitchenAdminBranch } from './kdsShared'
import { BranchSelect } from './StationsPage'

/** Every active menu item of the business (the list API pages at 50). */
async function allItems(businessId: string): Promise<MenuItem[]> {
  const out: MenuItem[] = []
  for (let page = 1; page < 40; page++) {
    const { items, meta } = await apiPage<MenuItem>('/menu-items', { query: { business_id: businessId, page } })
    out.push(...items)
    if (page * meta.per_page >= meta.total) break
  }
  return out
}

/** /admin/kitchen/routing (m5-ui §4.2): which menu items go to which station. */
export default function RoutingPage() {
  const { branches, branch, branchId, setBranch, params, setParams } = useKitchenAdminBranch()
  const [search, setSearch] = useState('')
  const [checked, setChecked] = useState<Set<string> | null>(null)
  const [pendingStation, setPendingStation] = useState<string | null>(null)
  const { busy, error, run, clear } = useSubmit()

  const data = useLoad(useCallback(async () => {
    if (!branchId || !branch) return null
    const [stations, routes, items] = await Promise.all([
      api<KitchenStation[]>(`/branches/${branchId}/kitchen/stations`),
      api<KitchenRoutes>(`/branches/${branchId}/kitchen/routes`),
      allItems(branch.business_id),
    ])
    return { stations: stations.filter((s) => !s.archived_at).sort((a, b) => Number(b.is_default) - Number(a.is_default) || a.sort_order - b.sort_order), routes, items: items.filter((i) => !i.archived_at) }
  }, [branchId, branch]))

  const stations = data.data?.stations ?? []
  const station = stations.find((s) => s.id === params.get('station')) ?? stations[0]
  const routeOf = new Map((data.data?.routes.routes ?? []).map((r) => [r.menu_item_id, r]))
  const saved = new Set((data.data?.routes.routes ?? []).filter((r) => r.station_id === station?.id).map((r) => r.menu_item_id))
  const current = checked ?? saved
  const changes = [...new Set([...current, ...saved])].filter((id) => current.has(id) !== saved.has(id)).length

  const blocker = useBlocker(({ currentLocation, nextLocation }) => changes > 0 && currentLocation.pathname !== nextLocation.pathname)

  if (!branches.length) return <><PageHeader title="Kitchen routing" /><Status loading={false} error="You don't have permission to manage kitchen routing." /></>

  const selectStation = (id: string) => {
    if (changes > 0) { setPendingStation(id); return }
    setChecked(null); clear()
    setParams((p) => { const n = new URLSearchParams(p); n.set('station', id); return n })
  }
  const toggle = (id: string) => setChecked(() => { const n = new Set(current); if (n.has(id)) n.delete(id); else n.add(id); return n })
  const save = async () => {
    if (!station) return
    if (await run(() => api(`/branches/${branchId}/kitchen/stations/${station.id}/items`, { method: 'PUT', body: { menu_item_ids: [...current] } }))) { setChecked(null); data.reload() }
  }

  const q = search.trim().toLowerCase()
  const items = (data.data?.items ?? []).filter((i) => !q || i.name.toLowerCase().includes(q))
  const kitchenItems = items.filter((i) => i.is_kitchen_item)
  const otherItems = items.filter((i) => !i.is_kitchen_item)
  const byCategory = new Map<string, MenuItem[]>()
  for (const i of kitchenItems) byCategory.set(i.category_name, [...(byCategory.get(i.category_name) ?? []), i])
  const defaultName = stations.find((s) => s.is_default)?.name ?? 'Kitchen'

  return (
    <>
      <PageHeader title="Kitchen routing"><BranchSelect branches={branches} value={branchId} onChange={(id) => { if (changes === 0 || window.confirm('Discard unsaved routing changes?')) { setChecked(null); setBranch(id) } }} /></PageHeader>
      {branches.length === 1 && <p className="-mt-4 mb-4 text-sm text-slate-500">{branch?.name}</p>}
      {data.loading && !data.data ? (
        <div className="grid gap-4 md:grid-cols-[16rem_1fr]" aria-busy="true"><div className="h-48 animate-pulse rounded-lg bg-slate-200" /><div className="h-96 animate-pulse rounded-lg bg-slate-200" /></div>
      ) : data.error ? <Status loading={false} error={data.error} onRetry={data.reload} /> : (
        <div className="grid gap-4 pb-20 md:grid-cols-[16rem_1fr]">
          <nav aria-label="Stations" className="space-y-1">
            {stations.map((s) => {
              const count = s.is_default ? (data.data?.items ?? []).filter((i) => i.is_kitchen_item && !routeOf.has(i.id)).length : (data.data?.routes.routes ?? []).filter((r) => r.station_id === s.id).length
              return (
                <button key={s.id} type="button" aria-current={s.id === station?.id} onClick={() => selectStation(s.id)}
                  className={`flex w-full items-center justify-between rounded-md px-3 py-2 text-left text-sm ${s.id === station?.id ? 'bg-slate-900 text-white' : 'bg-white text-slate-700 hover:bg-slate-100'}`}>
                  <span>{s.name}{s.is_default && ' (default)'}</span><span className="tabular-nums">{count}</span>
                </button>
              )
            })}
          </nav>
          <section className="rounded-lg border border-slate-200 bg-white p-4">
            <div className="mb-3 max-w-xs"><Input type="search" placeholder="Search items" aria-label="Search items" value={search} onChange={(e) => setSearch(e.target.value)} /></div>
            {!(data.data?.items ?? []).some((i) => i.is_kitchen_item) ? (
              <p className="text-sm text-slate-500">No menu items are sent to the kitchen yet. <Link className="underline" to="/admin/menu">Open Menu</Link></p>
            ) : station?.is_default ? (
              <>
                <p className="mb-3 text-sm text-slate-600">Everything not routed elsewhere comes here.</p>
                <ul className="divide-y divide-slate-100 text-sm">
                  {kitchenItems.filter((i) => !routeOf.has(i.id)).map((i) => <li key={i.id} className="py-2">{i.name} <span className="text-xs text-slate-500">· {i.category_name}</span></li>)}
                </ul>
              </>
            ) : (
              [...byCategory].map(([cat, list]) => (
                <div key={cat} className="mb-4">
                  <h3 className="mb-1 text-xs font-semibold uppercase tracking-wide text-slate-500">{cat}</h3>
                  <ul className="divide-y divide-slate-100 text-sm">
                    {list.map((i) => {
                      const r = routeOf.get(i.id)
                      const elsewhere = r && r.station_id !== station?.id ? r.station_name : null
                      const on = current.has(i.id)
                      return (
                        <li key={i.id}>
                          <label className="flex items-center gap-3 py-2">
                            <input type="checkbox" checked={on} onChange={() => toggle(i.id)} />
                            <span className="flex-1">{i.name}</span>
                            {on && elsewhere ? <span className="text-xs text-amber-700">Moves from {elsewhere}</span>
                              : elsewhere ? <Badge tone="grey">{elsewhere}</Badge>
                              : !on && <span className="text-xs text-slate-400">→ {defaultName} (default)</span>}
                          </label>
                        </li>
                      )
                    })}
                  </ul>
                </div>
              ))
            )}
            {!!otherItems.length && (
              <div className="mt-4 border-t border-slate-100 pt-3">
                {otherItems.map((i) => <p key={i.id} className="py-1 text-sm text-slate-400"><input type="checkbox" disabled className="mr-3" />{i.name} · Not sent to kitchen (change in Menu)</p>)}
              </div>
            )}
          </section>
        </div>
      )}
      {changes > 0 && (
        <div className="fixed inset-x-0 bottom-0 z-20 flex flex-wrap items-center justify-end gap-3 border-t border-slate-200 bg-white px-6 py-3 shadow-lg">
          <div className="mr-auto"><FormError error={error} /></div>
          <span className="text-sm">{changes} change{changes === 1 ? '' : 's'}</span>
          <Button variant="secondary" onClick={() => { setChecked(null); clear() }}>Discard</Button>
          <Button onClick={() => void save()} disabled={busy}>{busy ? 'Saving…' : 'Save'}</Button>
        </div>
      )}
      {pendingStation && (
        <ConfirmModal title="Discard changes?" body="You have unsaved routing changes for this station." confirmLabel="Discard" danger
          onClose={() => setPendingStation(null)} onConfirm={() => { const id = pendingStation; setPendingStation(null); setChecked(null); setParams((p) => { const n = new URLSearchParams(p); n.set('station', id); return n }) }} />
      )}
      {blocker.state === 'blocked' && (
        <ConfirmModal title="Leave without saving?" body={`${changes} routing change${changes === 1 ? '' : 's'} will be lost.`} confirmLabel="Leave" danger
          onClose={() => blocker.reset()} onConfirm={() => blocker.proceed()} />
      )}
    </>
  )
}
