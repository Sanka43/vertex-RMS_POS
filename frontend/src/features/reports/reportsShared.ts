/** M8 reports (backend/app/Modules/Reports/ReportController.php). All amounts are decimal strings in LKR. */
export type ReportKey = 'sales-summary' | 'sales-by-item' | 'sales-by-category' | 'sales-by-hour' | 'payments' | 'tax' | 'voids-refunds' | 'cashiers' | 'stock' | 'staff-performance' | 'sales-by-channel' | 'peak-hours' | 'aov-trend' | 'branch-comparison'
export type Row = Record<string, string | number | boolean | null>
export type ReportData = { rows?: Row[]; grid?: Row[]; series?: Row[]; totals?: Row | Record<string, unknown>; voided?: Row[]; group?: string }
export type ReportMeta = { definition?: string; timezone?: string; filters?: { from: string; to: string; branch_ids: string[] } }

export const REPORTS: { key: ReportKey; label: string; module?: string; permission?: string }[] = [
  { key: 'sales-summary', label: 'Sales summary' },
  { key: 'sales-by-item', label: 'By item' },
  { key: 'sales-by-category', label: 'By category' },
  { key: 'sales-by-hour', label: 'By hour' },
  { key: 'sales-by-channel', label: 'By channel' },
  { key: 'peak-hours', label: 'Peak hours' },
  { key: 'aov-trend', label: 'AOV trend' },
  { key: 'branch-comparison', label: 'Branches', permission: 'reports.compare' },
  { key: 'payments', label: 'Payments' },
  { key: 'tax', label: 'Tax' },
  { key: 'voids-refunds', label: 'Voids & refunds' },
  { key: 'cashiers', label: 'Cashiers' },
  { key: 'staff-performance', label: 'Staff' },
  { key: 'stock', label: 'Stock', module: 'inventory', permission: 'inventory.view' },
]

export const MONEY = new Set(['gross', 'discounts', 'net_sales', 'net', 'service_charge', 'tax_exclusive', 'tax_inclusive', 'total_billed', 'refunds',
  'net_after_refunds', 'average_bill', 'promotions', 'total', 'amount', 'taxable_amount', 'tax_amount', 'payments_taken', 'payments', 'net_collected', 'avg_bill', 'cash_variance'])
const HIDDEN = /(^|_)id$|^voided_by$/
const LABELS: Record<string, string> = {
  branch_name: 'Branch', item_name: 'Item', variant_name: 'Size', category_name: 'Category', void_quantity: 'Voided qty', net_sales: 'Net sales (ex tax)',
  tax_exclusive: 'Tax (added)', tax_inclusive: 'Tax (in price)', refund_count: 'Refunds (no.)', net_after_refunds: 'Net after refunds',
  payment_count: 'Payments (no.)', is_inclusive: 'In price', rate: 'Rate %', user_name: 'User', at: 'When', sale_reversal: 'Returned', is_low: 'Low',
  on_hand: 'On hand', reorder_level: 'Reorder at', void_lines: 'Voided lines', payments_taken: 'Payments taken',
  voided_by_name: 'Voided by', voided_at: 'When',
}
/** Index = ISO weekday % 7 (the API sends 1 = Monday … 7 = Sunday). */
export const WEEKDAYS = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat']
export const SECTIONS: Record<string, string> = { voided_line: 'Voided line', voided_payment: 'Voided payment', voided_bill: 'Voided bill', cancelled_order: 'Cancelled order', refund: 'Refund' }

export const label = (key: string) => LABELS[key] ?? key.charAt(0).toUpperCase() + key.slice(1).replaceAll('_', ' ')
/** M14a reports with their own views (AnalyticsViews.tsx). */
export const ANALYTICS = new Set<string>(['sales-by-channel', 'peak-hours', 'aov-trend', 'branch-comparison'])

export const columnsOf = (rows: Row[]) => (rows[0] ? Object.keys(rows[0]).filter((k) => !HIDDEN.test(k)) : [])

/** Local yyyy-mm-dd (dates are business dates, not UTC). */
export const ymd = (d: Date) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`

export type Preset = 'today' | 'yesterday' | 'last7' | 'last30' | 'month' | 'custom'
export function presetRange(p: Exclude<Preset, 'custom'>): { from: string; to: string } {
  const now = new Date()
  const day = (offset: number) => ymd(new Date(now.getFullYear(), now.getMonth(), now.getDate() + offset))
  if (p === 'today') return { from: day(0), to: day(0) }
  if (p === 'yesterday') return { from: day(-1), to: day(-1) }
  if (p === 'month') return { from: ymd(new Date(now.getFullYear(), now.getMonth(), 1)), to: day(0) }
  if (p === 'last30') return { from: day(-29), to: day(0) }
  return { from: day(-6), to: day(0) }
}

/** Branch the /admin/dashboard shows (also set by the Branches report). */
export const DASHBOARD_BRANCH_KEY = 'rms.dashboard.branch'
