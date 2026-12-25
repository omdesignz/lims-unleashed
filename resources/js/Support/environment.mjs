import { counted, formatQuantity, laboratoryDate, laboratoryInstant } from '../Utils/presentation.mjs'

/**
 * Assessment of an environmental reading against its control limits. It mirrors
 * `EnvironmentalCondition::evaluateStatus()`, so the form can say what the saved
 * reading will be before anybody signs it.
 */
export const channels = [
  { key: 'temperature', value: 'temperature_c', min: 'temperature_min_c', max: 'temperature_max_c', label: 'Temperatura', unit: '°C' },
  { key: 'humidity', value: 'humidity_percent', min: 'humidity_min_percent', max: 'humidity_max_percent', label: 'Humidade', unit: '%' },
  { key: 'pressure', value: 'pressure_kpa', min: 'pressure_min_kpa', max: 'pressure_max_kpa', label: 'Pressão', unit: 'kPa' },
  { key: 'co2', value: 'co2_ppm', min: 'co2_min_ppm', max: 'co2_max_ppm', label: 'CO₂', unit: 'ppm' },
]

export const limitKeys = channels.flatMap(field => [field.min, field.max])
export const followUpStates = {
  open: { label: 'Por conter', tone: 'bad' },
  investigating: { label: 'Em investigação', tone: 'wait' },
  verification: { label: 'Por verificar', tone: 'wait' },
  verified: { label: 'Verificado', tone: 'ok' },
}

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

  for (const { value, min, max, label, unit } of channels) {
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

export function band(limits, field) {
  const min = toNumber(limits?.[field.min])
  const max = toNumber(limits?.[field.max])
  if (min == null && max == null) return 'Sem limites'
  const value = min == null ? 'até ' + formatQuantity(max)
    : max == null ? 'desde ' + formatQuantity(min)
      : min === max ? formatQuantity(min) : formatQuantity(min) + ' a ' + formatQuantity(max)
  return value + ' ' + field.unit
}

export const outside = (reading, field) => ['above', 'below'].includes(position(reading?.[field.value], reading?.[field.min], reading?.[field.max]))
export const configured = (limits, field) => [field.min, field.max].some(key => toNumber(limits?.[key]) !== null)
export const decimal = value => String(value ?? '').replace('.', ',')
export const place = point => [point?.area, point?.location].filter(Boolean).join(' · ')
export const instrumentOption = item => item ? {
  value: item.id, label: [item.code, item.name].filter(Boolean).join(' · '), optionDetail: item.label,
  ready: item.ready, revision: item.revision,
} : null

export function frequency(minutes) {
  const unit = minutes % 1440 === 0 ? 1440 : minutes % 60 === 0 ? 60 : 1
  const count = minutes / unit
  const label = counted(count, { 1440: 'dia', 60: 'hora', 1: 'minuto' }[unit])
  return { unit, count, label }
}

export function limitInputs(record) {
  return Object.fromEntries(limitKeys.map(key => [key, decimal(record?.[key])]))
}

export function planProblem(limits) {
  if (!channels.some(field => configured(limits, field))) return 'Defina pelo menos um limite de controlo.'
  for (const field of channels) {
    const min = toNumber(limits[field.min])
    const max = toNumber(limits[field.max])
    if (min !== null && max !== null && min > max) return field.label + ' · O mínimo é superior ao máximo.'
  }
  return null
}

export function trendFor(item, field) {
  const rows = (item?.trend ?? []).filter(row => row[field.key] != null)
  const values = rows.map(row => row[field.key])
  const bounds = [field.min, field.max]
  const consistent = rows.every(row => bounds.every(key => toNumber(row.limits?.[key]) === toNumber(item?.limits?.[key])))
  const points = rows.flatMap((row, index) => {
    const where = position(row[field.key], row.limits?.[field.min], row.limits?.[field.max])
    return ['above', 'below'].includes(where) ? [{ index, tone: 'bad' }] : []
  })
  return { rows, values, points, consistent }
}

export function currentSchedule(plans, now) {
  return plans.map(plan => {
    const due = laboratoryInstant(plan.due_at)
    return plan.active && !plan.due && due && due <= now ? { ...plan, due: true } : plan
  })
}

export function measurementIssue(plan) {
  if (!plan) return null
  if (!plan.active) return 'Monitorização suspensa'
  if (plan.unavailable || (plan.equipment && !plan.equipment.ready)) return 'Instrumento indisponível'
  if (plan.equipment_required && !plan.equipment) return 'Requer acesso ao instrumento'
  return null
}

export const canMeasureAt = plan => !measurementIssue(plan)

export function dueForRound(plans) {
  return plans.filter(plan => plan?.due && canMeasureAt(plan))
    .map(({ id, due_at, revision }) => ({ id, due_at, revision }))
}

export function nextRoundPoint(round, plans) {
  const available = new Map(plans.map(plan => [plan.id, plan]))
  for (const [index, slot] of round.entries()) {
    const point = available.get(slot.id)
    if (!point?.due || !canMeasureAt(point) || point.due_at !== slot.due_at || point.revision !== slot.revision) continue
    return { point, remaining: round.slice(index + 1) }
  }
  return null
}

export function pointState(plan, item) {
  if (!plan) return item?.state ?? 'idle'
  if (plan.open_count) return 'open'
  if (!plan.active) return 'paused'
  if (plan.unavailable) return 'unavailable'
  if (plan.due) return item?.plan_version === plan.version ? 'late' : 'first'
  return item?.latest?.status ?? 'first'
}

export function readingValues(record, limits, now = new Date()) {
  return {
    area: record?.area ?? '', location: record?.location ?? '', notes: record?.notes ?? '',
    recorded_at: laboratoryDate(record?.recorded_at ?? now, true),
    ...Object.fromEntries(channels.map(({ value }) => [value, decimal(record?.[value])])),
    ...limitInputs(record || limits),
  }
}

export function originalAssessment(reading, source) {
  if (!source) return null
  const values = limitInputs(source)
  for (const field of channels) {
    if (configured(source, field)) values[field.value] = reading[field.value]
  }
  return assessReading(values)
}

export function monitorPlanPayload(data, plan, operation, contextLabId) {
  const { interval, unit, instrument, ...fields } = data
  const control = {
    operation, context_lab_id: contextLabId, reason: fields.reason,
    ...(plan ? { revision: plan.revision } : {}),
  }
  if (operation !== 'configure') return { ...control, equipment_revision: plan.equipment?.revision }
  return {
    ...control, ...fields, interval_minutes: Number(interval) * Number(unit),
    equipment_id: instrument?.value ?? null, equipment_revision: instrument?.revision ?? null,
  }
}

export function nextEnvironmentalAction({ deviation, plan, equipment, recovery, recoveryIssue, can }) {
  const step = (text, operation, label) => ({ text, operation: can.manage ? operation : null, label })
  if (deviation.state === 'verified') return null
  if (deviation.state === 'open') return step('Documente as medidas imediatas, o período afectado e o responsável.', 'contain', 'Conter desvio')
  if (deviation.state === 'investigating') return step('Registe a causa, a correcção aplicada e a decisão sobre a não conformidade.', 'investigate', 'Investigar e corrigir')
  if (deviation.disposition === 'escalate' && !deviation.has_case) {
    return { text: 'A investigação requer uma não conformidade. Abra ou associe um dossier.', operation: can.link ? 'link' : can.report ? 'report' : null,
      label: can.link ? 'Associar dossier' : 'Abrir não conformidade' }
  }
  if (equipment?.blocked) return step('Conclua a avaliação do equipamento antes de confirmar a recuperação.', null)
  if (recoveryIssue || !recovery) {
    const issue = measurementIssue(plan)
    if (issue) return { text: issue + '. Consulte o plano antes de voltar a medir.', operation: 'plan', label: 'Consultar ponto' }
    return { text: recoveryIssue || 'Registe uma nova leitura no mesmo ponto.', operation: can.measure ? 'measure' : null, label: 'Registar nova leitura' }
  }
  return step('Compare a leitura de confirmação com os limites originais e documente a conclusão.', 'verify', 'Confirmar recuperação')
}

export function recoveryHandoff({ deviation, linkedCase, lots = [] }) {
  if (deviation.state !== 'verified') return null
  if (deviation.has_case && !linkedCase) {
    return { text: 'Consulte o responsável pela qualidade para acompanhar o dossier associado.' }
  }
  if (linkedCase && !linkedCase.verified) {
    return {
      text: 'A eficácia das acções continua por verificar na não conformidade.',
      url: linkedCase.archived ? null : linkedCase.url, label: 'Ver ' + linkedCase.number,
    }
  }
  const pending = lots.filter(row => row.url && !row.archived && !row.excluded_at
    && ['pending', 'review_due', 'quarantined', 'investigation_required', 'review_completed'].includes(row.decision))
  if (!pending.length) return null
  return {
    text: pending.length === 1 ? 'A decisão sobre o lote é registada no CQ interno.'
      : pending.length + ' lotes têm seguimento no CQ interno. Consulte a lista abaixo.',
    url: pending[0].url, label: 'Ver lote ' + (pending[0].lot || pending[0].code),
  }
}
