const lkr = new Intl.NumberFormat('en-LK', { style: 'currency', currency: 'LKR' })
export const formatLkr = (amount: number) => lkr.format(amount)

const dateTime = new Intl.DateTimeFormat('en-LK', { dateStyle: 'medium', timeStyle: 'short', timeZone: 'Asia/Colombo' })
export const formatDateTime = (value: string) => dateTime.format(new Date(value))

/** Always "Rs 1,250.00", whatever the browser locale does. Accepts the API's money strings. */
export function formatRs(value: string | number): string {
  const n = Number(value)
  if (!Number.isFinite(n)) return 'Rs 0.00'
  const [whole, cents] = Math.abs(n).toFixed(2).split('.')
  return `${n < 0 ? '-' : ''}Rs ${whole.replace(/\B(?=(\d{3})+(?!\d))/g, ',')}.${cents}`
}

/** Whole minutes as "45 min", "3 h 20 min" or "12 d 1 h": the two largest units, rounded down. */
export function formatMinutes(minutes: number): string {
  const total = Math.max(0, Math.floor(minutes))
  if (total < 60) return `${total} min`
  const [big, small, bigUnit, smallUnit] = total < 1440
    ? [Math.floor(total / 60), total % 60, 'h', 'min']
    : [Math.floor(total / 1440), Math.floor((total % 1440) / 60), 'd', 'h']
  return small ? `${big} ${bigUnit} ${small} ${smallUnit}` : `${big} ${bigUnit}`
}

export function formatBytes(bytes: number): string {
  const units = ['B', 'KB', 'MB', 'GB', 'TB']
  let n = bytes
  let i = 0
  while (n >= 1024 && i < units.length - 1) { n /= 1024; i++ }
  return `${n.toLocaleString('en-LK', { maximumFractionDigits: i > 1 ? 1 : 0 })} ${units[i]}`
}
