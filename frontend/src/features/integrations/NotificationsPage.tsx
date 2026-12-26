import { useCallback, useState } from 'react'
import { api, apiWithMeta } from '../../shared/api'
import { formatDateTime } from '../../shared/format'
import { useLoad, useSubmit } from '../../shared/hooks'
import { Button, Card, FormError, Notice, PageHeader, Pagination, Status } from '../../shared/ui'
import type { NotificationRow, Preference } from './integrationsShared'

const PER_PAGE = 30
const ping = () => window.dispatchEvent(new Event('rms:notifications'))

/** Own inbox plus own per-event preferences (any signed-in user). */
export default function NotificationsPage() {
  const [unreadOnly, setUnreadOnly] = useState(false)
  const [page, setPage] = useState(1)
  const list = useLoad(useCallback(() => apiWithMeta<NotificationRow[]>('/notifications', { query: { page, ...(unreadOnly ? { unread: 1 } : {}) } }), [page, unreadOnly]))
  const act = useSubmit()
  const meta = list.data?.meta as { total?: number; unread?: number } | undefined
  const items = list.data?.data ?? []

  const markRead = async (id: string) => { if (await act.run(() => api(`/notifications/${id}/read`, { method: 'POST' }))) { list.reload(); ping() } }
  const readAll = async () => { if (await act.run(() => api('/notifications/read-all', { method: 'POST' }))) { list.reload(); ping() } }

  return (
    <>
      <PageHeader title="Notifications">
        <Button variant="secondary" disabled={!meta?.unread || act.busy} onClick={() => void readAll()}>Mark all as read</Button>
      </PageHeader>
      <div className="mb-3 flex items-center gap-3 text-sm">
        <span>{meta?.unread ?? 0} unread</span>
        <label className="flex items-center gap-2"><input type="checkbox" checked={unreadOnly} onChange={(e) => { setUnreadOnly(e.target.checked); setPage(1) }} /> Unread only</label>
      </div>
      <FormError error={act.error} />
      <Status loading={list.loading} error={list.error} empty={!list.loading && items.length === 0} onRetry={list.reload} />
      {items.length > 0 && (
        <ul className="divide-y divide-slate-100 rounded-lg border border-slate-200 bg-white">
          {items.map((n) => (
            <li key={n.id} className={`flex flex-wrap items-start gap-3 p-3 ${n.read_at ? '' : 'bg-blue-50/50'}`}>
              <div className="min-w-0 flex-1">
                <p className="text-sm font-medium">{!n.read_at && <span className="mr-2 rounded bg-blue-600 px-1.5 text-xs text-white">New</span>}{n.title}</p>
                {n.body && <p className="text-sm text-slate-600">{n.body}</p>}
                <p className="text-xs text-slate-500">{formatDateTime(n.created_at)}</p>
              </div>
              {!n.read_at && <Button variant="secondary" disabled={act.busy} onClick={() => void markRead(n.id)}>Mark as read</Button>}
            </li>
          ))}
        </ul>
      )}
      <Pagination page={page} total={meta?.total ?? 0} perPage={PER_PAGE} onPage={setPage} />
      <div className="mt-8"><Preferences /></div>
    </>
  )
}

function Preferences() {
  const prefs = useLoad(useCallback(() => api<{ preferences: Preference[] }>('/notification-preferences').then((r) => r.preferences), []))
  const [edited, setRows] = useState<Preference[] | null>(null)
  const rows = edited ?? prefs.data ?? []
  const [saved, setSaved] = useState(false)
  const save = useSubmit()
  const set = (event: string, key: 'in_app' | 'email' | 'sms', v: boolean) => { setSaved(false); setRows(rows.map((p) => (p.event === event ? { ...p, [key]: v } : p))) }

  return (
    <Card title="My notification settings">
      <p className="mb-3 text-sm text-slate-600">Choose how you hear about each event. Text messages aren’t sent yet: no SMS provider is set up.</p>
      <Status loading={prefs.loading} error={prefs.error} onRetry={prefs.reload} />
      {saved && <Notice tone="success">Settings saved.</Notice>}
      <FormError error={save.error} />
      {rows.length > 0 && (
        <div className="overflow-x-auto">
          <table className="w-full text-left text-sm">
            <thead className="text-slate-600"><tr><th className="p-2">Event</th><th className="p-2 text-center">In app</th><th className="p-2 text-center">Email</th><th className="p-2 text-center">SMS</th></tr></thead>
            <tbody>
              {rows.map((p) => (
                <tr key={p.event} className="border-t border-slate-100">
                  <td className="p-2">{p.label}</td>
                  {(['in_app', 'email', 'sms'] as const).map((k) => (
                    <td key={k} className="p-2 text-center">
                      <input type="checkbox" aria-label={`${p.label}: ${k === 'in_app' ? 'in app' : k}`} checked={p[k]} onChange={(e) => set(p.event, k, e.target.checked)} />
                    </td>
                  ))}
                </tr>
              ))}
            </tbody>
          </table>
          <div className="mt-3"><Button disabled={save.busy} onClick={() => void save.run(async () => { setRows((await api<{ preferences: Preference[] }>('/notification-preferences', { method: 'PUT', body: { preferences: rows } })).preferences); setSaved(true) })}>{save.busy ? 'Saving…' : 'Save settings'}</Button></div>
        </div>
      )}
    </Card>
  )
}
