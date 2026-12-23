import { useState, type ChangeEvent } from 'react'
import { ApiError, api } from '../../shared/api'
import type { MenuCsvImport as ImportData, MenuCsvRow, MenuCsvRowStatus } from '../../shared/types'
import { Badge, Button, FormError, Modal, Notice, type BadgeTone } from '../../shared/ui'

/** m10c-spec c6: upload → preview (nothing written) → apply (all-or-nothing). */
const MAX_BYTES = 1024 * 1024

const tone: Record<MenuCsvRowStatus, BadgeTone> = { create: 'blue', update: 'amber', unchanged: 'grey', error: 'red' }
const label: Record<MenuCsvRowStatus, string> = { create: 'New', update: 'Update', unchanged: 'No change', error: 'Error' }

const messages: Record<string, string> = {
  csv_too_large: 'The file is too large. Use a CSV of at most 1 MB and 2,000 rows.',
  csv_bad_header: 'The header row is wrong. Start from an exported file and keep its first row unchanged.',
  csv_invalid: 'This is not a readable CSV file. Save it as CSV (UTF-8) and try again.',
  csv_has_errors: 'Some rows have errors, so nothing was imported. Fix them and preview again.',
  last_active_variant: 'This import would leave an item with no active size. Keep at least one active.',
  forbidden: 'You do not have permission to import the menu.',
}

function explain(e: unknown): string {
  if (e instanceof ApiError) {
    if (e.status === 403) return messages.forbidden
    if (e.status === 429) return 'Too many imports in a short time. Wait a minute and try again.'
    return messages[e.code] ?? e.message
  }
  return 'Something went wrong. Try again.'
}

export default function MenuCsvImport({ businessId, onClose, onApplied }: { businessId: string; onClose: () => void; onApplied: () => void }) {
  const [file, setFile] = useState<File | null>(null)
  const [preview, setPreview] = useState<ImportData | null>(null)
  const [done, setDone] = useState<ImportData | null>(null)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)

  const send = (mode: 'preview' | 'apply', f: File) => {
    const body = new FormData()
    body.append('business_id', businessId)
    body.append('mode', mode)
    body.append('file', f)
    return api<ImportData>('/menu-items/import', { method: 'POST', body })
  }

  const choose = async (e: ChangeEvent<HTMLInputElement>) => {
    const f = e.target.files?.[0] ?? null
    e.target.value = ''
    setPreview(null); setDone(null); setError(null); setFile(f)
    if (!f) return
    if (!/\.csv$/i.test(f.name)) { setError(messages.csv_invalid); return }
    if (f.size > MAX_BYTES) { setError(messages.csv_too_large); return }
    setBusy(true)
    try { setPreview(await send('preview', f)) } catch (err) { setError(explain(err)) } finally { setBusy(false) }
  }

  const apply = async () => {
    if (!file) return
    setBusy(true); setError(null)
    try {
      setDone(await send('apply', file))
      setPreview(null)
      onApplied()
    } catch (err) {
      setError(explain(err))
      const rows = err instanceof ApiError ? (err.details.rows as MenuCsvRow[] | undefined) : undefined
      if (rows && preview) setPreview({ ...preview, rows: preview.rows.map((r) => rows.find((x) => x.line === r.line) ?? r) })
    } finally { setBusy(false) }
  }

  const errors = preview?.counts.error ?? 0
  const changes = preview ? preview.counts.create + preview.counts.update : 0

  return (
    <Modal title="Import menu CSV" onClose={onClose} wide>
      <div className="space-y-4">
        <p className="text-sm text-slate-600">
          Columns: item_id, category, name, description, variant, base_price, sort_order, is_active. Leave item_id blank for a new item.
          Categories must already exist. Rows are never deleted. Up to 1 MB and 2,000 rows.
        </p>
        <label className="inline-flex cursor-pointer items-center gap-2 rounded-md border border-slate-300 bg-white px-3 py-1.5 text-sm font-medium hover:bg-slate-100">
          {file ? 'Choose another file' : 'Choose CSV file'}
          <input type="file" accept=".csv,text/csv" className="sr-only" disabled={busy} onChange={(e) => void choose(e)} />
        </label>
        {file && <span className="ml-2 text-sm text-slate-500">{file.name}</span>}
        <FormError error={error} />
        {busy && <p className="text-sm text-slate-500" role="status">{preview ? 'Importing…' : 'Checking file…'}</p>}
        {done?.result && (
          <Notice tone="success">Menu imported: {done.result.items_created} items created, {done.result.items_updated} updated.</Notice>
        )}
        {preview && (
          <>
            <div className="flex flex-wrap gap-2 text-sm" aria-label="Row counts">
              {(Object.keys(label) as MenuCsvRowStatus[]).map((s) => <Badge key={s} tone={tone[s]}>{label[s]}: {preview.counts[s]}</Badge>)}
            </div>
            <div className="max-h-96 overflow-auto rounded-lg border border-slate-200">
              <table className="w-full text-left text-sm">
                <thead className="sticky top-0 bg-slate-50 text-slate-600">
                  <tr><th className="p-2">Line</th><th className="p-2">Name</th><th className="p-2">Variant</th><th className="p-2">Status</th><th className="p-2">Messages</th></tr>
                </thead>
                <tbody>
                  {preview.rows.map((r) => (
                    <tr key={r.line} className={`border-t border-slate-100 ${r.status === 'error' ? 'bg-red-50' : ''}`}>
                      <td className="p-2 tabular-nums">{r.line}</td>
                      <td className="p-2">{r.name}</td>
                      <td className="p-2">{r.variant ?? '—'}</td>
                      <td className="p-2"><Badge tone={tone[r.status]}>{label[r.status]}</Badge></td>
                      <td className="p-2 text-red-700">{r.messages.join(' ')}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
            {errors > 0 && <p className="text-sm text-red-700">Fix the {errors} row{errors > 1 ? 's' : ''} with errors and choose the file again. Nothing has been saved.</p>}
          </>
        )}
        <div className="flex justify-end gap-2 pt-2">
          <Button variant="secondary" onClick={onClose}>{done ? 'Close' : 'Cancel'}</Button>
          {!done && (
            <Button onClick={() => void apply()} disabled={busy || !preview || errors > 0 || changes === 0}
              title={errors > 0 ? 'Fix error rows first' : changes === 0 && preview ? 'Nothing to change' : undefined}>Apply</Button>
          )}
        </div>
      </div>
    </Modal>
  )
}
