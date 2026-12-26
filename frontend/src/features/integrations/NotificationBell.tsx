import { useCallback, useEffect } from 'react'
import { Link, useLocation } from 'react-router-dom'
import { apiWithMeta } from '../../shared/api'
import { useLoad } from '../../shared/hooks'

/** Bell with the unread count (meta.unread); refreshes on navigation and every 60 s. */
export default function NotificationBell() {
  const { pathname } = useLocation()
  const unread = useLoad(useCallback(() => apiWithMeta<unknown[]>('/notifications', { query: { unread: 1 } }).then((r) => Number(r.meta.unread ?? 0)), []))
  const { reload } = unread
  useEffect(() => { reload() }, [pathname, reload])
  useEffect(() => { const t = setInterval(reload, 60_000); return () => clearInterval(t) }, [reload])
  useEffect(() => { window.addEventListener('rms:notifications', reload); return () => window.removeEventListener('rms:notifications', reload) }, [reload])
  const n = unread.data ?? 0
  return (
    <Link to="/admin/notifications" className="relative inline-flex items-center gap-1 rounded-md px-2 py-1 text-sm text-slate-700 hover:bg-slate-100" aria-label={n ? `Notifications, ${n} unread` : 'Notifications'}>
      <svg aria-hidden="true" viewBox="0 0 24 24" className="h-5 w-5" fill="none" stroke="currentColor" strokeWidth="2"><path d="M6 8a6 6 0 1 1 12 0c0 7 3 9 3 9H3s3-2 3-9" /><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0" /></svg>
      {n > 0 && <span className="rounded-full bg-red-600 px-1.5 text-xs font-semibold text-white">{n > 99 ? '99+' : n}</span>}
    </Link>
  )
}
