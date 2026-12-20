import { useCallback, useEffect, useState, type FormEvent } from 'react'
import { Link, useNavigate } from 'react-router-dom'
import { api, apiPage } from '../../shared/api'
import { formatDateTime, formatRs } from '../../shared/format'
import { useLoad, useSubmit } from '../../shared/hooks'
import { Badge, Button, Field, FormError, Input, Modal, PageHeader, Pagination, Select, Status } from '../../shared/ui'
import { usePlatform } from './platformContext'
import { STATUS_TONE, usePlans, type TenantRow } from './platformShared'

export default function TenantsPage() {
  const { can } = usePlatform()
  const navigate = useNavigate()
  const [text, setText] = useState('')
  const [q, setQ] = useState('')
  const [status, setStatus] = useState('')
  const [page, setPage] = useState(1)
  const [creating, setCreating] = useState(false)
  useEffect(() => { const t = setTimeout(() => { setQ(text.trim()); setPage(1) }, 300); return () => clearTimeout(t) }, [text])
  const list = useLoad(useCallback(() => apiPage<TenantRow>('/tenants', { platform: true, query: { q, status, page } }), [q, status, page]))
  const items = list.data?.items ?? []
  return (
    <div>
      <PageHeader title="Tenants">{can('platform.tenants.manage') && <Button onClick={() => setCreating(true)}>New tenant</Button>}</PageHeader>
      <div className="mb-4 flex flex-wrap gap-2">
        <div className="min-w-56 flex-1"><Input type="search" aria-label="Search tenants" placeholder="Name, slug or code" value={text} onChange={(e) => setText(e.target.value)} /></div>
        <div className="w-40"><Select aria-label="Status" value={status} onChange={(e) => { setStatus(e.target.value); setPage(1) }}>
          <option value="">All statuses</option>{['active', 'suspended', 'cancelled', 'pending', 'provisioning', 'failed'].map((s) => <option key={s} value={s}>{s}</option>)}
        </Select></div>
      </div>
      <Status loading={list.loading && !list.data} error={list.error} empty={!list.loading && !items.length} onRetry={list.reload} />
      {items.length > 0 && (
        <div className={`overflow-x-auto rounded-lg border border-slate-200 bg-white ${list.loading ? 'opacity-60' : ''}`}>
          <table className="w-full text-sm">
            <thead className="bg-slate-50 text-left text-xs text-slate-500"><tr><th className="px-3 py-2">Code</th><th className="px-3 py-2">Name</th><th className="px-3 py-2">Slug</th><th className="px-3 py-2">Plan</th><th className="px-3 py-2">Status</th><th className="px-3 py-2">Created</th></tr></thead>
            <tbody>{items.map((t) => (
              <tr key={t.id} className="border-t border-slate-100 hover:bg-slate-50">
                <td className="px-3 py-2 font-mono text-xs">{t.code}</td>
                <td className="px-3 py-2"><Link className="underline" to={`/platform/tenants/${t.id}`}>{t.name}</Link></td>
                <td className="px-3 py-2 font-mono text-xs">{t.slug}</td>
                <td className="px-3 py-2">{t.plan_code ?? '—'}</td>
                <td className="px-3 py-2"><Badge tone={STATUS_TONE[t.status] ?? 'grey'}>{t.status}</Badge>{t.provisioning_status && t.provisioning_status !== 'completed' && <span className="ml-1 text-xs text-slate-500">setup: {t.provisioning_status}</span>}</td>
                <td className="whitespace-nowrap px-3 py-2">{formatDateTime(t.created_at)}</td>
              </tr>
            ))}</tbody>
          </table>
        </div>
      )}
      {list.data && <Pagination page={page} total={list.data.meta.total} perPage={list.data.meta.per_page} onPage={setPage} />}
      {creating && <CreateTenant onClose={() => setCreating(false)} onCreated={(id, command) => navigate(`/platform/tenants/${id}`, { state: { ownerCommand: command } })} />}
    </div>
  )
}

type Created = TenantRow & { owner_command: string }

/** Provisioning runs synchronously in the request (decision: no queue worker), so show progress and block closing. */
function CreateTenant({ onClose, onCreated }: { onClose: () => void; onCreated: (id: string, command: string) => void }) {
  const plans = usePlans()
  const [form, setForm] = useState({ name: '', slug: '', plan_code: '', owner_name: '', owner_email: '' })
  const { busy, error, fields, run, code } = useSubmit()
  const set = (k: keyof typeof form) => (e: { target: { value: string } }) => setForm((f) => ({ ...f, [k]: e.target.value }))
  const active = (plans.data ?? []).filter((p) => p.status === 'active')
  const plan = form.plan_code || active[0]?.code || ''

  async function submit(e: FormEvent) {
    e.preventDefault()
    let made: Created | null = null
    await run(async () => { made = await api<Created>('/tenants', { platform: true, method: 'POST', body: { ...form, slug: form.slug.trim() || null, plan_code: plan } }) })
    const result = made as Created | null
    if (result) onCreated(result.id, result.owner_command)
  }

  return (
    <Modal title="New tenant" onClose={busy ? () => undefined : onClose}>
      <form className="space-y-3" onSubmit={submit}>
        <FormError error={error} />
        {code === 'provisioning_failed' && <p className="text-xs text-slate-600">The tenant was registered but setup stopped. Retry on the server with <code className="rounded bg-slate-100 px-1">php artisan rms:tenant:provision {form.slug || '<slug>'}</code>.</p>}
        <Field label="Restaurant name" error={fields.name}><Input required maxLength={255} value={form.name} onChange={set('name')} autoFocus /></Field>
        <Field label="Slug (optional)" error={fields.slug}><Input maxLength={60} pattern="[a-z0-9]([a-z0-9\-]*[a-z0-9])?" title="Lowercase letters, numbers and dashes" value={form.slug} onChange={set('slug')} /></Field>
        <Field label="Plan" error={fields.plan_code}>
          <Select required value={plan} onChange={set('plan_code')}>{active.map((p) => <option key={p.code} value={p.code}>{p.name} ({formatRs(p.base_price)} / {p.billing_cycle})</option>)}</Select>
        </Field>
        <div className="grid gap-3 sm:grid-cols-2">
          <Field label="Owner name" error={fields.owner_name}><Input required maxLength={255} value={form.owner_name} onChange={set('owner_name')} /></Field>
          <Field label="Owner email" error={fields.owner_email}><Input type="email" required maxLength={255} value={form.owner_email} onChange={set('owner_email')} /></Field>
        </div>
        <p className="text-xs text-slate-500">This doesn’t create the owner’s login. After setup you’ll get the command to run on the server.</p>
        {busy && <p className="text-sm text-slate-600" role="status">Setting up the database and modules… this can take up to a minute. Keep this window open.</p>}
        <div className="flex justify-end gap-2 pt-2">
          <Button variant="secondary" disabled={busy} onClick={onClose}>Cancel</Button>
          <Button type="submit" disabled={busy || !plan}>{busy ? 'Creating…' : 'Create tenant'}</Button>
        </div>
      </form>
    </Modal>
  )
}
