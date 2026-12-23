import { toCents, type QrItem, type QrSubmitLine } from './publicApi'

export type CartLine = {
  key: string; itemId: string; name: string; variantId: string | null; variantName: string | null
  options: { id: string; name: string; price: string }[]; qty: number
  /** M10d d4: combo picks; names for display, server re-prices. */
  components?: { group_id: string; item_variant_id: string; name: string; price: string }[]; note: string; unitCents: number
}

export const MAX_LINES = 30
export const MAX_QTY = 20
export const NOTE_MAX = 200
/** Default branch cap (§6 H4); the server enforces the real value and answers qr_order_too_large. */
export const CAP_CENTS = 50_000_00

export function unitCents(item: QrItem, variantId: string | null, optionIds: string[], comboVariantIds: string[] = []) {
  const v = item.variants.find((x) => x.id === variantId) ?? item.variants[0]
  const opts = item.modifier_groups.flatMap((g) => g.options).filter((o) => optionIds.includes(o.id))
  const picks = (item.combo_groups ?? []).flatMap((g) => g.choices).filter((c) => comboVariantIds.includes(c.item_variant_id))
  return toCents(v?.promotion?.price ?? v?.price ?? 0) + opts.reduce((s, o) => s + toCents(o.price), 0) + picks.reduce((s, c) => s + toCents(c.price), 0)
}

export const cartTotal = (lines: CartLine[]) => lines.reduce((s, l) => s + l.unitCents * l.qty, 0)
export const cartCount = (lines: CartLine[]) => lines.reduce((s, l) => s + l.qty, 0)

export const toSubmit = (lines: CartLine[]): QrSubmitLine[] => lines.map((l) => ({
  menu_item_id: l.itemId, variant_id: l.variantId, modifier_ids: l.options.map((o) => o.id), ...(l.components ? { components: l.components.map((c) => ({ group_id: c.group_id, item_variant_id: c.item_variant_id })) } : {}), qty: l.qty, note: l.note.trim() || null,
}))

/** Survives a refresh in sessionStorage, keyed by table name; never the token (§2.4). */
const key = (table: string) => `rms.qr.cart.${table}`
export function loadCart(table: string): CartLine[] {
  try { return JSON.parse(sessionStorage.getItem(key(table)) ?? '[]') as CartLine[] } catch { return [] }
}
export function saveCart(table: string, lines: CartLine[]) {
  try { if (lines.length) sessionStorage.setItem(key(table), JSON.stringify(lines)); else sessionStorage.removeItem(key(table)) } catch { /* private mode */ }
}
