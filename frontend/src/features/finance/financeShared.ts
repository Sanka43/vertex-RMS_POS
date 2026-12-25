/** Shared finance types and helpers (m12-spec §c). Money stays as API strings; sums use integer cents (BigInt), never float. */
export type Category = { id: string; name: string; active: boolean }
export type Expense = {
  id: string; branch_id: string; business_date: string; category_id: string; description: string; supplier: string | null
  amount: string; input_vat: string; payment_source: 'petty_cash' | 'bank' | 'card' | 'drawer'; shift_id: string | null
  has_receipt: boolean; status: 'pending' | 'approved' | 'rejected' | 'void'; approved_at: string | null
  voided_at: string | null; void_reason: string | null; created_at: string | null
}
export type PettyMovement = { id: string; business_date: string; type: string; amount: string; balance_after: string; expense_id: string | null; reason: string | null; created_at: string }
export type ReconRow = { method: 'cash' | 'card'; expected: string; live_expected: string; counted: string | null; variance: string | null; status: 'open' | 'reconciled'; note: string | null; reconciled_at: string | null; open_shifts: number | null }
export type TaxRow = { tax_name: string; tax_type: string; rate: string; inclusive: boolean; taxable_base: string; tax: string; refunded_base: string; refunded_tax: string; net_base: string; net_tax: string }
export type JournalLine = { date: string; branch: string; mapping_key: string; account_code: string; description: string; debit: string; credit: string }
export type Mapping = { mapping_key: string; account_code: string; account_name: string | null }
export type DayClose = { id: string; business_date: string; closed_at: string; reopened_at: string | null; reopen_reason: string | null }
export type MonthClose = { id: string; month: string; closed_at: string; reopened_at: string | null; reopen_reason: string | null }

export const SOURCES: Record<Expense['payment_source'], string> = { petty_cash: 'Petty cash', bank: 'Bank', card: 'Card', drawer: 'Cash drawer (open shift)' }
export const STATUS_TONE = { pending: 'amber', approved: 'green', rejected: 'red', void: 'grey' } as const

export function today(): string {
  const d = new Date()
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
}

function cents(v: string | null | undefined): bigint {
  const s = (v ?? '0').trim() || '0'
  const neg = s.startsWith('-')
  const [w, f = ''] = s.replace('-', '').split('.')
  const c = BigInt(w || '0') * 100n + BigInt((f + '00').slice(0, 2))
  return neg ? -c : c
}

/** Exact sum of money strings, returned as "1234.50". */
export function sumMoney(values: (string | null | undefined)[]): string {
  const t = values.reduce((a, v) => a + cents(v), 0n)
  const abs = t < 0n ? -t : t
  return `${t < 0n ? '-' : ''}${abs / 100n}.${String(abs % 100n).padStart(2, '0')}`
}

export function isNegative(v: string | null | undefined): boolean { return cents(v) < 0n }
export function isZero(v: string | null | undefined): boolean { return cents(v) === 0n }
