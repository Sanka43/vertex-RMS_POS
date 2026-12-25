export type Branch = {
  id: string
  business_id: string
  name: string
  /** m12-spec §c: approval limit for expenses (money string); present once the branch payload carries it. */
  expense_approval_threshold?: string | null
  /** m13-spec §a decision 1: default reservation length (15–720, default 90). */
  reservation_default_minutes?: number
  branch_code: string
  address?: string | null
  phone?: string | null
  email?: string | null
  timezone?: string
  currency: string
  status?: 'active' | 'inactive'
  /** M10 H2: cash-up variance above this needs a manager (default 500). */
  cash_variance_threshold?: string | null
  /** M11a */ count_approval_threshold?: string | null
  /** M11c */ po_approval_threshold?: string | null
}

export type Business = { id: string; name: string; business_code: string; base_currency: string; status: string }

export type TaxProfile = {
  id: string
  branch_id: string
  tax_name: string
  rate: string
  tax_type: 'tax' | 'service_charge'
  is_inclusive: boolean
  is_active: boolean
}

export type Role = { id: string; name: string; description: string | null; is_system: boolean; permissions: { id: string; permission_code: string }[] }

export type RoleAssignment = { role_id: string; business_id: string | null; branch_id: string | null; role?: { id: string; name: string } }

export type StaffUser = { id: string; name: string; email: string; phone: string | null; status: 'active' | 'disabled'; assignments: RoleAssignment[] }

export type AuditEntry = {
  id: string
  action: string
  entity_type: string
  entity_id: string | null
  branch_id: string | null
  old_values: unknown
  new_values: unknown
  created_at: string
  user_name: string | null
}

export type Me = {
  user: { id: string; name: string; email: string }
  tenant: { id?: string; name: string; slug: string }
  modules: unknown
  permissions: string[]
  branches: Branch[]
  scopes?: Record<string, Scope>
}

export type Scope = { business_ids: string[]; branch_ids: string[]; branches?: Branch[] }

export type MenuCategory = {
  id: string; business_id: string; name: string; description: string | null; sort_order: number
  item_count: number; archived_at: string | null
}

export type ItemVariant = { id: string; name: string; base_price: string; sort_order: number; is_active: boolean }

export type ModifierOption = { id: string; name: string; price_delta: string; sort_order: number; is_active: boolean }

export type ModifierGroup = {
  id: string; business_id?: string; name: string; min_select: number; max_select: number; sort_order?: number
  options: ModifierOption[]; archived_at?: string | null; item_count?: number
}

export type ItemType = 'food' | 'beverage' | 'other'

export type MenuChannel = 'pos' | 'qr' | 'online' | 'kiosk'

/** M10d d4: combo groups and their choices (a choice is a plain item variant). */
export type ComboChoice = { item_variant_id: string; menu_item_id: string; name: string; variant_name: string; price_delta: string; is_default: boolean }
export type ComboGroup = { id: string; name: string; min_select: number; max_select: number; sort_order: number; choices: ComboChoice[] }
export type ItemKind = 'item' | 'combo'
export type OrderLineComponent = { group_name: string; menu_item_id?: string; item_variant_id?: string; name: string; variant_name: string; price_delta: string; quantity?: string }

export type MenuItem = {
  id: string; business_id: string; category_id: string; category_name: string; name: string; sku: string | null
  description: string | null; item_type: ItemType; is_kitchen_item: boolean; sort_order: number; archived_at: string | null
  /** M10c c4: minutes to prepare (1–240), drives the KDS late timer. */
  prep_minutes?: number | null
  /** M10d d3: re-encoded WebP image and 400 px thumbnail, null when none. */
  image_url?: string | null; thumb_url?: string | null
  /** M10d d3: where the item is sold; non-empty subset of pos/qr. */
  channels?: MenuChannel[]
  /** M10d d4 */ kind?: ItemKind; combo_groups?: ComboGroup[]
  variants: ItemVariant[]; modifier_groups?: ModifierGroup[]
}

export type BranchMenuVariant = { id: string; name: string; base_price: string; price: string; is_overridden: boolean; is_available: boolean }

export type BranchMenuItem = {
  id: string; name: string; item_type: ItemType; is_kitchen_item: boolean; tax_profile_ids: string[]
  variants: BranchMenuVariant[]; modifier_groups: ModifierGroup[]
  /** M10c c7: false when the item's schedule excludes now (still listed, greyed out on POS). */
  available_now?: boolean
  /** M10d d3 */
  thumb_url?: string | null; image_url?: string | null
  /** M10d d4 */ kind?: ItemKind; combo_groups?: ComboGroup[]
}

/** M10c c7: one availability window; branch_id null = all branches. day_of_week 0 = Sunday. */
export type MenuScheduleRow = { id?: string; branch_id: string | null; day_of_week: number; start_time: string; end_time: string }
export type MenuItemSchedules = { menu_item_id: string; always_available: boolean; schedules: MenuScheduleRow[] }

export type BranchMenu = { branch_id: string; currency: string; categories: { id: string; name: string; sort_order: number; items: BranchMenuItem[] }[] }

export type Floor = { id: string; branch_id: string; name: string; sort_order: number; table_count: number; archived_at: string | null }

export type TableStatus = 'available' | 'occupied' | 'reserved' | 'out_of_service'

export type DiningTable = {
  id: string; branch_id: string; floor_id: string; floor_name: string; code: string; seats: number
  status: TableStatus; sort_order: number; archived_at: string | null
  /** M10c c1: section waiter; new dine-in orders here default to them. */
  assigned_user?: UserRef | null
  /** m13-spec §a: pending/confirmed reservation from 30 min ago to 2 h ahead; null without reservations.view. */
  next_reservation?: { id: string; starts_at: string; guest_name: string } | null
} & Partial<TableLayout>

/** M10c c5: floor plan position in grid units (canvas 0–100), null pos_x = unplaced. */
export type TableShape = 'rect' | 'round'
export type TableRotation = 0 | 90 | 180 | 270
export type TableLayout = { pos_x: number | null; pos_y: number | null; width: number | null; height: number | null; shape: TableShape; rotation: TableRotation }
export type TableLayoutInput = { id: string; pos_x: number; pos_y: number; width: number; height: number; shape: TableShape; rotation: TableRotation }

// ---- M4: POS (docs/m4-spec.md §5). Money is always a string from the server.
export type UserRef = { id: string; name: string }
export type OrderType = 'dine_in' | 'takeaway' | 'pickup' | 'delivery'
export type OrderStatus = 'open' | 'billed' | 'paid' | 'partially_refunded' | 'refunded' | 'cancelled'
export type Discount = { type: 'percent' | 'fixed'; value: string; reason: string | null } | null

export type OrderLineModifier = { group_name: string; option_name: string; price_delta: string; quantity: number }

export type OrderLine = {
  id: string; item_variant_id: string; item_name: string; variant_name: string; sku: string | null
  quantity: string; unit_price: string; modifiers_total: string; modifiers: OrderLineModifier[]
  line_subtotal: string; discount: Discount; discount_amount: string; note: string | null; kitchen_status?: string; station_name?: string | null; kitchen_updated_at?: string | null
  voided_at: string | null; void_reason: string | null; added_by: UserRef | null; added_at?: string; created_at?: string
  /** M10c c2 */ seat_no?: number | null
  /** M10d d4: combo components (empty for plain items). */ components?: OrderLineComponent[]
  /** M10c c3: set by the server when a promotion applied. */ promotion?: { id: string; name: string; discount: string } | null
}

export type BillLine = {
  id: string; order_line_id: string; description: string; quantity: string; unit_price: string; discount_amount: string
  net_amount: string; service_charge_amount: string; tax_amount: string; total_amount: string; refunded_quantity?: number | string
  promotion_name?: string | null; promotion_discount?: string | null
}

export type BillTax = { tax_profile_id: string; tax_name: string; tax_type: string; rate: string; is_inclusive: boolean; taxable_amount: string; tax_amount: string }

export type Bill = {
  id: string; order_id: string; bill_number: string; status: 'issued' | 'paid' | 'void'
  subtotal: string; discount_total: string; service_charge_total: string; tax_total: string; tax_inclusive_total: string
  grand_total: string; paid_total: string; balance_due: string; lines?: BillLine[]; taxes?: BillTax[]
  issued_by: UserRef | null; issued_at: string; print_count: number
  /** M10c c2: live parts when the bill is split; empty otherwise. */ splits?: BillSplit[]
}

export type Payment = {
  id: string; method: 'cash' | 'card'; amount: string; tendered: string | null; change_due: string | null; reference: string | null
  status: string; received_by: UserRef | null; received_at: string; void_reason?: string | null; bill_id?: string; bill_split_id?: string | null
}

export type Refund = {
  id: string; amount: string; method: 'cash' | 'card'; reference: string | null; reason: string
  lines: { bill_line_id: string; quantity: number | string; amount?: string; description?: string }[]
  refunded_by: UserRef | null; refunded_at: string
}

export type Order = {
  id: string; branch_id: string; order_number: string; business_date: string; order_type: OrderType
  table: { id: string; code: string } | null; guest_count: number | null; customer_id?: string | null; customer_name: string | null; customer_phone: string | null
  note: string | null; status: OrderStatus; version: number; currency_code: string
  subtotal: string; discount_total: string; service_charge_total: string; tax_total: string; grand_total: string
  paid_total: string; refunded_total: string; discount: Discount; totals_are_estimate?: boolean
  lines?: OrderLine[]; bill?: Bill | null; payments?: Payment[]; refunds?: Refund[]
  opened_by: UserRef | null; opened_at: string; closed_at: string | null; cancelled_at: string | null; cancel_reason: string | null
  /** M10a §3 hold / resume. */
  held_at?: string | null; held_by?: UserRef | null; hold_label?: string | null
  /** M10c c1: pickup / delivery details and the assigned waiter. Phone and address only with orders.view. */
  pickup_at?: string | null; delivery_address?: string | null; delivery_fee?: string | null
  assigned_user?: UserRef | null
  /** M13c: kiosk orders (unpaid until settled on the POS). */
  source?: 'kiosk' | null; awaiting_payment?: boolean
  /** M12a: points redeemed on this order; the amount is inside discount_total. */
  loyalty?: { points: number; amount: string } | null
}

export type Receipt = {
  business: { name: string; registration_no: string | null; tax_no: string | null }
  branch: { name: string; address: string | null; phone: string | null }
  bill: { bill_number: string; order_number: string; order_type: OrderType; table_code: string | null; issued_at: string; cashier: string | null; print_count: number; is_copy: boolean; status?: string; balance_due?: string }
  lines: { description: string; quantity: string; unit_price: string; total: string; promotion_name?: string | null; promotion_discount?: string | null; components?: { name: string; variant_name: string | null; quantity: string }[] }[]
  totals: { subtotal: string; discount_total: string; service_charge_total: string; tax_total: string; tax_inclusive_total: string; grand_total: string; paid_total?: string; balance_due?: string; promotion_total?: string }
  taxes: { name: string; amount: string }[]
  payments: { method: 'cash' | 'card'; amount: string; reference?: string | null; tendered?: string | null; change_due?: string | null }[]
  refunds: { method: string; amount: string }[]
  currency_code: string; footer: string | null
}

export type PosTable = { id: string; code: string; seats: number; status: TableStatus; assigned_user?: UserRef | null; open_order: { id: string; order_number: string; grand_total: string; opened_at: string } | null } & Partial<TableLayout>
export type PosFloor = { id: string; name: string; tables: PosTable[] }

// M5 kitchen display (docs/m5-spec.md §5.1–5.3)
export type KitchenSettings = { warn_minutes: number; late_minutes: number; recall_minutes: number }
export type KitchenStation = {
  id: string; branch_id: string; name: string; station_code: string; is_default: boolean; sort_order: number
  item_count: number; active_ticket_count: number; archived_at: string | null; settings: KitchenSettings
  created_at: string; updated_at: string
}
export type KitchenRoute = { menu_item_id: string; item_name: string; station_id: string; station_name: string }
export type KitchenRoutes = { default_station_id: string; routes: KitchenRoute[] }
export type KitchenItemStatus = 'pending' | 'preparing' | 'ready' | 'served' | 'cancelled'
export type KitchenTicketStatus = 'held' | 'new' | 'in_progress' | 'ready' | 'completed' | 'cancelled'
export type KitchenTicketItem = {
  id: string; order_line_id: string; item_name: string; variant_name: string; quantity: string
  modifiers: { group_name: string; option_name: string }[]; line_note: string | null; status: KitchenItemStatus
  started_at: string | null; ready_at: string | null; served_at: string | null; cancelled_at: string | null
  updated_at?: string
  /** M10c c2 seat number, when the line has one (printed on the KOT). */
  seat?: number | null
  /** M10d d4: set when this item is a combo component. */
  combo_name?: string | null; order_line_component_id?: string | null
}
export type KitchenTicket = {
  id: string; branch_id: string; station_id: string; station_name: string; ticket_number: number; send_batch_id: string
  order_id: string; order_number: string; order_type: string; table_code: string | null; note: string | null
  customer_name?: string | null
  status: KitchenTicketStatus; priority: 'normal' | 'rush'; received_at: string; completed_at: string | null
  sent_by: UserRef | null; items: KitchenTicketItem[]; updated_at: string
  /** M10c c4: hold/fire, prep-time target (max prep_minutes, else branch late_minutes), KOT print count. */
  held_at?: string | null; fired_at?: string | null; target_minutes?: number | null; kot_print_count?: number
  /** Order waiter, when the API sends it; the KOT falls back to sent_by. */
  waiter?: UserRef | null
}
export type SendResult = {
  send_batch_id: string | null; ticket_number: number | null; order_version: number
  tickets: { id: string; station_id: string; station_name: string; item_count: number }[]
  lines: { id: string; kitchen_status: string; station_name: string | null }[]
}

// M10a shifts and cash-up (docs/m10-spec.md §1)
export type CashDrawer = { id: string; branch_id: string; name: string; active: boolean; in_use?: boolean }

export type ShiftTotals = { float: string; cash_sales: string; cash_refunds: string; cash_in: string; cash_out: string; expected: string; post_close: string }

export type Shift = {
  id: string; branch_id: string; cash_drawer_id: string; user: UserRef | null; status: 'open' | 'closed'
  opened_at: string; opening_float: string; closed_at: string | null; closed_by: UserRef | null
  expected_cash: string | null; counted_cash: string | null; variance: string | null; variance_reason: string | null; approved_by: UserRef | null
  totals?: ShiftTotals
}

export type CashMovement = { id: string; type: 'in' | 'out'; amount: string; reason: string; user: UserRef | null; created_at: string }

export type ShiftReport = Shift & {
  totals: ShiftTotals
  payments_by_method: { method: 'cash' | 'card'; count: number; total: string }[]
  refunds_by_method: { method: 'cash' | 'card'; count: number; total: string }[]
  movements: CashMovement[]
  post_close_adjustments: { payment_id: string; order_id: string; amount: string; received_at: string; is_offline: boolean }[]
}

export type MergeWarning = { code: string; order_id: string; order_number: string; message: string }

// ---- M10b: QR table ordering, staff side (docs/m10b-ui.md §3–§4). Money is a string from the server.
export type QrToken = {
  id: string; table_id: string; table_code: string | null; active: boolean; created_at: string | null
  deactivated_at: string | null; deactivated_reason: string | null
  /** Plain token and URL: only in the generate/rotate response, shown once. */
  token?: string; url?: string
}
export type QrInboxLine = { id: string; item_name: string; variant_name: string | null; quantity: number; modifiers: string[]; components?: string[]; note: string | null; line_subtotal: string }
export type QrInboxItem = { id: string; order_id: string; table_id: string; table_code: string | null; qr_session_id: string; created_at: string; expires_at: string; lines: QrInboxLine[]; total: string }
export type ServiceRequest = { id: string; type: 'waiter' | 'bill'; status: string; table_id: string; table_code: string | null; created_at: string; handled_at: string | null; handled_by: string | null }

/** M10c c2 (docs/m10c-spec.md §c2): one part of a split bill. */
export type BillSplit = {
  id: string; part_no: number; label: string | null; seat_no: number | null; status: string
  subtotal: string; discount_total: string; service_charge_total: string; tax_total: string; delivery_fee: string
  grand_total: string; paid_total: string; balance_due: string
  lines: { bill_line_id: string; quantity: string; total_amount: string }[]
}

/** M10c c3 (docs/m10c-spec.md §c3). */
export type Promotion = {
  id: string; name: string; type: 'percent' | 'fixed'; value: string; branch_id: string | null
  starts_at: string | null; ends_at: string | null; weekdays: number[] | null; time_from: string | null; time_to: string | null; active: boolean
  business_id: string; item_ids: string[]; category_ids: string[]
}

/** M10c c6: menu CSV import preview/apply. */
export type MenuCsvRowStatus = 'create' | 'update' | 'unchanged' | 'error'
export type MenuCsvRow = { line: number; item_id: string | null; name: string; variant: string | null; status: MenuCsvRowStatus; messages: string[] }
export type MenuCsvImport = {
  mode: 'preview' | 'apply'
  applied: boolean
  counts: Record<MenuCsvRowStatus, number>
  result: { items_created: number; items_updated: number } | null
  rows: MenuCsvRow[]
}
