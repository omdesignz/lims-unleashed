/**
 * The calculation of a calibration while the person types. `App\Support\CalibrationEngine`
 * makes the same one when the work is handed in and is the one that counts;
 * `tests/Frontend/calibration-cases.json` holds the cases both must solve.
 */
const ROOT3 = Math.sqrt(3)
const divisors = { normal: 2, standard: 1, rectangular: ROOT3, triangular: Math.sqrt(6), ushaped: Math.SQRT2 }
const coverage = [
  [1, 13.97], [2, 4.53], [3, 3.31], [4, 2.87], [5, 2.65], [6, 2.52], [7, 2.43], [8, 2.37], [9, 2.32], [10, 2.28],
  [11, 2.25], [12, 2.23], [13, 2.21], [14, 2.2], [15, 2.18], [16, 2.17], [17, 2.16], [18, 2.15], [19, 2.14], [20, 2.13],
  [25, 2.11], [30, 2.09], [35, 2.07], [40, 2.06], [45, 2.06], [50, 2.05], [100, 2.025],
]

export function toNumber(value) {
  if (value === null || value === undefined || typeof value === 'boolean') return null
  const text = typeof value === 'string' ? value.trim().replaceAll(' ', '').replaceAll(',', '.') : value
  return text === '' || !Number.isFinite(Number(text)) ? null : Number(text)
}

const numbers = values => Object.values(values ?? []).map(toNumber).filter(value => value !== null)
const sum = values => values.reduce((total, value) => total + value, 0)
const average = values => (values.length ? sum(values) / values.length : null)

export function deviation(values) {
  if (values.length < 2) return null
  const mean = average(values)
  return Math.sqrt(sum(values.map(value => (value - mean) ** 2)) / (values.length - 1))
}

export function roundTo(value, decimals) {
  const rounded = Number(`${Math.round(Number(`${Math.abs(value)}e${decimals}`))}e${-decimals}`)
  // Very small numbers are written with an exponent, which cannot take a second one.
  const result = Number.isNaN(rounded) ? Math.round(Math.abs(value) * 10 ** decimals) / 10 ** decimals : rounded
  return value < 0 && result !== 0 ? -result : result
}

export function coverageFactor(degrees) {
  if (degrees === null || degrees > 1000) return 2
  return coverage.reduce((factor, [limit, value]) => (limit <= degrees + 1e-9 ? value : factor), coverage[0][1])
}

export function uncertaintyDecimals(uncertainty) {
  if (!(uncertainty > 0)) return 3
  const places = value => 1 - Math.floor(Math.log10(value) + 1e-12)
  return places(roundTo(uncertainty, places(uncertainty)))
}

export function toleranceAt(tolerance, value, rangeMin = null, rangeMax = null) {
  const [absolute, reading, span] = ['absolute', 'percent_reading', 'percent_span'].map(key => toNumber(tolerance?.[key]))
  if (absolute === null && reading === null && span === null) return null
  const width = rangeMax === null ? 0 : rangeMax - (rangeMin ?? 0)
  return (absolute ?? 0) + ((reading ?? 0) / 100) * Math.abs(value) + ((span ?? 0) / 100) * width
}

export function conformity(rule, error, uncertainty, tolerance) {
  if (tolerance === null || rule === 'none') return null
  const size = Math.abs(error)
  const limit = tolerance + 1e-9 * Math.max(1, tolerance)
  if (rule === 'guard') return size + uncertainty <= limit ? 'pass' : 'fail'
  if (rule === 'guard_conditional') {
    if (size + uncertainty <= limit) return 'pass'
    if (size <= limit) return 'conditional_pass'
    return size - uncertainty <= limit ? 'conditional_fail' : 'fail'
  }
  return size <= limit ? 'pass' : 'fail'
}

/**
 * A certified value of a standard; on a scale, the correction between two points is interpolated.
 * Two pieces of a set with the same nominal are told apart by their mark (2 g and 2 g*).
 */
export function lookup(standard, nominal, mark = null) {
  const values = (standard.values ?? [])
    .map(row => ({ nominal: toNumber(row.nominal), value: toNumber(row.value), uncertainty: toNumber(row.uncertainty) ?? 0, drift: Math.abs(toNumber(row.drift) ?? 0), mark: row.mark ?? '' }))
    .filter(row => row.nominal !== null && row.value !== null)
    .sort((a, b) => a.nominal - b.nominal)
  const same = values.filter(row => Math.abs(row.nominal - nominal) <= 1e-9 * Math.max(1, Math.abs(nominal)))
  const exact = same.find(row => row.mark === (mark ?? '')) ?? same[0]
  if (exact) return { correction: exact.value - exact.nominal, uncertainty: exact.uncertainty, drift: exact.drift }
  if (standard.kind !== 'scale') return null
  const above = values.findIndex(row => row.nominal > nominal)
  if (above < 1) return null
  const [low, high] = [values[above - 1], values[above]]
  const part = (nominal - low.nominal) / (high.nominal - low.nominal)
  const first = low.value - low.nominal
  return {
    correction: first + part * (high.value - high.nominal - first),
    uncertainty: Math.max(low.uncertainty, high.uncertainty),
    drift: Math.max(low.drift, high.drift),
  }
}

export function referenceValue(references, standards) {
  const total = { value: 0, uncertainty: 0, drift: 0, issue: null }
  let used = 0
  for (const reference of references ?? []) {
    const standard = standards[reference.standard_id]
    const nominal = toNumber(reference.nominal)
    if (!standard || nominal === null) continue
    const found = lookup(standard, nominal, reference.mark)
    if (!found) return { value: null, uncertainty: 0, drift: 0, issue: 'outside_standard' }
    used++
    total.value += nominal + found.correction
    total.uncertainty += found.uncertainty / Math.max(1, toNumber(standard.coverage_factor) ?? 2)
    total.drift += found.drift
  }
  return used ? total : { value: null, uncertainty: 0, drift: 0, issue: 'no_standard' }
}

function evaluateChecks(checks) {
  const result = {}
  const repeated = numbers(checks?.repeatability?.readings)
  if (repeated.length > 1) {
    result.repeatability = { load: toNumber(checks.repeatability.load), count: repeated.length, deviation: deviation(repeated), range: Math.max(...repeated) - Math.min(...repeated) }
  }
  const positions = Object.values(checks?.eccentricity?.readings ?? []).map(toNumber)
  const load = toNumber(checks?.eccentricity?.load)
  if ((positions[0] ?? null) !== null && load && positions.slice(1).some(value => value !== null)) {
    const differences = positions.map(value => (value === null ? null : value - positions[0]))
    result.eccentricity = { load, differences, largest: Math.max(...differences.map(value => Math.abs(value ?? 0))) }
  }
  return result
}

function measure(model, configuration, point, standards) {
  const factor = toNumber(configuration.conversion_factor) || 1
  const nominal = toNumber(point.nominal)
  const result = {
    nominal, direction: point.direction ?? 'up', reference: null, mean: null, error: null, count: 0, deviation: null,
    standard_uncertainty: 0, drift: 0, issues: [],
  }
  let issue = null

  if (model === 'indication') {
    const reference = referenceValue(point.references, standards)
    const readings = numbers(point.readings)
    issue = reference.issue
    Object.assign(result, {
      reference: reference.value, mean: average(readings), count: readings.length, deviation: deviation(readings),
      standard_uncertainty: reference.uncertainty, drift: reference.drift,
    })
    if (result.mean !== null && reference.value !== null) result.error = result.mean - reference.value
  } else if (model === 'substitution') {
    const reference = referenceValue(point.references, standards)
    const onStandard = Object.values(point.reference_readings ?? []).map(toNumber)
    const differences = Object.values(point.readings ?? []).map(toNumber)
      .map((reading, index) => (reading === null || (onStandard[index] ?? null) === null ? null : (reading - onStandard[index]) * factor))
      .filter(value => value !== null)
    issue = reference.issue
    const value = !differences.length || reference.value === null ? null : reference.value + average(differences)
    Object.assign(result, {
      reference: value, mean: nominal, count: differences.length, deviation: deviation(differences),
      error: value === null || nominal === null ? null : value - nominal,
      standard_uncertainty: reference.uncertainty, drift: reference.drift,
    })
  } else {
    const standardId = point.references?.[0]?.standard_id ?? null
    const raw = Object.values((model === 'comparison' ? point.reference_readings : point.readings) ?? [])
    const indicated = Object.values(point.readings ?? [])
    const rows = []
    raw.forEach((value, index) => {
      const reading = toNumber(value)
      const indication = model === 'comparison' ? toNumber(indicated[index]) : 0
      if (reading === null || indication === null) return
      const reference = referenceValue([{ standard_id: standardId, nominal: reading }], standards)
      issue ??= reference.issue
      if (reference.value !== null) rows.push({ value: reference.value * factor, indication, uncertainty: reference.uncertainty * factor, drift: reference.drift * factor })
    })
    if (standardId === null || !standards[standardId]) issue = 'no_standard'
    if (rows.length) {
      const values = rows.map(row => row.value)
      const differences = rows.map(row => row.indication - row.value)
      const reference = average(values)
      const compared = model === 'comparison'
      Object.assign(result, {
        reference, count: rows.length, mean: compared ? average(rows.map(row => row.indication)) : nominal,
        error: compared ? average(differences) : nominal === null ? null : reference - nominal,
        deviation: deviation(compared ? differences : values),
        standard_uncertainty: Math.max(...rows.map(row => row.uncertainty)), drift: Math.max(...rows.map(row => row.drift)),
      })
    }
  }

  if (issue) result.issues.push(issue)
  if (result.count > 0 && result.count < Number(configuration.repetitions ?? 1)) result.issues.push('few_readings')
  return result
}

function contribution(component, point, instrument, checks, hysteresis, size) {
  const sensitivity = toNumber(component.sensitivity) ?? 1
  switch (component.source) {
    case 'repeatability': {
      const candidates = [
        point.deviation === null ? null : [point.deviation, point.count - 1],
        checks.repeatability ? [checks.repeatability.deviation, checks.repeatability.count - 1] : null,
      ].filter(Boolean).sort((a, b) => b[0] - a[0])
      return candidates.length ? [(sensitivity * candidates[0][0]) / Math.sqrt(Math.max(1, point.count)), candidates[0][1]] : [null, null]
    }
    case 'resolution': {
      const resolution = toNumber(component.value) ?? toNumber(instrument.resolution)
      return [resolution === null ? null : (sensitivity * resolution) / 2 / ROOT3, null]
    }
    case 'standard': return [sensitivity * point.standard_uncertainty, null]
    case 'drift': return [(sensitivity * point.drift) / ROOT3, null]
    case 'eccentricity': {
      const check = checks.eccentricity
      return [check ? ((sensitivity * check.largest) / (2 * Math.abs(check.load) * ROOT3)) * size : null, null]
    }
    case 'hysteresis': return [hysteresis === null ? null : (sensitivity * hysteresis) / 2 / ROOT3, null]
    default: {
      const value = toNumber(component.value)
      if (value === null) return [null, null]
      const scale = component.value_unit === 'percent' ? size / 100 : 1
      return [(sensitivity * value * scale) / (divisors[component.distribution] ?? ROOT3), Math.trunc(toNumber(component.degrees_of_freedom) ?? 0) || null]
    }
  }
}

const hasTolerance = tolerance => ['absolute', 'percent_reading', 'percent_span'].some(key => toNumber(tolerance?.[key]) !== null)

function judge(configuration, instrument, checks, point, hysteresis) {
  const empty = { components: [], combined: null, degrees_of_freedom: null, coverage_factor: null, expanded: null, uncertainty: null, cmc_applied: false, decimals: null, tolerance: null, conformity: null }
  if (point.error === null) return { ...empty, ...point }

  const size = Math.abs(point.reference ?? point.nominal ?? 0)
  const issues = [...point.issues]
  const components = (configuration.components ?? []).map((component, index) => {
    const [uncertainty, degrees] = contribution(component, point, instrument, checks, hysteresis, size)
    if (uncertainty === null) issues.push(`missing_${component.source}`)
    return {
      key: component.key ?? `${component.source}-${index}`, label: component.label ?? component.source, source: component.source,
      type: component.source === 'repeatability' ? 'A' : 'B', uncertainty, degrees_of_freedom: degrees,
    }
  })
  const variance = sum(components.map(component => (component.uncertainty ?? 0) ** 2))
  const combined = Math.sqrt(variance)
  const denominator = sum(components.map(component => (component.degrees_of_freedom ? (component.uncertainty ?? 0) ** 4 / component.degrees_of_freedom : 0)))
  const degrees = denominator > 0 ? combined ** 4 / denominator : null
  const factor = coverageFactor(degrees)
  const expanded = factor * combined
  const capability = toleranceAt(configuration.cmc, size) ?? 0
  const reported = Math.max(expanded, capability)
  const decimals = reported > 0 ? uncertaintyDecimals(reported) : 3
  const uncertainty = roundTo(reported, decimals)
  const error = roundTo(point.error, decimals)
  const tolerance = toleranceAt(hasTolerance(instrument.tolerance) ? instrument.tolerance : configuration.tolerance, point.nominal ?? size, toNumber(instrument.range_min), toNumber(instrument.range_max))

  return {
    ...point,
    components: components.map(component => ({ ...component, share: variance > 0 ? (component.uncertainty ?? 0) ** 2 / variance : 0 })),
    combined, degrees_of_freedom: degrees, coverage_factor: factor, expanded, cmc_applied: capability > expanded, decimals, uncertainty, reported_error: error, tolerance,
    conformity: reported > 0 ? conformity(configuration.decision_rule ?? 'none', error, uncertainty, tolerance) : null,
    issues: [...new Set(issues)],
  }
}

export function evaluateRun(procedure, instrument, run, standards) {
  const configuration = { ...procedure.configuration, conversion_factor: toNumber(run?.conversion_factor) ?? procedure.configuration?.conversion_factor }
  const checks = evaluateChecks(run?.checks)
  const measured = (run?.points ?? []).map(point => measure(procedure.model ?? 'indication', configuration, point, standards))
  const points = measured.map(point => {
    const pair = direction => measured.filter(other => other.nominal === point.nominal && other.direction === direction && other.error !== null).at(-1)?.error
    const [up, down] = [pair('up'), pair('down')]
    return judge(configuration, instrument, checks, point, up === undefined || down === undefined ? null : Math.abs(up - down))
  })
  const order = ['fail', 'conditional_fail', 'conditional_pass', 'pass']
  const judged = points.map(point => point.conformity).filter(Boolean).map(value => order.indexOf(value))
  return { points, checks, conformity: judged.length ? order[Math.min(...judged)] : null }
}
