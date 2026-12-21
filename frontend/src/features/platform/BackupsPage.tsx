import { useCallback } from 'react'
import { Link } from 'react-router-dom'
import { api } from '../../shared/api'
import { formatBytes, formatDateTime, formatMinutes } from '../../shared/format'
import { useLoad } from '../../shared/hooks'
import { Badge, Button, Card, PageHeader, Status, type BadgeTone } from '../../shared/ui'
import { usePlatform } from './platformContext'

/** GET /platform/backups (backend/app/Core/Backup/BackupHealth.php). tenant_id and slug are null for the control database. */
type BackupState = 'ok' | 'late' | 'failed' | 'never'
type CopyStatus = 'pending' | 'succeeded' | 'failed' | 'not_configured'
type DatabaseBackup = {
  tenant_id: string | null; slug: string | null; name: string; state: BackupState
  last_success_at: string | null; age_minutes: number | null; size_bytes: number | null; copy_status: CopyStatus | null
}
type Backups = { healthy: boolean; databases: DatabaseBackup[]; last_drill: { date: string; status: 'succeeded' | 'failed' } | null }

const STATE: Record<BackupState, { label: string; tone: BadgeTone; order: number }> = {
  failed: { label: 'Latest backup failed', tone: 'red', order: 0 },
  late: { label: 'Late', tone: 'amber', order: 1 },
  never: { label: 'Never backed up', tone: 'red', order: 2 },
  ok: { label: 'Up to date', tone: 'green', order: 3 },
}
const COPY: Record<CopyStatus, { label: string; tone: BadgeTone }> = {
  failed: { label: 'Failed', tone: 'red' },
  not_configured: { label: 'Not set up', tone: 'amber' },
  pending: { label: 'Not finished', tone: 'amber' },
  succeeded: { label: 'Copied', tone: 'green' },
}

const count = (n: number, text: string) => (n ? [`${n} ${text}`] : [])

/** One sentence on what is wrong, or that nothing is. The server decides `healthy`; this only explains it. */
function summary({ healthy, databases }: Backups): string {
  const total = `${databases.length} database${databases.length === 1 ? '' : 's'}`
  if (healthy) return `All backups are up to date, with second copies (${total}).`
  const state = (s: BackupState) => databases.filter((d) => d.state === s).length
  const copy = (s: CopyStatus) => databases.filter((d) => d.copy_status === s).length
  const states = [...count(state('failed'), 'failed'), ...count(state('late'), 'late'), ...count(state('never'), 'never backed up')]
  const copies = [...count(copy('failed'), 'failed'), ...count(copy('not_configured'), 'not set up'), ...count(copy('pending'), 'not finished')]
  const copyText = copies.length ? ` Second copies: ${copies.join(', ')}.` : ''
  if (states.length) return `Backups need attention: ${states.join(', ')}, out of ${total}.${copyText}`
  return `Backups are up to date, but the second copy is the problem.${copyText}`
}

function useBackups() {
  return useLoad(useCallback(() => api<Backups>('/backups', { platform: true }), []))
}

/** /platform/backups: read-only. Backups and restores run on the server (docs/backup-restore.md). */
export default function BackupsPage() {
  const { can } = usePlatform()
  const { data, loading, error, status, reload } = useBackups()
  if (status === 403) return <p className="text-slate-500">You do not have access to this page.</p>
  const rows = data ? [...data.databases].sort((a, b) =>
    STATE[a.state].order - STATE[b.state].order || Number(a.copy_status === 'succeeded') - Number(b.copy_status === 'succeeded')) : []
  return (
    <div>
      <PageHeader title="Backups">{data && <Button variant="secondary" disabled={loading} onClick={reload}>{loading ? 'Refreshing…' : 'Refresh'}</Button>}</PageHeader>
      {(error || !data) && <div className="mb-4"><Status loading={loading} error={error} onRetry={reload} /></div>}
      {data && (
        <>
          <p role="status" className={`mb-4 rounded-md border p-3 text-sm ${data.healthy ? 'border-emerald-200 bg-emerald-50 text-emerald-900' : 'border-amber-300 bg-amber-50 text-amber-900'}`}>
            {summary(data)}
          </p>
          <div className="mb-4 overflow-x-auto rounded-lg border border-slate-200 bg-white">
            <table className="w-full text-sm">
              <thead className="bg-slate-50 text-left text-xs text-slate-500"><tr>
                <th className="px-3 py-2">Database</th><th className="px-3 py-2">State</th><th className="px-3 py-2">Last good backup</th><th className="px-3 py-2 text-right">Size</th><th className="px-3 py-2">Second copy</th>
              </tr></thead>
              <tbody>{rows.map((d) => (
                <tr key={d.tenant_id ?? 'control'} className="border-t border-slate-100">
                  <td className="px-3 py-2">
                    {d.tenant_id && can('platform.tenants.view') ? <Link className="underline" to={`/platform/tenants/${d.tenant_id}`}>{d.name}</Link> : d.name}
                    {d.slug && <span className="block font-mono text-xs text-slate-500">{d.slug}</span>}
                  </td>
                  <td className="whitespace-nowrap px-3 py-2"><Badge tone={STATE[d.state].tone}>{STATE[d.state].label}</Badge></td>
                  <td className="whitespace-nowrap px-3 py-2"><LastGood backup={d} /></td>
                  <td className="whitespace-nowrap px-3 py-2 text-right tabular-nums">{d.size_bytes === null ? '—' : formatBytes(d.size_bytes)}</td>
                  <td className="whitespace-nowrap px-3 py-2">{d.copy_status ? <Badge tone={COPY[d.copy_status].tone}>{COPY[d.copy_status].label}</Badge> : '—'}</td>
                </tr>
              ))}</tbody>
            </table>
          </div>
          <Card title="Last restore test">
            {data.last_drill
              ? <p className="text-sm"><Badge tone={data.last_drill.status === 'succeeded' ? 'green' : 'red'}>{data.last_drill.status === 'succeeded' ? 'Passed' : 'Failed'}</Badge> {formatDateTime(data.last_drill.date)}</p>
              : <p className="text-sm text-slate-500">No restore test has been recorded yet.</p>}
          </Card>
        </>
      )}
    </div>
  )
}

function LastGood({ backup }: { backup: DatabaseBackup }) {
  if (!backup.last_success_at) return 'None'
  return <>{formatDateTime(backup.last_success_at)}{backup.age_minutes !== null && <span className="text-slate-500"> · {formatMinutes(backup.age_minutes)} ago</span>}</>
}

/** The tenant page's "Last backup" value. Render only with platform.backups.view. */
export function TenantLastBackup({ tenantId }: { tenantId: string }) {
  const { data, loading, error, reload } = useBackups()
  if (!data && loading) return <span className="text-slate-500" role="status">Loading…</span>
  if (!data || error) return <span role="alert">Couldn’t load. <button className="underline" onClick={reload}>Try again</button></span>
  const backup = data.databases.find((d) => d.tenant_id === tenantId)
  if (!backup) return 'Not backed up until setup is complete'
  return (
    <>
      <Badge tone={STATE[backup.state].tone}>{STATE[backup.state].label}</Badge>
      {backup.last_success_at && <span className="block"><LastGood backup={backup} /></span>}
      {backup.copy_status && backup.copy_status !== 'succeeded' && <span className="block text-xs text-slate-600">Second copy: {COPY[backup.copy_status].label.toLowerCase()}</span>}
    </>
  )
}
