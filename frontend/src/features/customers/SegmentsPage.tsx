import { useCallback, useState } from 'react'
import { Link } from 'react-router-dom'
import { api, apiDownload, apiPage } from '../../shared/api'
import { formatRs } from '../../shared/format'
import { useLoad, useSubmit } from '../../shared/hooks'
import { Badge, Button, ConfirmModal, Field, FormError, Input, Modal, MoneyInput, Notice, PageHeader, Pagination, Select, Status } from '../../shared/ui'
import { useAuth } from '../../shared/use-auth'
import type { LoyaltyProgram } from './customersShared'

type Rules = { tier_ids?: string[]; last_visit_before?: string | null; last_visit_after?: string | null; spend_min?: string | null; spend_max?: string | null; visits_min?: number | null; visits_max?: number | null; opt_in?: boolean | null }
type Segment = { id: string; name: string; rules: Rules; promotion_id: string | null; customer_count: number }
type SegmentCustomer = { id: string; customer_code: string; name: string; phone: string | null; email: string | null; marketing_consent: boolean; points_balance: number; visit_count: number; total_spend: string; last_visit_on: string | null }

function describe(r: Rules, tierName: (id: string) => string) {
  const parts: string[] = []
  if (r.tier_ids?.length) parts.push(`Tier: ${r.tier_ids.map(tierName).join(', ')}`)
  if (r.last_visit_after) parts.push(`Visited after ${r.last_visit_after}`)
  if (r.last_visit_before) parts.push(`Last visit before ${r.last_visit_before}`)
  if (r.spend_min != null) parts.push(`Spend ≥ ${formatRs(r.spend_min)}`)
  if (r.spend_max != null) parts.push(`Spend ≤ ${formatRs(r.spend_max)}`)
  if (r.visits_min != null) parts.push(`Visits ≥ ${r.visits_min}`)
  if (r.visits_max != null) parts.push(`Visits ≤ ${r.visits_max}`)
  if (r.opt_in != null) parts.push(r.opt_in ? 'Opted in' : 'Not opted in')
  return parts.length ? parts.join(' · ') : 'All customers'
}

/** /admin/segments (m12-spec §a decision 4): saved filters, preview, CSV export of opted-in contacts. */
export default function SegmentsPage() {
  const { can } = useAuth()
  const manage = can('customers.campaigns')
  const loaded = useLoad(useCallback(() => api<Segment[]>('/customer-segments'), []))
  const program = useLoad(useCallback(() => api<LoyaltyProgram>('/loyalty/program').catch(() => null), []))
  const tiers = program.data?.tiers ?? []
  const tierName = (id: string) => tiers.find((t) => t.id === id)?.name ?? 'removed tier'
  const [modal, setModal] = useState<null | 'new' | { edit: Segment } | { del: Segment } | { preview: Segment }>(null)
  const [notice, setNotice] = useState<string | null>(null)
  const [exportError, setExportError] = useState<string | null>(null)
  const del = useSubmit()

  async function exportCsv(s: Segment) {
    setExportError(null)
    try { await apiDownload(`/customer-segments/${s.id}/export`, {}, `segment-${s.name}.csv`) } catch (e) { setExportError((e as Error).message) }
  }

  return (
    <div>
      <PageHeader title="Customer segments">{manage && <Button onClick={() => setModal('new')}>New segment</Button>}</PageHeader>
      {notice && <Notice tone="success">{notice}</Notice>}
      <FormError error={exportError} />
      <Status loading={loaded.loading} error={loaded.error} empty={loaded.data?.length === 0} onRetry={loaded.reload} />
      {loaded.data && loaded.data.length > 0 && (
        <ul className="divide-y divide-slate-100 rounded-lg border border-slate-200 bg-white">
          {loaded.data.map((s) => (
            <li key={s.id} className="flex flex-wrap items-center justify-between gap-3 p-3 text-sm">
              <div>
                <p className="font-medium">{s.name} <Badge tone="blue">{s.customer_count} customers</Badge></p>
                <p className="text-xs text-slate-500">{describe(s.rules, tierName)}</p>
              </div>
              <div className="flex flex-wrap gap-2">
                <Button variant="secondary" onClick={() => setModal({ preview: s })}>Preview</Button>
                {manage && <Button variant="secondary" onClick={() => void exportCsv(s)}>Export CSV</Button>}
                {manage && <Button variant="secondary" onClick={() => setModal({ edit: s })}>Edit</Button>}
                {manage && <Button variant="danger" onClick={() => { del.clear(); setModal({ del: s }) }}>Delete</Button>}
              </div>
            </li>
          ))}
        </ul>
      )}
      <p className="mt-3 text-xs text-slate-500">Exports include only customers who agreed to marketing messages.</p>
      {(modal === 'new' || (modal && typeof modal === 'object' && 'edit' in modal)) && (
        <SegmentForm segment={modal === 'new' ? null : modal.edit} tiers={tiers} onClose={() => setModal(null)} onSaved={() => { setModal(null); setNotice('Segment saved.'); loaded.reload() }} />
      )}
      {modal && typeof modal === 'object' && 'del' in modal && (
        <ConfirmModal title="Delete segment" danger body={`Delete “${modal.del.name}”? Customers are not affected.`} confirmLabel="Delete" busy={del.busy} error={del.error}
          onClose={() => setModal(null)} onConfirm={async () => { const s = modal.del; if (await del.run(() => api(`/customer-segments/${s.id}`, { method: 'DELETE' }))) { setModal(null); setNotice('Segment deleted.'); loaded.reload() } }} />
      )}
      {modal && typeof modal === 'object' && 'preview' in modal && <PreviewModal segment={modal.preview} onClose={() => setModal(null)} />}
    </div>
  )
}

function SegmentForm({ segment, tiers, onClose, onSaved }: { segment: Segment | null; tiers: LoyaltyProgram['tiers']; onClose: () => void; onSaved: () => void }) {
  const r = segment?.rules ?? {}
  const [name, setName] = useState(segment?.name ?? '')
  const [tierIds, setTierIds] = useState<string[]>(r.tier_ids ?? [])
  const [after, setAfter] = useState(r.last_visit_after ?? '')
  const [before, setBefore] = useState(r.last_visit_before ?? '')
  const [spendMin, setSpendMin] = useState(r.spend_min ?? '')
  const [spendMax, setSpendMax] = useState(r.spend_max ?? '')
  const [visitsMin, setVisitsMin] = useState(r.visits_min != null ? String(r.visits_min) : '')
  const [visitsMax, setVisitsMax] = useState(r.visits_max != null ? String(r.visits_max) : '')
  const [optIn, setOptIn] = useState(r.opt_in == null ? '' : r.opt_in ? 'yes' : 'no')
  const { busy, error, fields, run } = useSubmit()
  const num = (v: string) => (v === '' ? null : Number(v))

  async function save() {
    const body = {
      name: name.trim(), promotion_id: segment?.promotion_id ?? null,
      rules: { tier_ids: tierIds, last_visit_after: after || null, last_visit_before: before || null, spend_min: spendMin || null, spend_max: spendMax || null, visits_min: num(visitsMin), visits_max: num(visitsMax), opt_in: optIn === '' ? null : optIn === 'yes' },
    }
    if (await run(() => api(segment ? `/customer-segments/${segment.id}` : '/customer-segments', { method: segment ? 'PUT' : 'POST', body }))) onSaved()
  }

  return (
    <Modal title={segment ? 'Edit segment' : 'New segment'} onClose={onClose} wide>
      <div className="space-y-3">
        <FormError error={error} />
        <Field label="Name" error={fields.name}><Input maxLength={80} value={name} onChange={(e) => setName(e.target.value)} /></Field>
        {tiers.length > 0 && (
          <fieldset className="text-sm"><legend className="font-medium text-slate-700">Tiers (none = any)</legend>
            <div className="mt-1 flex flex-wrap gap-3">{tiers.map((t) => t.id && (
              <label key={t.id} className="flex items-center gap-1"><input type="checkbox" checked={tierIds.includes(t.id)} onChange={(e) => setTierIds((ids) => (e.target.checked ? [...ids, t.id!] : ids.filter((x) => x !== t.id)))} />{t.name}</label>
            ))}</div>
          </fieldset>
        )}
        <div className="grid gap-3 sm:grid-cols-2">
          <Field label="Last visit on or after" error={fields['rules.last_visit_after']}><Input type="date" value={after} onChange={(e) => setAfter(e.target.value)} /></Field>
          <Field label="Last visit before" error={fields['rules.last_visit_before']}><Input type="date" value={before} onChange={(e) => setBefore(e.target.value)} /></Field>
          <Field label="Total spend from" error={fields['rules.spend_min']}><MoneyInput value={spendMin} onChange={(e) => setSpendMin(e.target.value)} /></Field>
          <Field label="Total spend up to" error={fields['rules.spend_max']}><MoneyInput value={spendMax} onChange={(e) => setSpendMax(e.target.value)} /></Field>
          <Field label="Visits from" error={fields['rules.visits_min']}><Input inputMode="numeric" value={visitsMin} onChange={(e) => setVisitsMin(e.target.value.replace(/\D/g, ''))} /></Field>
          <Field label="Visits up to" error={fields['rules.visits_max']}><Input inputMode="numeric" value={visitsMax} onChange={(e) => setVisitsMax(e.target.value.replace(/\D/g, ''))} /></Field>
          <Field label="Marketing consent" error={fields['rules.opt_in']}><Select value={optIn} onChange={(e) => setOptIn(e.target.value)}><option value="">Any</option><option value="yes">Opted in</option><option value="no">Not opted in</option></Select></Field>
        </div>
        <div className="flex justify-end gap-2 pt-2">
          <Button variant="secondary" onClick={onClose}>Cancel</Button>
          <Button disabled={busy || !name.trim()} onClick={() => void save()}>{busy ? 'Saving…' : 'Save'}</Button>
        </div>
      </div>
    </Modal>
  )
}

function PreviewModal({ segment, onClose }: { segment: Segment; onClose: () => void }) {
  const [page, setPage] = useState(1)
  const loaded = useLoad(useCallback(() => apiPage<SegmentCustomer>(`/customer-segments/${segment.id}/customers`, { query: { page } }), [segment.id, page]))
  return (
    <Modal title={`${segment.name}: customers`} onClose={onClose} wide>
      <Status loading={loaded.loading} error={loaded.error} empty={loaded.data?.items.length === 0} onRetry={loaded.reload} />
      {!loaded.loading && loaded.data && loaded.data.items.length > 0 && (
        <div className="max-h-[60vh] overflow-auto">
          <table className="w-full text-sm">
            <thead className="text-left text-xs text-slate-500"><tr><th className="py-1">Customer</th><th>Phone</th><th className="text-right">Visits</th><th className="text-right">Spend</th><th className="text-right">Points</th><th>Consent</th></tr></thead>
            <tbody>
              {loaded.data.items.map((c) => (
                <tr key={c.id} className="border-t border-slate-100">
                  <td className="py-1.5"><Link className="underline" to={`/admin/customers/${c.id}`}>{c.name || c.customer_code}</Link></td>
                  <td>{c.phone ?? '—'}</td>
                  <td className="text-right tabular-nums">{c.visit_count}</td>
                  <td className="text-right tabular-nums">{formatRs(c.total_spend)}</td>
                  <td className="text-right tabular-nums">{c.points_balance}</td>
                  <td>{c.marketing_consent ? <Badge tone="green">Yes</Badge> : <Badge tone="grey">No</Badge>}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
      {loaded.data && <Pagination page={page} total={loaded.data.meta.total} perPage={loaded.data.meta.per_page} onPage={setPage} />}
    </Modal>
  )
}
