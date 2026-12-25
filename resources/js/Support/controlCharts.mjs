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
  const source = String(text ?? '').trim()
  const grouped = /^[+-]?\d{1,3}(?:[ \u00a0\u202f]\d{3})+(?:[,.]\d+)?$/.test(source)
  const value = (grouped ? source.replace(/[ \u00a0\u202f]/g, '') : source).replace(',', '.')
  return /^[+-]?(?:\d+(?:\.\d*)?|\.\d+)(?:[eE][+-]?\d+)?$/.test(value) && Number.isFinite(Number(value)) ? Number(value) : null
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
export function limitWindow(points, since = '', lastPoints = null) {
  const included = points.filter(point => !point.excluded)
  if (lastPoints) return included.slice(-lastPoints)
  return since ? included.filter(point => point.measured_at_iso >= since) : included
}

export function limitImpact(points, proposed) {
  const evaluated = judge(points, proposed)
  const open = points.filter(point => point.needs_action).length
  const newSignals = []
  let out = 0
  evaluated.forEach(({ state }, index) => {
    if (state !== 'out_of_control') return
    out++
    const point = points[index]
    if (!point.needs_action && !point.corrective_action) newSignals.push(point.sequence)
  })
  return { out, open, newSignals, pending: open + newSignals.length }
}

export function judgeNext(points, limits, value) {
  return value === null ? null : judge([...points, { value, excluded: false }], limits).at(-1)
}

/** A date-only entry sorts after earlier readings at midnight and before readings later that day. */
export function judgeReading(points, limits, value, date, total = points.length) {
  if (value === null || !date) return null
  const at = date + ' 00:00:00'
  const included = points.filter(point => !point.excluded)
  const earlier = included.filter(point => (point.measured_at_time ?? point.measured_at_iso ?? '') <= at)
  const backdated = earlier.length < included.length
  const needed = Math.max(...Object.values(ruleSpans)) - 1
  if (limits && backdated && total > points.length && earlier.length < needed) {
    return { backdated, state: null, rules: [], incomplete: true }
  }
  return { ...judgeNext(earlier.slice(-needed), limits, value), backdated, incomplete: false }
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

/** The editable review, separate from the recorded measurement and signal. */
export function pointReviewFields(point) {
  return {
    revision: point.revision,
    excluded: point.excluded,
    exclusion_reason: point.exclusion_reason ?? '',
    corrective_action: point.corrective_action ?? '',
    reason: '',
  }
}

/** Reuse the draft where its starting fields still match. Never undo somebody else's review. */
export function refreshPointReview(initial, draft, current) {
  const values = pointReviewFields(current)
  const conflicts = []
  if (initial.corrective_action === values.corrective_action) {
    values.corrective_action = draft.corrective_action
  } else if (draft.corrective_action !== initial.corrective_action && draft.corrective_action !== values.corrective_action) {
    conflicts.push(draft.corrective_action || 'Retirar a acção')
  }

  if (initial.excluded === values.excluded && initial.exclusion_reason === values.exclusion_reason) {
    values.excluded = draft.excluded
    values.exclusion_reason = draft.exclusion_reason
  } else if ((draft.excluded !== initial.excluded || draft.exclusion_reason !== initial.exclusion_reason)
    && (draft.excluded !== values.excluded || (draft.excluded && draft.exclusion_reason !== values.exclusion_reason))) {
    conflicts.push(draft.excluded ? draft.exclusion_reason || 'Excluir o ponto' : 'Repor o ponto')
  }

  if (conflicts.length && draft.reason) conflicts.push(draft.reason)
  if (!conflicts.length) values.reason = draft.reason
  return { values, conflicts }
}

/** Preserve the original order of a signal, even if later readings were entered with earlier dates. */
export function signalReadings(points, point) {
  const snapshot = point.first_signal
  const rules = snapshot?.rules || point.rules
  if (!rules?.length) return []
  const span = Math.max(...rules.map(rule => ruleSpans[rule] || 1))
  if (span < 2) return []
  if (snapshot?.window?.length) {
    const byId = new Map(points.map(item => [item.id, item]))
    const sequences = snapshot.window_sequences?.slice(-span)
    return snapshot.window.slice(-span).map((id, index) => ({
      id, sequence: sequences?.[index] ?? null, reading: byId.get(id),
    }))
  }
  return pointsBehind(points, points.findIndex(item => item.id === point.id), rules)
    .map(index => ({ id: points[index].id, sequence: points[index].sequence, reading: points[index] }))
}

/** What a chart on the wall needs from somebody, the most pressing first. */
export function attention(chart, today) {
  if (chart.open_actions > 0) return 'action'
  if (chart.source_issues > 0) return 'source'
  if (chart.control_due_at && chart.control_due_at < today) return 'late'
  if (!chart.has_limits) return 'unset'
  if (chart.state === 'warning') return 'warning'
  return 'steady'
}

export function matchesNeed(chart, need, today) {
  if (!need) return true
  if (need === 'source') return chart.source_issues > 0
  if (need === 'late') return Boolean(chart.control_due_at && chart.control_due_at < today)
  if (need === 'unset') return !chart.has_limits
  if (need === 'warning') return chart.state === 'warning'
  return attention(chart, today) === need
}

export function awaitingActions(charts) {
  return charts.flatMap(chart => (chart.awaiting_action ?? []).map(point => ({ chart, point })))
    .sort((a, b) => a.point.measured_at_time.localeCompare(b.point.measured_at_time) || a.point.id - b.point.id)
}

const urgency = ['action', 'source', 'late', 'warning', 'unset', 'steady']
export const byUrgency = today => (a, b) => urgency.indexOf(attention(a, today)) - urgency.indexOf(attention(b, today)) || a.name.localeCompare(b.name, 'pt')
