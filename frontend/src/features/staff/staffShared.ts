/** M12b staff shapes (backend/app/Modules/Staff). Times are ISO strings; money is a decimal string. */
export type EmploymentStatus = 'active' | 'on_leave' | 'terminated'
export type Employee = {
  id: string; user_id: string | null; employee_code: string; first_name: string; last_name: string | null; name: string
  job_title: string | null; phone: string | null; nic_masked: string | null; employment_status: EmploymentStatus; has_pin: boolean
  branch_ids: string[]; hourly_rate: string | null; pay_visible: boolean
}
export type RotaShift = { id: string; branch_id: string; employee_id: string; employee_name: string | null; starts_at: string; ends_at: string; role: string | null; published: boolean }
export type Attendance = {
  id: string; employee_id: string; employee_name: string | null; clock_in_at: string; clock_out_at: string | null; source: string
  worked_minutes: number | null; stale_open: boolean; edited: boolean; edit_reason: string | null
}
export type TimesheetRow = {
  attendance_id: string; employee_id: string; employee_name: string | null; clock_in_at: string; clock_out_at: string | null; edited: boolean; stale_open: boolean
  scheduled_start: string | null; scheduled_end: string | null; worked_minutes: number | null; scheduled_minutes: number | null
  late_minutes: number; early_leave_minutes: number; overtime_minutes: number
}

export const STATUS_LABEL: Record<EmploymentStatus, string> = { active: 'Active', on_leave: 'On leave', terminated: 'Terminated' }
export const STATUS_TONE = { active: 'green', on_leave: 'amber', terminated: 'grey' } as const

/** ISO → value for <input type="datetime-local"> in the browser's zone. */
export function toLocalInput(iso: string | null | undefined) {
  if (!iso) return ''
  const d = new Date(iso)
  const p = (n: number) => String(n).padStart(2, '0')
  return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())}T${p(d.getHours())}:${p(d.getMinutes())}`
}
/** datetime-local value → ISO with offset, so the server never guesses the zone. */
export const fromLocalInput = (v: string) => (v ? new Date(v).toISOString() : null)

export const time = (iso: string) => new Date(iso).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })
export const hm = (min: number | null | undefined) => (min == null ? '—' : `${Math.floor(min / 60)}h ${String(min % 60).padStart(2, '0')}m`)

export const ymd = (d: Date) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
export function mondayOf(d: Date) {
  const x = new Date(d.getFullYear(), d.getMonth(), d.getDate())
  x.setDate(x.getDate() - ((x.getDay() + 6) % 7))
  return x
}
export const addDays = (d: Date, n: number) => new Date(d.getFullYear(), d.getMonth(), d.getDate() + n)
