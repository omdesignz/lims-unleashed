export function hexColour(value, fallback = '#0757b5') {
  const hex = String(value ?? '').trim().replace(/^#/, '')
  if (/^[0-9a-f]{6}$/i.test(hex)) return '#' + hex.toLowerCase()
  if (/^[0-9a-f]{3}$/i.test(hex)) return '#' + hex.toLowerCase().split('').map(char => char + char).join('')
  return fallback
}

function hexToRgb(hex) {
  const safeHex = hexColour(hex).slice(1)
  return {
    r: parseInt(safeHex.slice(0, 2), 16),
    g: parseInt(safeHex.slice(2, 4), 16),
    b: parseInt(safeHex.slice(4, 6), 16),
  }
}

export function contrastingText(hex) {
  const color = hexToRgb(hex)
  const linear = [color.r, color.g, color.b].map((channel) => {
    const value = channel / 255
    return value <= 0.04045 ? value / 12.92 : ((value + 0.055) / 1.055) ** 2.4
  })
  const luminance = linear[0] * 0.2126 + linear[1] * 0.7152 + linear[2] * 0.0722
  return luminance > 0.179 ? '#000000' : '#ffffff'
}

// The server supplies the complete theme. A preview needs only the local brand overrides.
export function buildBrandingCssVariables(branding = {}) {
  const primary = branding.primary_color || branding.app_primary_color || '#0757b5'
  return {
    '--brand-primary': primary,
    '--brand-on-primary': contrastingText(primary),
    '--brand-secondary': branding.secondary_color || branding.app_secondary_color || '#061f46',
    '--brand-accent': branding.accent_color || branding.app_accent_color || '#0757b5',
  }
}

export const initials = (name) => String(name || '')
  .replace(/\[[^\]]*\]/g, ' ')
  .split(/\s+/)
  .filter(Boolean)
  .slice(0, 2)
  .map((word) => word.charAt(0))
  .join('')
  .toUpperCase() || '·'
