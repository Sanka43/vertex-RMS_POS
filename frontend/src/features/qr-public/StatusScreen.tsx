import { useEffect, useState } from 'react'
import { money, QrError, toCents, type QrClient, type QrStatus } from './publicApi'
import { REQUEST_LIMITED, STATUS_LABEL } from './qrMessages'
import Sheet from './Sheet'

const time = new Intl.DateTimeFormat('en-LK', { hour: '2-digit', minute: '2-digit' })

export default function StatusScreen({ status, updatedAt, reconnecting, onMore, client, tableName, closed }: {
  status: QrStatus | null; updatedAt: Date | null; reconnecting: boolean; onMore: () => void; client: QrClient; tableName: string; closed: boolean
}) {
  return (
    <main className="mx-auto min-h-screen max-w-lg bg-white pb-40">
      <header className="border-b border-slate-200 px-4 py-3">
        <h1 className="text-lg font-semibold">Your orders · Table {tableName}</h1>
        <p className="text-xs text-slate-500" aria-live="polite">
          {reconnecting ? 'Reconnecting…' : updatedAt ? `Updated ${time.format(updatedAt)}` : 'Loading…'}
        </p>
      </header>
      {closed && <p className="m-4 rounded-lg bg-slate-100 p-3 text-sm">This table's order is closed. Thanks for visiting!</p>}
      <ul className="divide-y divide-slate-100 px-4" aria-live="polite">
        {status?.lines.map((l) => {
          const s = STATUS_LABEL[l.status] ?? STATUS_LABEL.pending
          const reason = l.status === 'rejected' && l.reason ? (/timed? ?out|expired/i.test(l.reason) ? 'Not confirmed in time — please ask staff' : l.reason) : null
          return (
            <li key={l.id} className="py-3">
              <div className="flex items-start justify-between gap-2">
                <div className="min-w-0">
                  <p className="font-medium">{l.qty} × {l.name}{l.variant ? ` · ${l.variant}` : ''}</p>
                  {!!l.components?.length && <p className="text-sm text-slate-600">{l.components.join(', ')}</p>}
                  {l.modifiers.length > 0 && <p className="text-sm text-slate-600">{l.modifiers.join(', ')}</p>}
                  {l.promotion && toCents(l.promotion.discount) > 0 && <p className="text-sm text-emerald-700">{l.promotion.name}: − {money(toCents(l.promotion.discount))}</p>}
                  {reason && <p className="text-sm text-red-800">{reason}</p>}
                </div>
                <span className={`shrink-0 rounded-full px-2.5 py-1 text-xs font-medium ${s.tone}`}>{s.label}</span>
              </div>
            </li>
          )
        })}
      </ul>
      {status && !status.lines.length && <p className="p-4 text-slate-600">No orders yet.</p>}
      {status && <p className="px-4 pt-3 font-semibold">Running total (confirmed items): <span className="tabular-nums">{money(toCents(status.approved_total))}</span></p>}
      <p className="px-4 pt-2 text-sm text-slate-600">Pay at the counter or ask for the bill.</p>
      <div className="fixed inset-x-0 bottom-0 space-y-2 border-t border-slate-200 bg-white p-3">
        {!closed && <ServiceButtons client={client} tableName={tableName} />}
        {!closed && <button type="button" onClick={onMore} className="h-12 w-full rounded-xl bg-slate-900 font-semibold text-white">Add more</button>}
      </div>
    </main>
  )
}

type Called = Record<'waiter' | 'bill', number | null>

export function ServiceButtons({ client, tableName }: { client: QrClient; tableName: string }) {
  const [called, setCalled] = useState<Called>({ waiter: null, bill: null })
  const [confirm, setConfirm] = useState<'waiter' | 'bill' | null>(null)
  const [msg, setMsg] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  const [now, setNow] = useState(() => Date.now())
  useEffect(() => { const t = setInterval(() => setNow(Date.now()), 30_000); return () => clearInterval(t) }, [])

  const active = (t: 'waiter' | 'bill') => called[t] !== null && now - called[t]! < 5 * 60_000
  const ago = (t: 'waiter' | 'bill') => Math.max(0, Math.round((now - called[t]!) / 60_000))

  const send = async (type: 'waiter' | 'bill') => {
    setBusy(true)
    setMsg(null)
    try {
      const r = await client.request(type)
      setCalled((c) => ({ ...c, [type]: new Date(r.created_at).getTime() || Date.now() }))
      setNow(Date.now())
      setConfirm(null)
    } catch (e) {
      setMsg(e instanceof QrError && e.status === 429 ? REQUEST_LIMITED : e instanceof QrError && e.status === 0 ? "You're offline." : 'Could not reach staff. Please try again.')
      if (e instanceof QrError && e.status === 429) setConfirm(null)
    } finally { setBusy(false) }
  }

  const label = { waiter: 'Call waiter', bill: 'Request bill' }
  return (
    <>
      <div className="grid grid-cols-2 gap-2">
        {(['waiter', 'bill'] as const).map((t) => (
          <button key={t} type="button" disabled={active(t)} onClick={() => setConfirm(t)} className="h-12 rounded-xl border border-slate-300 text-sm font-medium disabled:bg-slate-50 disabled:text-slate-600">
            {active(t) ? `${t === 'waiter' ? 'Waiter called' : 'Bill requested'} · ${ago(t)} min ago` : label[t]}
          </button>
        ))}
      </div>
      {msg && <p className="text-sm text-slate-700" role="status">{msg}</p>}
      {confirm && (
        <Sheet title={confirm === 'waiter' ? `Call a waiter to ${tableName}?` : `Ask for the bill at ${tableName}?`} onClose={() => setConfirm(null)} locked={busy}>
          <button type="button" disabled={busy} onClick={() => void send(confirm)} className="h-12 w-full rounded-xl bg-slate-900 font-semibold text-white disabled:opacity-50">
            {busy ? 'Sending…' : label[confirm]}
          </button>
        </Sheet>
      )}
    </>
  )
}
