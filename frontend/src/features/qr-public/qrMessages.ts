/** Customer-facing texts for the §2.8 error table (docs/m10b-ui.md). Plain words, no technical text. */
export type ScreenText = { title: string; body: string; action?: 'retry' | 'orders'; icon: string }

export const SCREENS: Record<string, ScreenText> = {
  qr_token_invalid: { icon: '⚠️', title: "This code doesn't work", body: 'Please ask staff for help.' },
  qr_token_rotated: { icon: '⚠️', title: 'This code is no longer valid', body: 'Please ask staff for a new code.' },
  qr_table_not_seated: { icon: '🪑', title: 'Please ask staff to seat you', body: 'Once a staff member seats you at this table, scan the code again or tap below.', action: 'retry' },
  qr_branch_closed: { icon: '🕒', title: "We're closed right now", body: 'Ordering opens when the restaurant is open.', action: 'retry' },
  qr_table_unavailable: { icon: '🚫', title: "This table isn't taking orders", body: 'Please ask staff.', action: 'retry' },
  qr_not_licensed: { icon: '🙋', title: "Table ordering isn't available here", body: 'Please order with staff.' },
  qr_session_closed: { icon: '🙏', title: "This table's order is closed", body: 'Thanks for visiting! Scan again if staff seat you for a new order.', action: 'orders' },
  qr_session_expired: { icon: '⏱️', title: 'Your session has ended', body: 'Scan the table code again.' },
  qr_session_wrong_table: { icon: '🔀', title: 'This code is for another table', body: 'Scan the code on your table.' },
  qr_table_session_limit: { icon: '📱', title: 'Too many phones at this table', body: 'Please order with a phone already in use, or ask staff.' },
  server_error: { icon: '⚠️', title: 'Something went wrong', body: 'Please try again or ask staff.', action: 'retry' },
}

export const isScreenCode = (code: string) => code in SCREENS

export const STATUS_LABEL: Record<string, { label: string; tone: string }> = {
  pending: { label: 'Waiting for staff', tone: 'bg-amber-100 text-amber-900' },
  approved: { label: 'Confirmed', tone: 'bg-sky-100 text-sky-900' },
  preparing: { label: 'Preparing', tone: 'bg-indigo-100 text-indigo-900' },
  served: { label: 'Served', tone: 'bg-emerald-100 text-emerald-900' },
  rejected: { label: 'Not accepted', tone: 'bg-red-100 text-red-900' },
}

export const SUBMIT_LIMITED = 'Lots of orders from this table just now. Wait a moment or ask staff.'
export const TOO_LARGE = 'Orders over LKR 50,000 need staff. Please ask a waiter.'
export const REQUEST_LIMITED = "You've already asked. Staff are on the way."
