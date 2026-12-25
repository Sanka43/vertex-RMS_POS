/** Wall-clock helpers in a named IANA zone (the branch's), independent of the browser's zone. */
const fmtCache = new Map<string, Intl.DateTimeFormat>()
function parts(ms: number, tz: string) {
  let f = fmtCache.get(tz)
  if (!f) { f = new Intl.DateTimeFormat('en-GB', { timeZone: tz, hourCycle: 'h23', year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', second: '2-digit' }); fmtCache.set(tz, f) }
  const o: Record<string, string> = {}
  for (const p of f.formatToParts(new Date(ms))) o[p.type] = p.value
  return { y: o.year, m: o.month, d: o.day, h: o.hour, i: o.minute, s: o.second }
}

export const browserZone = () => Intl.DateTimeFormat().resolvedOptions().timeZone

/** "YYYY-MM-DD" of the instant in the zone. */
export function tzYmd(iso: string | number | Date, tz: string): string {
  const p = parts(new Date(iso).getTime(), tz); return `${p.y}-${p.m}-${p.d}`
}
export const todayIn = (tz: string) => tzYmd(Date.now(), tz)
/** "HH:mm" in the zone. */
export function tzTime(iso: string, tz: string): string { const p = parts(new Date(iso).getTime(), tz); return `${p.h}:${p.i}` }
/** ISO → <input type="datetime-local"> value in the zone. */
export function tzToLocalInput(iso: string | null | undefined, tz: string): string {
  if (!iso) return ''
  const p = parts(new Date(iso).getTime(), tz); return `${p.y}-${p.m}-${p.d}T${p.h}:${p.i}`
}
function offsetMs(ms: number, tz: string): number {
  const p = parts(ms, tz)
  return Date.UTC(+p.y, +p.m - 1, +p.d, +p.h, +p.i, +p.s) - Math.floor(ms / 1000) * 1000
}
/** datetime-local value read as wall-clock time in the zone → ISO (UTC). */
export function tzFromLocalInput(v: string, tz: string): string | null {
  if (!v) return null
  const [date, t = '00:00'] = v.split('T')
  const [y, m, d] = date.split('-').map(Number)
  const [h, i] = t.split(':').map(Number)
  const guess = Date.UTC(y, m - 1, d, h, i)
  let ms = guess - offsetMs(guess, tz)
  ms = guess - offsetMs(ms, tz)
  return new Date(ms).toISOString()
}
/** Calendar arithmetic on "YYYY-MM-DD" strings. */
export function addYmd(ymd: string, days: number): string {
  const [y, m, d] = ymd.split('-').map(Number)
  return new Date(Date.UTC(y, m - 1, d + days)).toISOString().slice(0, 10)
}
