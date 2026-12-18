export function mediaObjectFit(value) {
  if (value === 'cover') return 'cover'
  return value === 'auto' ? 'scale-down' : 'contain'
}

function clamp(value, min, max) {
  return Math.min(Math.max(value, min), max)
}

const percent = /^(?:100(?:\.0{1,2})?|[1-9]?\d(?:\.\d{1,2})?)%$/
const positions = ['left', 'right', 'top', 'bottom', 'center']

export function safeCssPositionValue(value, fallback = 'center center') {
  const text = String(value || '').trim().toLowerCase()
  const tokens = text.split(/\s+/)
  return tokens.length <= 2 && tokens.every(token => positions.includes(token) || percent.test(token)) ? text : fallback
}

export function imagePositionCoordinates(position) {
  const tokens = safeCssPositionValue(position).split(/\s+/)
  let x = percent.test(tokens[0]) ? Math.round(parseFloat(tokens[0])) : 50
  let y = percent.test(tokens[1]) ? Math.round(parseFloat(tokens[1])) : 50

  tokens.forEach((token) => {
    if (token === 'left') {
      x = 0
    }

    if (token === 'right') {
      x = 100
    }

    if (token === 'top') {
      y = 0
    }

    if (token === 'bottom') {
      y = 100
    }
  })

  return { x, y }
}

export function imagePositionStringFromCoordinates(x, y) {
  return `${clamp(Math.round(Number(x) || 0), 0, 100)}% ${clamp(Math.round(Number(y) || 0), 0, 100)}%`
}
