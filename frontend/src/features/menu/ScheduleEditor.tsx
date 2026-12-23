import { useCallback, useState } from 'react'
import { api } from '../../shared/api'
import { useLoad, useSubmit } from '../../shared/hooks'
import type { Branch, MenuItemSchedules, MenuScheduleRow } from '../../shared/types'
import { Button, Field, FormError, Input, Select, Status } from '../../shared/ui'
import { markMenuForbidden } from './menuShared'

/** M10c c7 (spec "c7. Scheduled menus"): weekly windows, Sri Lanka time. No rows = always available. */
const DAYS = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday']
const MAX_ROWS = 50

export default function ScheduleEditor({ itemId, businessId, canEdit }: { itemId: string; businessId: string; canEdit: boolean }) {
  const loaded = useLoad(useCallback(() => api<MenuItemSchedules>(`/menu-items/${itemId}/schedules`), [itemId]))
  if (!loaded.data) return <Status loading={loaded.loading} error={loaded.error} onRetry={loaded.reload} />
  return <Editor itemId={itemId} businessId={businessId} canEdit={canEdit} initial={loaded.data.schedules} />
}

function Editor({ itemId, businessId, canEdit, initial }: { itemId: string; businessId: string; canEdit: boolean; initial: MenuScheduleRow[] }) {
  const branches = useLoad(useCallback(() => api<Branch[]>('/branches').catch(() => [] as Branch[]), []))
  const [rows, setRows] = useState<MenuScheduleRow[]>(initial)
  const [saved, setSaved] = useState(false)
  const { busy, error, fields, run } = useSubmit(markMenuForbidden)

  const ownBranches = (branches.data ?? []).filter((b) => b.business_id === businessId)
  const branchName = (id: string | null) => (id ? ownBranches.find((b) => b.id === id)?.name ?? 'Other branch' : 'All branches')
  const set = (i: number, patch: Partial<MenuScheduleRow>) => { setSaved(false); setRows(rows.map((r, j) => (j === i ? { ...r, ...patch } : r))) }
  const err = (i: number, key: string) => fields[`schedules.${i}.${key}`]

  const save = async () => {
    const body = { schedules: rows.map(({ branch_id, day_of_week, start_time, end_time }) => ({ branch_id, day_of_week, start_time, end_time })) }
    if (await run(async () => { const r = await api<MenuItemSchedules>(`/menu-items/${itemId}/schedules`, { method: 'PUT', body }); setRows(r.schedules) })) setSaved(true)
  }

  if (!canEdit) {
    if (!rows.length) return <p className="text-sm text-slate-600">Always available.</p>
    return (
      <ul className="space-y-1 text-sm">
        {rows.map((r) => <li key={r.id}>{DAYS[r.day_of_week]} {r.start_time}–{r.end_time} · {branchName(r.branch_id)}</li>)}
      </ul>
    )
  }

  return (
    <div>
      <FormError error={fields.schedules?.[0] ?? (error && Object.keys(fields).length ? 'Fix the highlighted rows.' : error)} />
      {saved && !error && <p className="mb-3 text-sm text-emerald-700" role="status">Schedule saved.</p>}
      {!rows.length && <p className="text-sm text-slate-600">Always available. Add a time window to limit when this item can be ordered.</p>}
      <div className="space-y-2">
        {rows.map((r, i) => (
          <div key={r.id ?? `new-${i}`} className="grid grid-cols-2 items-start gap-2 sm:grid-cols-[1fr_9rem_7rem_7rem_auto]">
            <Field label={i === 0 ? 'Branch' : ''} error={err(i, 'branch_id')}>
              <Select aria-label="Branch" value={r.branch_id ?? ''} onChange={(e) => set(i, { branch_id: e.target.value || null })}>
                <option value="">All branches</option>
                {ownBranches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
              </Select>
            </Field>
            <Field label={i === 0 ? 'Day' : ''} error={err(i, 'day_of_week')}>
              <Select aria-label="Day" value={r.day_of_week} onChange={(e) => set(i, { day_of_week: Number(e.target.value) })}>
                {DAYS.map((d, n) => <option key={d} value={n}>{d}</option>)}
              </Select>
            </Field>
            <Field label={i === 0 ? 'From' : ''} error={err(i, 'start_time')}><Input aria-label="From" type="time" value={r.start_time} onChange={(e) => set(i, { start_time: e.target.value })} required /></Field>
            <Field label={i === 0 ? 'To' : ''} error={err(i, 'end_time')}><Input aria-label="To" type="time" value={r.end_time} onChange={(e) => set(i, { end_time: e.target.value })} required /></Field>
            <div className={i === 0 ? 'sm:pt-6' : ''}><Button variant="secondary" aria-label="Remove window" onClick={() => { setSaved(false); setRows(rows.filter((_, j) => j !== i)) }}>✕</Button></div>
          </div>
        ))}
      </div>
      <div className="mt-3 flex flex-wrap items-center gap-2">
        <Button variant="secondary" disabled={rows.length >= MAX_ROWS} onClick={() => { setSaved(false); setRows([...rows, { branch_id: null, day_of_week: 1, start_time: '11:00', end_time: '15:00' }]) }}>Add time window</Button>
        <span className="text-xs text-slate-500">Sri Lanka time. A branch row replaces “All branches” rows for that branch.</span>
        <Button className="ml-auto" disabled={busy} onClick={() => void save()}>{busy ? 'Saving…' : 'Save schedule'}</Button>
      </div>
    </div>
  )
}
