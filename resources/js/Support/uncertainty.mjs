import { coverageFactor, deviation, roundTo, toNumber, uncertaintyDecimals } from './calibration.mjs'

/**
 * The combined uncertainty of a budget while the person types.
 * `App\Support\UncertaintyBudgetCalculation` makes the same calculation and is the one that
 * counts; `tests/Frontend/uncertainty-budget-cases.json` holds the cases both must solve.
 */
const divisors = { standard: 1, normal: 2, rectangular: Math.sqrt(3), triangular: Math.sqrt(6), ushaped: Math.SQRT2 }

function standardOf(source) {
  const value = toNumber(source.value)
  const factor = toNumber(source.coverage_factor)
  const divisor = source.distribution === 'normal' && factor > 0 ? factor : (divisors[source.distribution] ?? 1)
  const degrees = toNumber(source.degrees_of_freedom)
  return {
    id: source.id ?? null,
    standard: value === null ? null : (Math.abs(value) / divisor) * Math.abs(toNumber(source.sensitivity) ?? 1),
    relative: Boolean(source.is_relative),
    degrees: degrees > 0 ? degrees : null,
  }
}

export function evaluateBudget(budget, sources) {
  const level = Math.abs(toNumber(budget.level) ?? 0)
  const figures = sources.map(standardOf)
  const valued = figures.filter(figure => figure.standard !== null)
  const percent = level === 0 && valued.length > 0 && valued.every(figure => figure.relative)

  let square = 0
  let spread = 0
  for (const figure of figures) {
    figure.contribution = figure.standard
    if (figure.standard !== null && figure.relative && !percent) figure.contribution = level === 0 ? null : (figure.standard / 100) * level
    figure.issue = figure.standard === null ? 'no_value' : figure.contribution === null ? 'needs_level' : null
    square += (figure.contribution ?? 0) ** 2
    if (figure.contribution !== null && figure.degrees !== null) spread += figure.contribution ** 4 / figure.degrees
  }

  const known = figures.some(figure => figure.contribution !== null)
  const combined = known ? Math.sqrt(square) : null
  const degrees = known && spread > 0 ? square ** 2 / spread : null
  const factor = known ? coverageFactor(degrees) : null
  const expanded = known ? factor * combined : null
  const absolute = percent ? null : expanded
  const relative = percent ? expanded : expanded !== null && level > 0 ? (expanded / level) * 100 : null
  const reported = budget.expression === 'relative' ? relative : absolute
  const target = toNumber(budget.target_uncertainty)

  return {
    basis: percent ? 'relative' : 'absolute',
    components: figures.map(({ id, standard, contribution, issue }) => ({
      id, standard, contribution, issue, share: contribution === null || square <= 0 ? null : contribution ** 2 / square,
    })),
    combined,
    degrees_of_freedom: degrees,
    coverage_factor: factor,
    absolute,
    relative,
    reported,
    // Judged on the figure the laboratory writes down, not on digits nobody sees.
    meets_target: reported === null || target === null ? null : roundTo(reported, uncertaintyDecimals(reported)) <= target * (1 + 1e-9),
    missing: figures.filter(figure => figure.issue !== null).length,
  }
}

/** Two significant digits, with a decimal comma: the way an uncertainty is written. */
export function figure(value) {
  if (value === null || value === undefined) return null
  if (value === 0) return '0'
  const decimals = uncertaintyDecimals(Math.abs(value))
  const rounded = decimals < 0 ? Math.round(value * 10 ** decimals) / 10 ** decimals : value
  return rounded.toLocaleString('pt-PT', { minimumFractionDigits: Math.max(0, decimals), maximumFractionDigits: Math.max(0, decimals), useGrouping: false })
}

/** A value as it was entered, without the zeros the database adds. */
export function plain(value) {
  return value === null || value === undefined ? '' : String(Number(value)).replace('.', ',')
}

/** "± 0,12 mg/L (k = 2,0)" or "± 4,1 % (k = 2,0)", the way the budget reports it. */
export function statement(result, unit, expression) {
  const value = expression === 'relative' ? result?.relative : result?.absolute
  if (value === null || value === undefined) return null
  return `± ${figure(value)} ${expression === 'relative' ? '%' : unit ?? ''}`.trim()
}

/**
 * Standard deviation of repeated readings written one after the other, and of their mean.
 * A list may use commas for decimals as long as the readings are apart by spaces, lines or semicolons.
 */
export function replicates(text, averaged = 1) {
  const values = String(text ?? '').split(/[\s;]+/).map(toNumber).filter(value => value !== null)
  if (values.length < 2) return null
  const spread = deviation(values)
  const readings = Math.max(1, Math.round(toNumber(averaged) ?? 1))
  return { values, count: values.length, mean: values.reduce((total, value) => total + value, 0) / values.length, deviation: spread, standard: spread / Math.sqrt(readings), degrees: values.length - 1 }
}

/** The uncertainty an approved budget gives to one result, or why it gives none. */
export function uncertaintyFor(approved, value) {
  const result = toNumber(value)
  if (!approved || result === null) return null
  const [low, high] = [toNumber(approved.range_min), toNumber(approved.range_max)]
  if ((low !== null && result < low) || (high !== null && result > high)) return { value: null, outside: true }
  const uncertainty = approved.expression === 'relative' ? (Math.abs(result) * approved.relative) / 100 : approved.absolute
  return uncertainty === null || uncertainty === undefined ? null : { value: uncertainty, outside: false }
}

/**
 * What the approved budgets say about one result, ready to be written down. A budget in
 * another unit says nothing; when the report states its own k, the value follows that k.
 */
export function offersFor(budgets, { parameterId, value, unit, coverageFactor: stated }) {
  const same = text => String(text ?? '').toLowerCase().replaceAll('μ', 'µ').replace(/\s+/g, '')
  return budgets.filter(budget => budget.parameter_id === parameterId && (!unit || !budget.approved_result.unit || same(unit) === same(budget.approved_result.unit))).map(budget => {
    const found = uncertaintyFor(budget.approved_result, value)
    if (!found) return null
    const factor = toNumber(stated) ?? budget.approved_result.coverage_factor
    const amount = found.value === null ? null : (found.value / budget.approved_result.coverage_factor) * factor
    return { ...budget, outside: found.outside, factor, value: amount === null ? null : roundTo(amount, uncertaintyDecimals(amount)) }
  }).filter(Boolean)
}

/** Sources of a budget from the one that weighs most; the smallest are told apart from what matters. */
export function byWeight(shares) {
  return [...shares].sort((a, b) => b.share - a.share)
}
