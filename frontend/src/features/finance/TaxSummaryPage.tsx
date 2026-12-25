import { useCallback, useState } from 'react'
import { api, apiDownload } from '../../shared/api'
import { formatRs } from '../../shared/format'
import { useLoad } from '../../shared/hooks'
import { rulesMessage } from './financeErrors'
import { Card, Button, Field, FormError, Input, PageHeader, Status } from '../../shared/ui'
import { useAuth } from '../../shared/use-auth'
import { sumMoney, today, type TaxRow } from './financeShared'

/** /admin/finance/tax (m12-spec §c): output tax from stored bill taxes, refunds as their own line, input VAT shown apart (not netted). */
export default function TaxSummaryPage() {
  const { branchesFor } = useAuth()
  const branches = branchesFor('finance.view')
  const [from, setFrom] = useState(() => today().slice(0, 8) + '01')
  const [to, setTo] = useState(today)
  const [picked, setPicked] = useState<string[]>([])
  const loaded = useLoad(useCallback(() => api<{ from: string; to: string; rows: TaxRow[]; input_vat: string }>('/finance/tax-summary', { query: { from, to, branch_ids: picked.length ? picked : undefined } }), [from, to, picked]))
  const [err, setErr] = useState<string | null>(null)
  const rows = loaded.data?.rows ?? []

  async function csv() {
    setErr(null)
    try { await apiDownload('/finance/tax-summary', { query: { from, to, branch_ids: picked.length ? picked : undefined, format: 'csv' } }, `tax-summary-${from}-${to}.csv`) } catch (e) { setErr(rulesMessage(e)) }
  }

  return (
    <div>
      <PageHeader title="VAT / SSCL summary"><Button variant="secondary" disabled={!rows.length} onClick={() => void csv()}>Export CSV</Button></PageHeader>
      <FormError error={err} />
      <div className="mb-3 flex flex-wrap items-end gap-2">
        <div className="w-40"><Field label="From"><Input type="date" value={from} onChange={(e) => setFrom(e.target.value)} /></Field></div>
        <div className="w-40"><Field label="To"><Input type="date" value={to} onChange={(e) => setTo(e.target.value)} /></Field></div>
        {branches.length > 1 && (
          <fieldset className="flex flex-wrap gap-3 pb-2 text-sm"><legend className="sr-only">Branches</legend>
            {branches.map((b) => <label key={b.id} className="flex items-center gap-1"><input type="checkbox" checked={picked.includes(b.id)} onChange={(e) => setPicked((p) => e.target.checked ? [...p, b.id] : p.filter((x) => x !== b.id))} />{b.name}</label>)}
            <span className="text-xs text-slate-500">{picked.length ? '' : 'All branches'}</span>
          </fieldset>
        )}
      </div>
      <Status loading={loaded.loading && !loaded.data} error={loaded.error} empty={!!loaded.data && rows.length === 0} onRetry={loaded.reload} />
      {rows.length > 0 && (
        <div className="mb-4 overflow-x-auto rounded-lg border border-slate-200 bg-white">
          <table className="w-full text-sm">
            <thead className="bg-slate-50 text-left text-xs text-slate-500"><tr><th className="px-3 py-2">Tax</th><th className="text-right">Rate</th><th className="text-right">Taxable base</th><th className="text-right">Tax on sales</th><th className="text-right">Refunded tax</th><th className="px-3 text-right">Net output tax</th></tr></thead>
            <tbody>
              {rows.map((r) => (
                <tr key={`${r.tax_name}-${r.tax_type}-${r.rate}-${r.inclusive}`} className="border-t border-slate-100">
                  <td className="px-3 py-2">{r.tax_name}<span className="ml-1 text-xs text-slate-500">{r.tax_type.replace('_', ' ')}{r.inclusive ? ' · inclusive' : ''}</span></td>
                  <td className="text-right tabular-nums">{r.rate}%</td>
                  <td className="text-right tabular-nums">{formatRs(r.taxable_base)}</td>
                  <td className="text-right tabular-nums">{formatRs(r.tax)}</td>
                  <td className="text-right tabular-nums text-red-700">{r.refunded_tax === '0.00' ? '—' : `−${formatRs(r.refunded_tax)}`}</td>
                  <td className="px-3 text-right font-medium tabular-nums">{formatRs(r.net_tax)}</td>
                </tr>
              ))}
              <tr className="border-t border-slate-300 font-medium"><td className="px-3 py-2" colSpan={3}>Total</td><td className="text-right tabular-nums">{formatRs(sumMoney(rows.map((r) => r.tax)))}</td><td className="text-right tabular-nums text-red-700">−{formatRs(sumMoney(rows.map((r) => r.refunded_tax)))}</td><td className="px-3 text-right tabular-nums">{formatRs(sumMoney(rows.map((r) => r.net_tax)))}</td></tr>
            </tbody>
          </table>
        </div>
      )}
      {loaded.data && (
        <Card title="Input VAT on expenses (shown separately, not netted)">
          <p className="text-lg font-medium tabular-nums">{formatRs(loaded.data.input_vat)}</p>
          <p className="text-xs text-slate-500">From approved expenses dated {loaded.data.from} to {loaded.data.to}. Claimability is for your accountant to confirm.</p>
        </Card>
      )}
    </div>
  )
}
