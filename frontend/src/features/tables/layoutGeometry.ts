/** M10c c5 floor plan geometry (grid units, canvas 0–100). */
import type { TableLayoutInput, TableRotation, TableShape } from '../../shared/types'

export const GRID = 100
export const MIN = 2
export const MAX = 30

export type Box = Omit<TableLayoutInput, 'id'>
export type Placeable = { id: string; pos_x?: number | null; pos_y?: number | null; width?: number | null; height?: number | null; shape?: TableShape; rotation?: TableRotation }

export const clamp = (v: number, lo: number, hi: number) => Math.min(hi, Math.max(lo, v))
/** Footprint on the grid: 90/270 swap width and height (matches the server overlap rule). */
export const footprint = (b: Box) => (b.rotation === 90 || b.rotation === 270 ? { w: b.height, h: b.width } : { w: b.width, h: b.height })
export const isPlaced = (t: Placeable) => t.pos_x != null && t.pos_y != null && t.width != null && t.height != null
export const boxOf = (t: Placeable): Box => ({ pos_x: t.pos_x ?? 0, pos_y: t.pos_y ?? 0, width: t.width ?? 6, height: t.height ?? 6, shape: t.shape ?? 'rect', rotation: t.rotation ?? 0 })

export const overlaps = (a: Box, b: Box) => {
  const fa = footprint(a); const fb = footprint(b)
  return a.pos_x < b.pos_x + fb.w && b.pos_x < a.pos_x + fa.w && a.pos_y < b.pos_y + fb.h && b.pos_y < a.pos_y + fa.h
}
export const outOfBounds = (b: Box) => { const f = footprint(b); return b.pos_x < 0 || b.pos_y < 0 || b.pos_x + f.w > GRID || b.pos_y + f.h > GRID }

