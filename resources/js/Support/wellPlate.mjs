/**
 * Pictures drawn by the wells of a microplate. A picture receives the size of
 * the plate and the area it may use, and returns one entry per well, row by
 * row: how full it is, which ink it holds and how visible its rim is.
 *
 * @typedef {'fill'|'soft'|'deep'|'signal'} Ink
 * @typedef {{ level: number, ink: Ink, rim: number }} Well
 * @typedef {{ x: number, y: number, w: number, h: number, rim: (x: number, y: number) => number }} Area
 */

/** Rows of liquid at the bottom of a plate that holds some. */
export const liquidRows = 5

/** A colour diluted in another one, both following the laboratory's own brand. */
export const mix = (colour, share, other = 'var(--paper)') => `color-mix(in srgb, ${colour} ${share}%, ${other})`

const clamp = (value, low = 0, high = 1) => Math.min(high, Math.max(low, value))

/**
 * Where a picture goes and where the rims fade so that text stays readable:
 * beside the text, below it (from the first clear row) or in a corner.
 *
 * @returns {Area}
 */
export function placeFor(place, cols, rows, clearRow = 0, liquid = false) {
  const floor = liquid ? liquidRows - 1 : 0
  if (place === 'below') {
    const y = Math.min(rows, Math.ceil(clearRow) + 1)
    return { x: 1, y, w: cols - 2, h: Math.max(0, rows - y - Math.max(4, floor + 1)), rim: (_, row) => clamp((row - y + 3) / 4) }
  }
  if (place === 'corner') {
    const x = Math.floor(cols * 0.5)
    return { x, y: 2, w: cols - x - 2, h: Math.floor(rows * 0.62) - 1, rim: (col, row) => clamp((col / cols - 0.36) / 0.2) * clamp((0.86 - row / rows) / 0.2) }
  }
  const x = Math.floor(cols * 0.5)
  return { x, y: 1, w: cols - x - 2, h: rows - 3 - floor, rim: (col) => clamp((col / cols - 0.45) / 0.14) }
}

/** @returns {Well[]} */
function draw(cols, rows, area, well) {
  return Array.from({ length: cols * rows }, (_, index) => {
    const x = index % cols
    const y = Math.floor(index / cols)
    return { level: 0, ink: 'fill', rim: area.rim(x, y), ...well(x, y) }
  })
}

const blank = (cols, rows, area) => draw(cols, rows, area, () => ({}))

/** Draws `well(column, row)` in the middle of the area, or nothing if it does not fit. */
function centred(cols, rows, area, width, height, well) {
  if (width > area.w + 2 || height > area.h + 2) return blank(cols, rows, area)
  const left = area.x + Math.round((area.w - width) / 2)
  const top = area.y + Math.round((area.h - height) / 2)
  return draw(cols, rows, area, (x, y) => (x < left || y < top || x >= left + width || y >= top + height ? {} : well(x - left, y - top)))
}

/** How far the drop reaches: its centre, its radius and its tip, in wells. */
export function dropShape(cols, rows, area) {
  const floor = rows - liquidRows - 1.4
  const radius = Math.min((floor - area.y) / 3.35, area.w * 0.36)
  const cy = floor - radius
  return { cx: Math.round(area.x + area.w / 2), cy, radius, tip: cy - radius * 2.35 }
}

/** A drop about to fall, shaded like a halftone print. */
export function drop(cols, rows, area) {
  const { cx, cy, radius, tip } = dropShape(cols, rows, area)
  if (radius < 1.8) return blank(cols, rows, area)

  return draw(cols, rows, area, (x, y) => {
    const dx = x + 0.5 - cx
    const dy = y + 0.5 - cy
    const above = clamp(-dy / (cy - tip))
    const half = dy >= 0 ? Math.sqrt(Math.max(radius ** 2 - dy ** 2, 0)) : radius * (1 - above) ** 1.35 * (1 + above * 1.35)
    // Wells on the outline hold only the part of the drop that covers them.
    const cover = clamp(half - Math.abs(dx) + 0.5)
    if (!cover || y + 0.5 < tip) return {}

    const light = Math.hypot(dx + radius * 0.36, dy + radius * 0.12) / radius
    return { level: clamp(0.3 + light * 0.66, 0.3, 1.1) * cover ** 0.6 }
  })
}

/** A QR code that reads AMOSTRA RECEBIDA. */
export const code = [
  '#######..###..#######',
  '#.....#.##..#.#.....#',
  '#.###.#....##.#.###.#',
  '#.###.#..##...#.###.#',
  '#.###.#.#####.#.###.#',
  '#.....#...##..#.....#',
  '#######.#.#.#.#######',
  '..........#..........',
  '#.#.#.#...#.#...#..#.',
  '##......####...#.###.',
  '..######.###.####.#..',
  '.#.#...###.##....##..',
  '##.##.####.#..##...#.',
  '........####.###.##..',
  '#######..#..#.##.##.#',
  '#.....#..###.#.#...#.',
  '#.###.#.##..#.###.#..',
  '#.###.#..#.#....#.##.',
  '#.###.#.#....##.###.#',
  '#.....#..#...#..##.##',
  '#######.###....#..#.#',
]

/** Bars of a sample label, for plates too short for the QR code. */
const bars = '##.#..###.#.##..#.#.###..#'

/** The label on the bottle, as large as the plate allows. */
export function label(cols, rows, area) {
  const size = code.length
  const scale = Math.max(1, Math.floor(Math.min(area.w + 2, area.h + 2) / size))
  if (area.w + 2 >= size && area.h + 2 >= size) {
    return centred(cols, rows, area, size * scale, size * scale, (x, y) => ({ level: code[Math.floor(y / scale)][Math.floor(x / scale)] === '#' ? 1.12 : 0 }))
  }
  const width = Math.min(bars.length, area.w)
  return centred(cols, rows, area, width, Math.min(12, area.h), (x) => ({ level: bars[x] === '#' ? 1.12 : 0 }))
}

/** Samples in triplicate, each well weaker than the one before it. */
export function dilution(cols, rows, area) {
  const reach = [0.78, 0.42, 0.6, 0.24, 0.7, 0.34, 0.52]
  const groups = Math.floor((area.h + 1) / 4)
  const top = area.y + Math.floor((area.h - groups * 4 + 1) / 2)

  return draw(cols, rows, area, (x, y) => {
    const row = y - top
    if (x < area.x || row < 0 || row >= groups * 4 || row % 4 === 3) return {}
    const position = (x - area.x) / Math.max(1, cols - area.x)
    const strength = 1 / (1 + Math.exp((position - reach[Math.floor(row / 4) % reach.length]) * 11))
    return { level: clamp(strength * 1.05, 0.1), ink: strength > 0.86 ? 'deep' : strength > 0.4 ? 'fill' : 'soft' }
  })
}

const readings = [0.2, -0.3, 0.1, 0.55, 0, -0.5, -0.2, 0.3, 0.75, 0.25, 0, -0.45, -0.8, -0.3, 0.3, 1.5, 0.2, -0.2, 0.1, 0.5, 0, -0.35, 0.15, -0.1]

/** A control chart: the mean, both limits and the one result that left them. */
export function control(cols, rows, area) {
  const mean = area.y + Math.round(area.h * 0.56)
  const limit = Math.max(2, Math.round(area.h * 0.28))
  if (area.h < 9) return blank(cols, rows, area)
  const first = Math.max(0, 15 - Math.floor(area.w * 0.62))

  return draw(cols, rows, area, (x, y) => {
    if (x < area.x || x >= area.x + area.w) return {}
    const reading = readings[(first + x - area.x) % readings.length]
    const outside = reading > 1 && first + x - area.x < readings.length
    const at = mean - Math.round((outside ? reading : Math.min(reading, 0.8)) * limit)
    if (y === at) return { level: outside ? 1.35 : 1, ink: outside ? 'signal' : 'fill' }
    if (y > Math.min(at, mean) && y < Math.max(at, mean)) return { level: outside ? 0.7 : 0.5, ink: outside ? 'signal' : 'soft' }
    if (y === mean || y === mean - limit || y === mean + limit) return { level: 0.3, ink: 'soft' }
    return {}
  })
}

/** The issued document, with its lines and its approval left blank. */
export function certificate(cols, rows, area) {
  const height = Math.min(36, area.h, Math.floor(area.w * 1.1))
  if (height < 10) return blank(cols, rows, area)
  const width = Math.round(height / 1.3)
  const unit = height / 25
  const tick = [[0.24, 0.66], [0.42, 0.82], [0.78, 0.46]].map(([x, y]) => [x * width, y * height])
  const near = (x, y) => Math.min(...[0, 1].map((side) => {
    const [[ax, ay], [bx, by]] = [tick[side], tick[side + 1]]
    const along = clamp(((x - ax) * (bx - ax) + (y - ay) * (by - ay)) / ((bx - ax) ** 2 + (by - ay) ** 2))
    return Math.hypot(x - ax - along * (bx - ax), y - ay - along * (by - ay))
  }))

  return centred(cols, rows, area, width, height, (x, y) => {
    const fold = Math.round(4 * unit)
    if (x - (width - fold) > y) return {}
    const line = [0.13, 0.22, 0.31].findIndex((at) => y >= Math.round(at * height) && y < Math.round(at * height) + Math.max(1, Math.round(unit)))
    if (line >= 0 && x >= 2 && x < width * [0.55, 0.82, 0.68][line]) return {}
    return { level: near(x + 0.5, y + 0.5) < 1.25 * unit ? 0 : 1.1 }
  })
}

/** A flask in use, with bubbles rising through what it holds. */
export function flask(cols, rows, area) {
  const height = Math.min(30, area.h, Math.floor(area.w / 0.86))
  if (height < 10) return blank(cols, rows, area)
  const width = Math.round(height * 0.86)

  return centred(cols, rows, area, width, height, (x, y) => {
    const down = (y + 0.5) / height
    const away = Math.abs(x + 0.5 - width / 2) / (width / 2)
    const wall = down < 0.09 ? 0.38 : down < 0.4 ? 0.26 : 0.26 + ((down - 0.4) / 0.6) * 0.74
    if (away > wall) return {}
    if (down < 0.56) return { level: away > wall - 0.17 || down < 0.09 ? 0.95 : 0 }
    return { level: away < wall - 0.14 && (x * 7 + y * 5) % 11 === 0 ? 0.45 : 1.08 }
  })
}

/** A closed padlock, for the pages that protect or recover an account. */
export function lock(cols, rows, area) {
  const height = Math.min(28, area.h, Math.floor(area.w / 0.8))
  if (height < 10) return blank(cols, rows, area)
  const width = Math.round(height * 0.8)

  return centred(cols, rows, area, width, height, (x, y) => {
    const across = Math.abs(x + 0.5 - width / 2) / height
    const down = (y + 0.5) / height
    if (down > 0.44) {
      const keyhole = Math.hypot(across, down - 0.64) < 0.085 || (across < 0.04 && down > 0.64 && down < 0.84)
      return { level: keyhole ? 0 : 1.08 }
    }
    const away = down < 0.3 ? Math.hypot(across, down - 0.3) : across
    return { level: away > 0.16 && away < 0.29 ? 1.08 : 0 }
  })
}

/** A sealed envelope, for the messages sent by e-mail. */
export function letter(cols, rows, area) {
  const width = Math.min(34, area.w, Math.floor(area.h / 0.68))
  const height = Math.round(width * 0.68)
  if (height < 8) return blank(cols, rows, area)

  return centred(cols, rows, area, width, height, (x, y) => {
    const flap = (1 - Math.abs((2 * (x + 0.5)) / width - 1)) * height * 0.58 + 0.6
    return { level: Math.abs(y + 0.5 - flap) < Math.max(0.75, height * 0.05) ? 0 : 1.08 }
  })
}

const figures = ['111101101101111', '010110010010111', '111001111100111', '111001111001111', '101101111001001', '111100111001111', '111100111101111', '111001010010010', '111101111101111', '111101111001111']

/** The number of an error, as large as the plate allows. */
export function digits(number) {
  const text = String(number)
  return (cols, rows, area) => {
    const columns = text.length * 4 - 1
    const scale = Math.floor(Math.min((area.w * 0.92) / columns, area.h / 5))
    if (!scale) return blank(cols, rows, area)
    return centred(cols, rows, area, columns * scale, 5 * scale, (x, y) => {
      const column = Math.floor(x / scale)
      const figure = figures[text[Math.floor(column / 4)]]
      return { level: column % 4 < 3 && figure[Math.floor(y / scale) * 3 + (column % 4)] === '1' ? 1.08 : 0 }
    })
  }
}
