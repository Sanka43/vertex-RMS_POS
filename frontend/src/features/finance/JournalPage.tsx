import { useCallback, useState } from 'react'
import { api, apiDownload, apiWithMeta } from '../../shared/api'
import { formatRs } from '../../shared/format'
import { useLoad, useSubmit } from '../../shared/hooks'
import { Badge, Button, Card, Field, FormError, Input, Notice, PageHeader, Select, Status } from '../../shared/ui'
import { useAuth } from '../../shared/use-auth'
import { useInventoryBranch } from '../inventory/inventoryShared'
import { rulesMessage } from './financeErrors'
import { sumMoney, today, type JournalLine, type Mapping } from './financeShared'

const FIXED_KEYS = ['sales:uncategorised', 'sales:inclusive_tax', 'service_charge', 'discount', 'delivery', 'rounding', 'refunds', 'payment:cash', 'payment:card', 'source:petty_cash', 'source:bank', 'source:card']

/** /admin/finance/journal (m12-spec §c): daily balanced journal preview + CSV, and the account-mapping editor. */
export default function JournalPage() {
  const { can } = useAuth()
  const { branches, branchId, setBranchId } = useInventoryBranch('finance.export')
  const [date, setDate] = useState(today)
  const [err, setErr] = useState<string | null>(null)
  const journal = useLoad(useCallback(() => (branchId
    ? apiWithMeta<JournalLine[]>(`/branches/${branchId}/finance/journal`, { query: { date } }).then((r) => ({ lines: r.data, unmapped: (r.meta.unmapped as string[] | undefined) ?? [], error: null as string | null }), (e: unknown) => ({ lines: null, unmapped: [] as string[], error: rulesMessage(e) }))
    : Promise.resolve(null)), [branchId, date]))
  const lines = journal.data?.lines ?? null
  const unmapped = journal.data?.unmapped ?? []
  const maps = useLoad(useCallback(() => api<Mapping[]>('/finance/account-mappings'), []))

  async function csv() {
    setErr(null)
    try { await apiDownload(`/branches/${branchId}/finance/journal`, { query: { date, format: 'csv' } }, `journal-${date}.csv`) } catch (e) { setErr(rulesMessage(e)) }
  }

  const keys = [...new Set([...FIXED_KEYS, ...(maps.data ?? []).map((m) => m.mapping_key), ...(lines ?? []).map((l) => l.mapping_key)])].sort()
  const describe = Object.fromEntries((lines ?? []).map((l) => [l.mapping_key, l.description]))

  return (
    <div>
      <PageHeader title="Accounting export">{lines && lines.length > 0 && <Button variant="secondary" onClick={() => void csv()}>Download CSV</Button>}</PageHeader>
      <div className="mb-3 flex flex-wrap items-end gap-2">
        {branches.length > 1 && <div className="w-44"><Field label="Branch"><Select value={branchId} onChange={(e) => setBranchId(e.target.value)}>{branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</Select></Field></div>}
        <div className="w-40"><Field label="Business day"><Input type="date" max={today()} value={date} onChange={(e) => setDate(e.target.value)} /></Field></div>
      </div>
      <FormError error={err ?? journal.data?.error ?? journal.error} />
      {unmapped.length > 0 && <Notice tone="info">{unmapped.length} line(s) have no account code yet: {unmapped.join(', ')}. Map them below before importing the CSV.</Notice>}
      <Status loading={journal.loading && !journal.data} error={null} empty={!!lines && lines.length === 0} />
      {lines && lines.length > 0 && (
        <div className="mb-6 overflow-x-auto rounded-lg border border-slate-200 bg-white">
          <table className="w-full text-sm">
            <thead className="bg-slate-50 text-left text-xs text-slate-500"><tr><th className="px-3 py-2">Account</th><th>Description</th><th className="text-right">Debit</th><th className="px-3 text-right">Credit</th></tr></thead>
            <tbody>
              {lines.map((l) => <tr key={l.mapping_key} className="border-t border-slate-100"><td className="px-3 py-2">{l.account_code || <Badge tone="amber">unmapped</Badge>}<div className="text-xs text-slate-500">{l.mapping_key}</div></td><td>{l.description}</td><td className="text-right tabular-nums">{l.debit === '0.00' ? '' : formatRs(l.debit)}</td><td className="px-3 text-right tabular-nums">{l.credit === '0.00' ? '' : formatRs(l.credit)}</td></tr>)}
              <tr className="border-t border-slate-300 font-medium"><td className="px-3 py-2" colSpan={2}>Totals</td><td className="text-right tabular-nums">{formatRs(sumMoney(lines.map((l) => l.debit)))}</td><td className="px-3 text-right tabular-nums">{formatRs(sumMoney(lines.map((l) => l.credit)))}</td></tr>
            </tbody>
          </table>
        </div>
      )}
      <Status loading={maps.loading && !maps.data} error={maps.error} onRetry={maps.reload} />
      {maps.data && <MappingEditor keys={keys} describe={describe} mappings={maps.data} editable={can('finance.export')} onSaved={() => { maps.reload(); journal.reload() }} />}
    </div>
  )
}

function MappingEditor({ keys, describe, mappings, editable, onSaved }: { keys: string[]; describe: Record<string, string>; mappings: Mapping[]; editable: boolean; onSaved: () => void }) {
  const initial = () => Object.fromEntries(mappings.map((m) => [m.mapping_key, { code: m.account_code, name: m.account_name ?? '' }]))
  const [rows, setRows] = useState<Record<string, { code: string; name: string }>>(initial)
  const [ok, setOk] = useState(false)
  const s = useSubmit()
  const changed = keys.filter((k) => {
    const a = rows[k] ?? { code: '', name: '' }
    const m = mappings.find((x) => x.mapping_key === k)
    return a.code.trim() !== (m?.account_code ?? '') || a.name !== (m?.account_name ?? '')
  })
  const save = () => s.run(async () => {
    setOk(false)
    await api('/finance/account-mappings', { method: 'PUT', body: { mappings: changed.map((k) => ({ mapping_key: k, account_code: rows[k]?.code.trim() || null, account_name: rows[k]?.name || null })) } })
    setOk(true); onSaved()
  })
  const set = (k: string, f: 'code' | 'name', v: string) => setRows((p) => ({ ...p, [k]: { ...(p[k] ?? { code: '', name: '' }), [f]: v } }))
  return (
    <Card title="Account mapping">
      <p className="mb-2 text-xs text-slate-500">Each journal line maps to an account code in your accounting package. Clear a code to remove the mapping. Category keys appear once they have activity.</p>
      <table className="w-full text-sm">
        <thead className="text-left text-xs text-slate-500"><tr><th className="py-1">Key</th><th>Account code</th><th>Account name</th></tr></thead>
        <tbody>
          {keys.map((k) => (
            <tr key={k} className="border-t border-slate-100">
              <td className="py-1 pr-2"><div>{describe[k] ?? k}</div>{describe[k] && <div className="text-xs text-slate-500">{k}</div>}</td>
              <td className="w-40 pr-2"><Input aria-label={`Account code for ${k}`} disabled={!editable} value={rows[k]?.code ?? ''} onChange={(e) => set(k, 'code', e.target.value)} /></td>
              <td><Input aria-label={`Account name for ${k}`} disabled={!editable} value={rows[k]?.name ?? ''} onChange={(e) => set(k, 'name', e.target.value)} /></td>
            </tr>
          ))}
        </tbody>
      </table>
      <div className="mt-2"><FormError error={s.error} /></div>
      {ok && <p className="mt-2 text-sm text-green-700">Mappings saved.</p>}
      {editable && <div className="mt-3 flex justify-end"><Button disabled={s.busy || changed.length === 0} onClick={() => void save()}>Save {changed.length || ''} change{changed.length === 1 ? '' : 's'}</Button></div>}
    </Card>
  )
}
