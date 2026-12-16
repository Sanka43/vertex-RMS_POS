import { useEffect, useState } from 'react'
import { formatRs } from '../../../shared/format'
import type { BranchMenuItem, BranchMenuVariant } from '../../../shared/types'
import { Badge, Button, Field, FormError, Input, MoneyInput, Notice, Status } from '../../../shared/ui'
import { cents, fromCents, useBranchCan, usePosBranch } from '../posShared'
import { pullSnapshot, queueSale, readSnapshot, type Snapshot } from './sync'
import { calcTaxes } from './tax'
import { useOfflineSync } from './useOfflineSync'

type Option = { id: string; name: string; price_delta: string }
type Line = { key: string; item: BranchMenuItem; variant: BranchMenuVariant; options: Option[]; quantity: number }
type Pick = { item: BranchMenuItem; variant: BranchMenuVariant; chosen: string[] }

const groupsOf = (item: BranchMenuItem) => (item.modifier_groups ?? []).map((g) => ({ ...g, options: g.options.filter((o) => o.is_active) })).filter((g) => g.options.length)
/** Per-unit price including modifiers, as backend PosService::addLines (unit + modifier deltas). */
const unitC = (l: Pick | Line, opts: Option[]) => cents(l.variant.price) + opts.reduce((t, o) => t + cents(o.price_delta), 0)
const lineName = (l: Line) => `${l.item.name}${l.variant.name ? ` · ${l.variant.name}` : ''}${l.options.length ? ` (${l.options.map((o) => o.name).join(', ')})` : ''}`

/**
 * Offline quick sale (m6-spec §3, spec §8): takeaway, menu from the saved branch snapshot, cash only.
 * The sale is queued as events and synced in order when the connection returns. The server re-prices
 * and flags any price change as a conflict, so the amounts here are the device's best knowledge.
 */
export default function OfflineSale() {
  const { branchId } = usePosBranch()
  const can = useBranchCan(branchId)
  const sync = useOfflineSync()
  const [snap, setSnap] = useState<Snapshot | null | undefined>(undefined)
  const [loadError, setLoadError] = useState<string | null>(null)
  const [lines, setLines] = useState<Line[]>([])
  const [name, setName] = useState('')
  const [tendered, setTendered] = useState('')
  const [error, setError] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  const [pick, setPick] = useState<Pick | null>(null)
  const [done, setDone] = useState<{ changeC: number } | null>(null)

  const [attempt, setAttempt] = useState(0)
  useEffect(() => {
    let alive = true
    void readSnapshot(branchId).then(async (saved) => {
      if (!alive) return
      setSnap(saved ?? null)
      if (!navigator.onLine) return
      try { const fresh = await pullSnapshot(branchId); if (alive) setSnap(fresh) } catch (e) { if (alive && !saved) setLoadError((e as Error).message) }
    })
    return () => { alive = false }
  }, [branchId, attempt])

  if (!can('pos.offline') && !can('orders.manage')) return <p className="text-slate-500">You do not have permission to take offline sales at this branch.</p>
  if (snap === undefined) return <Status loading error={null} />
  if (!snap) return <Status loading={false} error={loadError ?? 'This device has no saved menu yet. Connect once to download it.'} onRetry={() => { setLoadError(null); setAttempt((n) => n + 1) }} />

  const noTaxes = !snap.tax_profiles
  const calc = calcTaxes(lines.map((l) => ({ gross_c: unitC(l, l.options) * l.quantity, tax_profile_ids: l.item.tax_profile_ids ?? [] })), snap.tax_profiles ?? [])
  const totalC = calc.grand_c
  const tenderedC = cents(tendered)
  const addLine = (item: BranchMenuItem, variant: BranchMenuVariant, options: Option[]) => {
    setDone(null)
    const key = [variant.id, ...options.map((o) => o.id).sort()].join('|')
    setLines((ls) => ls.some((l) => l.key === key)
      ? ls.map((l) => l.key === key ? { ...l, quantity: l.quantity + 1 } : l)
      : [...ls, { key, item, variant, options, quantity: 1 }])
  }
  const add = (item: BranchMenuItem, variant: BranchMenuVariant) => groupsOf(item).length ? setPick({ item, variant, chosen: [] }) : addLine(item, variant, [])
  const pickGroups = pick ? groupsOf(pick.item) : []
  const pickInvalid = pickGroups.find((g) => { const n = g.options.filter((o) => pick!.chosen.includes(o.id)).length; return n < g.min_select || n > g.max_select })
  const toggle = (groupId: string, optionId: string) => setPick((p) => {
    if (!p) return p
    const g = pickGroups.find((x) => x.id === groupId)!
    const inGroup = g.options.map((o) => o.id)
    if (p.chosen.includes(optionId)) return { ...p, chosen: p.chosen.filter((id) => id !== optionId) }
    const others = g.max_select === 1 ? p.chosen.filter((id) => !inGroup.includes(id)) : p.chosen
    if (g.max_select > 1 && p.chosen.filter((id) => inGroup.includes(id)).length >= g.max_select) return p
    return { ...p, chosen: [...others, optionId] }
  })
  const confirmPick = () => {
    if (!pick || pickInvalid) return
    addLine(pick.item, pick.variant, pickGroups.flatMap((g) => g.options.filter((o) => pick.chosen.includes(o.id))))
    setPick(null)
  }
  const change = (key: string, by: number) => setLines((ls) => ls.map((l) => l.key === key ? { ...l, quantity: l.quantity + by } : l).filter((l) => l.quantity > 0))

  const pay = async () => {
    setError(null)
    if (noTaxes) return setError('This device has no saved tax rates. Connect once to refresh the menu.')
    if (!lines.length) return setError('Add at least one item.')
    if (tenderedC < totalC) return setError('Tendered can’t be less than the total.')
    setBusy(true)
    try {
      await queueSale(branchId, {
        order: { order_type: 'takeaway', customer_name: name.trim() || null },
        lines: lines.map((l) => ({ menu_item_id: l.item.id, variant_id: l.variant.id, modifier_option_ids: l.options.map((o) => o.id), name: lineName(l), quantity: l.quantity, unit_price: l.variant.price })),
        totals: { tax_total: fromCents(calc.tax_c), grand_total: fromCents(calc.grand_c) },
        send: lines.some((l) => l.item.is_kitchen_item),
        cash: { amount: fromCents(totalC), tendered: fromCents(tenderedC) },
      })
      setDone({ changeC: tenderedC - totalC })
      setLines([]); setName(''); setTendered('')
    } catch (e) {
      setError(`The sale could not be saved on this device: ${(e as Error).message}`)
    } finally {
      setBusy(false)
    }
  }

  return (
    <div className="grid gap-4 lg:grid-cols-[1fr_22rem]">
      <section aria-label="Menu">
        <div className="mb-3 flex flex-wrap items-center gap-2">
          <h1 className="text-lg font-semibold">Offline sale</h1>
          <Badge tone={sync.online ? 'green' : 'amber'}>{sync.online ? 'Online' : 'Offline'}</Badge>
          <span className="text-xs text-slate-500">Menu saved {new Date(snap.saved_at).toLocaleString('en-LK')}</span>
        </div>
        {pick && (
          <div role="dialog" aria-label={`Options for ${pick.item.name}`} className="mb-4 space-y-3 rounded-lg border border-slate-300 bg-white p-4">
            <p className="font-medium">{pick.item.name}{pick.variant.name ? ` · ${pick.variant.name}` : ''}</p>
            {pickGroups.map((g) => (
              <fieldset key={g.id}>
                <legend className="mb-1 text-sm text-slate-700">{g.name} <span className="text-xs text-slate-500">{g.min_select ? `choose ${g.min_select === g.max_select ? g.min_select : `${g.min_select}–${g.max_select}`}` : `optional, up to ${g.max_select}`}</span></legend>
                <div className="flex flex-wrap gap-2">
                  {g.options.map((o) => {
                    const on = pick.chosen.includes(o.id)
                    return <button key={o.id} type="button" aria-pressed={on} onClick={() => toggle(g.id, o.id)} className={`rounded-md border px-3 py-1.5 text-sm ${on ? 'border-slate-900 bg-slate-900 text-white' : 'border-slate-300 bg-white hover:bg-slate-50'}`}>{o.name}{Number(o.price_delta) ? ` +${formatRs(o.price_delta)}` : ''}</button>
                  })}
                </div>
              </fieldset>
            ))}
            <div className="flex gap-2">
              <Button disabled={!!pickInvalid} onClick={confirmPick}>Add {formatRs(fromCents(unitC(pick, pickGroups.flatMap((g) => g.options.filter((o) => pick.chosen.includes(o.id))))))}</Button>
              <Button variant="secondary" onClick={() => setPick(null)}>Cancel</Button>
            </div>
          </div>
        )}
        {snap.menu.categories.map((c) => (
          <div key={c.id} className="mb-4">
            <h2 className="mb-2 text-sm font-semibold text-slate-700">{c.name}</h2>
            <ul className="grid grid-cols-2 gap-2 sm:grid-cols-3 xl:grid-cols-4">
              {c.items.flatMap((item) => item.variants.filter((v) => v.is_available).map((v) => (
                <li key={v.id}>
                  <button onClick={() => add(item, v)} className="flex min-h-16 w-full flex-col items-start rounded-lg border border-slate-200 bg-white p-3 text-left hover:bg-slate-50">
                    <span className="text-sm font-medium">{item.name}{v.name ? ` · ${v.name}` : ''}</span>
                    <span className="mt-auto text-sm tabular-nums text-slate-600">{formatRs(v.price)}</span>
                  </button>
                </li>
              )))}
            </ul>
          </div>
        ))}
      </section>

      <aside aria-label="Sale" className="h-fit space-y-4 rounded-lg border border-slate-200 bg-white p-4 lg:sticky lg:top-4">
        {done && <Notice tone="success">Sale saved on this device. Change {formatRs(fromCents(done.changeC))}. {sync.online ? 'Syncing now.' : 'It will sync when the connection returns.'}</Notice>}
        <Field label="Customer name (optional)"><Input value={name} maxLength={60} onChange={(e) => setName(e.target.value)} /></Field>
        {!lines.length ? <p className="text-sm text-slate-500">Tap items to add them.</p> : (
          <ul className="divide-y divide-slate-100">
            {lines.map((l) => (
              <li key={l.key} className="flex items-center gap-2 py-2 text-sm">
                <span className="flex-1">{lineName(l)}</span>
                <Button variant="secondary" aria-label={`One less ${l.item.name}`} onClick={() => change(l.key, -1)}>−</Button>
                <span className="w-6 text-center tabular-nums">{l.quantity}</span>
                <Button variant="secondary" aria-label={`One more ${l.item.name}`} onClick={() => change(l.key, 1)}>+</Button>
                <span className="w-24 text-right tabular-nums">{formatRs(fromCents(unitC(l, l.options) * l.quantity))}</span>
              </li>
            ))}
          </ul>
        )}
        <dl className="space-y-1 border-t border-slate-200 pt-3 text-sm">
          <div className="flex justify-between"><dt>Subtotal</dt><dd className="tabular-nums">{formatRs(fromCents(calc.subtotal_c))}</dd></div>
          {calc.rows.map((r) => (
            <div key={r.tax_profile_id} className="flex justify-between text-slate-600">
              <dt>{r.tax_name} {Number(r.rate)}%{r.is_inclusive ? ' (incl.)' : ''}</dt><dd className="tabular-nums">{formatRs(fromCents(r.tax_c))}</dd>
            </div>
          ))}
          <div className="flex justify-between text-base font-semibold"><dt>Total</dt><dd className="tabular-nums">{formatRs(fromCents(totalC))}</dd></div>
        </dl>
        {noTaxes && <Notice>This device has no saved tax rates. Connect once to refresh the menu before taking offline sales.</Notice>}
        <p className="text-xs text-slate-500">Cash only while offline. Prices and tax are from the saved menu; the server checks them when the sale syncs.</p>
        <Field label="Cash tendered"><MoneyInput inputMode="decimal" value={tendered} onChange={(e) => setTendered(e.target.value)} /></Field>
        {tenderedC >= totalC && totalC > 0 && <p className="text-sm">Change <span className="font-semibold tabular-nums">{formatRs(fromCents(tenderedC - totalC))}</span></p>}
        <FormError error={error} />
        <Button size="lg" className="w-full" disabled={busy || !lines.length} onClick={() => void pay()}>{busy ? 'Saving…' : 'Take cash'}</Button>
      </aside>
    </div>
  )
}
