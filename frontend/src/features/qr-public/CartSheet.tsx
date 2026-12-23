import { money } from './publicApi'
import Sheet from './Sheet'
import { Stepper } from './MenuScreen'
import { CAP_CENTS, cartTotal, MAX_LINES, NOTE_MAX, type CartLine } from './cart'
import { TOO_LARGE } from './qrMessages'

export default function CartSheet({ lines, note, onNote, onChange, onClose, onSend, sending, error, badItems, online }: {
  lines: CartLine[]; note: string; onNote: (s: string) => void; onChange: (lines: CartLine[]) => void; onClose: () => void
  onSend: () => void; sending: boolean; error: string | null; badItems: string[]; online: boolean
}) {
  const total = cartTotal(lines)
  const tooMany = lines.length > MAX_LINES
  const tooLarge = total > CAP_CENTS
  const hasBad = lines.some((l) => badItems.includes(l.itemId))
  const set = (key: string, patch: Partial<CartLine>) => onChange(lines.map((l) => (l.key === key ? { ...l, ...patch } : l)))

  return (
    <Sheet title="Your order" onClose={onClose} locked={sending}>
      {!lines.length && <p className="text-slate-600">Your order is empty.</p>}
      <ul className="divide-y divide-slate-100">
        {lines.map((l) => {
          const bad = badItems.includes(l.itemId)
          return (
            <li key={l.key} className={`py-3 ${bad ? 'rounded-lg bg-red-50 px-2' : ''}`}>
              <div className="flex justify-between gap-2">
                <div className="min-w-0">
                  <p className="font-medium">{l.name}{l.variantName ? ` · ${l.variantName}` : ''}</p>
                  {!!l.components?.length && <p className="text-sm text-slate-600">{l.components.map((c) => c.name).join(', ')}</p>}
                  {l.options.length > 0 && <p className="text-sm text-slate-600">{l.options.map((o) => o.name).join(', ')}</p>}
                  {l.note && <p className="text-sm italic text-slate-600">“{l.note}”</p>}
                  {bad && <p className="text-sm font-medium text-red-800">No longer available</p>}
                </div>
                <p className="shrink-0 tabular-nums">{money(l.unitCents * l.qty)}</p>
              </div>
              <div className="mt-2 flex items-center justify-between">
                <Stepper value={l.qty} onChange={(qty) => set(l.key, { qty })} label={l.name} />
                <button type="button" disabled={sending} onClick={() => onChange(lines.filter((x) => x.key !== l.key))} className="h-12 px-3 text-sm text-red-800 underline">Remove</button>
              </div>
            </li>
          )
        })}
      </ul>
      {hasBad && (
        <button type="button" onClick={() => onChange(lines.filter((l) => !badItems.includes(l.itemId)))} className="mt-2 h-12 w-full rounded-xl border border-red-300 font-medium text-red-800">
          Remove unavailable items
        </button>
      )}
      <label htmlFor="qr-order-note" className="mt-4 block font-medium">Note for the order</label>
      <textarea id="qr-order-note" value={note} maxLength={NOTE_MAX} rows={2} onChange={(e) => onNote(e.target.value)} className="w-full rounded-xl border border-slate-300 p-3 text-base" />
      <div className="mt-3 flex justify-between text-lg font-semibold"><span>Total</span><span className="tabular-nums">{money(total)}</span></div>
      <p className="text-sm text-slate-600">Estimated. Final prices are confirmed by the restaurant.</p>
      {tooMany && <p className="mt-2 text-sm text-amber-900">Up to 30 items per order. Send this and add more after.</p>}
      {tooLarge && <p className="mt-2 text-sm text-amber-900">{TOO_LARGE}</p>}
      {error && <p className="mt-2 rounded-lg bg-red-50 p-3 text-sm text-red-900" role="alert">{error}</p>}
      <button type="button" onClick={onSend} disabled={sending || !lines.length || tooMany || tooLarge || hasBad || !online}
        className="mt-4 h-14 w-full rounded-xl bg-slate-900 text-base font-semibold text-white disabled:opacity-50">
        {sending ? 'Sending…' : 'Send order'}
      </button>
    </Sheet>
  )
}
