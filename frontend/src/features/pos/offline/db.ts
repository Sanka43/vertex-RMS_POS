/** IndexedDB for the offline POS (spec §8.1, m6-spec §2): reference data, device ids and the event queue. */

export type EventStatus = 'pending' | 'accepted' | 'duplicate' | 'conflict' | 'rejected'
export type EventType = 'order.created' | 'order.item_added' | 'order.item_voided' | 'order.sent' | 'payment.cash'

export type QueuedEvent = {
  seq?: number
  event_uuid: string
  branch_id: string
  /** The cashier who made the sale; only they may push it (m6 security fix). */
  user_id: string
  event_type: EventType
  occurred_at: string
  payload: Record<string, unknown>
  status: EventStatus
  server_id?: string | null
  error_code?: string | null
  message?: string | null
  conflict?: unknown
  /** Set once the server accepted a dismissal (m7-spec "Dismiss"); hidden from the review list. */
  dismissed_at?: string | null
}

const DB_NAME = 'rms-offline'
let opening: Promise<IDBDatabase> | null = null

function db(): Promise<IDBDatabase> {
  opening ??= new Promise((resolve, reject) => {
    const req = indexedDB.open(DB_NAME, 1)
    req.onupgradeneeded = () => {
      req.result.createObjectStore('kv')
      const events = req.result.createObjectStore('events', { keyPath: 'seq', autoIncrement: true })
      events.createIndex('event_uuid', 'event_uuid', { unique: true })
    }
    req.onsuccess = () => resolve(req.result)
    req.onerror = () => { opening = null; reject(req.error) }
  })
  return opening
}

function done<T>(req: IDBRequest<T>): Promise<T> {
  return new Promise((resolve, reject) => { req.onsuccess = () => resolve(req.result); req.onerror = () => reject(req.error) })
}

async function store(name: 'kv' | 'events', mode: IDBTransactionMode) {
  return (await db()).transaction(name, mode).objectStore(name)
}

export async function kvGet<T>(key: string): Promise<T | undefined> {
  return done((await store('kv', 'readonly')).get(key)) as Promise<T | undefined>
}

export async function kvSet(key: string, value: unknown) {
  await done((await store('kv', 'readwrite')).put(value, key))
}

/** Adds events in one transaction so an offline sale is queued whole or not at all. */
export async function addEvents(events: QueuedEvent[]) {
  const tx = (await db()).transaction('events', 'readwrite')
  const s = tx.objectStore('events')
  for (const e of events) s.add(e)
  await new Promise<void>((resolve, reject) => { tx.oncomplete = () => resolve(); tx.onerror = () => reject(tx.error); tx.onabort = () => reject(tx.error) })
}

/** All events in queue order (seq). */
export async function allEvents(): Promise<QueuedEvent[]> {
  return done((await store('events', 'readonly')).getAll()) as Promise<QueuedEvent[]>
}

export async function putEvent(e: QueuedEvent) {
  await done((await store('events', 'readwrite')).put(e))
}
