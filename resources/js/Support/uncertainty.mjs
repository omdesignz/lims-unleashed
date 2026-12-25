import { readingNumber } from './resultLimits.js'
import { coverageFactor, roundTo, toNumber, uncertaintyDecimals } from './calibration.mjs'

/**
 * The combined uncertainty of a budget while the person types.
 * `App\Support\UncertaintyBudgetCalculation` makes the same calculation and is the one that
 * counts; `tests/Frontend/uncertainty-budget-cases.json` holds the cases both must solve.
 */
const divisors = { standard: 1, normal: 2, rectangular: Math.sqrt(3), triangular: Math.sqrt(6), ushaped: Math.SQRT2 }

function standardOf(source, unit) {
  const value = toNumber(source.value)
  const factor = toNumber(source.coverage_factor)
  const divisor = source.distribution === 'normal' && factor > 0 ? factor : (divisors[source.distribution] ?? 1)
  const degrees = toNumber(source.degrees_of_freedom)
  const input = value === null ? null : Math.abs(value) / divisor
  const unitChanged = !source.is_relative && ((source.output_unit && !sameUnit(source.output_unit, unit))
    || (source.input_unit && !sameUnit(source.input_unit, unit) && toNumber(source.sensitivity) === null))
  const coefficient = toNumber(source.sensitivity) ?? 1
  return {
    id: source.id ?? null, input_standard: input, divisor, coefficient,
    unitChanged, standard: unitChanged || input === null ? null : input * Math.abs(coefficient),
    relative: Boolean(source.is_relative),
    degrees: degrees > 0 ? degrees : null,
  }
}

export function evaluateBudget(budget, sources) {
  const level = Math.abs(toNumber(budget.level) ?? 0)
  const figures = sources.map(source => standardOf(source, budget.unit))
  const valued = figures.filter(figure => figure.standard !== null)
  const percent = level === 0 && valued.length > 0 && valued.every(figure => figure.relative)

  let square = 0
  let spread = 0
  for (const figure of figures) {
    figure.contribution = figure.standard
    if (figure.standard !== null && figure.relative && !percent) figure.contribution = level === 0 ? null : (figure.standard / 100) * level
    figure.issue = figure.unitChanged ? 'unit_changed' : figure.standard === null ? 'no_value' : figure.contribution === null ? 'needs_level' : null
    square += (figure.contribution ?? 0) ** 2
    if (figure.contribution !== null && figure.degrees !== null) spread += figure.contribution ** 4 / figure.degrees
  }

  const known = figures.some(figure => figure.contribution !== null)
  const combined = known ? Math.sqrt(square) : null
  const degrees = known && spread > 0 ? square ** 2 / spread : null
  const automatic = known ? coverageFactor(degrees) : null
  const factor = known ? (toNumber(budget.fixed_factor) ?? automatic) : null
  const expanded = known ? factor * combined : null
  const absolute = percent ? null : expanded
  const relative = percent ? expanded : expanded !== null && level > 0 ? (expanded / level) * 100 : null
  const reported = budget.expression === 'relative' ? relative : absolute
  const target = toNumber(budget.target_uncertainty)

  return {
    basis: percent ? 'relative' : 'absolute',
    components: figures.map(({ id, input_standard, divisor, coefficient, standard, contribution, issue }) => ({
      id, input_standard, divisor, coefficient, standard, contribution, issue, share: contribution === null || square <= 0 ? null : contribution ** 2 / square,
    })),
    combined,
    degrees_of_freedom: degrees,
    coverage_factor: factor, automatic_factor: automatic,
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
  const number = toNumber(value)
  if (number === null) return null
  if (number === 0) return '0'
  const decimals = uncertaintyDecimals(Math.abs(number))
  const rounded = roundTo(Number(number.toPrecision(14)), decimals)
  if (decimals > 20 || Math.abs(rounded) >= 1e21) return rounded.toExponential(1).replace('.', ',')
  return rounded.toFixed(Math.max(0, decimals)).replace('.', ',')
}

/** A value as it was entered, without the zeros the database adds. */
export function plain(value) {
  const number = toNumber(value)
  if (number === null) return ''
  const [base, exponent] = Math.abs(number).toString().split('e')
  if (!exponent) return String(number).replace('.', ',')
  const digits = base.replace('.', '')
  const point = Number(exponent) + 1
  const expanded = point <= 0 ? '0,' + '0'.repeat(-point) + digits
    : point >= digits.length ? digits.padEnd(point, '0') : digits.slice(0, point) + ',' + digits.slice(point)
  return (number < 0 ? '-' : '') + expanded
}

/** Expanded uncertainty in the chosen expression. */
export function statement(result, unit, expression) {
  const value = expression === 'relative' ? result?.relative : result?.absolute
  if (value === null || value === undefined) return null
  return `± ${figure(value)} ${expression === 'relative' ? '%' : unit ?? ''}`.trim()
}

/**
 * Standard deviation of repeated readings written one after the other, and of their mean.
 * A list may use commas for decimals as long as the readings are apart by spaces, lines or semicolons.
 */
export function readingSeries(text, averaged = 1) {
  const tokens = String(text ?? '').trim().split(/[\s;]+/).filter(Boolean)
  if (tokens.length < 2 || tokens.length > 200) return { error: 'Indique entre 2 e 200 leituras.' }
  const values = tokens.map(readingNumber)
  const invalid = values.findIndex(value => !Number.isFinite(value) || Math.abs(value) > 1e9)
  if (invalid >= 0) return { error: 'Confira a leitura ' + (invalid + 1) + ' (' + tokens[invalid].slice(0, 35) + ').' }
  const readings = toNumber(averaged)
  if (!Number.isInteger(readings) || readings < 1 || readings > 200) return { error: 'Use de 1 a 200 leituras por resultado.' }
  const offsets = values.map(value => value - values[0])
  const centre = offsets.reduce((total, value) => total + value, 0) / values.length
  const spread = Math.sqrt(offsets.reduce((sum, value) => sum + (value - centre) ** 2, 0) / (values.length - 1))
  const standard = spread / Math.sqrt(readings)
  if (standard > 1e9 || (standard > 0 && roundTo(standard, 12) === 0)) return { error: 'Confira a escala das leituras.' }
  return { values, count: values.length, mean: values[0] + centre, deviation: spread, standard, degrees: values.length - 1 }
}

export function replicates(text, averaged = 1) {
  const found = readingSeries(text, averaged)
  return found.error ? null : found
}

/** The uncertainty an approved budget gives to one result, or why it gives none. */
export function uncertaintyFor(approved, value) {
  const result = readingNumber(value)
  if (!approved || result === null) return null
  const [low, high] = [toNumber(approved.range_min), toNumber(approved.range_max)]
  if ((low !== null && result < low) || (high !== null && result > high)) return { value: null, outside: true }
  if (!['relative', 'absolute'].includes(approved.expression)) return null
  const expanded = toNumber(approved[approved.expression])
  if (!(expanded > 0) || (approved.expression === 'relative' && result === 0)) return null
  return { value: approved.expression === 'relative' ? Math.abs(result) * expanded / 100 : expanded, outside: false }
}

export function sameUnit(a, b) {
  const normalize = unit => String(unit ?? '').trim().replaceAll('μ', 'µ')
  return Boolean(normalize(a)) && normalize(a) === normalize(b)
}

const normalize = text => String(text ?? '').trim().replace(/\s+/g, ' ').toLowerCase()
const matches = (scope, options) => !normalize(scope) || options.map(normalize).includes(normalize(scope))

/** Keep a matching study or chart identifier when completing the scope from a profile. */
export function profileScope({ methods, matrices, unit }, current) {
  const values = unit ? { unit } : {}
  const method = methods.join(' / ')
  if (method && (!normalize(current.method) || !matches(current.method, [...methods, method]))) {
    values.method = method.length <= 200 ? method : methods[0]
  }
  if (matrices.length === 1) {
    const { code, description } = matrices[0]
    if (!normalize(current.matrix) || !matches(current.matrix, [code, description])) values.matrix = code || description || ''
  }
  return values
}

/** Match the exact issued scope and express U at the profile factor, when the profile specifies one. */
export function offersFor(budgets, { parameterId, value, unit, coverageFactor: stated, methods = [], matrix = {} }) {
  const labels = [...new Set(methods.filter(label => normalize(label)))]
  return budgets.flatMap(budget => {
    const approved = budget.approved_result
    if (Number(budget.parameter_id) !== Number(parameterId) || !parameterId || !sameUnit(unit, approved?.unit)
        || !matches(budget.method, [...labels, labels.join(' / ')]) || !matches(budget.matrix, [matrix?.code, matrix?.description])) return []
    const found = uncertaintyFor(approved, value)
    const factor = toNumber(stated) ?? toNumber(approved.coverage_factor)
    if (!found || !(factor >= 1) || !(toNumber(approved.coverage_factor) >= 1)) return []
    const amount = found.outside ? null : found.value / approved.coverage_factor * factor
    if (amount !== null && (!(amount >= 1e-99) || amount > 1e99)) return []
    return [{ ...budget, outside: found.outside, factor, value: amount === null ? null : roundTo(Number(amount.toPrecision(14)), uncertaintyDecimals(amount)) }]
  })
}

export function profileFactor(result) {
  return Object.hasOwn(result, 'profile_factor') ? result.profile_factor : result.uncertainty_coverage_factor ?? null
}

export function resultOffers(budgets, result, value) {
  return offersFor(budgets, {
    parameterId: result.parameter_id?.value ?? result.parameter_id, value, coverageFactor: profileFactor(result),
    unit: result.unit_label || result.unit_id?.label || result.unit_id?.code,
    methods: ['standard', 'protocol', 'nwp'].map(name => result[name + '_label'] || result[name + '_id']?.label),
    matrix: result.uncertainty_matrix,
  })
}

/** Only an explicit selection establishes provenance. A matching manual number is still manual. */
export function uncertaintyFields(row = {}) {
  return {
    uncertainty_value: row.uncertainty_value ?? null,
    uncertainty_budget_id: row.uncertainty_budget_id ?? null,
    uncertainty_revision: row.uncertainty_revision ?? null,
    uncertainty_manual_reason: row.uncertainty_manual_reason ?? null,
    uncertainty_coverage_factor: row.uncertainty_coverage_factor ?? null,
    uncertainty_label: row.uncertainty_label ?? budgetLabel(row.uncertainty_snapshot),
    profile_factor: profileFactor(row),
  }
}

export function budgetLabel(offer) {
  return offer?.reference ? offer.reference + (offer.version ? ' · v' + offer.version : '') : null
}

export function chooseUncertainty(row, offer) {
  if (!offer?.id || !offer.revision || !(offer.value > 0) || offer.outside) return null
  return {
    uncertainty_value: figure(offer.value).replace(',', '.'),
    uncertainty_budget_id: offer.id, uncertainty_revision: offer.revision, uncertainty_label: budgetLabel(offer),
    uncertainty_coverage_factor: offer.factor, profile_factor: profileFactor(row), uncertainty_manual_reason: null,
  }
}

export function manualUncertainty(row) {
  return uncertaintyFields({ uncertainty_coverage_factor: profileFactor(row) })
}

export function replacementIssue(result, fields) {
  if (!result?.uncertainty_snapshot || fields?.uncertainty_budget_id) return ''
  const amount = readingNumber(fields?.uncertainty_value)
  if (amount === null || amount < 0) return 'Indique uma incerteza manual não negativa.'
  if (Array.from(String(fields?.uncertainty_manual_reason ?? '').trim()).length < 5) return 'Justifique a substituição com pelo menos 5 caracteres.'
  return ''
}

export function budgetState(budget) {
  if (budget.status === 'submitted') return { key: 'submitted', label: 'Em revisão', tone: 'run', next: 'Rever a submissão' }
  if (budget.status === 'returned') return { key: 'returned', label: 'Devolvido', tone: 'wait', next: 'Corrigir e submeter' }
  if (budget.approved_result && !budget.released) return { key: 'suspended', label: 'Suspenso', tone: 'bad', next: 'Rever a suspensão' }
  if (budget.status === 'approved') return { key: 'approved', label: 'Aprovado', tone: 'ok', next: budget.review_state === 'soon' ? 'Renovar a aprovação' : 'Consultar a decisão' }
  if (budget.problems?.length) return { key: 'draft', label: 'Em preparação', tone: 'neutral', next: budget.problems[0] }
  return { key: 'ready', label: 'Para submeter', tone: 'run', next: 'Submeter para revisão' }
}

/** Sources of a budget from the one that weighs most; the smallest are told apart from what matters. */
export function byWeight(shares) {
  return [...shares].sort((a, b) => b.share - a.share)
}

/** Match the controlled budget PDF for every contribution, including the largest. */
export function varianceShare(share) {
  return share == null ? '' : (share * 100).toLocaleString('pt-PT', { minimumFractionDigits: 1, maximumFractionDigits: 1 }) + ' %'
}
