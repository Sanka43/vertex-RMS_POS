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
