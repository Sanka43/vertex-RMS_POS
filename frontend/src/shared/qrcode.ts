/**
 * Minimal QR Code encoder (ISO/IEC 18004): byte mode, error correction M, versions 1–10 (up to 213 bytes).
 * Enough for table URLs (docs/m10b-ui.md §4.3) without adding a library.
 */
const EC: [number, number, number, number, number][] = [ // ec per block, g1 blocks, g1 data, g2 blocks, g2 data
  [10, 1, 16, 0, 0], [16, 1, 28, 0, 0], [26, 1, 44, 0, 0], [18, 2, 32, 0, 0], [24, 2, 43, 0, 0],
  [16, 4, 27, 0, 0], [18, 4, 31, 0, 0], [22, 2, 38, 2, 39], [22, 3, 36, 2, 37], [26, 4, 43, 1, 44],
]
const ALIGN = [[], [6, 18], [6, 22], [6, 26], [6, 30], [6, 34], [6, 22, 38], [6, 24, 42], [6, 26, 46], [6, 28, 50]]

const EXP = new Array<number>(512)
const LOG = new Array<number>(256)
{
  let x = 1
  for (let i = 0; i < 255; i++) { EXP[i] = x; LOG[x] = i; x <<= 1; if (x & 0x100) x ^= 0x11d }
  for (let i = 255; i < 512; i++) EXP[i] = EXP[i - 255]
}
const mul = (a: number, b: number) => (a && b ? EXP[LOG[a] + LOG[b]] : 0)

function ecBytes(data: number[], degree: number): number[] {
  let gen = [1]
  for (let i = 0; i < degree; i++) {
    const next = new Array<number>(gen.length + 1).fill(0)
    gen.forEach((g, j) => { next[j] ^= g; next[j + 1] ^= mul(g, EXP[i]) })
    gen = next
  }
  const msg = [...data, ...new Array<number>(degree).fill(0)]
  for (let i = 0; i < data.length; i++) {
    const c = msg[i]
    if (c) for (let j = 0; j < gen.length; j++) msg[i + j] ^= mul(gen[j], c)
  }
  return msg.slice(data.length)
}

function bch(value: number, poly: number, bits: number): number {
  let r = value << bits
  for (let i = 30; i >= bits; i--) if ((r >>> i) & 1) r ^= poly << (i - bits)
  return (value << bits) | r
}

/** Returns the module grid (true = dark), without the quiet zone. */
export function qrMatrix(text: string, forceMask?: number): boolean[][] {
  const bytes = [...new TextEncoder().encode(text)]
  let v = 0
  for (; v < EC.length; v++) {
    const [, b1, d1, b2, d2] = EC[v]
    if (4 + (v < 9 ? 8 : 16) + bytes.length * 8 <= (b1 * d1 + b2 * d2) * 8) break
  }
  if (v === EC.length) throw new Error('Text too long for a QR code')
  const [ecLen, b1, d1, b2, d2] = EC[v]
  const capacity = (b1 * d1 + b2 * d2) * 8

  const bits: number[] = []
  const push = (val: number, n: number) => { for (let i = n - 1; i >= 0; i--) bits.push((val >>> i) & 1) }
  push(4, 4)
  push(bytes.length, v < 9 ? 8 : 16)
  bytes.forEach((b) => push(b, 8))
  push(0, Math.min(4, capacity - bits.length))
  while (bits.length % 8) bits.push(0)
  for (let pad = 0xec; bits.length < capacity; pad ^= 0xec ^ 0x11) push(pad, 8)
  const data: number[] = []
  for (let i = 0; i < bits.length; i += 8) data.push(parseInt(bits.slice(i, i + 8).join(''), 2))

  const blocks: number[][] = []
  let k = 0
  for (let i = 0; i < b1 + b2; i++) { const n = i < b1 ? d1 : d2; blocks.push(data.slice(k, k + n)); k += n }
  const ecs = blocks.map((b) => ecBytes(b, ecLen))
  const final: number[] = []
  for (let i = 0; i < Math.max(d1, d2); i++) blocks.forEach((b) => { if (i < b.length) final.push(b[i]) })
  for (let i = 0; i < ecLen; i++) ecs.forEach((e) => final.push(e[i]))

  const size = 21 + v * 4
  const m: boolean[][] = Array.from({ length: size }, () => new Array<boolean>(size).fill(false))
  const fn: boolean[][] = Array.from({ length: size }, () => new Array<boolean>(size).fill(false))
  const set = (x: number, y: number, dark: boolean) => { m[y][x] = dark; fn[y][x] = true }

  for (let i = 0; i < size; i++) { set(6, i, i % 2 === 0); set(i, 6, i % 2 === 0) }
  for (const [cx, cy] of [[3, 3], [size - 4, 3], [3, size - 4]]) {
    for (let dy = -4; dy <= 4; dy++) for (let dx = -4; dx <= 4; dx++) {
      const x = cx + dx, y = cy + dy
      if (x < 0 || y < 0 || x >= size || y >= size) continue
      const d = Math.max(Math.abs(dx), Math.abs(dy))
      set(x, y, d !== 2 && d !== 4)
    }
  }
  const al = ALIGN[v]
  al.forEach((ay, i) => al.forEach((ax, j) => {
    if ((i === 0 && j === 0) || (i === 0 && j === al.length - 1) || (i === al.length - 1 && j === 0)) return
    for (let dy = -2; dy <= 2; dy++) for (let dx = -2; dx <= 2; dx++) set(ax + dx, ay + dy, Math.max(Math.abs(dx), Math.abs(dy)) !== 1)
  }))
  const drawFormat = (mask: number) => {
    const f = bch(mask, 0x537, 10) ^ 0x5412 // EC level M = 00
    const bit = (i: number) => ((f >>> i) & 1) === 1
    for (let i = 0; i <= 5; i++) set(8, i, bit(i))
    set(8, 7, bit(6)); set(8, 8, bit(7)); set(7, 8, bit(8))
    for (let i = 9; i < 15; i++) set(14 - i, 8, bit(i))
    for (let i = 0; i < 8; i++) set(size - 1 - i, 8, bit(i))
    for (let i = 8; i < 15; i++) set(8, size - 15 + i, bit(i))
    set(8, size - 8, true)
  }
  drawFormat(0)
  if (v + 1 >= 7) {
    const vb = bch(v + 1, 0x1f25, 12)
    for (let i = 0; i < 18; i++) {
      const dark = ((vb >>> i) & 1) === 1, a = size - 11 + (i % 3), b = Math.floor(i / 3)
      set(a, b, dark); set(b, a, dark)
    }
  }

  let i = 0
  for (let right = size - 1; right >= 1; right -= 2) {
    if (right === 6) right = 5
    for (let vert = 0; vert < size; vert++) for (let j = 0; j < 2; j++) {
      const x = right - j, up = ((right + 1) & 2) === 0, y = up ? size - 1 - vert : vert
      if (!fn[y][x]) { m[y][x] = i < final.length * 8 && ((final[i >>> 3] >>> (7 - (i & 7))) & 1) === 1; i++ }
    }
  }

  const masks: ((x: number, y: number) => boolean)[] = [
    (x, y) => (x + y) % 2 === 0, (_x, y) => y % 2 === 0, (x) => x % 3 === 0, (x, y) => (x + y) % 3 === 0,
    (x, y) => (Math.floor(x / 3) + Math.floor(y / 2)) % 2 === 0, (x, y) => ((x * y) % 2) + ((x * y) % 3) === 0,
    (x, y) => (((x * y) % 2) + ((x * y) % 3)) % 2 === 0, (x, y) => (((x + y) % 2) + ((x * y) % 3)) % 2 === 0,
  ]
  const apply = (mask: number) => { for (let y = 0; y < size; y++) for (let x = 0; x < size; x++) if (!fn[y][x] && masks[mask](x, y)) m[y][x] = !m[y][x] }
  const penalty = () => {
    let p = 0, dark = 0
    for (let y = 0; y < size; y++) {
      for (let x = 0, runR = 0, runC = 0; x < size; x++) {
        runR = x && m[y][x] === m[y][x - 1] ? runR + 1 : 1; if (runR === 5) p += 3; else if (runR > 5) p++
        runC = x && m[x][y] === m[x - 1][y] ? runC + 1 : 1; if (runC === 5) p += 3; else if (runC > 5) p++
        if (m[y][x]) dark++
        if (x < size - 1 && y < size - 1 && m[y][x] === m[y][x + 1] && m[y][x] === m[y + 1][x] && m[y][x] === m[y + 1][x + 1]) p += 3
      }
    }
    return p + Math.floor(Math.abs(dark * 20 - size * size * 10) / (size * size)) * 10
  }
  let best = 0, bestScore = Infinity
  for (let mask = 0; mask < 8; mask++) {
    apply(mask); drawFormat(mask)
    const s = penalty()
    if (s < bestScore) { best = mask; bestScore = s }
    apply(mask)
  }
  if (forceMask !== undefined) best = forceMask
  apply(best); drawFormat(best)
  return m
}

/** SVG path data for the dark modules, offset by a 4-module quiet zone. */
export function qrPath(text: string): { path: string; size: number } {
  const m = qrMatrix(text)
  let path = ''
  m.forEach((row, y) => row.forEach((dark, x) => { if (dark) path += `M${x + 4} ${y + 4}h1v1h-1z` }))
  return { path, size: m.length + 8 }
}
