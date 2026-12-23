import { useEffect, useState } from 'react'
import { SCREENS } from './qrMessages'

/** Full-screen end/error states (§2.3, §2.8). */
export default function ErrorScreen({ code, onRetry, onOrders }: { code: string; onRetry: () => void; onOrders?: () => void }) {
  const s = SCREENS[code] ?? SCREENS.server_error
  const [wait, setWait] = useState(0)
  useEffect(() => {
    if (wait <= 0) return
    const t = setTimeout(() => setWait((n) => n - 1), 1000)
    return () => clearTimeout(t)
  }, [wait])

  return (
    <main className="flex min-h-screen flex-col items-center justify-center gap-4 bg-white p-6 text-center" role="alert">
      <span className="text-5xl" aria-hidden="true">{s.icon}</span>
      <h1 className="text-2xl font-semibold text-slate-900">{s.title}</h1>
      <p className="max-w-xs text-base text-slate-700">{s.body}</p>
      {s.action === 'retry' && (
        <button type="button" disabled={wait > 0} onClick={() => { setWait(10); onRetry() }}
          className="mt-2 h-12 w-full max-w-xs rounded-xl bg-slate-900 text-base font-semibold text-white disabled:opacity-50">
          {wait > 0 ? `Try again in ${wait}s` : 'Try again'}
        </button>
      )}
      {s.action === 'orders' && onOrders && (
        <button type="button" onClick={onOrders} className="mt-2 h-12 w-full max-w-xs rounded-xl border border-slate-300 text-base font-semibold">View my orders</button>
      )}
    </main>
  )
}

export function LoadingScreen({ onRetry }: { onRetry: () => void }) {
  const [slow, setSlow] = useState(false)
  useEffect(() => { const t = setTimeout(() => setSlow(true), 8000); return () => clearTimeout(t) }, [])
  return (
    <main className="min-h-screen bg-white" aria-busy="true">
      <div className="h-14 animate-pulse bg-slate-100" />
      <div className="flex gap-2 p-4">{[0, 1, 2].map((i) => <div key={i} className="h-9 w-24 animate-pulse rounded-full bg-slate-100" />)}</div>
      <div className="space-y-3 px-4">{[0, 1, 2, 3].map((i) => <div key={i} className="h-20 animate-pulse rounded-xl bg-slate-100" />)}</div>
      <p className="p-4 text-center text-slate-600" role="status">Opening the menu…</p>
      {slow && (
        <div className="px-4 text-center">
          <p className="text-slate-700">Still loading. Check your connection.</p>
          <button type="button" onClick={onRetry} className="mt-3 h-12 w-full rounded-xl bg-slate-900 font-semibold text-white">Try again</button>
        </div>
      )}
    </main>
  )
}
