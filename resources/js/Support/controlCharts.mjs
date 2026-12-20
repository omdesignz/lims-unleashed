/**
 * Control charts on the screen: what a value would mean before it is recorded.
 * The limits and the four rules are those of `App\Support\ControlChartEvaluation`;
 * both are tested against the same cases.
 */

export const states = {
  in_control: { label: 'Sob controlo', tone: 'ok' },
  warning: { label: 'Aviso', tone: 'wait' },
  out_of_control: { label: 'Fora de controlo', tone: 'bad' },
  excluded: { label: 'Excluído', tone: 'neutral' },
  not_evaluated: { label: 'Sem limites', tone: 'neutral' },
}

const rangeWarning = 2.512
const rangeAction = 3.267
/** How many points, counting back from the last, each rule looks at. */
export const ruleSpans = { action: 1, two_of_three: 3, trend: 7, shift: 11 }

export function parseFigure(text) {
  const value = String(text ?? '').replace(/[\s\u00a0\u202f]/g, '').replace(',', '.')
  return value !== '' && Number.isFinite(Number(value)) ? Number(value) : null
}

/** Decimals the recorded values were written with, so a column of them lines up. */
export const decimalsOf = points => Math.min(6, Math.max(0, ...points.map(point => String(Number(point.value)).split('.')[1]?.length ?? 0)))

/** A measurement in Portuguese notation, with the decimals its size needs or the ones asked for. */
export function figure(value, signed = false, decimals = null) {
  if (value === null || value === undefined || value === '' || !Number.isFinite(Number(value))) return '—'
  const magnitude = Math.abs(Number(value))
  const digits = magnitude >= 1000 ? 1 : magnitude >= 100 ? 2 : magnitude >= 1 ? 3 : magnitude >= 0.01 || magnitude === 0 ? 4 : 6
  return new Intl.NumberFormat('pt-PT', { minimumFractionDigits: decimals ?? 0, maximumFractionDigits: decimals ?? digits, signDisplay: signed ? 'exceptZero' : 'auto' }).format(Number(value))
}

export const percent = (value, signed = false) => (value === null || value === undefined
  ? '—'
  : `${new Intl.NumberFormat('pt-PT', { maximumFractionDigits: Math.abs(value) < 10 ? 1 : 0, signDisplay: signed ? 'exceptZero' : 'auto' }).format(value)} %`)

export function limitsOf(isRange, centre, deviation) {
  if (centre === null || centre === undefined || !Number.isFinite(Number(centre))) return null
  if (isRange) {
    return centre > 0
      ? { centre, upper_warning: rangeWarning * centre, upper_action: rangeAction * centre, lower_warning: null, lower_action: null }
      : null
  }
  if (!(deviation > 0)) return null
  return {
    centre, upper_warning: centre + 2 * deviation, upper_action: centre + 3 * deviation, lower_warning: centre - 2 * deviation, lower_action: centre - 3 * deviation,
  }
}

/** Limits these values would give, or null when they cannot give any. */
export function proposedLimits(isRange, values, minimum = 10) {
  if (values.length < minimum) return null
  const centre = values.reduce((sum, value) => sum + value, 0) / values.length
  const deviation = Math.sqrt(values.reduce((sum, value) => sum + (value - centre) ** 2, 0) / (values.length - 1))
  const limits = limitsOf(isRange, centre, isRange ? null : deviation)
  return limits && { centre, deviation: isRange ? null : deviation, limits }
}

function zoneOf(value, limits) {
  if (value > limits.upper_action) return 'upper_action'
  if (value > limits.upper_warning) return 'upper_warning'
  if (limits.lower_action !== null && value < limits.lower_action) return 'lower_action'
  if (limits.lower_warning !== null && value < limits.lower_warning) return 'lower_warning'
  return null
}

function brokenRules(history) {
  const current = history.at(-1)
  const rules = []
  if (current.zone?.endsWith('action')) rules.push('action')
  if (current.zone) {
    const side = current.zone.slice(0, 5)
    if (history.slice(-3).filter(point => point.zone?.startsWith(side)).length >= 2) rules.push('two_of_three')
  }
  const run = history.slice(-ruleSpans.trend)
  if (run.length === ruleSpans.trend) {
    const steps = run.slice(1).map((point, index) => Math.sign(point.value - run[index].value))
    if (steps[0] !== 0 && steps.every(step => step === steps[0])) rules.push('trend')
  }
  const around = history.slice(-ruleSpans.shift)
  if (current.side !== 0 && around.length >= 10 && around.filter(point => point.side === current.side).length >= 10) rules.push('shift')
  return rules
}

/** Each point's state and the rules it breaks, in order of measurement. */
export function judge(points, limits) {
  const history = []
  return points.map(point => {
    if (point.excluded) return { state: 'excluded', rules: [], zone: null }
    if (!limits) return { state: 'not_evaluated', rules: [], zone: null }
    const value = Number(point.value)
    const zone = zoneOf(value, limits)
    history.push({ value, zone, side: Math.sign(value - limits.centre) })
    const rules = brokenRules(history)
    return { state: rules.length ? 'out_of_control' : zone ? 'warning' : 'in_control', rules, zone }
  })
}

/** What a value being typed would be, after the points already on the chart. */
export function judgeNext(points, limits, value) {
  return value === null ? null : judge([...points, { value, excluded: false }], limits).at(-1)
}

/** The value of one entry: what was read, or the difference between duplicates. */
export function entryValue(entry, isRange) {
  if (!isRange) return parseFigure(entry.value)
  const [first, second] = [parseFigure(entry.replicate_a), parseFigure(entry.replicate_b)]
  return first === null || second === null ? null : Math.abs(first - second)
}

/** Distance from the centre line, in standard deviations. */
export function deviations(value, limits, isRange) {
  if (!limits || value === null || value === undefined) return null
  const deviation = isRange ? limits.centre : (limits.upper_warning - limits.centre) / 2
  return isRange ? value / deviation : (value - limits.centre) / deviation
}

export function distance(value, limits, isRange) {
  const amount = deviations(value, limits, isRange)
  if (amount === null) return null
  const text = new Intl.NumberFormat('pt-PT', { minimumFractionDigits: 1, maximumFractionDigits: 1, signDisplay: isRange ? 'auto' : 'exceptZero' }).format(amount)
  return isRange ? `${text} × R̄` : `${text} s`
}

/** The points a broken rule is about, as positions in the list, ending at `index`. */
export function pointsBehind(points, index, rules) {
  const included = points.map((point, position) => ({ point, position })).filter(({ point }) => !point.excluded)
  const end = included.findIndex(({ position }) => position === index)
  const span = Math.max(0, ...rules.map(rule => ruleSpans[rule] ?? 0))
  return end < 0 ? [] : included.slice(Math.max(0, end - span + 1), end + 1).map(({ position }) => position)
}

/** What a chart on the wall needs from somebody, the most pressing first. */
export function attention(chart, today) {
  if (chart.open_actions > 0) return 'action'
  if (chart.control_due_at && chart.control_due_at < today) return 'late'
  if (!chart.has_limits) return 'unset'
  if (chart.state === 'warning') return 'warning'
  return 'steady'
}

const urgency = ['action', 'late', 'warning', 'unset', 'steady']
export const byUrgency = today => (a, b) => urgency.indexOf(attention(a, today)) - urgency.indexOf(attention(b, today)) || a.name.localeCompare(b.name, 'pt')
