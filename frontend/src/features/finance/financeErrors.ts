import { ApiError } from '../../shared/api'
import { isRuleCode, ruleMessage } from '../../shared/rules'
import { formatRs } from '../../shared/format'

/** Friendly message for a finance error, adding the details the API sends (gaps, balances). */
export function rulesMessage(e: unknown): string {
  if (!(e instanceof ApiError)) return e instanceof Error ? e.message : String(e ?? 'Something went wrong.')
  const base = isRuleCode(e.code) ? ruleMessage(e) : e.message
  const d = e.details ?? {}
  if (e.code === 'export_unbalanced') {
    if (d.debit !== undefined) return `${base} Debits ${formatRs(String(d.debit))}, credits ${formatRs(String(d.credit))}.`
    if (d.difference !== undefined) return `${base} Difference ${formatRs(String(d.difference))}.`
  }
  if (e.code === 'days_not_closed' && Array.isArray(d.missing)) {
    const list = (d.missing as unknown[]).slice(0, 10).map((m) => { const x = m as { branch?: string; date?: string }; return `${x.branch ?? ''} ${x.date ?? ''}`.trim() }).join(', ')
    return `${base} ${d.count ?? d.missing.length} still open: ${list}${Number(d.count) > 10 ? '…' : ''}`
  }
  if (e.code === 'open_shifts_exist' && d.open_shifts !== undefined) return `${base} (${Array.isArray(d.open_shifts) ? d.open_shifts.length : String(d.open_shifts)} open)`
  if (e.code === 'period_closed' && d.business_date) return `${base} (${String(d.business_date)})`
  if (e.code === 'petty_cash_insufficient' && d.balance !== undefined) return `${base} Balance ${formatRs(String(d.balance))}.`
  return base
}
