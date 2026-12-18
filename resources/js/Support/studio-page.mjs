export const pageSizeCatalog = {
  A4: { width: 210, height: 297 },
  Letter: { width: 216, height: 279 },
  Legal: { width: 216, height: 356 },
}

function customSize(value, fallback) {
  const millimetres = Number(value)
  return millimetres >= 50 && millimetres <= 2000 ? millimetres : fallback
}

export function numericSetting(value, fallback) {
  const number = Number(value)

  return value !== null && value !== '' && Number.isFinite(number) ? number : fallback
}

function clamp(value, min, max) {
  return Math.min(max, Math.max(min, value))
}

export function studioPageDimensions(exportSettings = {}) {
  const selectedSize = exportSettings.paper_size === 'custom'
    ? {
        width: customSize(exportSettings.custom_page_width, pageSizeCatalog.A4.width),
        height: customSize(exportSettings.custom_page_height, pageSizeCatalog.A4.height),
      }
    : (pageSizeCatalog[exportSettings.paper_size] || pageSizeCatalog.A4)

  if (exportSettings.orientation === 'L') {
    return {
      width: Math.max(selectedSize.width, selectedSize.height),
      height: Math.min(selectedSize.width, selectedSize.height),
    }
  }

  return {
    width: Math.min(selectedSize.width, selectedSize.height),
    height: Math.max(selectedSize.width, selectedSize.height),
  }
}

export function studioPageFormatLabel(exportSettings = {}) {
  const dimensions = studioPageDimensions(exportSettings)
  const paperSize = exportSettings.paper_size === 'custom'
    ? `${dimensions.width} × ${dimensions.height} mm`
    : String(exportSettings.paper_size || 'A4').toUpperCase()
  const orientation = exportSettings.orientation === 'L' ? 'Paisagem' : 'Retrato'

  return `${paperSize} · ${orientation}`
}

function marginPercent(value, axisSize, fallback = 0) {
  const margin = numericSetting(value, fallback)

  if (!axisSize) {
    return '0%'
  }

  return `${clamp((margin / axisSize) * 100, 0, 45)}%`
}

export function studioPageMargins(exportSettings = {}, pageNumber = 1, { top = 22, bottom = 18 } = {}) {
  const dimensions = studioPageDimensions(exportSettings)
  const normalTop = numericSetting(exportSettings.margin_top, top)
  const topMargin = pageNumber === 1 ? numericSetting(exportSettings.first_page_margin_top, normalTop) : normalTop

  return {
    top: marginPercent(topMargin, dimensions.height),
    right: marginPercent(exportSettings.margin_right, dimensions.width, 14),
    bottom: marginPercent(exportSettings.margin_bottom, dimensions.height, bottom),
    left: marginPercent(exportSettings.margin_left, dimensions.width, 14),
  }
}
