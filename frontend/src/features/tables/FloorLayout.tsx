/** M10c c5 (docs/m10c-spec.md "c5. Floor plan editor"): per-floor layout editor and the read-only plan used by POS. */
import { useCallback, useMemo, useRef, useState, type PointerEvent as ReactPointerEvent, type ReactNode } from 'react'
import { api, apiPage } from '../../shared/api'
import { useLoad, useSubmit } from '../../shared/hooks'
import type { DiningTable, TableRotation } from '../../shared/types'
import { Button, FormError, Status } from '../../shared/ui'

import { boxOf, clamp, footprint, GRID, isPlaced, MAX, MIN, outOfBounds, overlaps, type Box, type Placeable } from './layoutGeometry'

/** Absolute position (percent) on a square canvas. */
const placeStyle = (b: Box) => { const f = footprint(b); return { left: `${b.pos_x}%`, top: `${b.pos_y}%`, width: `${f.w}%`, height: `${f.h}%` } }

/** Square grid canvas; children are absolutely positioned in percent. */
function Canvas({ children, canvasRef, label }: { children: ReactNode; canvasRef?: React.Ref<HTMLDivElement>; label: string }) {
  return (
    <div ref={canvasRef} role="group" aria-label={label}
      className="relative aspect-square w-full touch-none select-none overflow-hidden rounded-lg border border-slate-300 bg-white"
      style={{ backgroundImage: 'linear-gradient(to right, rgb(241 245 249) 1px, transparent 1px), linear-gradient(to bottom, rgb(241 245 249) 1px, transparent 1px)', backgroundSize: '5% 5%' }}>
      {children}
    </div>
  )
}

/** Read-only plan for POS. `render` draws the inside of each placed table. */
export function FloorPlanView<T extends Placeable>({ tables, label, render }: { tables: T[]; label: string; render: (t: T, style: React.CSSProperties, round: boolean) => ReactNode }) {
  return (
    <div className="mx-auto max-w-3xl">
      <Canvas label={label}>{tables.filter(isPlaced).map((t) => { const b = boxOf(t); return render(t, { position: 'absolute', ...placeStyle(b) }, b.shape === 'round') })}</Canvas>
    </div>
  )
}

async function loadFloorTables(branchId: string, floorId: string): Promise<DiningTable[]> {
  const all: DiningTable[] = []
  for (let page = 1; page <= 10; page++) {
    const r = await apiPage<DiningTable>(`/branches/${branchId}/tables`, { query: { floor_id: floorId, page } })
    all.push(...r.items)
    if (all.length >= r.meta.total || !r.items.length) break
  }
  return all.filter((t) => !t.archived_at)
}

type Drag = { id: string; mode: 'move' | 'resize'; startX: number; startY: number; start: Box; unit: number }

export function LayoutEditor({ branchId, floorId, floorName, readOnly }: { branchId: string; floorId: string; floorName: string; readOnly: boolean }) {
  const tables = useLoad(useCallback(() => loadFloorTables(branchId, floorId), [branchId, floorId]))
  const [draft, setDraft] = useState<Record<string, Box | null>>({})
  const [selected, setSelected] = useState<string | null>(null)
  const [saved, setSaved] = useState(false)
  const { busy, error, code, run } = useSubmit()
  const canvasRef = useRef<HTMLDivElement>(null)
  const drag = useRef<Drag | null>(null)

  const list = useMemo(() => tables.data ?? [], [tables.data])
  const boxes = useMemo(() => {
    const m: Record<string, Box> = {}
    for (const t of list) { if (t.id in draft) { const d = draft[t.id]; if (d) m[t.id] = d } else if (isPlaced(t)) m[t.id] = boxOf(t) }
    return m
  }, [list, draft])
  const unplaced = list.filter((t) => !boxes[t.id])
  const dirty = Object.keys(draft).length > 0
  const conflicts = useMemo(() => {
    const bad = new Set<string>()
    const ids = Object.keys(boxes)
    ids.forEach((a, i) => {
      if (outOfBounds(boxes[a])) bad.add(a)
      for (const b of ids.slice(i + 1)) if (overlaps(boxes[a], boxes[b])) { bad.add(a); bad.add(b) }
    })
    return bad
  }, [boxes])

  const update = (id: string, b: Box) => { setSaved(false); setDraft((d) => ({ ...d, [id]: b })) }

  const place = (t: DiningTable) => {
    const base = boxOf({ ...t, pos_x: 0, pos_y: 0 })
    const f = footprint(base)
    for (let y = 0; y + f.h <= GRID; y++) for (let x = 0; x + f.w <= GRID; x++) {
      const b = { ...base, pos_x: x, pos_y: y }
      if (!Object.values(boxes).some((o) => overlaps(o, b))) { update(t.id, b); setSelected(t.id); return }
    }
    update(t.id, base); setSelected(t.id)
  }

  const onDown = (e: ReactPointerEvent, id: string, mode: Drag['mode']) => {
    if (readOnly || !canvasRef.current) return
    e.stopPropagation(); e.preventDefault()
    ;(e.currentTarget as Element).setPointerCapture(e.pointerId)
    setSelected(id)
    drag.current = { id, mode, startX: e.clientX, startY: e.clientY, start: boxes[id], unit: canvasRef.current.getBoundingClientRect().width / GRID }
  }
  const onMove = (e: ReactPointerEvent) => {
    const d = drag.current
    if (!d) return
    const dx = Math.round((e.clientX - d.startX) / d.unit)
    const dy = Math.round((e.clientY - d.startY) / d.unit)
    const s = d.start
    const f = footprint(s)
    let next: Box
    if (d.mode === 'move') next = { ...s, pos_x: clamp(s.pos_x + dx, 0, GRID - f.w), pos_y: clamp(s.pos_y + dy, 0, GRID - f.h) }
    else {
      const fw = clamp(f.w + dx, MIN, Math.min(MAX, GRID - s.pos_x))
      const fh = clamp(f.h + dy, MIN, Math.min(MAX, GRID - s.pos_y))
      const swap = s.rotation === 90 || s.rotation === 270
      next = { ...s, width: swap ? fh : fw, height: swap ? fw : fh }
    }
    const cur = boxes[d.id]
    if (cur.pos_x !== next.pos_x || cur.pos_y !== next.pos_y || cur.width !== next.width || cur.height !== next.height) update(d.id, next)
  }
  const onUp = () => { drag.current = null }

  const sel = selected ? boxes[selected] : undefined
  const selTable = list.find((t) => t.id === selected)
  const nudge = (dx: number, dy: number) => {
    if (!selected || !sel) return
    const f = footprint(sel)
    update(selected, { ...sel, pos_x: clamp(sel.pos_x + dx, 0, GRID - f.w), pos_y: clamp(sel.pos_y + dy, 0, GRID - f.h) })
  }
  const rotate = () => {
    if (!selected || !sel) return
    const r = (((sel.rotation + 90) % 360) as TableRotation)
    const b = { ...sel, rotation: r }
    const f = footprint(b)
    update(selected, { ...b, pos_x: clamp(b.pos_x, 0, GRID - f.w), pos_y: clamp(b.pos_y, 0, GRID - f.h) })
  }

  const discard = () => { setDraft({}); setSelected(null); setSaved(false) }
  const save = async () => {
    const body = {
      tables: Object.entries(draft).map(([id, b]) => {
        if (b) return { id, ...b }
        const t = list.find((x) => x.id === id)
        return { id, pos_x: null, pos_y: null, width: null, height: null, shape: t?.shape ?? 'rect', rotation: t?.rotation ?? 0 }
      }),
    }
    if (await run(() => api(`/branches/${branchId}/floors/${floorId}/layout`, { method: 'PUT', body }))) {
      setSaved(true); setDraft({}); tables.reload()
    }
  }

  if (tables.loading && !tables.data) return <Status loading error={null} />
  if (tables.error) return <Status loading={false} error={tables.error} onRetry={tables.reload} />
  if (!list.length) return <div className="rounded-lg border border-dashed border-slate-300 p-6 text-center text-sm text-slate-500">No tables on this floor. Add tables first, then place them here.</div>

  return (
    <div className="flex flex-col gap-4 md:flex-row" onKeyDown={(e) => {
      if (readOnly || !selected) return
      const k: Record<string, [number, number]> = { ArrowLeft: [-1, 0], ArrowRight: [1, 0], ArrowUp: [0, -1], ArrowDown: [0, 1] }
      if (k[e.key]) { e.preventDefault(); nudge(...k[e.key]) }
    }}>
      <div className="min-w-0 flex-1">
        {!readOnly && (
          <div className="mb-3 flex flex-wrap items-center gap-2">
            <Button onClick={() => void save()} disabled={!dirty || busy || conflicts.size > 0} title={conflicts.size ? 'Fix the tables marked red first' : undefined}>{busy ? 'Saving…' : 'Save layout'}</Button>
            <Button variant="secondary" onClick={discard} disabled={!dirty || busy}>Discard</Button>
            <span className="text-sm text-slate-500" aria-live="polite">
              {conflicts.size ? `${conflicts.size} table${conflicts.size === 1 ? '' : 's'} overlap or sit outside the grid.` : dirty ? 'Unsaved changes.' : saved ? 'Layout saved.' : ''}
            </span>
          </div>
        )}
        <FormError error={error} />
        {code === 'table_not_on_floor' && <div className="mb-2"><Button variant="secondary" onClick={() => { discard(); tables.reload() }}>Reload layout</Button></div>}
        <div className="mx-auto max-w-3xl" onPointerMove={onMove} onPointerUp={onUp} onPointerCancel={onUp}>
          <Canvas canvasRef={canvasRef} label={`Floor plan for ${floorName}`}>
            {list.filter((t) => boxes[t.id]).map((t) => {
              const b = boxes[t.id]
              const bad = conflicts.has(t.id)
              const isSel = t.id === selected
              return (
                <div key={t.id} style={placeStyle(b)} className="absolute p-px">
                  <button type="button" aria-label={`Table ${t.code}, ${b.width} by ${b.height}${bad ? ', overlapping or out of bounds' : ''}`} aria-pressed={isSel}
                    onPointerDown={(e) => onDown(e, t.id, 'move')} onClick={() => setSelected(t.id)}
                    className={`flex h-full w-full items-center justify-center border-2 text-xs font-semibold sm:text-sm ${b.shape === 'round' ? 'rounded-full' : 'rounded-md'} ${bad ? 'border-red-500 bg-red-50 text-red-700' : isSel ? 'border-slate-900 bg-slate-100' : 'border-slate-400 bg-slate-50'} ${readOnly ? 'cursor-default' : 'cursor-move'}`}>
                    <span className="truncate px-0.5">{t.code}</span>
                  </button>
                  {isSel && !readOnly && (
                    <span role="presentation" onPointerDown={(e) => onDown(e, t.id, 'resize')}
                      className="absolute -bottom-1.5 -right-1.5 h-5 w-5 cursor-se-resize rounded-sm border-2 border-white bg-slate-900" title="Drag to resize" />
                  )}
                </div>
              )
            })}
          </Canvas>
        </div>
      </div>
      <aside className="w-full shrink-0 space-y-4 md:w-56">
        {!readOnly && selTable && sel && (
          <div className="rounded-lg border border-slate-200 bg-white p-3">
            <h3 className="mb-2 text-sm font-semibold">Table {selTable.code}</h3>
            <p className="mb-2 text-xs text-slate-500">{sel.width} × {sel.height} at {sel.pos_x}, {sel.pos_y} · {sel.rotation}°</p>
            <div className="flex flex-wrap gap-2">
              <Button variant="secondary" onClick={() => update(selTable.id, { ...sel, shape: sel.shape === 'rect' ? 'round' : 'rect' })}>{sel.shape === 'rect' ? 'Make round' : 'Make square'}</Button>
              <Button variant="secondary" onClick={rotate}>Rotate 90°</Button>
              <Button variant="secondary" onClick={() => { setSaved(false); setDraft((d) => ({ ...d, [selTable.id]: null })); setSelected(null) }}>Remove from plan</Button>
            </div>
            <p className="mt-2 text-xs text-slate-500">Drag to move, corner handle to resize. Arrow keys nudge.</p>
          </div>
        )}
        <div className="rounded-lg border border-slate-200 bg-white p-3">
          <h3 className="mb-2 text-sm font-semibold">Unplaced ({unplaced.length})</h3>
          {!unplaced.length ? <p className="text-xs text-slate-500">Every table is on the plan.</p> : (
            <ul className="flex flex-wrap gap-2 md:flex-col">
              {unplaced.map((t) => (
                <li key={t.id}>
                  {readOnly ? <span className="font-mono text-sm">{t.code}</span>
                    : <Button variant="secondary" onClick={() => place(t)} aria-label={`Place table ${t.code} on the plan`}>Place {t.code}</Button>}
                </li>
              ))}
            </ul>
          )}
        </div>
      </aside>
    </div>
  )
}
