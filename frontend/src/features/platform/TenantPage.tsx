import { useCallback, useState } from 'react'
import { Link, useLocation, useParams } from 'react-router-dom'
import { api } from '../../shared/api'
import { formatDateTime, formatRs } from '../../shared/format'
import { useLoad, useSubmit } from '../../shared/hooks'
import { Badge, Button, Card, Field, FormError, Modal, Notice, PageHeader, Select, Status, Textarea, Toggle } from '../../shared/ui'
import { AuditTable } from './CatalogPages'
import { TenantLastBackup } from './BackupsPage'
import { usePlatform } from './platformContext'
import { STATUS_TONE, type PlatformModule, type TenantDetail } from './platformShared'
import { usePlans } from './platformShared'

export default function TenantPage() {
  const { tenantId = '' } = useParams()
  const { can } = usePlatform()
  const location = useLocation()
  const [stats, setStats] = useState(false)
  const loaded = useLoad(useCallback(() => api<TenantDetail>(`/tenants/${tenantId}`, { platform: true, query: { stats: stats ? 1 : undefined } }), [tenantId, stats]))
  const [modal, setModal] = useState<null | 'status' | 'plan'>(null)
  const [notice, setNotice] = useState<string | null>(null)
  const [tab, setTab] = useState<'history' | 'audit'>('history')
  const t = loaded.data
  if (!t) return <Status loading={loaded.loading} error={loaded.error} onRetry={loaded.reload} />
  const manage = can('platform.tenants.manage')
  const created = (location.state as { ownerCommand?: string } | null)?.ownerCommand
  const done = (text: string) => { setModal(null); setNotice(text); loaded.reload() }
  return (
    <div>
      <p className="mb-2 text-sm"><Link className="underline" to="/platform/tenants">← Tenants</Link></p>
      <PageHeader title={t.name}>
        {manage && <Button variant="secondary" onClick={() => setModal('plan')}>Change plan</Button>}
        {manage && <Button variant="secondary" onClick={() => setModal('status')}>Change status</Button>}
      </PageHeader>
      {created && <Notice tone="success">Tenant created. To give the owner a login, run on the server: <code className="ml-1 rounded bg-white px-1">{created}</code></Notice>}
      {notice && <Notice tone="success">{notice}</Notice>}
      <div className="grid gap-4 lg:grid-cols-2">
        <Card title="Tenant">
          <dl className="grid grid-cols-[8rem_1fr] gap-y-1 text-sm">
            <dt className="text-slate-500">Code</dt><dd className="font-mono">{t.code}</dd>
            <dt className="text-slate-500">Slug</dt><dd className="font-mono">{t.slug}</dd>
            <dt className="text-slate-500">Status</dt><dd><Badge tone={STATUS_TONE[t.status] ?? 'grey'}>{t.status}</Badge></dd>
            <dt className="text-slate-500">Domain</dt><dd>{t.primary_domain ?? '—'}</dd>
            <dt className="text-slate-500">Plan</dt><dd>{t.subscription ? `${t.subscription.plan_name} (${t.subscription.status})` : '—'}</dd>
            <dt className="text-slate-500">Created</dt><dd>{formatDateTime(t.created_at)}</dd>
            <dt className="text-slate-500">Setup</dt>
            <dd>{t.provisioning ? `${t.provisioning.status}${t.provisioning.step ? ` · ${t.provisioning.step}` : ''}` : '—'}{t.provisioning?.error_message && <span className="block text-xs text-red-700">{t.provisioning.error_message}</span>}</dd>
            {can('platform.backups.view') && <><dt className="text-slate-500">Last backup</dt><dd><TenantLastBackup tenantId={t.id} /></dd></>}
          </dl>
          <p className="mt-3 text-xs text-slate-500">Owner login: <code className="rounded bg-slate-100 px-1">{t.owner_command}</code></p>
        </Card>
        <Card title="Usage">
          {t.stats ? (
            <dl className="grid grid-cols-[8rem_1fr] gap-y-1 text-sm">
              <dt className="text-slate-500">Businesses</dt><dd>{t.stats.businesses}</dd><dt className="text-slate-500">Branches</dt><dd>{t.stats.branches}</dd>
              <dt className="text-slate-500">Users</dt><dd>{t.stats.users}</dd><dt className="text-slate-500">Orders (30 days)</dt><dd>{t.stats.orders_30d}</dd>
            </dl>
          ) : <Button variant="secondary" disabled={loaded.loading} onClick={() => setStats(true)}>{loaded.loading ? 'Loading…' : 'Load usage counts'}</Button>}
        </Card>
      </div>
      <ModulesCard key={JSON.stringify(t.module_licenses)} tenant={t} manage={manage} onSaved={() => done('Modules saved.')} />
      <Card>
        <div className="mb-3 flex gap-2" role="tablist">
          <button role="tab" aria-selected={tab === 'history'} className={`rounded-md px-3 py-1.5 text-sm ${tab === 'history' ? 'bg-slate-900 text-white' : 'bg-slate-100'}`} onClick={() => setTab('history')}>Status history</button>
          <button role="tab" aria-selected={tab === 'audit'} className={`rounded-md px-3 py-1.5 text-sm ${tab === 'audit' ? 'bg-slate-900 text-white' : 'bg-slate-100'}`} onClick={() => setTab('audit')}>Audit</button>
        </div>
        {tab === 'history' ? (
          t.status_history.length === 0 ? <p className="text-sm text-slate-500">No changes yet.</p> : (
            <ul className="space-y-2 text-sm">{t.status_history.map((h, i) => (
              <li key={i}><span className="text-slate-500">{formatDateTime(h.created_at)}</span> · {h.old_status ?? '—'} → <strong>{h.new_status}</strong>{h.changed_by && ` by ${h.changed_by}`}{h.reason && <span className="block text-xs text-slate-600">{h.reason}</span>}</li>
            ))}</ul>
          )
        ) : <AuditTable rows={t.audit} />}
      </Card>
      {modal === 'status' && <StatusModal tenant={t} onClose={() => setModal(null)} onDone={() => done('Status changed.')} />}
      {modal === 'plan' && <PlanModal tenant={t} onClose={() => setModal(null)} onDone={() => done('Plan changed.')} />}
    </div>
  )
}

function ModulesCard({ tenant, manage, onSaved }: { tenant: TenantDetail; manage: boolean; onSaved: () => void }) {
  const modules = useLoad(useCallback(() => api<PlatformModule[]>('/modules', { platform: true }), []))
  const plans = usePlans()
  const planModules = new Set(plans.data?.find((p) => p.code === tenant.subscription?.plan_code)?.modules ?? [])
  const licensed = new Map(tenant.module_licenses.map((l) => [l.code, l.status === 'active']))
  const [changes, setChanges] = useState<Record<string, boolean>>({})
  const { busy, error, run } = useSubmit()
  const dirty = Object.keys(changes).length > 0
  return (
    <Card title="Modules">
      <FormError error={error} />
      <Status loading={modules.loading} error={modules.error} onRetry={modules.reload} />
      <ul className="grid gap-2 sm:grid-cols-2">
        {(modules.data ?? []).map((m) => {
          const inPlan = planModules.has(m.code)
          const on = changes[m.code] ?? licensed.get(m.code) ?? false
          return (
            <li key={m.code} className="rounded-md border border-slate-200 p-2 text-sm">
              <div className="flex items-center justify-between gap-2">
                <span><strong>{m.name}</strong> <span className="font-mono text-xs text-slate-500">{m.code}</span></span>
                {inPlan ? <Badge tone="blue">in plan</Badge> : <Toggle label={`Add-on ${m.name}`} srOnlyLabel checked={on} disabled={!manage || busy} onChange={(v) => setChanges((c) => ({ ...c, [m.code]: v }))} />}
              </div>
              {m.requires.length > 0 && <p className="text-xs text-slate-500">Needs {m.requires.join(', ')}</p>}
              {tenant.modules.includes(m.code) && <p className="text-xs text-emerald-700">Entitled now</p>}
            </li>
          )
        })}
      </ul>
      {manage && dirty && (
        <div className="mt-3 flex justify-end gap-2">
          <Button variant="secondary" onClick={() => setChanges({})}>Discard</Button>
          <Button disabled={busy} onClick={async () => {
            const body = { modules: Object.entries(changes).map(([code, enabled]) => ({ code, enabled })) }
            if (await run(() => api(`/tenants/${tenant.id}/modules`, { platform: true, method: 'PUT', body }))) onSaved()
          }}>{busy ? 'Saving…' : 'Save modules'}</Button>
        </div>
      )}
    </Card>
  )
}

function StatusModal({ tenant, onClose, onDone }: { tenant: TenantDetail; onClose: () => void; onDone: () => void }) {
  const options = ['active', 'suspended', 'cancelled'].filter((s) => s !== tenant.status)
  const [status, setStatus] = useState(options[0])
  const [reason, setReason] = useState('')
  const { busy, error, fields, run } = useSubmit()
  return (
    <Modal title="Change status" onClose={onClose}>
      <div className="space-y-3">
        <FormError error={error} />
        <Field label="New status" error={fields.status}><Select value={status} onChange={(e) => setStatus(e.target.value)}>{options.map((s) => <option key={s} value={s}>{s}</option>)}</Select></Field>
        {status !== 'active' && <p className="text-sm text-amber-800">Staff at this restaurant can’t use the system while it is {status}.</p>}
        <Field label="Reason" error={fields.reason}><Textarea required maxLength={255} value={reason} onChange={(e) => setReason(e.target.value)} /></Field>
        <div className="flex justify-end gap-2">
          <Button variant="secondary" onClick={onClose}>Cancel</Button>
          <Button variant={status === 'active' ? 'primary' : 'danger'} disabled={busy || !reason.trim()} onClick={async () => { if (await run(() => api(`/tenants/${tenant.id}/status`, { platform: true, method: 'POST', body: { status, reason: reason.trim() } }))) onDone() }}>{busy ? 'Saving…' : 'Change status'}</Button>
        </div>
      </div>
    </Modal>
  )
}

function PlanModal({ tenant, onClose, onDone }: { tenant: TenantDetail; onClose: () => void; onDone: () => void }) {
  const plans = usePlans()
  const [code, setCode] = useState(tenant.subscription?.plan_code ?? '')
  const { busy, error, fields, run } = useSubmit()
  return (
    <Modal title="Change plan" onClose={busy ? () => undefined : onClose}>
      <div className="space-y-3">
        <FormError error={error} />
        <Field label="Plan" error={fields.plan_code}><Select value={code} onChange={(e) => setCode(e.target.value)}>
          {(plans.data ?? []).filter((p) => p.status === 'active').map((p) => <option key={p.code} value={p.code}>{p.name} ({formatRs(p.base_price)} / {p.billing_cycle})</option>)}
        </Select></Field>
        {busy && <p className="text-sm text-slate-600" role="status">Updating the plan and permissions… this takes a few seconds.</p>}
        <div className="flex justify-end gap-2">
          <Button variant="secondary" disabled={busy} onClick={onClose}>Cancel</Button>
          <Button disabled={busy || !code || code === tenant.subscription?.plan_code} onClick={async () => { if (await run(() => api(`/tenants/${tenant.id}/plan`, { platform: true, method: 'PUT', body: { plan_code: code } }))) onDone() }}>{busy ? 'Saving…' : 'Change plan'}</Button>
        </div>
      </div>
    </Modal>
  )
}
