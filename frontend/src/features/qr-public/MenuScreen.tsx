import { useMemo, useState } from 'react'
import { money, toCents, type QrComboGroup, type QrItem, type QrMenu, type QrVariant } from './publicApi'
import Sheet from './Sheet'
import { MAX_QTY, NOTE_MAX, unitCents, type CartLine } from './cart'

export default function MenuScreen({ menu, onAdd, hasOrders, onOrders, header, subtitle }: {
  menu: QrMenu; onAdd: (line: CartLine) => void; hasOrders: boolean; onOrders: () => void; header?: React.ReactNode
  /** M13b online store: replaces the table line. */
  subtitle?: string
}) {
  const [open, setOpen] = useState<QrItem | null>(null)
  const [query, setQuery] = useState('')
  const itemCount = menu.categories.reduce((n, c) => n + c.items.length, 0)
  const cats = useMemo(() => {
    const q = query.trim().toLowerCase()
    return q ? menu.categories.map((c) => ({ ...c, items: c.items.filter((i) => i.name.toLowerCase().includes(q)) })).filter((c) => c.items.length) : menu.categories
  }, [menu, query])

  return (
    <>
      <header className="sticky top-0 z-20 border-b border-slate-200 bg-white">
        <div className="flex items-center justify-between gap-2 px-4 py-3">
          <div className="min-w-0">
            <p className="truncate font-semibold">{menu.branch.name}</p>
            <p className="text-sm text-slate-600">{subtitle ?? `Table ${menu.table.name}`}</p>
          </div>
          {hasOrders && <button type="button" onClick={onOrders} className="h-12 px-2 text-sm font-medium underline">Your orders</button>}
        </div>
        {header}
        <nav aria-label="Categories" className="flex gap-2 overflow-x-auto px-4 pb-3">
          {cats.map((c) => (
            <button key={c.id} type="button" onClick={() => document.getElementById(`cat-${c.id}`)?.scrollIntoView({ behavior: 'smooth' })}
              className="h-10 shrink-0 rounded-full border border-slate-300 px-4 text-sm">{c.name}</button>
          ))}
        </nav>
      </header>
      {itemCount >= 20 && (
        <div className="px-4 pt-3">
          <input type="search" value={query} onChange={(e) => setQuery(e.target.value)} placeholder="Search the menu" aria-label="Search the menu"
            className="h-12 w-full rounded-xl border border-slate-300 px-3 text-base" />
        </div>
      )}
      {!menu.categories.length && <p className="p-6 text-center text-slate-600">Nothing to order right now. Please ask staff.</p>}
      {cats.map((c) => (
        <section key={c.id} id={`cat-${c.id}`} className="scroll-mt-32 px-4 pt-4">
          <h2 className="mb-2 text-lg font-semibold">{c.name}</h2>
          <ul className="divide-y divide-slate-100">
            {c.items.map((item) => (
              <li key={item.id} className={`flex gap-3 py-3 ${item.available ? '' : 'opacity-50'}`}>
                {(item.thumb_url ?? item.photo_url)
                  ? <img src={item.thumb_url ?? item.photo_url ?? undefined} alt="" loading="lazy" width={64} height={64} className="h-16 w-16 shrink-0 rounded-lg object-cover" />
                  : <div className="h-16 w-16 shrink-0 rounded-lg bg-slate-100" aria-hidden="true" />}
                <div className="min-w-0 flex-1">
                  <p className="font-medium">{item.name}</p>
                  {item.description && <p className="line-clamp-2 text-sm text-slate-600">{item.description}</p>}
                  <VariantPrice v={item.variants.find((v) => v.available) ?? item.variants[0]} className="mt-1 block text-sm" />
                </div>
                {item.available
                  ? <button type="button" onClick={() => setOpen(item)} className="h-12 shrink-0 self-center rounded-xl bg-slate-900 px-4 font-semibold text-white" aria-label={`Add ${item.name}`}>Add</button>
                  : <span className="self-center text-sm text-slate-600">Not available</span>}
              </li>
            ))}
          </ul>
        </section>
      ))}
      {open && <ItemSheet item={open} onClose={() => setOpen(null)} onAdd={(l) => { onAdd(l); setOpen(null) }} />}
    </>
  )
}

function ItemSheet({ item, onClose, onAdd, initial }: { item: QrItem; onClose: () => void; onAdd: (line: CartLine) => void; initial?: CartLine }) {
  const variants = item.variants.filter((v) => v.available)
  const [variantId, setVariantId] = useState<string | null>(initial?.variantId ?? variants[0]?.id ?? null)
  const [picked, setPicked] = useState<string[]>(initial?.options.map((o) => o.id) ?? [])
  const [qty, setQty] = useState(initial?.qty ?? 1)
  const [note, setNote] = useState(initial?.note ?? '')
  const combos = item.kind === 'combo' ? (item.combo_groups ?? []) : []
  const [chosen, setChosen] = useState<Record<string, string[]>>(() => Object.fromEntries(combos.map((g) => [g.id,
    initial?.components ? initial.components.filter((c) => c.group_id === g.id).map((c) => c.item_variant_id) : g.choices.filter((c) => c.is_default).slice(0, g.max_select).map((c) => c.item_variant_id)])))
  const chosenIds = combos.flatMap((g) => chosen[g.id] ?? [])
  const unit = unitCents(item, variantId, picked, chosenIds)
  const groupsOk = item.modifier_groups.every((g) => {
    const n = g.options.filter((o) => picked.includes(o.id)).length
    return n >= g.min_select && (g.max_select <= 0 || n <= g.max_select)
  }) && combos.every((g) => (chosen[g.id]?.length ?? 0) >= g.min_select)
  const pickChoice = (g: QrComboGroup, vid: string) => setChosen((p) => {
    const cur = p[g.id] ?? []
    if (cur.includes(vid)) return { ...p, [g.id]: cur.filter((x) => x !== vid) }
    if (g.max_select === 1) return { ...p, [g.id]: [vid] }
    if (cur.length >= g.max_select) return p
    return { ...p, [g.id]: [...cur, vid] }
  })

  const toggle = (groupId: string, optionId: string) => {
    const g = item.modifier_groups.find((x) => x.id === groupId)!
    setPicked((cur) => {
      if (cur.includes(optionId)) return cur.filter((x) => x !== optionId)
      const inGroup = cur.filter((x) => g.options.some((o) => o.id === x))
      if (g.max_select === 1) return [...cur.filter((x) => !inGroup.includes(x)), optionId]
      if (g.max_select > 0 && inGroup.length >= g.max_select) return cur
      return [...cur, optionId]
    })
  }

  const add = () => {
    const v = item.variants.find((x) => x.id === variantId)
    const options = item.modifier_groups.flatMap((g) => g.options).filter((o) => picked.includes(o.id))
    onAdd({ key: initial?.key ?? `${item.id}:${Date.now()}`, itemId: item.id, name: item.name, variantId, variantName: item.variants.length > 1 ? v?.name ?? null : null,
      options, qty, note: note.slice(0, NOTE_MAX), unitCents: unit,
      ...(combos.length ? { components: combos.flatMap((g) => (chosen[g.id] ?? []).map((vid) => {
        const c = g.choices.find((x) => x.item_variant_id === vid)!
        return { group_id: g.id, item_variant_id: vid, name: c.variant_name === 'Regular' ? c.name : `${c.name} (${c.variant_name})`, price: c.price }
      })) } : {}) })
  }

  return (
    <Sheet title={item.name} onClose={onClose}>
      {item.description && <p className="mb-3 text-slate-700">{item.description}</p>}
      {variants.length > 1 && (
        <fieldset className="mb-4">
          <legend className="mb-1 font-medium">Size</legend>
          {variants.map((v) => (
            <label key={v.id} className="flex min-h-12 items-center justify-between gap-2">
              <span className="flex items-center gap-2"><input type="radio" name="variant" checked={variantId === v.id} onChange={() => setVariantId(v.id)} className="h-5 w-5" />{v.name}</span>
              <VariantPrice v={v} className="text-slate-700" />
            </label>
          ))}
        </fieldset>
      )}
      {combos.map((g) => (
        <fieldset key={g.id} className="mb-4">
          <legend className="mb-1 font-medium">{g.name} <span className="text-sm font-normal text-slate-600">({g.min_select > 0 ? `pick ${g.min_select === g.max_select ? g.min_select : `${g.min_select}–${g.max_select}`}` : `up to ${g.max_select}`})</span></legend>
          {g.choices.map((c) => (
            <label key={c.item_variant_id} className="flex min-h-12 items-center justify-between gap-2">
              <span className="flex items-center gap-2"><input type={g.max_select === 1 ? 'radio' : 'checkbox'} name={`combo-${g.id}`} checked={chosen[g.id]?.includes(c.item_variant_id) ?? false} onChange={() => pickChoice(g, c.item_variant_id)} className="h-5 w-5" />{c.variant_name === 'Regular' ? c.name : `${c.name} (${c.variant_name})`}</span>
              {toCents(c.price) !== 0 ? <span className="tabular-nums text-slate-700">+{money(toCents(c.price))}</span> : <span className="text-sm text-slate-500">Included</span>}
            </label>
          ))}
        </fieldset>
      ))}
      {item.modifier_groups.map((g) => (
        <fieldset key={g.id} className="mb-4">
          <legend className="mb-1 font-medium">{g.name} {g.min_select > 0 && <span className="text-sm font-normal text-slate-600">(pick {g.min_select === g.max_select ? g.min_select : `at least ${g.min_select}`})</span>}</legend>
          {g.options.map((o) => (
            <label key={o.id} className="flex min-h-12 items-center justify-between gap-2">
              <span className="flex items-center gap-2"><input type="checkbox" checked={picked.includes(o.id)} onChange={() => toggle(g.id, o.id)} className="h-5 w-5" />{o.name}</span>
              {toCents(o.price) !== 0 && <span className="tabular-nums text-slate-700">+{money(toCents(o.price))}</span>}
            </label>
          ))}
        </fieldset>
      ))}
      <label className="mb-1 block font-medium" htmlFor="qr-note">Any requests?</label>
      <textarea id="qr-note" value={note} maxLength={NOTE_MAX} onChange={(e) => setNote(e.target.value)} rows={2} className="w-full rounded-xl border border-slate-300 p-3 text-base" />
      <p className="text-right text-xs text-slate-500">{note.length}/{NOTE_MAX}</p>
      <div className="mt-3 flex items-center gap-3">
        <Stepper value={qty} onChange={setQty} label={item.name} />
        <button type="button" disabled={!groupsOk || !variantId} onClick={add} className="h-12 flex-1 rounded-xl bg-slate-900 font-semibold text-white disabled:opacity-50">
          {initial ? 'Update' : 'Add'} · <span className="tabular-nums">{money(unit * qty)}</span>
        </button>
      </div>
    </Sheet>
  )
}

export function Stepper({ value, onChange, label, min = 1 }: { value: number; onChange: (n: number) => void; label: string; min?: number }) {
  return (
    <div className="flex items-center rounded-xl border border-slate-300">
      <button type="button" className="h-12 w-12 text-xl" disabled={value <= min} onClick={() => onChange(value - 1)} aria-label={`Fewer ${label}`}>−</button>
      <span className="w-8 text-center tabular-nums" aria-live="polite">{value}</span>
      <button type="button" className="h-12 w-12 text-xl" disabled={value >= MAX_QTY} onClick={() => onChange(value + 1)} aria-label={`More ${label}`}>+</button>
    </div>
  )
}

/** M10c c3: promotion price with the usual price struck through. */
function VariantPrice({ v, className }: { v: QrVariant | undefined; className?: string }) {
  if (!v) return null
  if (!v.promotion) return <span className={`tabular-nums ${className ?? ''}`}>{money(toCents(v.price))}</span>
  return (
    <span className={`tabular-nums ${className ?? ''}`}>
      <s className="mr-1 text-slate-400">{money(toCents(v.price))}</s>
      <span className="font-semibold text-emerald-700">{money(toCents(v.promotion.price))}</span>
      <span className="ml-1 text-xs text-emerald-700">{v.promotion.name}</span>
    </span>
  )
}
