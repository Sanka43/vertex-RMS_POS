import { useState, type ReactNode } from 'react'
import { useNavigate } from 'react-router-dom'
import { disconnectRealtime } from '../../shared/realtime'
import { useAuth } from '../../shared/use-auth'

/** Dark full-screen shell for the kitchen display (m5-ui §1). The board fills the centre and right slots. */
export default function KdsLayout({ title, subtitle, centre, right, children, muted, onToggleMute }: {
  title: string; subtitle?: string; centre?: ReactNode; right?: ReactNode; children: ReactNode; muted?: boolean; onToggleMute?: () => void
}) {
  const { me, logout } = useAuth()
  const navigate = useNavigate()
  const [menu, setMenu] = useState(false)
  const fullscreen = () => (document.fullscreenElement ? document.exitFullscreen() : document.documentElement.requestFullscreen()).catch(() => undefined)
  return (
    <div className="flex min-h-screen flex-col bg-slate-900 text-slate-100">
      <header className="sticky top-0 z-30 flex min-h-14 flex-wrap items-center gap-3 border-b border-slate-700 bg-slate-900 px-4 py-2">
        <div className="mr-auto">
          <span className="text-xl font-semibold">{title}</span>
          {subtitle && <span className="ml-2 text-sm text-slate-400">{subtitle}</span>}
        </div>
        {centre && <div className="text-lg text-slate-300">{centre}</div>}
        <div className="ml-auto flex flex-wrap items-center gap-2">
          {right}
          <button type="button" onClick={fullscreen} className="rounded-md border border-slate-600 px-3 py-1.5 text-sm hover:bg-slate-800">Full screen</button>
          <span className="relative">
            <button type="button" aria-expanded={menu} onClick={() => setMenu((m) => !m)} className="rounded-md border border-slate-600 px-3 py-1.5 text-sm hover:bg-slate-800">{me?.user.name ?? 'Menu'} ▾</button>
            {menu && (
              <div className="absolute right-0 z-40 mt-2 w-48 overflow-hidden rounded-md bg-slate-700 text-sm shadow-xl" role="menu">
                {onToggleMute && <button role="menuitem" className="block w-full px-4 py-3 text-left hover:bg-slate-600" onClick={() => { setMenu(false); onToggleMute() }}>{muted ? 'Turn sound on' : 'Mute sound'}</button>}
                {me && me.permissions.includes('inventory.wastage') && Array.isArray(me.modules) && (me.modules as unknown[]).includes('inventory') && <button role="menuitem" className="block w-full px-4 py-3 text-left hover:bg-slate-600" onClick={() => navigate('/kds/wastage')}>Record wastage</button>}
                {me && (me.permissions.some((p) => !p.startsWith('kds.'))) && <button role="menuitem" className="block w-full px-4 py-3 text-left hover:bg-slate-600" onClick={() => navigate('/admin')}>Back to admin</button>}
                <button role="menuitem" className="block w-full px-4 py-3 text-left hover:bg-slate-600" onClick={async () => { if (!(await logout())) return; disconnectRealtime(); navigate('/login') }}>Sign out</button>
              </div>
            )}
          </span>
        </div>
      </header>
      <main className="flex-1 p-4">{children}</main>
    </div>
  )
}
