import { deviation, toNumber } from './calibration.mjs'

/**
 * What the readings of a validation study show, while the person types.
 * `App\Support\MethodValidationCalculation` makes the same calculation and is the one that
 * counts; `tests/Frontend/method-validation-cases.json` holds the cases both must solve.
 */
export const judged = ['selectivity', 'robustness', 'other']
const mean = values => values.reduce((sum, value) => sum + value, 0) / values.length
const few = (values, issue = 'few_readings') => [{ count: values.length }, null, issue]

const solve = {
  repeatability({ values }) {
    if (values.length < 2) return few(values)
    const [centre, spread] = [mean(values), deviation(values)]
    return [{ count: values.length, mean: centre, deviation: spread, limit: 2.8 * spread, degrees: values.length - 1 }, centre === 0 ? null : (spread / Math.abs(centre)) * 100, centre === 0 ? 'zero_mean' : null]
  },
  intermediate_precision({ rows, values }) {
    const total = values.length
    if (rows.length < 2 || total <= rows.length) return [{ count: total, groups: rows.length }, null, 'few_groups']
    const centre = mean(values)
    let within = 0
    let between = 0
    let squares = 0
    for (const row of rows) {
      const own = mean(row)
      within += row.reduce((sum, value) => sum + (value - own) ** 2, 0)
      between += row.length * (own - centre) ** 2
      squares += row.length ** 2
    }
    const repeatability = within / (total - rows.length)
    const size = (total - squares / total) / (rows.length - 1)
    const spread = Math.max(0, (between / (rows.length - 1) - repeatability) / size)
    const combined = Math.sqrt(repeatability + spread)
    return [{ count: total, groups: rows.length, mean: centre, repeatability: Math.sqrt(repeatability), between: Math.sqrt(spread), deviation: combined, degrees: total - 1 }, centre === 0 ? null : (combined / Math.abs(centre)) * 100, centre === 0 ? 'zero_mean' : null]
  },
  trueness({ values, study }) {
    const reference = toNumber(study.reference_value)
    if (!reference) return few(values, 'no_reference')
    if (values.length < 2) return few(values)
    const centre = mean(values)
    const bias = centre - reference
    const uncertainty = Math.sqrt(deviation(values) ** 2 / values.length + (toNumber(study.reference_uncertainty) ?? 0) ** 2)
    return [{ count: values.length, mean: centre, bias, relative_bias: (bias / Math.abs(reference)) * 100, uncertainty, significant: Math.abs(bias) > 2 * uncertainty ? 1 : 0 }, (centre / reference) * 100, null]
  },
  linearity({ rows }) {
    const pairs = rows.filter(row => row.length >= 2)
    const levels = new Set(pairs.map(([x]) => x)).size
    if (pairs.length < 3 || levels < 3) return few(pairs, 'few_levels')
    const [centre, height] = [mean(pairs.map(([x]) => x)), mean(pairs.map(([, y]) => y))]
    const sum = part => pairs.reduce((all, [x, y]) => all + part(x - centre, y - height), 0)
    const syy = sum((x, y) => y * y)
    if (syy === 0) return few(pairs, 'few_levels')
    const slope = sum((x, y) => x * y) / sum(x => x * x)
    const intercept = height - slope * centre
    let left = 0
    let worst = null
    for (const [x, y] of pairs) {
      const expected = intercept + slope * x
      left += (y - expected) ** 2
      // At the blank the expected value is close to zero, and a share of it means nothing.
      if (x !== 0 && expected !== 0) worst = Math.max(worst ?? 0, Math.abs((y - expected) / expected) * 100)
    }
    return [{ count: pairs.length, levels, slope, intercept, residual: Math.sqrt(left / (pairs.length - 2)), worst }, 1 - left / syy, null]
  },
  detection_limit({ values }) {
    if (values.length < 2) return few(values)
    const spread = deviation(values)
    return [{ count: values.length, mean: mean(values), deviation: spread, detection: 3 * spread }, 10 * spread, null]
  },
}

export function evaluateStudy(study) {
  if (judged.includes(study.characteristic)) return { figures: {}, value: null, meets: study.judged ? study.judged === 'pass' : null, issue: study.judged ? null : 'no_judgement' }
  const rows = (study.readings ?? []).filter(row => row.length)
  const [figures, value, issue] = solve[study.characteristic]({ rows, values: rows.flat(), study })
  const [low, high] = [toNumber(study.limit_min), toNumber(study.limit_max)]
  const limited = low !== null || high !== null
  return { figures, value, issue: issue ?? (limited ? null : 'no_limit'), meets: value === null || !limited ? null : (low === null || value >= low) && (high === null || value <= high) }
}

/**
 * Readings as pasted from a worksheet: one line per series, values apart by a space, a tab
 * or a semicolon, and a decimal comma or point. What is not a number is returned apart.
 */
export function parseReadings(text) {
  const wrong = []
  const rows = String(text ?? '').split(/\r?\n/).map(line => line.split(/[\s;]+/).map(part => part.replace(/,$/, '')).filter(Boolean).flatMap((part) => {
    const value = /^[-+−]?\d+(?:[.,]\d+)?(?:e[-+]?\d+)?$/i.test(part) ? Number(part.replace('−', '-').replace(',', '.')) : NaN
    if (Number.isFinite(value)) return [value]
    wrong.push(part)
    return []
  })).filter(row => row.length)
  return { rows, wrong }
}
export const writeReadings = rows => (rows ?? []).map(row => row.map(value => String(value).replace('.', ',')).join(' ')).join('\n')

/** What to write, and what the limits are set on, for each characteristic. */
export const guides = {
  repeatability: { readings: 'Leituras da mesma amostra, no mesmo dia', measure: 'Desvio-padrão relativo', unit: '%', limits: ['max'] },
  intermediate_precision: { readings: 'Uma linha por dia, operador ou lote', measure: 'Desvio-padrão relativo', unit: '%', limits: ['max'] },
  trueness: { readings: 'Leituras do material de referência ou da amostra fortificada', measure: 'Recuperação', unit: '%', limits: ['min', 'max'] },
  linearity: { readings: 'Uma linha por ponto: concentração e resposta', measure: 'r²', unit: '', limits: ['min'] },
  detection_limit: { readings: 'Leituras de brancos ou de amostras perto do limite', measure: 'Limite de quantificação', unit: null, limits: ['max'] },
}
export const issueWords = {
  few_readings: 'Faltam leituras: são precisas pelo menos duas.',
  few_groups: 'São precisas pelo menos duas séries, e repetições em alguma.',
  few_levels: 'São precisos pelo menos três níveis diferentes.',
  no_reference: 'Indique o valor de referência.',
  zero_mean: 'A média é zero, por isso não há desvio relativo.',
  no_limit: 'Falta o critério de aceitação.',
  no_judgement: 'Falta a conclusão.',
}

// What was written is shown as it was written; what was worked out is rounded.
export const exact = value => (value === null || value === undefined || value === '' ? '—' : String(value).replace('.', ','))
const figure = value => (value === null || value === undefined ? '—' : exact(Math.abs(value) >= 1e5 ? Math.round(value) : Number(Number(value).toPrecision(5))))
export function showValue(study, result, unit = '') {
  if (result.value === null) return '—'
  if (study.characteristic === 'linearity') return result.value.toFixed(5).replace('.', ',')
  const own = guides[study.characteristic].unit ?? unit
  return `${figure(result.value)}${own ? ` ${own}` : ''}`
}
export function showLimits(study, unit = '') {
  const guide = guides[study.characteristic]
  if (!guide) return ''
  const own = guide.unit ?? unit
  const [low, high] = [toNumber(study.limit_min), toNumber(study.limit_max)]
  const text = low !== null && high !== null ? `${exact(low)} a ${exact(high)}` : low !== null ? `≥ ${exact(low)}` : high !== null ? `≤ ${exact(high)}` : ''
  return text && own ? `${text} ${own}` : text
}
/** The figures behind the value, as label and text. */
export function details(study, result, unit = '') {
  const f = result.figures
  if (result.value === null) return []
  const u = value => `${figure(value)}${unit ? ` ${unit}` : ''}`
  return {
    repeatability: () => [['Média', u(f.mean)], ['Desvio-padrão', u(f.deviation)], ['Limite de repetibilidade', u(f.limit)], ['Leituras', f.count]],
    intermediate_precision: () => [['Média', u(f.mean)], ['Dentro da série', u(f.repeatability)], ['Entre séries', u(f.between)], ['Precisão intermédia', u(f.deviation)], ['Séries', f.groups], ['Leituras', f.count]],
    trueness: () => [['Média', u(f.mean)], ['Referência', `${exact(toNumber(study.reference_value))}${unit ? ` ${unit}` : ''}`], ['Desvio', `${figure(f.relative_bias)} %`], ['Desvio significativo', f.significant ? 'Sim' : 'Não'], ['Leituras', f.count]],
    linearity: () => [['Declive', figure(f.slope)], ['Ordenada na origem', figure(f.intercept)], ['Desvio dos resíduos', figure(f.residual)], ['Maior resíduo', f.worst === null ? '—' : `${figure(f.worst)} %`], ['Níveis', f.levels], ['Pontos', f.count]],
    detection_limit: () => [['Limite de detecção', u(f.detection)], ['Média', u(f.mean)], ['Desvio-padrão', u(f.deviation)], ['Leituras', f.count]],
  }[study.characteristic]()
}
