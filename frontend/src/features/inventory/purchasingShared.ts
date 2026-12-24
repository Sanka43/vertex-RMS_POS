import { useCallback } from 'react'
import { api, apiPage, type PageMeta } from '../../shared/api'
import { useLoad } from '../../shared/hooks'
import { useAuth } from '../../shared/use-auth'
import { useInventoryModule, type StockItem } from './inventoryShared'

/** Shapes of the M11c purchasing API (backend/app/Modules/Inventory/PurchasingController.php). Money and quantities are decimal strings. */
export type Supplier = {
  id: string; supplier_code: string; name: string; contact_person: string | null; phone: string | null; email: string | null
  address: string | null; tax_number: string | null; payment_terms_days: number; notes: string | null; status: 'active' | 'inactive'; balance_due?: string
}
export type PoStatus = 'draft' | 'submitted' | 'approved' | 'partially_received' | 'received' | 'cancelled'
export type PoLine = {
  id: string; inventory_item_id: string; name: string; item_code: string; quantity: string; unit_id: string; unit: string; base_quantity: string
  base_unit: string; unit_cost: string; tax_amount: string; line_total: string; received_base_quantity: string; remaining_base_quantity: string
}
export type PurchaseOrder = {
  id: string; branch_id: string; location_id: string; supplier_id: string; supplier_name: string; po_number: string; status: PoStatus; note: string | null
  subtotal: string; tax_total: string; total: string; rejection_note: string | null; order_date: string; expected_date: string | null
  submitted_at: string | null; approved_at: string | null; cancelled_at: string | null; created_at: string
  items?: PoLine[]; receipts?: { id: string; receipt_number: string; received_date: string; total: string }[]
}
export type GoodsReceipt = {
  id: string; purchase_order_id: string; po_number: string | null; supplier_id: string; supplier_name: string; receipt_number: string; received_date: string
  supplier_reference: string | null; note: string | null; total: string; created_at: string
  items?: { id: string; purchase_order_item_id: string; inventory_item_id: string; name: string; quantity: string; unit_id: string; unit: string; base_quantity: string; unit_cost: string; line_total: string; batch_number?: string | null; expiry_date?: string | null }[]
}
export type InvoiceStatus = 'unpaid' | 'partially_paid' | 'paid' | 'cancelled'
export type SupplierInvoice = {
  id: string; supplier_id: string; supplier_name: string; purchase_order_id: string | null; invoice_number: string; invoice_date: string; due_date: string
  subtotal: string; tax_total: string; total: string; amount_paid: string; balance: string; status: InvoiceStatus; is_overdue: boolean; note: string | null
  payments?: { id: string; amount: string; payment_method: PayMethod; paid_at: string; reference: string | null }[]
  reconciliation?: { received_value: string; returned_value: string; net_received_value: string; difference: string }
}
export type SupplierReturn = {
  id: string; supplier_id: string; supplier_name: string; goods_receipt_id: string | null; return_number: string; reason: string; total: string; created_at: string
  items: { inventory_item_id: string; name: string; quantity: string; unit: string; line_total: string }[]
}
export type CostHistory = {
  standard_cost: string | null
  history: { supplier_id: string; supplier_name: string; receipt_number: string; base_unit_cost: string; base_quantity: string; effective_at: string }[]
  suppliers: { supplier_id: string; supplier_name: string; last_unit_cost: string; last_at: string; min_unit_cost: string; avg_unit_cost: string; receipts: number }[]
}

export const PO_STATUS: Record<PoStatus, { label: string; tone: 'green' | 'grey' | 'amber' | 'red' | 'blue' }> = {
  draft: { label: 'Draft', tone: 'grey' }, submitted: { label: 'Waiting approval', tone: 'amber' }, approved: { label: 'Placed', tone: 'blue' },
  partially_received: { label: 'Part received', tone: 'amber' }, received: { label: 'Received', tone: 'green' }, cancelled: { label: 'Cancelled', tone: 'red' },
}
export const INVOICE_STATUS: Record<InvoiceStatus, { label: string; tone: 'green' | 'grey' | 'amber' | 'red' | 'blue' }> = {
  unpaid: { label: 'Unpaid', tone: 'amber' }, partially_paid: { label: 'Part paid', tone: 'blue' }, paid: { label: 'Paid', tone: 'green' }, cancelled: { label: 'Cancelled', tone: 'grey' },
}
export type PayMethod = 'cash' | 'bank_transfer' | 'cheque' | 'card'
export const PAY_METHODS: Record<PayMethod, string> = { cash: 'Cash', bank_transfer: 'Bank transfer', cheque: 'Cheque', card: 'Card' }

export type PurchasingPermission = 'purchasing.view' | 'purchasing.manage' | 'purchasing.approve' | 'purchasing.receive' | 'purchasing.pay'

/** Purchasing permission check; purchasing lives under the inventory module licence. */
export function usePurchasingCan() {
  const { can } = useAuth()
  const on = useInventoryModule()
  return (code: PurchasingPermission) => on && can(code)
}

export function useSuppliers(branchId: string, status?: 'active') {
  return useLoad(useCallback(() => (branchId ? api<Supplier[]>('/suppliers', { query: { branch_id: branchId, status } }) : Promise.resolve([])), [branchId, status]))
}

/** Active stock items; on_hand is for `locationId` when given, else the branch's default store. */
export function useActiveItems(branchId: string, locationId = '') {
  return useLoad(useCallback(() => (branchId ? api<StockItem[]>('/inventory/items', { query: { branch_id: branchId, status: 'active', ...(locationId ? { location_id: locationId } : {}) } }) : Promise.resolve([])), [branchId, locationId]))
}

export const isMoney = (v: string) => /^\d+(\.\d{1,2})?$/.test(v.trim())
export const isCost = (v: string) => /^\d+(\.\d{1,4})?$/.test(v.trim())
export const today = () => new Date().toLocaleDateString('en-CA')

/** Purchasing lists return `meta.pagination` ({page, per_page, total}); unwrap it to the shared PageMeta shape. */
export async function purchasingPage<T>(path: string, init: Parameters<typeof apiPage>[1] = {}): Promise<{ items: T[]; meta: PageMeta }> {
  const r = await apiPage<T>(path, init)
  const m = (r.meta as unknown as { pagination?: PageMeta }).pagination
  return { items: r.items, meta: m ?? r.meta }
}
