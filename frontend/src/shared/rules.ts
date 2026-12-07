import type { ApiError } from './api'

const MESSAGES: Record<string, string> = {
  category_has_items: 'This category still has items. Move or archive its items first.',
  floor_has_tables: 'This floor still has tables. Archive its tables first.',
  table_in_use: 'This table is occupied or reserved. Set it to Available or Out of service first.',
  parent_archived: 'Its parent is archived. Restore it first.',
  last_active_variant: 'An item needs at least one active size. Add or turn on another size first.',
  max_select_exceeds_options: 'Max choices is more than the number of active options. Lower max choices or add options.',
}

export const isRuleCode = (code: string) => code in MESSAGES

/** Plain-English text for a 422 rule error; falls back to the server message. */
export function ruleMessage(e: Pick<ApiError, 'code' | 'message'>): string {
  return MESSAGES[e.code] ?? e.message
}
