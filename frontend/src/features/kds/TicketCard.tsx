import { useRef, useState } from 'react'
import type { KitchenSettings, KitchenTicket, KitchenTicketItem } from '../../shared/types'
import { formatAge, footerLabel, ITEM_CHIP, ITEM_WORD, nextStatus, orderTypeWord, prevStatus } from './kdsShared'

type Props = {
  ticket: KitchenTicket
  now: number
  settings: KitchenSettings
  canUpdate: boolean
  busy: Set<string>
  flash: boolean
  highlight: boolean
  leaving: boolean
  showStation: boolean
  onTouch: () => void
  onBumpItem: (item: KitchenTicketItem) => void
  onRecallItem: (item: KitchenTicketItem) => void
  onBumpTicket: () => void
  onRecallTicket: () => void
  onRush: () => void
  onClear: () => void
  /** M10c c4 */
  canSend: boolean
  onHold: () => void
  onFire: () => void
  onPrint: () => void
}

const LONG_PRESS_MS = 600
const DEBOUNCE_MS = 400

export default function TicketCard(p: Props) {
  const { ticket: t, settings } = p
  const [menu, setMenu] = useState(false)
  const [itemMenu, setItemMenu] = useState<string | null>(null)
  const press = useRef<{ timer: number; fired: boolean } | null>(null)
  const lastTap = useRef<Record<string, number>>({})

  const ageMs = p.now - new Date(t.received_at).getTime()
  const mins = ageMs / 60000
  // M10c c4: late at target_minutes (prep time), warn at 75 %. Held tickets have no timer.
  const isHeld = t.status === 'held'
  const target = t.target_minutes ?? settings.late_minutes
  const late = !isHeld && mins >= target
  const warn = !isHeld && !late && mins >= target * 0.75
  const rush = t.priority === 'rush'
  const cancelledAll = t.status === 'cancelled'
  const footer = footerLabel(t)

  const border = isHeld ? 'border-l-violet-500' : late ? 'border-l-red-500' : warn ? 'border-l-amber-400' : 'border-l-slate-500'
  const timerCls = late ? 'text-red-400' : warn ? 'text-amber-300' : 'text-slate-200'
  const bg = t.status === 'ready' ? 'bg-emerald-950' : 'bg-slate-800'
  const ring = p.flash ? 'ring-4 ring-yellow-400' : p.highlight ? 'ring-4 ring-sky-400' : ''

  const startPress = (item: KitchenTicketItem) => {
    if (!p.canUpdate || isHeld) return
    p.onTouch()
    const timer = window.setTimeout(() => { if (press.current) press.current.fired = true; setItemMenu(item.id) }, LONG_PRESS_MS)
    press.current = { timer, fired: false }
  }
  const endPress = () => { if (press.current) window.clearTimeout(press.current.timer) }
  const tap = (item: KitchenTicketItem) => {
    if (!p.canUpdate || isHeld) return
    if (press.current?.fired) { press.current = null; return }
    press.current = null
    const last = lastTap.current[item.id] ?? 0
    if (Date.now() - last < DEBOUNCE_MS) return
    lastTap.current[item.id] = Date.now()
    if (item.status === 'cancelled' || !nextStatus(item.status) || p.busy.has(item.id)) return
    p.onBumpItem(item)
  }

  const head = t.table_code ? `${t.table_code} · ${orderTypeWord(t.order_type)}` : `${orderTypeWord(t.order_type)}${t.customer_name ? ` · ${t.customer_name}` : ''}`

  return (
    <article onPointerDown={p.onTouch}
      className={`flex w-80 flex-col overflow-visible rounded-xl border-l-4 ${border} ${bg} ${ring} ${rush ? 'border-t-4 border-t-red-500' : ''} transition-opacity duration-200 ${p.leaving ? 'opacity-0' : 'opacity-100'}`}
      aria-label={`Ticket ${t.ticket_number}`}>
      <header className="relative border-b border-slate-700 px-4 pb-2 pt-3">
        <div className="flex items-center gap-2">
          <span className="text-4xl font-bold">#{t.ticket_number}</span>
          {rush && <span className="rounded bg-red-600 px-2 py-0.5 text-sm font-bold text-white">RUSH</span>}
          {late && <span className="rounded bg-red-900 px-2 py-0.5 text-sm font-bold text-red-100">LATE</span>}
          {isHeld ? <span className="ml-auto rounded bg-violet-600 px-2 py-0.5 text-lg font-bold text-white">Held</span> : (
          <span className={`ml-auto flex items-center gap-2 font-mono text-2xl tabular-nums ${timerCls}`} title={`Target ${target} min`}>
            {late && <span className="h-2.5 w-2.5 rounded-full bg-red-500 motion-safe:animate-pulse" aria-hidden />}
            {formatAge(ageMs)}
          </span>
          )}
          {(
            <button type="button" aria-label="Ticket actions" aria-expanded={menu} onClick={() => setMenu((m) => !m)}
              className="min-h-14 min-w-12 rounded-md text-3xl leading-none text-slate-300 hover:bg-slate-700">⋯</button>
          )}
        </div>
        <p className="text-lg text-slate-300">{head} · {t.order_number}</p>
        {p.showStation && <p className="text-lg font-semibold text-sky-300">{t.station_name}</p>}
        {menu && (
          <div className="absolute right-2 top-16 z-20 w-56 overflow-hidden rounded-lg bg-slate-700 text-lg shadow-xl" role="menu">
            {isHeld && p.canSend && <button role="menuitem" className="block min-h-14 w-full px-4 text-left font-semibold hover:bg-slate-600" onClick={() => { setMenu(false); p.onFire() }}>Fire now</button>}
            {t.status === 'new' && p.canUpdate && <button role="menuitem" className="block min-h-14 w-full px-4 text-left hover:bg-slate-600" onClick={() => { setMenu(false); p.onHold() }}>Hold</button>}
            {p.canUpdate && !isHeld && <button role="menuitem" className="block min-h-14 w-full px-4 text-left hover:bg-slate-600" onClick={() => { setMenu(false); p.onRush() }}>{rush ? 'Remove rush' : 'Mark rush'}</button>}
            {p.canUpdate && !isHeld && <button role="menuitem" className="block min-h-14 w-full px-4 text-left hover:bg-slate-600" onClick={() => { setMenu(false); p.onRecallTicket() }}>Recall last step</button>}
            <button role="menuitem" className="block min-h-14 w-full px-4 text-left hover:bg-slate-600" onClick={() => { setMenu(false); p.onPrint() }}>Print KOT{t.kot_print_count ? ` (printed ${t.kot_print_count}×)` : ''}</button>
          </div>
        )}
      </header>

      {cancelledAll && <p className="bg-red-700 px-4 py-2 text-xl font-bold text-white">Order cancelled</p>}

      <ul className="flex-1 divide-y divide-slate-700">
        {t.items.map((it, idx) => {
          const comboHead = !!it.combo_name && t.items[idx - 1]?.order_line_id !== it.order_line_id
          const chip = ITEM_CHIP[it.status]
          const cancelled = it.status === 'cancelled'
          const next = nextStatus(it.status)
          const label = `${it.item_name}, ${Number(it.quantity)}, ${ITEM_WORD[it.status]}.${p.canUpdate && next ? ` Tap to mark ${ITEM_WORD[next].toLowerCase()}` : ''}`
          return (
            <li key={it.id} className={`relative ${it.combo_name ? 'border-l-4 border-sky-700' : ''}`}>
              {comboHead && <p className="px-4 pt-2 text-xl font-semibold text-sky-300">{it.combo_name}</p>}
              <button type="button" aria-label={label} disabled={!p.canUpdate || isHeld}
                onPointerDown={() => startPress(it)} onPointerUp={endPress} onPointerLeave={endPress} onClick={() => tap(it)}
                onContextMenu={(e) => e.preventDefault()}
                className={`flex min-h-14 w-full items-start gap-3 px-4 py-2 text-left select-none disabled:cursor-default ${p.canUpdate ? 'active:bg-slate-700' : ''} ${it.status === 'served' ? 'opacity-50' : ''} ${p.busy.has(it.id) ? 'opacity-60' : ''}`}>
                <span className={`flex-1 text-2xl ${cancelled ? 'text-slate-500 line-through' : ''}`}>
                  {it.combo_name && <span className="text-slate-500">↳ </span>}<b>{Number(it.quantity)}</b> × {it.item_name}{it.variant_name && it.variant_name !== 'Regular' && <span className="text-slate-300"> {it.variant_name}</span>}
                  {it.modifiers.map((m, i) => <span key={i} className="block pl-6 text-xl text-slate-300">+ {m.option_name}</span>)}
                  {it.line_note && <span className="block pl-6 text-xl italic text-amber-200">“{it.line_note}”</span>}
                </span>
                <span className={`mt-1 shrink-0 rounded px-2 py-1 text-base font-semibold ${chip.cls}`}>{p.busy.has(it.id) ? '…' : chip.label}</span>
              </button>
              {itemMenu === it.id && (
                <div className="absolute right-2 top-12 z-20 w-48 overflow-hidden rounded-lg bg-slate-700 text-lg shadow-xl" role="menu">
                  <button role="menuitem" disabled={!prevStatus(it.status)} className="block min-h-14 w-full px-4 text-left hover:bg-slate-600 disabled:opacity-40"
                    onClick={() => { setItemMenu(null); p.onRecallItem(it) }}>Recall</button>
                  <button role="menuitem" className="block min-h-14 w-full px-4 text-left hover:bg-slate-600" onClick={() => setItemMenu(null)}>Close</button>
                </div>
              )}
            </li>
          )
        })}
      </ul>

      {t.note && <p className="border-t border-slate-700 px-4 py-2 text-xl text-amber-200">Note: {t.note}</p>}
      {isHeld ? (p.canSend && <div className="p-3"><button type="button" onClick={p.onFire} className="min-h-14 w-full rounded-lg bg-violet-500 text-xl font-semibold text-white hover:bg-violet-400">Fire now</button></div>) : p.canUpdate && (cancelledAll
        ? <div className="p-3"><button type="button" onClick={p.onClear} className="min-h-14 w-full rounded-lg bg-red-700 text-xl font-semibold text-white hover:bg-red-600">Clear</button></div>
        : footer && <div className="p-3"><button type="button" onClick={p.onBumpTicket} className="min-h-14 w-full rounded-lg bg-slate-100 text-xl font-semibold text-slate-900 hover:bg-white">{footer}</button></div>)}
    </article>
  )
}
