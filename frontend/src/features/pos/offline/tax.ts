import type { TaxProfile } from '../../../shared/types'

/** Decimal string (up to 4 dp) → integer scaled by 10^4. */
const scaled4 = (v: string) => {
  const [i, f = ''] = v.trim().split('.')
  return BigInt(i || '0') * 10000n + BigInt((f + '0000').slice(0, 4))
}
/** num / den rounded HALF_UP (non-negative inputs), as backend Money::mulDiv. */
const divHalfUp = (num: bigint, den: bigint) => (2n * num + den) / (2n * den)

export type TaxRow = { tax_profile_id: string; tax_name: string; rate: string; is_inclusive: boolean; taxable_c: number; tax_c: number }

/**
 * Offline mirror of backend Pos/TaxCalculator for a takeaway sale without discounts:
 * no service charge, each active 'tax' profile on the sum of its linked lines (no compounding),
 * rounded once per row to 2 dp HALF_UP. Inclusive rows are extracted (base × r / (100 + r)) and not added.
 */
export function calcTaxes(lines: { gross_c: number; tax_profile_ids: string[] }[], profiles: TaxProfile[]) {
  const rows: TaxRow[] = []
  for (const p of profiles) {
    if (!p.is_active || p.tax_type !== 'tax') continue
    const linked = lines.filter((l) => l.tax_profile_ids.includes(p.id))
    if (!linked.length) continue
    const base = linked.reduce((s, l) => s + l.gross_c, 0)
    const r = scaled4(p.rate)
    const tax = p.is_inclusive ? divHalfUp(BigInt(base) * r, 1000000n + r) : divHalfUp(BigInt(base) * r, 1000000n)
    rows.push({ tax_profile_id: p.id, tax_name: p.tax_name, rate: p.rate, is_inclusive: p.is_inclusive, taxable_c: base, tax_c: Number(tax) })
  }
  const subtotal_c = lines.reduce((s, l) => s + l.gross_c, 0)
  const tax_c = rows.filter((r) => !r.is_inclusive).reduce((s, r) => s + r.tax_c, 0)
  return { rows, subtotal_c, tax_c, grand_c: subtotal_c + tax_c }
}
