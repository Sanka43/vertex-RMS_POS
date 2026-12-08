import type { ApiError } from './api'

const MESSAGES: Record<string, string> = {
  category_has_items: 'This category still has items. Move or archive its items first.',
  floor_has_tables: 'This floor still has tables. Archive its tables first.',
  table_in_use: 'This table is occupied or reserved. Set it to Available or Out of service first.',
  parent_archived: 'Its parent is archived. Restore it first.',
  last_active_variant: 'An item needs at least one active size. Add or turn on another size first.',
  order_version_conflict: "This order was changed on another device. We've loaded the latest version — check it and try again.",
  idempotency_key_reused: 'This request was already sent with different details. Close the form and start again.',
  order_not_open: "This order is no longer open, so items can't be changed. Reopen the bill first.",
  order_not_billable: 'Add at least one item before issuing the bill.',
  order_not_cancellable: "This order can't be cancelled: it has payments or is already closed.",
  bill_not_reopenable: "This bill has payments, so it can't be reopened. Void the payments first.",
  table_unavailable: 'This table is not free (occupied, reserved or out of service). Pick another table.',
  item_unavailable: 'An item is not available at this branch right now.',
  modifier_selection_invalid: 'Check the choices for this item: some required options are missing or too many are picked.',
  discount_exceeds_limit: 'The discount is more than the order total (or over 100%).',
  line_already_voided: 'This line was already voided.',
  bill_not_payable: 'This bill is already paid or voided.',
  payment_exceeds_balance: 'The payments add up to more than the balance due. Lower an amount.',
  tendered_too_low: 'Cash given is less than the amount. Enter the cash received.',
  payment_already_void: 'This payment was already voided.',
  bill_already_paid: "The bill is fully paid, so payments can't be voided. Use a refund instead.",
  order_not_refundable: 'Only paid orders can be refunded.',
  refund_exceeds_paid: "The refund is more than what's left to refund.",
  refund_quantity_exceeded: "You're refunding more of an item than was billed or is left.",
  bill_void: "This bill was voided and can't be printed.",
  max_select_exceeds_options: 'Max choices is more than the number of active options. Lower max choices or add options.',
}

export const isRuleCode = (code: string) => code in MESSAGES

/** Plain-English text for a 422 rule error; falls back to the server message. */
export function ruleMessage(e: Pick<ApiError, 'code' | 'message'>): string {
  return MESSAGES[e.code] ?? e.message
}
