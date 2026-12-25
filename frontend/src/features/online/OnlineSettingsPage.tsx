import { useCallback, useState } from 'react'
import { api } from '../../shared/api'
import { formatRs } from '../../shared/format'
import { useLoad, useSubmit } from '../../shared/hooks'
import { Badge, Button, Card, ConfirmModal, Field, FormError, Input, Modal, MoneyInput, Notice, PageHeader, Select, Status, Textarea, Toggle } from '../../shared/ui'
import { useAuth } from '../../shared/use-auth'
import { useInventoryBranch } from '../inventory/inventoryShared'
import type { OnlineSettings, Zone } from './onlineShared'

/** /admin/online (m13-spec §b decisions 1–2): branch store settings and delivery zones (archive, never delete). */
export default function OnlineSettingsPage() {
  const { branchesFor, me } = useAuth()
  const { branches, branchId, setBranchId } = useInventoryBranch('online.view')
  const manage = branchesFor('online.manage').some((b) => b.id === branchId)
  const settings = useLoad(useCallback(() => (branchId ? api<OnlineSettings>(`/branches/${branchId}/online/settings`) : Promise.resolve(null)), [branchId]))

  return (
    <div>
      <PageHeader title="Online ordering" />
      {branches.length > 1 && <div className="mb-3 w-56"><Field label="Branch"><Select value={branchId} onChange={(e) => setBranchId(e.target.value)}>{branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</Select></Field></div>}
      <Status loading={settings.loading} error={settings.error} onRetry={settings.reload} />
      {settings.data && <SettingsForm key={`${branchId}:${settings.data.updated_at}`} branchId={branchId} s={settings.data} tenant={me?.tenant.slug ?? ''} manage={manage} onSaved={settings.reload} />}
      {branchId && <Zones key={branchId} branchId={branchId} manage={manage} />}
    </div>
  )
}

/** Public store address: /o/{tenant}/{slug} (the tenant segment becomes X-Tenant). */
function storeUrl(tenant: string, slug: string) {
  return `${window.location.origin}/o/${encodeURIComponent(tenant)}/${encodeURIComponent(slug)}`
}

function SettingsForm({ branchId, s, tenant, manage, onSaved }: { branchId: string; s: OnlineSettings; tenant: string; manage: boolean; onSaved: () => void }) {
  const [f, setF] = useState({
    public_slug: s.public_slug ?? '', enabled: s.enabled, accepting_orders: s.accepting_orders, pickup_enabled: s.pickup_enabled,
    delivery_enabled: s.delivery_enabled, minimum_order: s.minimum_order, pickup_prep_minutes: String(s.pickup_prep_minutes), delivery_minutes: String(s.delivery_minutes),
  })
  const [saved, setSaved] = useState(false)
  const sub = useSubmit()
  const flag = (k: 'enabled' | 'accepting_orders' | 'pickup_enabled' | 'delivery_enabled') => (v: boolean) => setF((p) => ({ ...p, [k]: v }))
  const text = (k: 'public_slug' | 'minimum_order' | 'pickup_prep_minutes' | 'delivery_minutes') => (e: { target: { value: string } }) => setF((p) => ({ ...p, [k]: e.target.value }))
  const slugOk = /^[a-z0-9-]{3,60}$/.test(f.public_slug)
  const save = async () => {
    setSaved(false)
    const ok = await sub.run(() => api(`/branches/${branchId}/online/settings`, { method: 'PUT', body: {
      ...f, public_slug: f.public_slug || undefined, minimum_order: f.minimum_order || '0',
      pickup_prep_minutes: Number(f.pickup_prep_minutes || 0), delivery_minutes: Number(f.delivery_minutes || 0),
    } }))
    if (ok) { setSaved(true); onSaved() }
  }

  return (
    <Card title="Store">
      <div className="mb-3 flex flex-wrap items-center gap-2 text-sm">
        {!s.configured && <Badge tone="grey">Not set up yet</Badge>}
        {s.configured && <Badge tone={s.open ? 'green' : 'amber'}>{s.open ? 'Open for orders' : 'Not taking orders'}</Badge>}
        {s.configured && s.public_slug && s.enabled && <a className="text-sky-700 underline" href={storeUrl(tenant, s.public_slug)} target="_blank" rel="noreferrer">{storeUrl(tenant, s.public_slug)}</a>}
      </div>
      {saved && <Notice tone="success">Saved.</Notice>}
      <fieldset disabled={!manage} className="grid gap-3 sm:grid-cols-2">
        <Field label="Store web address (a–z, 0–9 and -)" error={sub.fields.public_slug}>
          <Input value={f.public_slug} maxLength={60} onChange={text('public_slug')} placeholder="colombo-main" />
        </Field>
        <Field label="Minimum order" error={sub.fields.minimum_order}><MoneyInput value={f.minimum_order} onChange={text('minimum_order')} inputMode="decimal" /></Field>
        <Field label="Pickup prep time (minutes)" error={sub.fields.pickup_prep_minutes}><Input type="number" min={0} max={600} value={f.pickup_prep_minutes} onChange={text('pickup_prep_minutes')} /></Field>
        <Field label="Delivery time (minutes)" error={sub.fields.delivery_minutes}><Input type="number" min={0} max={600} value={f.delivery_minutes} onChange={text('delivery_minutes')} /></Field>
        <div className="space-y-2 sm:col-span-2">
          <Toggle label="Online store on" checked={f.enabled} onChange={flag('enabled')} disabled={!manage} />
          <Toggle label="Taking orders now" checked={f.accepting_orders} onChange={flag('accepting_orders')} disabled={!manage} />
          <Toggle label="Pickup" checked={f.pickup_enabled} onChange={flag('pickup_enabled')} disabled={!manage} />
          <Toggle label="Delivery" checked={f.delivery_enabled} onChange={flag('delivery_enabled')} disabled={!manage} />
        </div>
      </fieldset>
      <p className="mt-2 text-xs text-slate-500">Customers pay at the counter or on delivery. Menu items appear online only when their channels include Online.</p>
      <div className="mt-3"><FormError error={sub.error} /></div>
      {manage && <div className="mt-3 flex justify-end"><Button disabled={sub.busy || (!s.configured && !slugOk)} onClick={() => void save()}>{sub.busy ? 'Saving…' : 'Save'}</Button></div>}
    </Card>
  )
}

function Zones({ branchId, manage }: { branchId: string; manage: boolean }) {
  const [status, setStatus] = useState<'active' | 'archived'>('active')
  const zones = useLoad(useCallback(() => api<Zone[]>(`/branches/${branchId}/online/zones`, { query: { status } }), [branchId, status]))
  const [modal, setModal] = useState<null | 'new' | { edit: Zone } | { archive: Zone }>(null)
  const done = () => { setModal(null); zones.reload() }
  const rows = zones.data ?? []

  return (
    <Card title="Delivery zones">
      <div className="mb-3 flex flex-wrap items-end justify-between gap-2">
        <div className="w-40"><Field label="Show"><Select value={status} onChange={(e) => setStatus(e.target.value as 'active' | 'archived')}><option value="active">Active</option><option value="archived">Archived</option></Select></Field></div>
        {manage && <Button onClick={() => setModal('new')}>Add zone</Button>}
      </div>
      <Status loading={zones.loading} error={zones.error} empty={!zones.loading && !rows.length} onRetry={zones.reload} />
      {rows.length > 0 && (
        <div className="overflow-x-auto">
          <table className="w-full text-sm">
            <thead><tr className="border-b text-left text-slate-500"><th className="py-2">Zone</th><th>Delivery fee</th><th>Minimum order</th><th>Area</th><th /></tr></thead>
            <tbody>
              {rows.map((z) => (
                <tr key={z.id} className="border-b last:border-0">
                  <td className="py-2 font-medium">{z.name}</td>
                  <td className="tabular-nums">{formatRs(z.delivery_fee)}</td>
                  <td className="tabular-nums">{z.minimum_order ? formatRs(z.minimum_order) : <span className="text-slate-500">Store minimum</span>}</td>
                  <td className="max-w-xs truncate text-slate-600">{z.boundary_description}</td>
                  <td className="text-right">
                    {manage && (z.status === 'active'
                      ? <span className="flex justify-end gap-2"><Button variant="secondary" onClick={() => setModal({ edit: z })}>Edit</Button><Button variant="secondary" onClick={() => setModal({ archive: z })}>Archive</Button></span>
                      : <RestoreButton branchId={branchId} z={z} onDone={done} />)}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
      {(modal === 'new' || (modal && 'edit' in modal)) && <ZoneForm branchId={branchId} z={modal === 'new' ? null : modal.edit} onClose={() => setModal(null)} onDone={done} />}
      {modal && typeof modal === 'object' && 'archive' in modal && <ArchiveZone branchId={branchId} z={modal.archive} onClose={() => setModal(null)} onDone={done} />}
    </Card>
  )
}

function RestoreButton({ branchId, z, onDone }: { branchId: string; z: Zone; onDone: () => void }) {
  const s = useSubmit()
  return (
    <span className="flex flex-col items-end gap-1">
      <Button variant="secondary" disabled={s.busy} onClick={() => void s.run(() => api(`/branches/${branchId}/online/zones/${z.id}`, { method: 'PATCH', body: { status: 'active' } })).then((ok) => ok && onDone())}>Restore</Button>
      {s.error && <span className="text-xs text-red-700">{s.fields.name?.[0] ?? s.error}</span>}
    </span>
  )
}

function ArchiveZone({ branchId, z, onClose, onDone }: { branchId: string; z: Zone; onClose: () => void; onDone: () => void }) {
  const s = useSubmit()
  return (
    <ConfirmModal title={`Archive ${z.name}?`} danger confirmLabel="Archive" busy={s.busy} error={s.error} onClose={onClose}
      body={<p>Customers can no longer pick this zone. Past orders keep it. You can restore it later.</p>}
      onConfirm={() => void s.run(() => api(`/branches/${branchId}/online/zones/${z.id}`, { method: 'PATCH', body: { status: 'archived' } })).then((ok) => ok && onDone())} />
  )
}

function ZoneForm({ branchId, z, onClose, onDone }: { branchId: string; z: Zone | null; onClose: () => void; onDone: () => void }) {
  const [f, setF] = useState({ name: z?.name ?? '', delivery_fee: z?.delivery_fee ?? '', minimum_order: z?.minimum_order ?? '', boundary_description: z?.boundary_description ?? '', sort_order: String(z?.sort_order ?? 0) })
  const set = (k: keyof typeof f) => (e: { target: { value: string } }) => setF((p) => ({ ...p, [k]: e.target.value }))
  const s = useSubmit()
  const save = () => s.run(async () => {
    const body = { name: f.name.trim(), delivery_fee: f.delivery_fee || '0', minimum_order: f.minimum_order.trim() || null, boundary_description: f.boundary_description.trim() || null, sort_order: Number(f.sort_order || 0) }
    await api(z ? `/branches/${branchId}/online/zones/${z.id}` : `/branches/${branchId}/online/zones`, { method: z ? 'PATCH' : 'POST', body })
    onDone()
  })
  return (
    <Modal title={z ? `Edit ${z.name}` : 'Add delivery zone'} onClose={onClose}>
      <div className="space-y-3">
        <Field label="Name" error={s.fields.name}><Input maxLength={120} value={f.name} onChange={set('name')} placeholder="Colombo 03–05" /></Field>
        <div className="grid grid-cols-2 gap-3">
          <Field label="Delivery fee" error={s.fields.delivery_fee}><MoneyInput inputMode="decimal" value={f.delivery_fee} onChange={set('delivery_fee')} /></Field>
          <Field label="Minimum order (optional)" error={s.fields.minimum_order}><MoneyInput inputMode="decimal" value={f.minimum_order} onChange={set('minimum_order')} placeholder="Store minimum" /></Field>
        </div>
        <Field label="Area covered (shown to customers)" error={s.fields.boundary_description}><Textarea maxLength={500} value={f.boundary_description} onChange={set('boundary_description')} /></Field>
        <div className="w-32"><Field label="Sort order" error={s.fields.sort_order}><Input type="number" min={0} value={f.sort_order} onChange={set('sort_order')} /></Field></div>
        <FormError error={s.error} />
        <div className="flex justify-end gap-2"><Button variant="secondary" onClick={onClose}>Cancel</Button><Button disabled={s.busy || !f.name.trim()} onClick={() => void save()}>Save</Button></div>
      </div>
    </Modal>
  )
}
