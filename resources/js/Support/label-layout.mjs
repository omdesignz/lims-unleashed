/**
 * Where things go on a label and on the sheet that carries it, in millimetres.
 * `app/Support/LabelSheet.php` makes the same decisions for the printer;
 * `tests/Frontend/label-layout.json` and `label-sheets.json` hold the cases
 * both must solve.
 */
const MARGIN = 2
const GAP = 1

export const papers = { A3: [297, 420], A4: [210, 297], Letter: [215.9, 279.4], Legal: [215.9, 355.6] }

const round = value => Math.round(value * 100) / 100
const size = (value, fallback) => Number(value) > 0 ? Number(value) : fallback
const given = value => value !== null && value !== undefined && value !== '' && Number.isFinite(Number(value))

function part(position, left, top, width, height) {
  const placed = given(position?.top) && given(position?.left)
  return { left: round(placed ? Number(position.left) : left), top: round(placed ? Number(position.top) : top), width, height }
}

/** The codes and the logo of a label: at the place it gives them, otherwise in their corners. */
export function labelParts(label) {
  const width = size(label.width, 50)
  const height = size(label.height, 25)
  const qr = size(label.qr_code_size, 10)
  const logo = size(label.logo_size, 15)
  const barcode = [size(label.barcode_width, 30), size(label.barcode_height, 10)]

  return {
    ...(label.has_qr_code && { qr: part(label.qr_code_position, MARGIN, MARGIN, qr, qr) }),
    ...(label.logo_path && { logo: part(label.logo_position, width - MARGIN - logo, MARGIN, logo, logo) }),
    ...(label.has_barcode && { barcode: part(label.barcode_position, width - MARGIN - barcode[0], height - MARGIN - barcode[1], ...barcode) }),
  }
}

/** The largest free rectangle of a label, so its text never prints over a code. */
export function labelTextBox(label) {
  const width = size(label.width, 50)
  const height = size(label.height, 25)
  const parts = Object.values(labelParts(label))
  const lefts = [MARGIN, ...parts.map(item => item.left + item.width + GAP)]
  const rights = [width - MARGIN, ...parts.map(item => item.left - GAP)]
  const tops = [MARGIN, ...parts.map(item => item.top + item.height + GAP)]
  const bottoms = [height - MARGIN, ...parts.map(item => item.top - GAP)]
  let best = null
  let area = 0

  for (const left of lefts) for (const right of rights) for (const top of tops) for (const bottom of bottoms) {
    const space = round((right - left) * (bottom - top))
    if (left < MARGIN || top < MARGIN || right > width - MARGIN || bottom > height - MARGIN || right - left < 8 || bottom - top < 3 || space <= area) continue
    if (parts.some(item => item.left < right && item.left + item.width > left && item.top < bottom && item.top + item.height > top)) continue
    area = space
    best = { left: round(left), top: round(top), width: round(right - left), height: round(bottom - top) }
  }

  return best ?? { left: MARGIN, top: MARGIN, width: Math.max(1, width - MARGIN * 2), height: Math.max(1, height - MARGIN * 2) }
}

/** The sheet in millimetres. A roll ("Label") is as large as the label itself. */
export function labelPaper(sizes, settings) {
  if (settings.page_size === 'Label') {
    return { width: Math.max(...sizes.map(item => item[0])), height: Math.max(...sizes.map(item => item[1])), margin: 0, spacing: 0, columns: 1, rows: 1, start_at: 1 }
  }
  let [width, height] = papers[settings.page_size] ?? papers.A4
  if (settings.orientation === 'landscape') [width, height] = [height, width]

  return {
    width,
    height,
    margin: Number(settings.margin ?? 5),
    spacing: Number(settings.spacing ?? 5),
    columns: Math.trunc(Number(settings.columns ?? 0)) || 0,
    rows: Math.trunc(Number(settings.rows ?? 0)) || 0,
    start_at: Math.max(1, Math.trunc(Number(settings.start_at ?? 1)) || 1),
  }
}

/** Puts each label on its page, row by row, after the positions already used on the first sheet. */
export function placeLabels(sizes, paper) {
  if (!sizes.length) return []
  const used = paper.start_at - 1
  const right = paper.width - paper.margin + 0.01
  const bottom = paper.height - paper.margin + 0.01
  let left = paper.margin
  let top = paper.margin
  let page = 0
  let row = 0
  let column = 0
  let rowHeight = 0
  const places = []

  ;[...Array(used).fill(sizes[0]), ...sizes].forEach(([width, height], index) => {
    if (column > 0 && ((paper.columns > 0 && column >= paper.columns) || left + width > right)) {
      left = paper.margin
      top += rowHeight + paper.spacing
      rowHeight = column = 0
      row += 1
    }
    if ((row > 0 || column > 0) && ((paper.rows > 0 && row >= paper.rows) || top + height > bottom)) {
      left = top = paper.margin
      rowHeight = row = column = 0
      page += 1
    }
    if (index >= used) places.push({ page, left: round(left), top: round(top) })
    left += width + paper.spacing
    rowHeight = Math.max(rowHeight, height)
    column += 1
  })

  // Used positions may fill whole sheets; those are not printed again.
  const first = places[0].page
  return places.map(place => ({ ...place, page: place.page - first }))
}
