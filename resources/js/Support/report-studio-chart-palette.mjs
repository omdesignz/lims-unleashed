export function normalizedHexColor(value, fallback = '#0f172a') {
  return /^#[0-9a-f]{6}$/i.test(String(value || '')) ? value : fallback
}

export const defaultStudioChartPalette = ['#143d37', '#d9b05f', '#0f766e', '#475569', '#7c2d12', '#3f6f58']

export function splitStudioChartList(value) {
  const source = String(value ?? '')
  const items = []
  let current = ''

  for (let index = 0; index < source.length; index += 1) {
    const character = source[index]
    const previousCharacter = source[index - 1] || ''
    const nextCharacter = source[index + 1] || ''
    const isHardSeparator = character === ';' || character === '\n' || character === '\r'
    const isListComma = character === ','
      && !(/\d/.test(previousCharacter) && /\d/.test(nextCharacter))

    if (isHardSeparator || isListComma) {
      const item = current.trim()

      if (item) {
        items.push(item)
      }

      current = ''

      continue
    }

    current += character
  }

  const item = current.trim()

  if (item) {
    items.push(item)
  }

  return items
}

export function normalizeStudioChartList(value) {
  if (Array.isArray(value)) {
    return value
      .flatMap((item) => splitStudioChartList(item))
      .filter(Boolean)
  }

  return splitStudioChartList(value)
}

export function sanitizeStudioChartSvg(value) {
  const source = String(value || '').trim()

  if (!/^\s*<svg(?:\s|>)/i.test(source)) {
    return ''
  }

  const sanitized = source
    .replace(/<\s*(script|iframe|object|embed|foreignObject|link|meta)\b[^>]*>.*?<\s*\/\s*\1\s*>/gis, '')
    .replace(/<\s*(script|iframe|object|embed|foreignObject|link|meta)\b[^>]*\/?\s*>/gis, '')
    .replace(/\s+on[a-zA-Z]+\s*=\s*("[^"]*"|'[^']*'|[^\s>]+)/g, '')
    .replace(/\s+(?:xlink:href|href)\s*=\s*("[']?)\s*javascript:[^"'>\s]*\1/gi, '')
    .replace(/url\(\s*(['"]?)\s*javascript:[^)]+\)/gi, '')
  const svgDocument = sanitized.match(/^[\s\S]*?<\s*\/\s*svg\s*>/i)?.[0]?.trim() || ''

  return svgDocument
}

function hexToRgb(hexColor) {
  const hex = normalizedHexColor(hexColor, '#f8f4ea').slice(1)

  return {
    red: Number.parseInt(hex.slice(0, 2), 16),
    green: Number.parseInt(hex.slice(2, 4), 16),
    blue: Number.parseInt(hex.slice(4, 6), 16),
  }
}

function relativeLuminance({ red, green, blue }) {
  const channel = (value) => {
    const normalized = value / 255

    return normalized <= 0.03928
      ? normalized / 12.92
      : ((normalized + 0.055) / 1.055) ** 2.4
  }

  return (0.2126 * channel(red)) + (0.7152 * channel(green)) + (0.0722 * channel(blue))
}

export function chartSvgPalette(backgroundColor = '#f8f4ea') {
  const luminance = relativeLuminance(hexToRgb(backgroundColor))

  if (luminance < 0.42) {
    return {
      ink: '#fffdf7',
      muted: '#d7e3dc',
      grid: '#48615a',
      markerStroke: '#07110f',
    }
  }

  return {
    ink: '#0f172a',
    muted: '#64748b',
    grid: '#cbd5e1',
    markerStroke: '#fffaf0',
  }
}

function escapeStudioChartSvgText(value) {
  return String(value ?? '')
    .replaceAll('&', '&amp;')
    .replaceAll('<', '&lt;')
    .replaceAll('>', '&gt;')
    .replaceAll('"', '&quot;')
}

export function generatedStudioChartSvg(block = {}, options = {}) {
  const interpolate = options.interpolate ?? (value => value)
  const colour = options.colorInputValue ?? normalizedHexColor
  const list = source => (Array.isArray(source) ? source : [source]).flatMap(item => {
    const elements = splitStudioChartList(interpolate(String(item ?? '')))
    return elements.length ? elements : ['']
  })
  const values = list(block.chart_values ?? block.chart_series).slice(0, 12)
    .map(item => /^[-+]?(?:\d+(?:[.,]\d*)?|[.,]\d+)(?:e[+-]?\d+)?$/i.test(item) ? Number(item.replace(',', '.')) : NaN)
  if (!values.length || !values.every(Number.isFinite)) return ''

  const labels = list(block.chart_labels)
  const names = values.map((_, i) => labels[i] || `S${i + 1}`)
  const chosen = list(block.chart_colors).filter(item => /^#[0-9a-f]{6}$/i.test(item))
  const colors = chosen.length ? chosen : defaultStudioChartPalette
  const title = escapeStudioChartSvgText(interpolate(block.chart_title || block.title || 'Gráfico'))
  const background = colour(interpolate(block.chart_background_color || ''), '#f8f4ea')
  const primary = colour(interpolate(block.chart_primary_color || ''), colors[0])
  const show = block.chart_show_values !== false
  const { ink, muted, grid, markerStroke } = chartSvgPalette(background)
  const total = values.reduce((sum, value) => sum + value, 0)
  const invalidRing = block.chart_type === 'doughnut' && (Math.min(...values) < 0 || !Number.isFinite(total))
  const type = !invalidRing && ['line', 'doughnut'].includes(block.chart_type) ? block.chart_type : 'bar'
  const format = value => String(Number(value.toPrecision(12)))
  const count = values.length
  let height = 260
  let body = ''

  if (type === 'doughnut') {
    height = Math.max(260, 78 + count * 26)
    let offset = 0
    body = `<circle cx="130" cy="128" r="40" fill="none" stroke="${grid}" stroke-width="18"/>`
    values.forEach((value, i) => {
      const color = colors[i % colors.length]
      if (value > 0) {
        const length = (value / total) * 251.2
        body += `<circle cx="130" cy="128" r="40" fill="none" stroke="${color}" stroke-width="18" stroke-dasharray="${length.toFixed(2)} ${(251.2 - length).toFixed(2)}" stroke-dashoffset="${(-offset).toFixed(2)}" transform="rotate(-90 130 128)"/>`
        offset += length
      }
      const y = 70 + i * 26
      const fit = Array.from(names[i]).length > 30 ? ' textLength="204" lengthAdjust="spacingAndGlyphs"' : ''
      body += `<rect x="220" y="${y - 10}" width="12" height="12" rx="3" fill="${color}"/><text x="240" y="${y}" font-size="12" fill="${muted}"${fit}>${escapeStudioChartSvgText(names[i])}</text>`
      if (show) body += `<text x="532" y="${y}" font-size="12" font-weight="700" fill="${ink}" text-anchor="end">${format(value)}</text>`
    })
    body += `<text x="130" y="126" text-anchor="middle" font-size="18" font-weight="800" fill="${ink}">${format(total)}</text>`
    body += `<text x="130" y="144" text-anchor="middle" font-size="10" fill="${muted}">total</text>`
  } else {
    const scale = Math.max(...values.map(Math.abs)) || 1
    const low = Math.min(...values, 0) / scale
    const span = Math.max(...values, 0) / scale - low || 1
    const baseline = 202 + low / span * 132
    const slot = 470 / count
    const line = type === 'line'
    const indexed = names.some(name => Array.from(name).length * 6 > slot - 4)
    const points = []
    let marks = ''
    body = `<line x1="52" y1="${baseline.toFixed(1)}" x2="532" y2="${baseline.toFixed(1)}" stroke="${grid}"/><line x1="52" y1="70" x2="52" y2="202" stroke="${grid}"/>`
    values.forEach((value, i) => {
      const x = line ? 58 + i * 470 / Math.max(1, count - 1) : 58 + (i + 0.5) * slot
      const y = 202 - (value / scale - low) / span * 132
      const color = colors[i % colors.length]
      if (line) {
        points.push(`${x.toFixed(1)},${y.toFixed(1)}`)
        marks += `<circle cx="${x.toFixed(1)}" cy="${y.toFixed(1)}" r="5" fill="${color}" stroke="${markerStroke}" stroke-width="2"/>`
      } else {
        marks += `<rect x="${(x - slot * 0.35).toFixed(1)}" y="${Math.min(y, baseline).toFixed(1)}" width="${(slot * 0.7).toFixed(1)}" height="${Math.abs(y - baseline).toFixed(1)}" rx="4" fill="${color}"/>`
      }
      if (show) marks += `<text x="${x.toFixed(1)}" y="${(y + (value < 0 ? 16 : -10)).toFixed(1)}" text-anchor="middle" font-size="11" font-weight="700" fill="${ink}">${format(value)}</text>`
      const label = escapeStudioChartSvgText(names[i])
      marks += `<text x="${x.toFixed(1)}" y="238" text-anchor="middle" font-size="10" fill="${muted}">${indexed ? i + 1 : label}</text>`
      if (indexed) {
        height = 264 + Math.ceil(count / 2) * 20
        const fit = Array.from(names[i]).length > 34 ? ' textLength="240" lengthAdjust="spacingAndGlyphs"' : ''
        marks += `<text x="${28 + (i % 2) * 260}" y="${264 + Math.floor(i / 2) * 20}" font-size="11" fill="${muted}"${fit}>${i + 1} · ${label}</text>`
      }
    })
    if (line) body += `<polyline points="${points.join(' ')}" fill="none" stroke="${primary}" stroke-width="4" stroke-linecap="round" stroke-linejoin="round"/>`
    body += marks
    if (invalidRing) {
      body += `<text x="28" y="${height + 4}" font-size="11" fill="${muted}">Escala em barras para valores sem proporção circular.</text>`
      height += 24
    }
  }
  return `<svg class="report-chart-svg" data-chart-type="${type}" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 560 ${height}" role="img" aria-label="${title}" style="font-family:inherit;"><rect width="560" height="${height}" rx="24" fill="${background}"/><text x="28" y="38" font-size="16" font-weight="700" fill="${ink}">${title}</text>${body}</svg>`
}
