/** M10c c4 KOT: browser print of an 80 mm kitchen order ticket (no ESC/POS), one per station ticket. */
import { api } from '../../shared/api'
import type { KitchenTicket } from '../../shared/types'
import { orderTypeWord } from './kdsShared'

const esc = (s: string) => s.replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c] ?? c)

const CSS = `
@page { size: 80mm auto; margin: 3mm; }
* { box-sizing: border-box; }
body { margin: 0; width: 74mm; font: 12px/1.35 ui-monospace, Menlo, Consolas, monospace; color: #000; }
.kot { page-break-after: always; break-after: page; }
.kot:last-child { page-break-after: auto; break-after: auto; }
.banner { border: 2px solid #000; text-align: center; font-weight: 700; font-size: 18px; padding: 2px 0; margin-bottom: 4px; }
.banner.inv { background: #000; color: #fff; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
h1 { font-size: 22px; margin: 2px 0; text-align: center; }
.c { text-align: center; }
.row { display: flex; justify-content: space-between; gap: 6px; }
hr { border: 0; border-top: 1px dashed #000; margin: 4px 0; }
.line { font-size: 15px; font-weight: 700; margin-top: 3px; }
.sub { padding-left: 14px; }
.void { text-decoration: line-through; }
`

/** Builds the HTML for one ticket. `count` is kot_print_count after this print. */
export function kotHtml(t: KitchenTicket, branchName: string, count: number): string {
  const banners: string[] = []
  if (t.status === 'held') banners.push('<div class="banner inv">HELD — DO NOT COOK</div>')
  if (count > 1) banners.push(`<div class="banner">REPRINT${count > 2 ? ` ×${count - 1}` : ''}</div>`)
  if (t.priority === 'rush') banners.push('<div class="banner inv">RUSH</div>')
  const where = t.table_code ? `Table ${esc(t.table_code)}` : esc(orderTypeWord(t.order_type))
  const waiter = t.waiter ?? t.sent_by
  const time = new Date(t.fired_at ?? t.received_at).toLocaleString('en-GB', { day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit' })
  const lines = t.items.map((it, idx) => {
    const head = it.combo_name && t.items[idx - 1]?.order_line_id !== it.order_line_id ? `<div class="line">${esc(it.combo_name)}</div>` : ''
    const cls = it.status === 'cancelled' ? ' void' : ''
    const size = it.variant_name && it.variant_name !== 'Regular' ? ` (${esc(it.variant_name)})` : ''
    const seat = it.seat ? ` [S${it.seat}]` : ''
    return head + `<div class="line${cls}">${it.combo_name ? '  - ' : ''}${Number(it.quantity)} x ${esc(it.item_name)}${size}${seat}${it.status === 'cancelled' ? ' — CANCELLED' : ''}</div>`
      + it.modifiers.map((m) => `<div class="sub${cls}">+ ${esc(m.option_name)}</div>`).join('')
      + (it.line_note ? `<div class="sub${cls}">* ${esc(it.line_note)}</div>` : '')
  }).join('')
  return `<section class="kot">${banners.join('')}
<div class="c">${esc(branchName)}</div>
<h1>${esc(t.station_name)} #${t.ticket_number}</h1>
<div class="row"><span>Order ${esc(t.order_number)}</span><span>${time}</span></div>
<div class="row"><span><b>${where}</b>${t.customer_name ? ` · ${esc(t.customer_name)}` : ''}</span><span>${waiter ? esc(waiter.name) : ''}</span></div>
<hr>${lines}<hr>
${t.note ? `<div><b>Note:</b> ${esc(t.note)}</div><hr>` : ''}
</section>`
}

/** Prints the given tickets on one job through a hidden iframe. */
export function printHtml(body: string) {
  const frame = document.createElement('iframe')
  frame.setAttribute('aria-hidden', 'true')
  frame.style.cssText = 'position:fixed;right:0;bottom:0;width:0;height:0;border:0;'
  document.body.appendChild(frame)
  const doc = frame.contentDocument
  if (!doc) { frame.remove(); return }
  doc.open()
  doc.write(`<!doctype html><html><head><meta charset="utf-8"><title>KOT</title><style>${CSS}</style></head><body>${body}</body></html>`)
  doc.close()
  const win = frame.contentWindow
  const cleanup = () => window.setTimeout(() => frame.remove(), 500)
  win?.addEventListener('afterprint', cleanup)
  window.setTimeout(() => { win?.focus(); win?.print(); window.setTimeout(cleanup, 60000) }, 50)
}

/**
 * Records each print (POST kot-printed, which returns the ticket with the new count) and prints them.
 * If recording fails the KOT still prints, using the count we know plus one.
 */
export async function printKots(branchId: string, branchName: string, tickets: KitchenTicket[]): Promise<KitchenTicket[]> {
  const done = await Promise.all(tickets.map(async (t) => {
    try { return await api<KitchenTicket>(`/branches/${branchId}/kitchen/tickets/${t.id}/kot-printed`, { method: 'POST' }) }
    catch { return { ...t, kot_print_count: (t.kot_print_count ?? 0) + 1 } }
  }))
  printHtml(done.map((t) => kotHtml(t, branchName, t.kot_print_count ?? 1)).join(''))
  return done
}

export const KOT_AUTO_KEY = 'rms.pos.kotAutoPrint'
export const readKotAuto = () => localStorage.getItem(KOT_AUTO_KEY) === '1'
export const saveKotAuto = (on: boolean) => localStorage.setItem(KOT_AUTO_KEY, on ? '1' : '0')
