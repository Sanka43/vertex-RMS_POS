import { useCallback, useEffect, useState } from 'react'
import { Link, useSearchParams } from 'react-router-dom'
import { api, apiPage } from '../../shared/api'
import { useLoad, useSubmit } from '../../shared/hooks'
import { qrPath } from '../../shared/qrcode'
import type { DiningTable, QrToken } from '../../shared/types'
import { ApiError } from '../../shared/api'
import { Badge, Button, Card, ConfirmModal, Field, FormError, MoneyInput, Notice, PageHeader, Select, Status, Toggle } from '../../shared/ui'
import { formatDateTime } from '../../shared/format'
import { useAuth } from '../../shared/use-auth'

/** M10b §4: table QR codes. Plain tokens come back once (generate/rotate) and are kept in memory for printing only. */
type Printable = { tableCode: string; url: string }

async function allTables(branchId: string): Promise<DiningTable[]> {
  const out: DiningTable[] = []
  for (let page = 1; page < 50; page++) {
    const { items, meta } = await apiPage<DiningTable>(`/branches/${branchId}/tables`, { query: { page } })
    out.push(...items)
    if (out.length >= meta.total || !items.length) break
  }
  return out
}

function useQrBranch() {
  const { branchesFor } = useAuth()
  const branches = branchesFor('qr.manage')
  const [params, setParams] = useSearchParams()
  const branchId: string = branches.find((b) => b.id === params.get('branch'))?.id ?? branches[0]?.id ?? ''
  return { branches, branchId, setParams }
}

async function loadCodes(branchId: string) {
  if (!branchId) return null
  const [tables, tokens] = await Promise.all([allTables(branchId), api<QrToken[]>(`/branches/${branchId}/qr/tokens`)])
  return { tables: tables.filter((t) => !t.archived_at), tokens }
}

export default function TableCodesPage() {
  const { me } = useAuth()
  const { branches, branchId, setParams } = useQrBranch()
  const load = useCallback(() => loadCodes(branchId), [branchId])
  const data = useLoad(load)
  const submit = useSubmit()
  const [selected, setSelected] = useState<string[]>([])
  const [confirm, setConfirm] = useState<{ kind: 'rotate' | 'deactivate'; table: DiningTable; token: QrToken } | null>(null)
  const [print, setPrint] = useState<Printable[]>([])
  const [printing, setPrinting] = useState(false)

  const tokenFor = new Map((data.data?.tokens ?? []).map((t) => [t.table_id, t]))
  const keep = (t: QrToken, table: DiningTable): Printable | null => (t.url ? { tableCode: table.code, url: t.url } : null)

  const generate = (tables: DiningTable[]) => submit.run(async () => {
    const made: Printable[] = []
    for (const table of tables) {
      const t = await api<QrToken>(`/branches/${branchId}/qr/tokens`, { method: 'POST', body: { table_id: table.id } })
      const p = keep(t, table)
      if (p) made.push(p)
    }
    setPrint((cur) => [...cur.filter((c) => !made.some((m) => m.tableCode === c.tableCode)), ...made])
    data.reload()
  })

  const doConfirm = () => confirm && submit.run(async () => {
    const t = await api<QrToken>(`/branches/${branchId}/qr/tokens/${confirm.token.id}/${confirm.kind}`, { method: 'POST' })
    if (confirm.kind === 'rotate') { const p = keep(t, confirm.table); if (p) setPrint((cur) => [...cur.filter((c) => c.tableCode !== p.tableCode), p]) }
    else setPrint((cur) => cur.filter((c) => c.tableCode !== confirm.table.code))
    setConfirm(null)
    data.reload()
  })

  // Leaving with unprinted codes loses them (§4.3).
  useEffect(() => {
    if (!print.length) return
    const warn = (e: BeforeUnloadEvent) => { e.preventDefault() }
    window.addEventListener('beforeunload', warn)
    return () => window.removeEventListener('beforeunload', warn)
  }, [print.length])

  if (printing) return <PrintSheet codes={print.filter((p) => !selected.length || selected.some((id) => data.data?.tables.find((t) => t.id === id)?.code === p.tableCode))} businessName={me?.tenant.name ?? ''} onBack={() => setPrinting(false)} />

  const tables = data.data?.tables ?? []
  const without = tables.filter((t) => !tokenFor.has(t.id))

  return (
    <div className="space-y-4">
      <PageHeader title="Table QR codes">
        {branches.length > 1 && (
          <div className="w-48"><Select aria-label="Branch" value={branchId} onChange={(e) => { setParams({ branch: e.target.value }); setPrint([]); setSelected([]) }}>
            {branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
          </Select></div>
        )}
        <Button variant="secondary" disabled={!print.length} onClick={() => setPrinting(true)}>Print {print.length ? `(${print.length})` : ''}</Button>
      </PageHeader>
      {branchId && <QrSettingsCard key={branchId} branchId={branchId} />}
      {print.length > 0 && <Notice>Print now. These codes can't be shown again; to reprint, rotate the code.</Notice>}
      <FormError error={submit.error} />
      <Status loading={data.loading} error={data.error} onRetry={data.reload} />
      {data.data && !tables.length && <p className="text-slate-500">Add tables first in <Link className="underline" to="/admin/tables">Floors & tables</Link>.</p>}
      {tables.length > 0 && (
        <>
          {without.length > 0 && <Button disabled={submit.busy} onClick={() => void generate(without)}>Generate for all without code ({without.length})</Button>}
          <div className="overflow-x-auto rounded-lg border border-slate-200 bg-white">
            <table className="w-full text-sm">
              <thead className="bg-slate-50 text-left text-slate-600">
                <tr><th className="p-3"><span className="sr-only">Select</span></th><th className="p-3">Table</th><th className="p-3">Area</th><th className="p-3">QR</th><th className="p-3">Created</th><th className="p-3 text-right">Actions</th></tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {tables.map((table) => {
                  const t = tokenFor.get(table.id)
                  const printable = print.some((p) => p.tableCode === table.code)
                  return (
                    <tr key={table.id}>
                      <td className="p-3"><input type="checkbox" aria-label={`Select ${table.code}`} disabled={!printable} checked={selected.includes(table.id)} onChange={(e) => setSelected((s) => (e.target.checked ? [...s, table.id] : s.filter((x) => x !== table.id)))} /></td>
                      <td className="p-3 font-medium">{table.code}</td>
                      <td className="p-3">{table.floor_name}</td>
                      <td className="p-3">{t ? <Badge tone="green">Active</Badge> : <Badge tone="grey">No code</Badge>}{printable && <span className="ml-2 text-xs text-slate-500">ready to print</span>}</td>
                      <td className="p-3 text-slate-600">{t?.created_at ? formatDateTime(t.created_at) : '—'}</td>
                      <td className="space-x-2 p-3 text-right whitespace-nowrap">
                        {t ? (
                          <>
                            <Button variant="secondary" disabled={submit.busy} onClick={() => setConfirm({ kind: 'rotate', table, token: t })}>Rotate</Button>
                            <Button variant="danger" disabled={submit.busy} onClick={() => setConfirm({ kind: 'deactivate', table, token: t })}>Deactivate</Button>
                          </>
                        ) : <Button disabled={submit.busy} onClick={() => void generate([table])}>Generate</Button>}
                      </td>
                    </tr>
                  )
                })}
              </tbody>
            </table>
          </div>
          <p className="text-xs text-slate-500">Rotating or deactivating a code also ends the open phone sessions at that table.</p>
        </>
      )}
      {confirm && (
        <ConfirmModal
          title={confirm.kind === 'rotate' ? `Make a new code for ${confirm.table.code}?` : `Turn off QR ordering for ${confirm.table.code}?`}
          body={confirm.kind === 'rotate' ? 'The old printed code stops working right away and phones at the table must scan the new one.' : "The printed code will show 'no longer valid'."}
          confirmLabel={confirm.kind === 'rotate' ? 'Rotate' : 'Deactivate'} danger={confirm.kind === 'deactivate'}
          busy={submit.busy} error={submit.error} onConfirm={() => void doConfirm()} onClose={() => { setConfirm(null); submit.clear() }} />
      )}
    </div>
  )
}

/** §4.3: A4 sheet, 2×3 cards, or one A5 tent card per page. */
function PrintSheet({ codes, businessName, onBack }: { codes: Printable[]; businessName: string; onBack: () => void }) {
  const [tent, setTent] = useState(false)
  return (
    <div>
      <style>{`@media print { body * { visibility: hidden } #qr-print, #qr-print * { visibility: visible } #qr-print { position: absolute; inset: 0 } @page { size: ${tent ? 'A5' : 'A4'}; margin: 10mm } }`}</style>
      <div className="mb-4 flex flex-wrap items-center gap-3 print:hidden">
        <Button variant="secondary" onClick={onBack}>Back</Button>
        <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={tent} onChange={(e) => setTent(e.target.checked)} />One per page (A5 tent card)</label>
        <Button onClick={() => window.print()} disabled={!codes.length}>Print</Button>
      </div>
      {!codes.length && <p className="text-slate-500">These codes are no longer available to print. Rotate to print again.</p>}
      <div id="qr-print" className={tent ? '' : 'grid grid-cols-2 gap-4'}>
        {codes.map((c) => {
          const { path, size } = qrPath(c.url)
          return (
            <div key={c.tableCode} className={`flex flex-col items-center rounded-lg border border-slate-300 bg-white p-4 text-center ${tent ? 'mb-4 break-after-page' : 'break-inside-avoid'}`}>
              <p className="text-sm font-semibold">{businessName}</p>
              <svg viewBox={`0 0 ${size} ${size}`} className="my-2 h-48 w-48" style={{ minWidth: '45mm', minHeight: '45mm' }} role="img" aria-label={`QR code for table ${c.tableCode}`} shapeRendering="crispEdges">
                <rect width={size} height={size} fill="#fff" /><path d={path} fill="#000" />
              </svg>
              <p className="text-3xl font-bold">{c.tableCode}</p>
              <p className="font-medium">Scan to order</p>
              <p className="mt-1 max-w-full truncate text-[10px] text-slate-500">{c.url}</p>
              <p className="text-xs text-slate-600">Pay at counter</p>
            </div>
          )
        })}
      </div>
    </div>
  )
}

type QrSettings = { qr_requires_approval: boolean; qr_max_order_value: string; qr_max_order_value_cap: string }

/** M10b §4.2: approval switch and per-order value limit (0 = no limit, capped by the server). */
function QrSettingsCard({ branchId }: { branchId: string }) {
  const loaded = useLoad(useCallback(() => api<QrSettings>(`/branches/${branchId}/qr/settings`), [branchId]))
  const [form, setForm] = useState<{ approval: boolean; max: string } | null>(null)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [saved, setSaved] = useState(false)
  const [confirmOff, setConfirmOff] = useState(false)
  const s = loaded.data
  const cur = form ?? (s ? { approval: s.qr_requires_approval, max: s.qr_max_order_value } : null)
  const cap = Number(s?.qr_max_order_value_cap ?? 50000)
  const n = Number(cur?.max)
  const invalid = !cur || cur.max.trim() === '' || !Number.isFinite(n) || n < 0 || n > cap || !/^\d+(\.\d{1,2})?$/.test(cur.max.trim())

  const save = async () => {
    if (!cur || invalid) return
    setBusy(true); setError(null); setSaved(false)
    try {
      const r = await api<QrSettings>(`/branches/${branchId}/qr/settings`, { method: 'PATCH', body: { qr_requires_approval: cur.approval, qr_max_order_value: cur.max.trim() } })
      setForm({ approval: r.qr_requires_approval, max: r.qr_max_order_value })
      setSaved(true)
    } catch (e) { setError(e instanceof ApiError ? e.message : 'Could not save.') } finally { setBusy(false) }
  }

  return (
    <Card title="QR ordering settings">
      <Status loading={loaded.loading} error={loaded.error} onRetry={loaded.reload} />
      {cur && (
        <div className="grid gap-3 sm:grid-cols-[1fr_16rem_auto] sm:items-end">
          <div>
            <Toggle label="Staff approve QR orders before they go to the kitchen" checked={cur.approval} onChange={(v) => { setForm({ ...cur, approval: v }); setSaved(false) }} />
            <p className="mt-1 text-xs text-slate-500">Off: QR orders go straight to the kitchen.</p>
          </div>
          <Field label="Max order value" error={invalid ? [`0 to ${cap.toLocaleString('en-LK')}, up to 2 decimals`] : undefined}>
            <MoneyInput inputMode="decimal" value={cur.max} invalid={invalid} onChange={(e) => { setForm({ ...cur, max: e.target.value }); setSaved(false) }} />
          </Field>
          <Button disabled={busy || invalid} onClick={() => { if (s?.qr_requires_approval && cur && !cur.approval) setConfirmOff(true); else void save() }}>{busy ? 'Saving…' : 'Save'}</Button>
        </div>
      )}
      <p className="mt-2 text-xs text-slate-500">0 means no limit.</p>
      <FormError error={error} />
      {saved && <p className="text-sm text-emerald-700" role="status">Saved.</p>}
      {confirmOff && (
        <ConfirmModal title="Turn off staff approval?" body="QR orders will go straight to the kitchen without staff checking them." confirmLabel="Turn off approval" danger busy={busy} error={error}
          onClose={() => setConfirmOff(false)} onConfirm={() => void save().then(() => setConfirmOff(false))} />
      )}
    </Card>
  )
}
