import Echo from 'laravel-echo'
import Pusher from 'pusher-js'
import { useCallback, useEffect, useRef, useState } from 'react'
import { apiPage, readSession } from './api'
import type { KitchenTicket } from './types'
import { useAuth } from './use-auth'

/** Live kitchen updates (docs/m5-spec.md D11, D12, §5.4): Reverb first, 5 s polling when the socket is not up. */
export type ChannelMode = 'connecting' | 'live' | 'polling' | 'offline'

export type KitchenEventName = 'kitchen.ticket.created' | 'kitchen.ticket.updated' | 'kitchen.item.updated' | 'kitchen.station.updated' | 'kitchen.ticket.held' | 'kitchen.ticket.fired'

export type KitchenHandlers = {
  /** A socket event (a hint: apply only if newer). */
  onEvent?: (name: KitchenEventName, payload: Record<string, unknown>) => void
  /** Tickets changed since the last server_time, from a poll. */
  onPoll?: (tickets: KitchenTicket[]) => void
  /** Socket came back after a gap: do one full refetch. */
  onResync?: () => void
}

const env = import.meta.env
const KEY = env.VITE_REVERB_APP_KEY as string | undefined
const EVENTS: KitchenEventName[] = ['kitchen.ticket.created', 'kitchen.ticket.updated', 'kitchen.item.updated', 'kitchen.station.updated', 'kitchen.ticket.held', 'kitchen.ticket.fired']
const GRACE_MS = 10_000
const POLL_MS = 5_000

type AnyEcho = Echo<'reverb'>
let echo: AnyEcho | null = null
let echoToken = ''

/** One socket per signed-in session, shared by every screen. */
function getEcho(): AnyEcho | null {
  const session = readSession()
  if (!session || !KEY) return null
  if (echo && echoToken === session.token) return echo
  echo?.disconnect()
  const scheme = (env.VITE_REVERB_SCHEME as string | undefined) ?? 'http'
  const port = Number(env.VITE_REVERB_PORT ?? 8080)
  echoToken = session.token
  echo = new Echo({
    broadcaster: 'reverb',
    key: KEY,
    wsHost: (env.VITE_REVERB_HOST as string | undefined) ?? window.location.hostname,
    wsPort: port,
    wssPort: port,
    forceTLS: scheme === 'https',
    enabledTransports: ['ws', 'wss'],
    Pusher,
    authorizer: (channel: { name: string }) => ({
      authorize: (socketId: string, callback: (error: Error | null, data: unknown) => void) => {
        const s = readSession()
        fetch('/api/v1/broadcasting/auth', {
          method: 'POST',
          headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-Tenant': s?.tenant ?? '', Authorization: `Bearer ${s?.token ?? ''}` },
          body: JSON.stringify({ socket_id: socketId, channel_name: channel.name }),
        })
          .then(async (r) => {
            if (!r.ok) throw Object.assign(new Error('Channel auth failed'), { status: r.status })
            callback(null, await r.json())
          })
          .catch((e: Error) => callback(e, null))
      },
    }),
  } as never) as AnyEcho
  return echo
}

export function disconnectRealtime() {
  echo?.disconnect()
  echo = null
  echoToken = ''
}

type PusherConnection = { state: string; bind: (e: string, f: (s: { current: string }) => void) => void; unbind: (e: string, f: (s: { current: string }) => void) => void }

/**
 * Subscribes to the branch kitchen channel. Callers do their own first full load and report each list
 * response's meta.server_time through markServerTime, which becomes the next updated_since.
 */
export function useKitchenChannel(branchId: string, handlers: KitchenHandlers, opts: { stationId?: string } = {}) {
  const { me } = useAuth()
  const tenantId = me?.tenant.id
  const handlersRef = useRef(handlers)
  useEffect(() => { handlersRef.current = handlers })

  // Connection flags belong to one branch channel; a new branch starts clean (reset during render).
  const key = `${tenantId}:${branchId}`
  const [st, setSt] = useState({ key, up: false, denied: false, grace: false })
  if (st.key !== key) setSt({ key, up: false, denied: false, grace: false })
  const socketUp = st.up, denied = st.denied, graceOver = st.grace
  const setSocketUp = (up: boolean) => setSt((s) => ({ ...s, up }))
  const [pollFails, setPollFails] = useState(0)
  const [lastUpdate, setLastUpdate] = useState<Date | null>(null)
  const since = useRef<string | null>(null)
  const wasDown = useRef(false)

  const markServerTime = useCallback((serverTime: unknown) => {
    if (typeof serverTime === 'string') since.current = serverTime
    setLastUpdate(new Date())
  }, [])

  // Socket + channel subscription.
  useEffect(() => {
    wasDown.current = false
    const grace = window.setTimeout(() => setSt((s) => ({ ...s, grace: true })), GRACE_MS)
    const e = branchId && tenantId ? getEcho() : null
    if (!e) return () => window.clearTimeout(grace)

    const name = `tenant.${tenantId}.branch.${branchId}.kitchen`
    const conn = (e.connector as unknown as { pusher: { connection: PusherConnection } }).pusher.connection
    let subscribed = false
    const onState = ({ current }: { current: string }) => {
      if (current !== 'connected') { wasDown.current = true; setSocketUp(false) } else if (subscribed) setSocketUp(true)
    }
    conn.bind('state_change', onState)
    const channel = e.private(name)
    channel.subscribed(() => {
      subscribed = true
      if (conn.state === 'connected') {
        setSocketUp(true)
        if (wasDown.current) { wasDown.current = false; handlersRef.current.onResync?.() }
      }
    })
    channel.error((err: { status?: number } | undefined) => { setSt((s) => ({ ...s, up: false, denied: s.denied || err?.status === 403 })) })
    for (const ev of EVENTS) channel.listen(`.${ev}`, (payload: Record<string, unknown>) => { setLastUpdate(new Date()); handlersRef.current.onEvent?.(ev, payload) })
    return () => {
      window.clearTimeout(grace)
      conn.unbind('state_change', onState)
      e.leave(name)
    }
  }, [branchId, tenantId])

  // Once live after being down, resync; mark socket loss so the next connect resyncs.
  useEffect(() => { if (!socketUp && graceOver) wasDown.current = true }, [socketUp, graceOver])

  const polling = !socketUp && (graceOver || denied)
  const stationId = opts.stationId

  useEffect(() => {
    if (!polling || !branchId) return
    let live = true
    const tick = async () => {
      try {
        const { items, meta } = await apiPage<KitchenTicket>(`/branches/${branchId}/kitchen/tickets`, {
          query: { updated_since: since.current ?? undefined, station_id: stationId },
        })
        if (!live) return
        markServerTime((meta as unknown as { server_time?: string }).server_time)
        setPollFails(0)
        handlersRef.current.onPoll?.(items)
      } catch {
        if (live) setPollFails((n) => n + 1)
      }
    }
    const id = window.setInterval(tick, POLL_MS)
    return () => { live = false; window.clearInterval(id) }
  }, [polling, branchId, stationId, markServerTime])

  const mode: ChannelMode = socketUp ? 'live' : !polling ? 'connecting' : pollFails >= 3 ? 'offline' : 'polling'
  return { mode, denied, lastUpdate, markServerTime }
}

export type QrEventName = 'qr.order.submitted' | 'qr.request.created'

/**
 * M10b: QR hints on the branch kitchen channel (ids only: callers refetch). Returns true while the socket
 * is subscribed, so callers can relax their fallback polling. Uses stopListening, not leave, so the kitchen
 * listeners on the same channel keep working.
 */
export function useQrEvents(branchId: string, onEvent: (name: QrEventName, payload: Record<string, unknown>) => void) {
  const { me } = useAuth()
  const tenantId = me?.tenant.id
  const ref = useRef(onEvent)
  useEffect(() => { ref.current = onEvent })
  const [live, setLive] = useState(false)
  useEffect(() => {
    const e = branchId && tenantId ? getEcho() : null
    if (!e) return
    const channel = e.private(`tenant.${tenantId}.branch.${branchId}.kitchen`)
    const conn = (e.connector as unknown as { pusher: { connection: PusherConnection } }).pusher.connection
    const onState = ({ current }: { current: string }) => { if (current !== 'connected') setLive(false) }
    conn.bind('state_change', onState)
    channel.subscribed(() => setLive(conn.state === 'connected'))
    channel.error(() => setLive(false))
    const names: QrEventName[] = ['qr.order.submitted', 'qr.request.created']
    const fns = names.map((n) => [n, (p: Record<string, unknown>) => ref.current(n, p)] as const)
    for (const [n, f] of fns) channel.listen(`.${n}`, f)
    return () => {
      conn.unbind('state_change', onState)
      for (const [n, f] of fns) channel.stopListening(`.${n}`, f)
      setLive(false)
    }
  }, [branchId, tenantId])
  return live
}

/** M10d d2: payload of `order.ready` on the branch front-of-house channel (no prices or customer details). */
export type OrderReadyEvent = {
  order_id: string; order_number: string; ticket_id: string; station_name: string
  order_type: string; table_label: string | null; assigned_user_id: string | null; ready_at: string
}

/**
 * M10d d2: subscribes to `tenant.{t}.branch.{b}.foh` for `order.ready`. onResync runs when the socket
 * comes back after a gap, so callers can refetch the ready list. Returns true while subscribed.
 */
export function useFohChannel(branchId: string, onReady: (e: OrderReadyEvent) => void, onResync?: () => void) {
  const { me } = useAuth()
  const tenantId = me?.tenant.id
  const ref = useRef({ onReady, onResync })
  useEffect(() => { ref.current = { onReady, onResync } })
  const [live, setLive] = useState(false)
  useEffect(() => {
    const e = branchId && tenantId ? getEcho() : null
    if (!e) return
    const name = `tenant.${tenantId}.branch.${branchId}.foh`
    const conn = (e.connector as unknown as { pusher: { connection: PusherConnection } }).pusher.connection
    let wasDown = false
    let subscribed = false
    const onState = ({ current }: { current: string }) => {
      if (current !== 'connected') { wasDown = true; setLive(false) } else if (subscribed) {
        setLive(true)
        if (wasDown) { wasDown = false; ref.current.onResync?.() }
      }
    }
    conn.bind('state_change', onState)
    const channel = e.private(name)
    channel.subscribed(() => { subscribed = true; setLive(conn.state === 'connected') })
    channel.error(() => setLive(false))
    channel.listen('.order.ready', (p: OrderReadyEvent) => ref.current.onReady(p))
    return () => {
      conn.unbind('state_change', onState)
      e.leave(name)
      setLive(false)
    }
  }, [branchId, tenantId])
  return live
}

/**
 * M13b/M13c: order-created hints on the branch foh channel (`online.order.created`, `kiosk.order.created`;
 * ids only: callers refetch). Returns true while subscribed. Uses stopListening, not leave, so
 * useFohChannel on the same channel keeps working.
 */
export type FohOrderEventName = 'online.order.created' | 'kiosk.order.created'

export function useFohOrderEvents(branchId: string, events: readonly FohOrderEventName[], onCreated: (name: FohOrderEventName, payload: Record<string, unknown>) => void) {
  const { me } = useAuth()
  const tenantId = me?.tenant.id
  const ref = useRef(onCreated)
  useEffect(() => { ref.current = onCreated })
  const [live, setLive] = useState(false)
  const key = events.join(',')
  useEffect(() => {
    const e = branchId && tenantId ? getEcho() : null
    if (!e) return
    const channel = e.private(`tenant.${tenantId}.branch.${branchId}.foh`)
    const conn = (e.connector as unknown as { pusher: { connection: PusherConnection } }).pusher.connection
    const onState = ({ current }: { current: string }) => { if (current !== 'connected') setLive(false) }
    conn.bind('state_change', onState)
    channel.subscribed(() => setLive(conn.state === 'connected'))
    channel.error(() => setLive(false))
    const fns = (key.split(',') as FohOrderEventName[]).map((n) => [n, (p: Record<string, unknown>) => ref.current(n, p)] as const)
    for (const [n, f] of fns) channel.listen(`.${n}`, f)
    return () => {
      conn.unbind('state_change', onState)
      for (const [n, f] of fns) channel.stopListening(`.${n}`, f)
      setLive(false)
    }
  }, [branchId, tenantId, key])
  return live
}

const ONLINE_ONLY = ['online.order.created'] as const

/** M13b: `online.order.created` only. */
export function useOnlineOrderEvents(branchId: string, onCreated: (payload: Record<string, unknown>) => void) {
  return useFohOrderEvents(branchId, ONLINE_ONLY, (_n, p) => onCreated(p))
}
