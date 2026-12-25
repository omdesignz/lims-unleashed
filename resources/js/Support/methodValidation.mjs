import { toNumber } from './calibration.mjs'

/**
 * What the readings of a validation study show, while the person types.
 * `App\Support\MethodValidationCalculation` makes the same calculation and is the one that
 * counts; `tests/Frontend/method-validation-cases.json` holds the cases both must solve.
 */
export const judged = ['selectivity', 'robustness', 'other']
// Match the server's compensated sum around an observed value, including exact repeats.
function mean(values) {
  const origin = values.some(n => n < 0) && values.some(n => n > 0) ? 0 : values[0]
  let total = 0
  let correction = 0
  for (const value of values) {
    const offset = value - origin
    const next = total + offset
    correction += Math.abs(total) >= Math.abs(offset) ? (total - next) + offset : (offset - next) + total
    total = next
  }
  return origin + (total + correction) / values.length
}
function deviation(values) {
  const centre = mean(values)
  return Math.sqrt(values.reduce((sum, value) => sum + (value - centre) ** 2, 0) / (values.length - 1))
}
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
    if (rows.some(row => row.length !== 2)) return few(rows, 'invalid_pairs')
    const pairs = rows
    const levels = new Set(pairs.map(([x]) => x)).size
    if (pairs.length < 3 || levels < 3) return few(pairs, 'few_levels')
    const [centre, height] = [mean(pairs.map(([x]) => x)), mean(pairs.map(([, y]) => y))]
    const sum = part => pairs.reduce((all, [x, y]) => all + part(x - centre, y - height), 0)
    const syy = sum((x, y) => y * y)
    if (syy === 0 || sum(x => x * x) === 0) return few(pairs, 'few_levels')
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
  if ([value, ...Object.values(figures)].some(n => n !== null && !Number.isFinite(n))) return { figures: { count: figures.count }, value: null, meets: null, issue: 'invalid_scale' }
  if (!issue && Number(study.minimum_count) > figures.count) return { figures, value, meets: null, issue: 'below_plan' }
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
/** Flag the same worksheet bounds as the request before showing a decision or a plot. */
export function readingProblem({ rows, wrong }) {
  if (wrong.length) return 'Corrija os valores não reconhecidos (' + wrong.slice(0, 3).map(token => token.slice(0, 36)).join(', ') + ').'
  if (!rows) return null
  if (rows.length > 200) return 'Foram detectadas ' + rows.length + ' linhas. O máximo é de 200 linhas por registo.'
  for (const [index, row] of rows.entries()) {
    if (row.length > 200) return 'A linha ' + (index + 1) + ' tem ' + row.length + ' valores. O máximo é de 200 por linha.'
    const column = row.findIndex(value => !Number.isFinite(value) || Math.abs(value) > 100000000000)
    if (column >= 0) return 'Linha ' + (index + 1) + ', coluna ' + (column + 1) + ' fora do intervalo permitido (−10¹¹ a 10¹¹).'
  }
  return null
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
  below_plan: 'Ainda não foi atingido o número de leituras previsto no plano.',
  invalid_pairs: 'Cada linha deve ter exactamente dois valores.',
  invalid_scale: 'Confira a escala e as unidades dos valores.',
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
  const linear = study.characteristic === 'linearity'
  const rounded = linear ? result.value.toFixed(5).replace('.', ',') : figure(result.value)
  const onBoundary = [study.limit_min, study.limit_max].map(toNumber)
    .some(limit => limit !== null && Math.sign(result.value - limit) !== Math.sign(toNumber(rounded) - limit))
  const own = guides[study.characteristic].unit ?? unit
  return [onBoundary ? exact(result.value) : rounded, own].filter(Boolean).join(' ')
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

export const stages = {
  archived: { label: 'Arquivado', tone: 'neutral', priority: 7 },
  draft: { label: 'Em planeamento', tone: 'neutral', priority: 5 },
  running: { label: 'Em execução', tone: 'run', priority: 4 },
  failed: { label: 'Não cumpre', tone: 'bad', priority: 1 },
  returned: { label: 'Devolvido', tone: 'wait', priority: 2 },
  submitted: { label: 'Para decisão', tone: 'wait', priority: 3 },
  approved: { label: 'Aprovado', tone: 'ok', priority: 6 },
  review: { label: 'Rever aprovação', tone: 'bad', priority: 0 },
}

export const phase = study => ({ draft: 0, running: 1, returned: 1, submitted: 2, approved: 3 }[study.status])
export const due = study => study.archived_at ? null : study.status === 'approved' ? study.review_due_at : study.plan_due_at
export const range = item => {
  const low = item.range_min == null ? '' : exact(item.range_min)
  const high = item.range_max == null ? '' : exact(item.range_max)
  const bounds = low && high ? low + ' a ' + high : low ? 'A partir de ' + low : high ? 'Até ' + high : ''
  return [bounds, item.unit].filter(Boolean).join(' ')
}

export const queues = [
  ['draft', 'Planos', 'neutral', ['draft']],
  ['running', 'Em execução', 'run', ['running']],
  ['action', 'A corrigir', 'bad', ['failed', 'returned']],
  ['submitted', 'Para decisão', 'wait', ['submitted']],
  ['review', 'Por rever', 'bad', ['review']],
  ['approved', 'Aprovados', 'ok', ['approved']],
]
const fold = text => text.normalize('NFD').replace(/\p{M}/gu, '').toLowerCase()
export function filterStudies(items, filter, search, late) {
  const group = queues.find(([key]) => key === filter)?.[3]
  const term = fold(search.trim())
  return items.filter(item => (!group || group.includes(item.stage)) && (!late || item.late) &&
    fold([item.title, item.method, item.matrix, item.parameter?.name, item.parameter?.code, item.reference, item.responsible].filter(Boolean).join(' ')).includes(term))
    .sort((a, b) => Number(!!b.late) - Number(!!a.late) || stages[a.stage].priority - stages[b.stage].priority ||
      (due(a) || '9999').localeCompare(due(b) || '9999') || b.id - a.id)
}

export const plain = value => value == null ? '' : String(value).replace('.', ',')
export function criterionFields(row) {
  return {
    characteristic: row.characteristic, title: row.title ?? '', criterion: row.criterion ?? '',
    minimum_count: row.minimum_count ?? '', limit_min: plain(row.limit_min), limit_max: plain(row.limit_max),
  }
}
/** Scope and acceptance criteria only. Each repeated level remains a separate study row. */
export function freshPlan(method, studies) {
  return {
    template_id: method.id, template_revision: method.revision, template_reference: method.reference,
    kind: method.kind, method: method.method, matrix: method.matrix, unit: method.unit, parameter_id: method.parameter_id,
    range_min: method.range_min, range_max: method.range_max, requirements: method.requirements,
    uncertainty_max: method.uncertainty_max, uncertainty_expression: method.uncertainty_expression,
    programme: studies.map(criterionFields),
  }
}

export function criterionPayload(row) {
  const guide = guides[row.characteristic]
  return {
    characteristic: row.characteristic, title: row.title || null, criterion: row.criterion || null,
    limit_min: guide?.limits.includes('min') && row.limit_min !== '' ? row.limit_min : null,
    limit_max: guide?.limits.includes('max') && row.limit_max !== '' ? row.limit_max : null,
    minimum_count: guide && row.minimum_count !== '' ? row.minimum_count : null,
  }
}

export function nextStep(method, studies) {
  if (method.archived_at) return { text: 'Registo arquivado para consulta.' }
  if (method.status === 'approved') {
    if (method.stage === 'review') return { text: method.attention ? 'A evidência mudou. Reveja a aprovação antes de voltar a usar o método.' : 'O prazo de revisão terminou. Reavalie o método.', action: 'replan', label: 'Rever plano' }
    return { text: 'A decisão e as evidências constam do relatório.', action: 'pdf', label: 'Relatório' }
  }
  if (method.status === 'draft') {
    if (!studies.length) return { text: 'Escolha o que será avaliado e defina os critérios.', action: 'add', label: 'Adicionar critério' }
    const incomplete = studies.find(row => row.criterion_issue)
    if (incomplete) return { text: incomplete.criterion_issue, action: 'study', label: 'Definir critério', row: incomplete }
    if (method.issues.length) return { text: method.issues[0], action: 'edit', label: 'Completar plano' }
    return { text: 'Confirme o âmbito e os critérios antes de registar resultados.', action: 'start', label: 'Confirmar plano' }
  }
  if (method.status === 'submitted') {
    if (method.issues.length) return { text: 'A evidência mudou. Devolva o estudo para uma nova avaliação.', action: 'return', label: 'Devolver' }
    if (!method.canInspect) return { text: 'A decisão requer acesso a todas as fontes associadas.' }
    if (method.independent) return { text: 'A aguardar a decisão de outro responsável autorizado.' }
    return { text: 'Confira os resultados e a conclusão antes de autorizar o uso.', action: 'approve', label: 'Rever e aprovar' }
  }
  const problem = studies.find(row => row.problems.length > 0)
  if (problem) {
    if (problem.restricted) return { text: 'É necessário acesso às fontes desta avaliação para corrigir o resultado.' }
    return { text: problem.problems[0], action: 'study', label: problem.confirmed ? 'Rever resultado' : 'Registar resultados', row: problem }
  }
  if (method.budget_issue) return { text: method.budget_issue, action: 'budget', label: 'Ver incerteza' }
  if (method.issues.length) return { text: method.issues[0], action: 'replan', label: 'Rever plano' }
  if (!method.canInspect) return { text: 'A submissão requer acesso às fontes associadas.' }
  return { text: 'Os critérios foram cumpridos. Registe a conclusão para revisão.', action: 'submit', label: 'Submeter estudo' }
}

export function sourceFields(study) {
  const material = study.material
  return {
    origin: material ? 'usage' : '', material: material ? { ...material, properties: material.property ? [material.property] : [], saved: true } : null,
    property_index: material?.property_index ?? null, reference_factor: plain(material?.factor), quantity_used: '',
    controls: study.controls ?? [], from_controls: study.from_controls ?? false,
  }
}
export const coverage = property => property?.coverage?.match(/^\s*k\s*=\s*(\d+(?:[.,]\d+)?)\s*$/iu)?.[1]?.replace('.', ',') ?? ''
export const propertyOf = data => data.material?.saved ? data.material.property : data.material?.properties?.[data.property_index]
export function referenceFields(data) {
  const property = propertyOf(data)
  if (!data.origin) return { reference_value: data.reference_value, reference_uncertainty: data.reference_uncertainty }
  const factor = toNumber(data.reference_factor)
  const expanded = toNumber(property?.uncertainty)
  const standard = expanded === null ? data.reference_uncertainty : factor >= 1 ? Number((expanded / factor).toFixed(12)) : null
  return { reference_value: property?.value ?? null, reference_uncertainty: standard }
}
export function observations(data) {
  if (judged.includes(data.characteristic)) return { rows: null, wrong: [] }
  if (!data.from_controls) return parseReadings(data.text)
  return { rows: data.controls.flatMap(control => control.importable ? [control.results.map(row => row.number)] : []), wrong: [] }
}
export function observationPayload(data) {
  const reference = data.characteristic === 'trueness'
  const material = data.material
  return {
    performed_by_id: data.performed_by_id, performed_at: data.performed_at, notes: data.notes, change_reason: data.change_reason || null,
    readings: data.from_controls ? null : observations(data).rows, judged: judged.includes(data.characteristic) ? data.judged : null,
    controls: data.controls.map(({ id, revision }) => ({ id, revision })), from_controls: data.from_controls,
    ...(data.origin && material && {
      material_certificate_id: material.certificate.id,
      ...(data.origin === 'material' ? { batch_id: material.batch_id, quantity_used: data.quantity_used } : { material_use_id: material.id }),
      ...(reference && { property_index: data.property_index, reference_factor: data.reference_factor || null }),
    }),
    ...(reference && !data.origin && { reference_value: data.reference_value }),
    ...(reference && (!data.origin || !propertyOf(data)?.uncertainty) && { reference_uncertainty: data.reference_uncertainty }),
  }
}

/** The plot uses the same fit as the decision. Coordinates remain meaningful for identical readings. */
export function studyPlot(study, result) {
  const linear = study.characteristic === 'linearity'
  const grouped = study.characteristic === 'intermediate_precision'
  const rows = (study.readings ?? []).filter(row => row.length).map(row => row.map(Number))
  if (!rows.length || result.value == null) return null
  const points = linear ? rows : grouped ? rows.flatMap((row, i) => row.map(y => [i + 1, y])) : rows.flat().map((y, i) => [i + 1, y])
  const reference = study.characteristic === 'trueness' ? toNumber(study.reference_value) : null
  const { slope, intercept, mean: centre } = result.figures
  const fitted = x => linear ? intercept + slope * x : centre
  const xs = points.map(([x]) => x)
  const first = Math.min(...xs)
  const last = Math.max(...xs)
  const values = [...points.map(([, y]) => y), fitted(first), fitted(last)]
  if (reference !== null) values.push(reference)
  const low = Math.min(...values)
  const high = Math.max(...values)
  const left = x => first === last ? 50 : 4 + 92 * ((x - first) / (last - first))
  const top = y => low === high ? 50 : 9 + 82 * ((high - y) / (high - low))
  return {
    low, high, first, last, linear, grouped, flat: low === high,
    points: points.map(([x, y]) => ({ x: left(x), y: top(y), horizontal: x, vertical: y })),
    means: grouped ? rows.map((row, i) => ({ x: left(i + 1), y: top(mean(row)) })) : [],
    start: top(fitted(first)), end: top(fitted(last)), reference: reference === null ? null : top(reference),
  }
}
