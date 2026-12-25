import { toNumber } from './calibration.mjs'

/** Where an instrument is on its way through the laboratory. */
export const jobStages = {
  received: { label: 'Por medir', note: 'Recebidos, à espera da bancada.', tone: 'neutral' },
  measuring: { label: 'Em medição', note: 'Com leituras por acabar.', tone: 'run' },
  review: { label: 'Em revisão', note: 'À espera de aprovação.', tone: 'wait' },
  issued: { label: 'Por entregar', note: 'Com certificado emitido.', tone: 'ok' },
  delivered: { label: 'Entregue', plural: 'Entregues', tone: 'done' },
  cancelled: { label: 'Cancelada', plural: 'Canceladas', tone: 'neutral' },
}

export const conformities = {
  pass: { label: 'Conforme', tone: 'ok' },
  conditional_pass: { label: 'Conforme, sob condição', tone: 'wait' },
  conditional_fail: { label: 'Não conforme, sob condição', tone: 'bad' },
  fail: { label: 'Não conforme', tone: 'bad' },
}

export const decisionRules = {
  none: { label: 'Sem declaração', note: 'O certificado mostra erros e incertezas, sem dizer se o instrumento está conforme.' },
  simple: { label: 'Aceitação simples', note: 'Conforme quando o erro cabe na tolerância. A incerteza não é descontada.' },
  guard: { label: 'Com banda de guarda', note: 'Conforme quando o erro mais a incerteza cabem na tolerância.' },
  guard_conditional: { label: 'Banda de guarda, quatro resultados', note: 'Separa os casos claros dos que ficam sob condição junto ao limite.' },
}

export const models = {
  indication: { label: 'Valor de referência conhecido', note: 'O padrão tem um valor e o instrumento é lido. Balanças com pesos, paquímetros com blocos.' },
  comparison: { label: 'Leitura lado a lado', note: 'Lê-se o instrumento e o padrão ao mesmo tempo. Termómetros em banho, manómetros.' },
  substitution: { label: 'Comparador', note: 'O padrão e o item passam à vez pelo mesmo comparador. Pesos, blocos-padrão.' },
  measure: { label: 'Medida medida pelo padrão', note: 'O item guarda um valor que o padrão mede. Pipetas e vidraria por pesagem.' },
}

export const sources = {
  repeatability: { label: 'Repetibilidade', note: 'Dispersão das leituras do ponto ou do ensaio de repetibilidade, a maior das duas.' },
  resolution: { label: 'Resolução', note: 'Meia divisão, distribuição rectangular. Sem valor, usa a resolução do instrumento.' },
  standard: { label: 'Certificado do padrão', note: 'Incerteza do certificado dividida pelo seu factor k.' },
  drift: { label: 'Deriva do padrão', note: 'Quanto o padrão mudou entre os dois últimos certificados.' },
  eccentricity: { label: 'Excentricidade', note: 'Maior diferença do ensaio de excentricidade, proporcional à carga.' },
  hysteresis: { label: 'Histerese', note: 'Diferença entre a leitura a subir e a descer.' },
  fixed: { label: 'Valor definido pelo laboratório', note: 'Um limite ou uma incerteza que o laboratório conhece.' },
}

export const distributions = {
  rectangular: 'Rectangular (± limite, ÷ √3)',
  triangular: 'Triangular (± limite, ÷ √6)',
  ushaped: 'Em U (± limite, ÷ √2)',
  normal: 'Incerteza expandida (÷ 2)',
  standard: 'Incerteza-padrão (÷ 1)',
}

export const pointIssues = {
  no_standard: 'Falta o padrão',
  outside_standard: 'O padrão não tem valor certificado para este ponto',
  few_readings: 'Menos leituras do que o procedimento pede',
  missing_repeatability: 'Falta a repetibilidade',
  missing_resolution: 'Falta a resolução do instrumento',
  missing_eccentricity: 'Falta o ensaio de excentricidade',
  missing_hysteresis: 'Faltam leituras a subir e a descer',
  missing_fixed: 'Há uma contribuição sem valor no procedimento',
}

/** Items whose own value is measured (a pipette, a weight) report a deviation, not an error of indication. */
export const isMaterialMeasure = model => model === 'measure' || model === 'substitution'

/** The bench writes what the standard showed as well. */
export const readsStandard = model => model === 'comparison' || model === 'substitution'

/** A measured figure in Portuguese notation, with exactly the decimals asked for. */
export function formatMeasure(value, decimals = null) {
  const number = toNumber(value)
  if (number === null) return '—'
  const text = decimals === null ? Number(number.toPrecision(12)).toString() : number.toFixed(Math.max(0, decimals))
  if (text.includes('e')) return text.replace('.', ',')
  const [whole, fraction] = text.split('.')
  const grouped = whole.replace(/\B(?=(\d{3})+(?!\d))/g, '\u202f')
  const result = fraction ? `${grouped},${fraction}` : grouped
  return /^-0(,0*)?$/.test(result) ? result.slice(1) : result
}

export function formatTolerance(tolerance, unit) {
  const parts = [
    [tolerance?.absolute, value => `${formatMeasure(value)} ${unit}`],
    [tolerance?.percent_reading, value => `${formatMeasure(value)} % da leitura`],
    [tolerance?.percent_span, value => `${formatMeasure(value)} % da escala`],
  ].filter(([value]) => toNumber(value) !== null).map(([value, write]) => write(value))
  return parts.length ? `± ${parts.join(' + ')}` : null
}

export function formatRange(instrument) {
  const high = toNumber(instrument?.range_max)
  if (high === null) return null
  const low = toNumber(instrument.range_min)
  return `${low === null ? 'até ' : `${formatMeasure(low)} a `}${formatMeasure(high)} ${instrument.unit}`
}

/** The value of a planned point on this instrument; null when a percentage has no range to apply to. */
export function nominalOf(point, instrument) {
  const value = toNumber(point?.value)
  if (value === null || point.kind !== 'percent') return value
  const high = toNumber(instrument.range_max)
  if (high === null) return null
  const low = toNumber(instrument.range_min) ?? 0
  return Number((low + (value / 100) * (high - low)).toPrecision(10))
}

const blanks = count => Array.from({ length: Number(count) || 0 }, () => '')
const decimalsOf = value => String(toNumber(value) ?? '').split('.')[1]?.length ?? 0
/** A figure as the display showed it: 100,0010 on an instrument that reads to 0,0001. */
const shown = (value, resolution) => (value === null || value === undefined || value === '' ? '' : Math.abs(value) >= 1e-6 && decimalsOf(value) < decimalsOf(resolution) ? Number(value).toFixed(decimalsOf(resolution)).replace('.', ',') : String(value).replace('.', ','))
const padded = (values, count, resolution = null) => [...(values ?? []).map(value => shown(value, resolution)), ...blanks(Math.max(0, count - (values?.length ?? 0)))]
const written = value => (value === null || value === undefined ? '' : String(value).replace('.', ','))

/** The empty bench sheet a procedure asks for: its points, up and down, and its extra tests. */
export function blankRun(procedure, instrument) {
  const { points = [], repetitions = 1, directions, checks } = procedure.configuration
  const planned = points.map(point => nominalOf(point, instrument))
  const rows = [
    ...planned.map(nominal => ({ nominal, direction: 'up' })),
    ...(directions === 'up_down' ? [...planned].reverse().map(nominal => ({ nominal, direction: 'down' })) : []),
  ]
  return {
    conversion_factor: written(procedure.configuration.conversion_factor),
    points: rows.map(row => ({
      nominal: written(row.nominal), direction: row.direction, references: [], readings: blanks(repetitions),
      reference_readings: readsStandard(procedure.model) ? blanks(repetitions) : [],
    })),
    checks: {
      ...(checks?.repeatability ? { repeatability: { load: written(nominalOf(checks.repeatability.load, instrument)), readings: blanks(checks.repeatability.readings) } } : {}),
      ...(checks?.eccentricity ? { eccentricity: { load: written(nominalOf(checks.eccentricity.load, instrument)), readings: blanks(checks.eccentricity.positions) } } : {}),
    },
  }
}

/** What was saved, back on a sheet with room for every reading the procedure asks for. */
export function sheetOf(saved, procedure, instrument) {
  const blank = blankRun(procedure, instrument)
  if (!saved?.points?.length) return blank
  const repetitions = Number(procedure.configuration.repetitions) || 1
  const checks = {}
  for (const [name, check] of Object.entries(blank.checks)) {
    const before = saved.checks?.[name]
    checks[name] = before ? { load: written(before.load), readings: padded(before.readings, check.readings.length, instrument.resolution) } : check
  }
  return {
    conversion_factor: written(saved.conversion_factor ?? procedure.configuration.conversion_factor),
    points: saved.points.map(point => ({
      nominal: written(point.nominal), direction: point.direction ?? 'up',
      references: (point.references ?? []).map(reference => ({ standard_id: Number(reference.standard_id), nominal: toNumber(reference.nominal), mark: reference.mark ?? null })),
      readings: padded(point.readings, repetitions, procedure.model === 'measure' ? null : instrument.resolution),
      reference_readings: readsStandard(procedure.model) ? padded(point.reference_readings, repetitions) : [],
    })),
    checks,
  }
}

/** The pieces of the chosen sets, heaviest first. */
export function piecesOf(standards) {
  return standards.filter(standard => standard.kind === 'set')
    .flatMap(standard => (standard.values ?? []).map(value => ({ standard_id: standard.id, nominal: toNumber(value.nominal), mark: value.mark ?? null })))
    .filter(piece => piece.nominal > 0)
    .sort((a, b) => b.nominal - a.nominal)
}

/**
 * Pieces that add up exactly to a nominal, starting from the largest so that few are used.
 * An empty list when the set cannot make it.
 */
export function composePieces(pieces, nominal) {
  const target = toNumber(nominal)
  if (target === null || target <= 0) return []
  const slack = 1e-9 * Math.max(1, target)
  const left = [...pieces.keys()].map(index => pieces.slice(index).reduce((total, piece) => total + piece.nominal, 0))
  let steps = 0

  function search(index, rest) {
    if (Math.abs(rest) <= slack) return []
    if (index >= pieces.length || rest < 0 || left[index] < rest - slack || ++steps > 20000) return null
    if (pieces[index].nominal <= rest + slack) {
      const found = search(index + 1, rest - pieces[index].nominal)
      if (found) return [pieces[index], ...found]
    }
    return search(index + 1, rest)
  }
  return search(0, target) ?? []
}

export const samePiece = (a, b) => a.standard_id === b.standard_id && a.nominal === b.nominal && (a.mark ?? '') === (b.mark ?? '')

export const describePieces = references => (references ?? []).map(piece => `${formatMeasure(piece.nominal)}${piece.mark ?? ''}`).join(' + ')

/** Figures copied from a spreadsheet or a balance: one per cell or line, with a decimal comma or point. */
export function figuresIn(text) {
  return String(text).split(/[\t\n\r;]+/).map(part => part.trim()).filter(part => toNumber(part) !== null)
}

/** The stages of a job with the day each was reached. */
export function jobJourney(job, certificate, format) {
  const order = ['received', 'measuring', 'review', 'issued', 'delivered']
  const at = order.indexOf(job.status)
  const steps = [
    { label: 'Recepção', title: format(job.received_at), note: job.customer ?? 'Equipamento próprio' },
    { label: 'Medição', title: job.calibrated_at ? format(job.calibrated_at) : '—', note: job.measured_by ?? job.technician ?? 'Sem técnico' },
    { label: 'Revisão', title: job.submitted_at ? format(job.submitted_at) : '—', note: job.submitted_at ? 'Entregue para revisão' : 'Por entregar' },
    { label: 'Certificado', title: certificate?.number ?? '—', note: certificate ? format(certificate.issued_at) : 'Por emitir' },
    { label: 'Entrega', title: job.delivered_at ? format(job.delivered_at) : '—', note: job.delivered_to ?? 'Por entregar' },
  ]
  return steps.map((step, index) => ({ ...step, state: job.status === 'delivered' || index < at ? 'done' : index === at ? 'current' : 'todo' }))
}

/** What was found wrong the last time compares with this time, point by point. */
export function changeSince(previous, point) {
  const before = previous?.points?.find(item => item.nominal === point.nominal && item.direction === point.direction)?.error
  return before === undefined || before === null || point.error === null ? null : point.error - before
}

/** Days until a calibration is due, in words. */
export function dueState(next, daysUntil, format) {
  if (!next) return null
  const days = daysUntil(next)
  if (days < 0) return { tone: 'bad', label: `Vencida a ${format(next)}` }
  return { tone: days <= 60 ? 'wait' : 'neutral', label: `Até ${format(next)}` }
}

/** Only replace identifiers that still came from the previous equipment selection. */
export function equipmentPrefill(form, item, previous = null) {
  const values = { inventory_item_id: item?.id ?? null }
  if (form.id) return values
  const before = instrumentFromEquipment(previous)
  const after = instrumentFromEquipment(item)
  for (const key of ['name', 'manufacturer', 'model', 'serial_number', 'location', 'interval_months']) {
    if (!form[key] || form[key] === before[key]) values[key] = after[key]
  }
  return values
}

export function instrumentFromEquipment(item) {
  if (!item) return instrumentValues()
  return instrumentValues({
    inventory_item_id: item.id, name: item.name, manufacturer: item.brand, model: item.model,
    serial_number: item.serial_number, location: item.location, interval_months: '',
  })
}

export function instrumentValues(instrument = {}) {
  const tolerance = instrument.tolerance ?? {}
  return {
    id: null, customer_id: null, inventory_item_id: null, calibration_procedure_id: null, code: '', name: '', discipline: 'mass', manufacturer: '', model: '', serial_number: '',
    customer_tag: '', location: '', unit: '', accuracy_class: '', interval_months: instrument.interval_months === null ? '' : 12, status: 'active', notes: '',
    ...Object.fromEntries(Object.entries(instrument).filter(([key, value]) => value !== null && ['id', 'customer_id', 'inventory_item_id', 'calibration_procedure_id', 'code', 'name', 'discipline', 'manufacturer', 'model', 'serial_number', 'customer_tag', 'location', 'unit', 'accuracy_class', 'interval_months', 'status', 'notes'].includes(key))),
    range_min: written(instrument.range_min), range_max: written(instrument.range_max), resolution: written(instrument.resolution),
    tolerance: { absolute: written(tolerance.absolute), percent_reading: written(tolerance.percent_reading), percent_span: written(tolerance.percent_span) },
  }
}
