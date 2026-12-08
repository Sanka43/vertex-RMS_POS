import { useCallback, useEffect, useState } from 'react'
import { Link, useBlocker } from 'react-router-dom'
import { api } from '../../shared/api'
import { formatRs } from '../../shared/format'
import { useLoad, useSubmit } from '../../shared/hooks'
import type { BranchMenu, BranchMenuItem, TaxProfile } from '../../shared/types'
import { Badge, Button, ConfirmModal, Field, FormError, Input, Modal, MoneyInput, Notice, PageHeader, Select, Status, Toggle } from '../../shared/ui'
import { useAuth } from '../../shared/use-auth'

type Change = { price: string; is_available: boolean }

const sameMoney = (a: string, b: string) => a.trim() !== '' && Number(a) === Number(b)

export default function BranchMenuPage() {
  const { branchesFor } = useAuth()
  const branches = branchesFor('menu.view')
  const [branchId, setBranchId] = useState(branches[0]?.id ?? '')
  const branch = branches.find((b) => b.id === branchId)
  const canManage = branchesFor('menu.manage').some((b) => b.id === branchId)
  const [categoryId, setCategoryId] = useState('')
  const [search, setSearch] = useState('')
  const [unavailableOnly, setUnavailableOnly] = useState(false)
  const [editing, setEditing] = useState(false)
  const [changes, setChanges] = useState<Record<string, Change>>({})
  const [sent, setSent] = useState<string[]>([])
  const [done, setDone] = useState(false)
  const [taxItem, setTaxItem] = useState<BranchMenuItem | null>(null)
  const { busy, error, fields, run } = useSubmit()
  const dirty = Object.keys(changes).length

  const menu = useLoad(useCallback(() => (branchId ? api<BranchMenu>(`/branches/${branchId}/menu`) : Promise.resolve(null)), [branchId]))
  const taxes = useLoad(useCallback(() => (branchId ? api<TaxProfile[]>(`/branches/${branchId}/tax-profiles`).catch(() => [] as TaxProfile[]) : Promise.resolve([])), [branchId]))

  useEffect(() => {
    if (!dirty) return
    const warn = (e: BeforeUnloadEvent) => e.preventDefault()
    window.addEventListener('beforeunload', warn)
    return () => window.removeEventListener('beforeunload', warn)
  }, [dirty])

  // In-app navigation away with unsaved edits asks first (reload/close is covered by beforeunload).
  const blocker = useBlocker(({ currentLocation, nextLocation }) => dirty > 0 && currentLocation.pathname !== nextLocation.pathname)

  useEffect(() => {
    if (!done) return
    const t = setTimeout(() => setDone(false), 4000)
    return () => clearTimeout(t)
  }, [done])

  if (!branches.length) return <><PageHeader title="Branch menu" /><Status loading={false} error={null} empty /></>

  const discardOk = () => !dirty || window.confirm('Discard unsaved price changes?')
  const chooseBranch = (id: string) => {
    if (!discardOk()) return
    setChanges({}); setEditing(false); setBranchId(id); setCategoryId('')
  }
  const cancel = () => { if (discardOk()) { setChanges({}); setEditing(false) } }

  const setChange = (v: { id: string; base_price: string; price: string; is_overridden: boolean; is_available: boolean }, patch: Partial<Change>) => {
    const current = changes[v.id] ?? { price: v.is_overridden ? v.price : '', is_available: v.is_available }
    const next = { ...current, ...patch }
    const origPrice = v.is_overridden ? v.price : ''
    const unchanged = next.is_available === v.is_available && (next.price === origPrice || (next.price !== '' && origPrice !== '' && Number(next.price) === Number(origPrice)))
    const copy = { ...changes }
    if (unchanged) delete copy[v.id]
    else copy[v.id] = next
    setChanges(copy)
  }

  const save = async () => {
    const all = menu.data?.categories.flatMap((c) => c.items.flatMap((i) => i.variants)) ?? []
    const ids = Object.keys(changes)
    const prices = ids.map((id) => {
      const c = changes[id]
      const base = all.find((v) => v.id === id)?.base_price ?? ''
      return { item_variant_id: id, price: c.price.trim() === '' || sameMoney(c.price, base) ? null : c.price.trim(), is_available: c.is_available }
    })
    setSent(ids)
    if (await run(() => api(`/branches/${branchId}/menu-prices`, { method: 'PUT', body: { prices } }))) {
      setChanges({}); setEditing(false); setDone(true); menu.reload()
    }
  }

  const rowError = (variantId: string) => {
    const i = sent.indexOf(variantId)
    return i >= 0 ? fields[`prices.${i}.price`] ?? fields[`prices.${i}.item_variant_id`] : undefined
  }

  const taxName = (id: string) => {
    const t = taxes.data?.find((x) => x.id === id)
    return t ? `${t.tax_name} ${Number(t.rate)}%` : null
  }

  const term = search.trim().toLowerCase()
  const cats = (menu.data?.categories ?? [])
    .filter((c) => !categoryId || c.id === categoryId)
    .map((c) => ({ ...c, items: c.items.filter((i) => (!term || i.name.toLowerCase().includes(term)) && (!unavailableOnly || i.variants.some((v) => !(changes[v.id]?.is_available ?? v.is_available)))) }))
    .filter((c) => c.items.length)

  const leaveModal = blocker.state === 'blocked' && (
    <ConfirmModal title="Leave without saving?" body={`You have ${dirty} unsaved price ${dirty === 1 ? 'change' : 'changes'} for ${branch?.name ?? 'this branch'}. They will be lost.`}
      confirmLabel="Discard changes" danger onConfirm={() => blocker.proceed()} onClose={() => blocker.reset()} />
  )

  return (
    <>
      <PageHeader title="Branch menu">
        {canManage && !editing && <Button onClick={() => setEditing(true)} disabled={!menu.data}>Edit prices</Button>}
        {editing && <Button variant="secondary" onClick={cancel}>Cancel</Button>}
        {editing && <Button disabled={!dirty || busy} onClick={() => void save()}>{busy ? 'Saving…' : `Save changes (${dirty})`}</Button>}
      </PageHeader>
      {leaveModal}
      {branches.length === 1 && <p className="-mt-4 mb-4 text-sm text-slate-500">{branch?.name}</p>}
      {canManage && <p className="-mt-2 mb-4 text-xs text-slate-500">Names, sizes and base prices are shared by all branches and set on the <Link className="underline" to="/admin/menu">Menu</Link> page.</p>}
      {done && <Notice tone="success">Prices updated</Notice>}
      <FormError error={error} />
      <div className="mb-4 flex flex-wrap items-end gap-3">
        {branches.length > 1 && (
          <div className="w-56"><Field label="Branch"><Select value={branchId} onChange={(e) => chooseBranch(e.target.value)}>
            {branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
          </Select></Field></div>
        )}
        <div className="w-56"><Field label="Category"><Select value={categoryId} onChange={(e) => setCategoryId(e.target.value)}>
          <option value="">All categories</option>
          {menu.data?.categories.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
        </Select></Field></div>
        <div className="w-56"><Field label="Search"><Input type="search" value={search} onChange={(e) => setSearch(e.target.value)} placeholder="Item name" /></Field></div>
        <label className="flex items-center gap-2 pb-2 text-sm"><input type="checkbox" checked={unavailableOnly} onChange={(e) => setUnavailableOnly(e.target.checked)} /> Unavailable only</label>
      </div>
      <Status loading={menu.loading && !menu.data} error={menu.error} onRetry={menu.reload} />
      {menu.data && !cats.length && (
        <p className="rounded-md border border-dashed border-slate-300 p-6 text-center text-sm text-slate-500">
          {menu.data.categories.length ? 'No items match this filter.' : <>No menu items yet. Add them on the <Link className="underline" to="/admin/menu">Menu</Link> page.</>}
        </p>
      )}
      {!!cats.length && (
        <div className="overflow-x-auto rounded-lg border border-slate-200 bg-white">
          <table className="w-full text-left text-sm">
            <thead className="bg-slate-50 text-slate-600">
              <tr><th className="p-3">Item</th><th className="p-3">Size</th><th className="p-3 text-right">Base price</th><th className="p-3 text-right">Branch price</th><th className="p-3">Available</th><th className="p-3"><span className="sr-only">Tax</span></th></tr>
            </thead>
            {cats.map((c) => (
              <tbody key={c.id}>
                <tr className="border-t border-slate-200 bg-slate-50"><td colSpan={6} className="p-3 font-semibold">{c.name}</td></tr>
                {c.items.flatMap((item) => item.variants.map((v, vi) => {
                  const change = changes[v.id]
                  const available = change?.is_available ?? v.is_available
                  const onlyRegular = item.variants.length === 1 && v.name === 'Regular'
                  const taxNames = item.tax_profile_ids.map(taxName).filter(Boolean)
                  const err = rowError(v.id)
                  return (
                    <tr key={v.id} className={`border-t border-slate-100 align-top ${change ? 'bg-amber-50/50' : ''}`}>
                      <td className="p-3">{vi === 0 && <><span className="font-medium">{item.name}</span><span className="block text-xs text-slate-500">{taxNames.length ? taxNames.join(', ') : item.tax_profile_ids.length ? `${item.tax_profile_ids.length} tax` : 'No tax'}</span></>}</td>
                      <td className="p-3">{onlyRegular ? '' : v.name}</td>
                      <td className="p-3 text-right tabular-nums text-slate-500">{formatRs(v.base_price)}</td>
                      <td className="p-3 text-right tabular-nums">
                        {editing ? (
                          <div className="ml-auto w-36">
                            <MoneyInput aria-label={`Branch price: ${item.name} ${v.name}`} placeholder={v.base_price} value={change?.price ?? (v.is_overridden ? v.price : '')} invalid={!!err}
                              onChange={(e) => setChange(v, { price: e.target.value })} />
                            {err && <span className="block text-left text-xs text-red-700">{err[0]}</span>}
                          </div>
                        ) : <>{formatRs(v.price)} {v.is_overridden && <Badge tone="amber">Custom</Badge>}</>}
                      </td>
                      <td className="p-3">
                        {editing
                          ? <Toggle label={`Available: ${item.name} ${v.name}`} srOnlyLabel checked={available} onChange={(on) => setChange(v, { is_available: on })} />
                          : <Badge tone={v.is_available ? 'green' : 'grey'}>{v.is_available ? 'Available' : 'Unavailable'}</Badge>}
                      </td>
                      <td className="p-3 text-right">{vi === 0 && canManage && !editing && <Button variant="secondary" onClick={() => setTaxItem(item)}>Tax</Button>}</td>
                    </tr>
                  )
                }))}
              </tbody>
            ))}
          </table>
        </div>
      )}
      {taxItem && branch && (
        <TaxModal branchId={branchId} branchName={branch.name} item={taxItem} profiles={(taxes.data ?? []).filter((t) => t.is_active)}
          onClose={() => setTaxItem(null)} onSaved={() => { setTaxItem(null); menu.reload() }} />
      )}
    </>
  )
}

function TaxModal({ branchId, branchName, item, profiles, onClose, onSaved }: { branchId: string; branchName: string; item: BranchMenuItem; profiles: TaxProfile[]; onClose: () => void; onSaved: () => void }) {
  const [selected, setSelected] = useState<string[]>(item.tax_profile_ids)
  const { busy, error, run } = useSubmit()
  const save = async () => {
    if (await run(() => api(`/branches/${branchId}/menu-items/${item.id}/tax-profiles`, { method: 'PUT', body: { tax_profile_ids: selected } }))) onSaved()
  }
  return (
    <Modal title={`Tax for ${item.name} at ${branchName}`} onClose={onClose}>
      <div className="space-y-3">
        <FormError error={error} />
        {!profiles.length ? (
          <p className="text-sm text-slate-600">This branch has no active taxes. Add them on <Link className="underline" to="/admin/tax">Taxes &amp; charges</Link>.</p>
        ) : (
          <fieldset className="space-y-2">
            <legend className="sr-only">Taxes</legend>
            {profiles.map((t) => {
              const on = selected.includes(t.id)
              return (
                <Toggle key={t.id} checked={on} disabled={!on && selected.length >= 5}
                  label={`${t.tax_name} · ${Number(t.rate)}% · ${t.is_inclusive ? 'Included in price' : 'Added to price'}`}
                  onChange={(v) => setSelected(v ? [...selected, t.id] : selected.filter((x) => x !== t.id))} />
              )
            })}
            <p className="text-xs text-slate-500">Up to 5. Leave all unticked for no tax at this branch.</p>
          </fieldset>
        )}
        <div className="flex justify-end gap-2 pt-2">
          <Button variant="secondary" onClick={onClose}>Cancel</Button>
          {!!profiles.length && <Button disabled={busy} onClick={() => void save()}>{busy ? 'Saving…' : 'Save'}</Button>}
        </div>
      </div>
    </Modal>
  )
}
