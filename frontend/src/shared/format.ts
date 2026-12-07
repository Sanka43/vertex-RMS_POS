const lkr = new Intl.NumberFormat('en-LK', { style: 'currency', currency: 'LKR' })
export const formatLkr = (amount: number) => lkr.format(amount)

const dateTime = new Intl.DateTimeFormat('en-LK', { dateStyle: 'medium', timeStyle: 'short', timeZone: 'Asia/Colombo' })
export const formatDateTime = (value: string) => dateTime.format(new Date(value))
