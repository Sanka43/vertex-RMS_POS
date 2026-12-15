import { useState } from 'react'
import type { ChannelMode } from '../../shared/realtime'

const TEXT: Record<ChannelMode, { dot: string; label: string; help: string }> = {
  live: { dot: 'bg-emerald-500', label: 'Live', help: 'Connected. Changes show up instantly.' },
  connecting: { dot: 'bg-slate-400', label: 'Connecting…', help: 'Connecting to live updates. What you see was loaded just now.' },
  polling: { dot: 'bg-amber-400', label: 'Checking every 5 s', help: 'Live updates are not connected, so the screen checks the server every 5 seconds.' },
  offline: { dot: 'bg-red-500', label: 'Offline', help: "Can't reach the server. Tickets may be out of date." },
}

/** Connection pill for KDS (dark) and POS (light). Tap for a one-line explanation. */
export default function ConnectionPill({ mode, denied, lastUpdate, dark = false, small = false }: { mode: ChannelMode; denied?: boolean; lastUpdate?: Date | null; dark?: boolean; small?: boolean }) {
  const [open, setOpen] = useState(false)
  const t = TEXT[mode]
  const last = lastUpdate ? lastUpdate.toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit' }) : null
  const label = denied && mode !== 'offline' ? 'No access to live updates' : mode === 'offline' && last ? `Offline – last update ${last}` : t.label
  return (
    <span className="relative inline-block">
      <button type="button" onClick={() => setOpen((o) => !o)} aria-expanded={open}
        className={`inline-flex items-center gap-2 rounded-full border ${small ? 'px-2 py-0.5 text-xs' : 'px-3 py-1.5 text-sm'} ${dark ? 'border-slate-600 bg-slate-800 text-slate-100' : 'border-slate-300 bg-white text-slate-700'}`}>
        <span className={`h-2.5 w-2.5 rounded-full ${denied ? 'bg-red-500' : t.dot}`} aria-hidden />{label}
      </button>
      {open && (
        <span role="status" className={`absolute right-0 z-30 mt-2 w-64 rounded-md p-3 text-sm shadow-lg ${dark ? 'bg-slate-700 text-slate-100' : 'border border-slate-200 bg-white text-slate-700'}`}>
          {denied ? 'This login has no access to live updates here, so the screen checks the server instead.' : t.help}
        </span>
      )}
    </span>
  )
}
