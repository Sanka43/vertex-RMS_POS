/** M10c c4: POS-side ticket loading and auto-print after send. */
import { api, apiPage } from '../../shared/api'
import type { KitchenTicket } from '../../shared/types'
import { printKots } from '../kds/kot'

/**
 * All of an order's open tickets, held ones included. Sends `order_id` for when the API filters by it;
 * until then the list is today's branch tickets (first 50), filtered here.
 */
export async function loadOrderTickets(branchId: string, orderId: string): Promise<KitchenTicket[]> {
  const r = await apiPage<KitchenTicket>(`/branches/${branchId}/kitchen/tickets`, { query: { order_id: orderId, status: 'held,new,in_progress,ready' } })
  return r.items.filter((t) => t.order_id === orderId)
}

/** Prints KOTs for the tickets one send created. Returns an error text, or null. */
export async function autoPrintSent(branchId: string, branchName: string, ticketIds: string[]): Promise<string | null> {
  if (!ticketIds.length) return null
  try {
    const tickets = await Promise.all(ticketIds.map((id) => api<KitchenTicket>(`/branches/${branchId}/kitchen/tickets/${id}`)))
    await printKots(branchId, branchName, tickets)
    return null
  } catch {
    return "Sent, but the KOT couldn't be printed. Use Print KOT."
  }
}

