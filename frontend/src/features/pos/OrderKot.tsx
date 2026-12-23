/** M10c c4: the order's kitchen tickets on POS — fire held tickets, print KOTs, per-device auto-print. */
import { useCallback, useState } from 'react'
import { api, ApiError } from '../../shared/api'
import { useLoad } from '../../shared/hooks'
import { ruleMessage } from '../../shared/rules'
import { Button } from '../../shared/ui'
import { printKots, readKotAuto, saveKotAuto } from '../kds/kot'
import { loadOrderTickets } from './orderKotApi'

export default function OrderKot({ branchId, branchName, orderId, canSend }: { branchId: string; branchName: string; orderId: string; canSend: boolean }) {
  const tickets = useLoad(useCallback(() => loadOrderTickets(branchId, orderId), [branchId, orderId]))
  const [auto, setAuto] = useState(readKotAuto)
  const [busy, setBusy] = useState(false)
  const [msg, setMsg] = useState<string | null>(null)
  const list = (tickets.data ?? []).filter((t) => t.status !== 'cancelled')
  const held = list.filter((t) => t.status === 'held')

  const fire = async () => {
    setBusy(true); setMsg(null)
    try {
      for (const t of held) await api(`/branches/${branchId}/kitchen/tickets/${t.id}/fire`, { method: 'POST', body: {} })
      setMsg(`Fired ${held.length} held ticket${held.length === 1 ? '' : 's'}.`)
    } catch (e) {
      setMsg(e instanceof ApiError ? (e.status === 403 ? "You don't have permission to fire tickets." : ruleMessage(e)) : 'Something went wrong.')
    } finally { setBusy(false); tickets.reload() }
  }
  const print = async () => {
    setBusy(true); setMsg(null)
    try { await printKots(branchId, branchName, list) } catch { setMsg("Couldn't print the KOT.") } finally { setBusy(false); tickets.reload() }
  }

  return (
    <div className="grid gap-2">
      {held.length > 0 && (
        <p className="rounded-md bg-violet-50 px-3 py-2 text-sm text-violet-800">{held.length} ticket{held.length === 1 ? '' : 's'} on hold: {held.map((t) => `${t.station_name} #${t.ticket_number}`).join(', ')}</p>
      )}
      <div className="flex flex-wrap gap-2">
        {canSend && held.length > 0 && <Button size="lg" className="flex-1" disabled={busy} onClick={() => void fire()}>Fire held ({held.length})</Button>}
        {list.length > 0 && <Button size="lg" variant="secondary" className="flex-1" disabled={busy} onClick={() => void print()}>Print KOT</Button>}
      </div>
      <label className="flex items-center gap-2 text-sm text-slate-600">
        <input type="checkbox" checked={auto} onChange={(e) => { setAuto(e.target.checked); saveKotAuto(e.target.checked) }} />
        Print KOT after each send (this device)
      </label>
      {msg && <p role="status" className="text-sm text-slate-700">{msg}</p>}
    </div>
  )
}
