/**
 * Assessment of an environmental reading against its control limits. It mirrors
 * `EnvironmentalCondition::evaluateStatus()`, so the form can say what the saved
 * reading will be before anybody signs it.
 */
const assessed = [
  { value: 'temperature_c', min: 'temperature_min_c', max: 'temperature_max_c', label: 'Temperatura', unit: '°C' },
  { value: 'humidity_percent', min: 'humidity_min_percent', max: 'humidity_max_percent', label: 'Humidade', unit: '%' },
]

export function toNumber(value) {
  if (value == null || String(value).trim() === '') return null
  const number = Number(String(value).trim().replace(',', '.'))
  return Number.isFinite(number) ? number : null
}

/** Where one measurement stands: 'above', 'below', 'inside' or null when it cannot be compared. */
export function position(value, min, max) {
  const [reading, low, high] = [value, min, max].map(toNumber)
  if (reading === null || (low === null && high === null)) return null
  if (low !== null && reading < low) return 'below'
  if (high !== null && reading > high) return 'above'
  return 'inside'
}

export function assessReading(reading) {
  let compared = false
  let missing = false
  const breaches = []

  for (const { value, min, max, label, unit } of assessed) {
    if ([value, min, max].every(key => toNumber(reading[key]) === null)) continue
    const where = position(reading[value], reading[min], reading[max])
    if (where === null) {
      missing = true
      continue
    }
    compared = true
    if (where === 'inside') continue
    const limit = toNumber(reading[where === 'above' ? max : min])
    breaches.push({ label, unit, where, limit, distance: Math.abs(Number((toNumber(reading[value]) - limit).toFixed(2))) })
  }

  return { status: breaches.length ? 'critical' : compared && !missing ? 'within_limits' : 'pending', breaches }
}
