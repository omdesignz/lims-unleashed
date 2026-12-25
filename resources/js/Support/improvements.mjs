import { formatDate, formatQuantity } from '../Utils/presentation.mjs'

const months = { monthly: 1, quarterly: 3, half_yearly: 6, yearly: 12 }

export function firstReading(frequency, lastDay) {
  const size = months[frequency]
  if (!size || !lastDay) return null
  const [year, month] = lastDay.split('-').map(Number)
  const date = new Date(Date.UTC(year, month - 1 + 2 * size - ((month - 1) % size), 1))
  return Number.isFinite(date.getTime()) ? date.toISOString().slice(0, 10) : null
}

export function asFigure(value) {
  const raw = String(value ?? '').trim().replace(',', '.')
  return /^-?(?:\d+(?:\.\d{1,4})?|\.\d{1,4})$/.test(raw) && Math.abs(Number(raw)) <= 999999999 ? Number(raw) : null
}

export function meetsTarget(metric, value) {
  const result = asFigure(value)
  const target = asFigure(metric.target)
  if (result === null || target === null || (metric.unit === '%' && (result < 0 || result > 100))) return null
  return metric.direction === 'at_most' ? result <= target : result >= target
}

export function figure(value, unit) {
  if (value == null || value === '') return '—'
  return [formatQuantity(value), unit].filter(Boolean).join(' ')
}

export function targetLabel(metric) {
  return (metric.direction === 'at_most' ? '≤ ' : '≥ ') + figure(metric.target, metric.unit)
}

export function deltaLabel(metric, result = metric.result) {
  if (asFigure(result) === null || asFigure(metric.baseline) === null) return ''
  const difference = Number((asFigure(result) - asFigure(metric.baseline)).toFixed(4))
  if (difference === 0) return 'Sem variação'
  return (difference > 0 ? '+' : '') + figure(difference, metric.unit === '%' ? 'p.p.' : metric.unit)
}

export function improvementTone(row) {
  if (row.late || ['recheck', 'rework'].includes(row.stage)) return 'bad'
  if (row.blocked) return 'wait'
  return { proposed: 'neutral', implementing: 'run', verifying: 'wait', effective: 'ok', dismissed: 'done' }[row.stage]
}

export function sourceKey(source) {
  return [source.type, source.id, source.period_start].join(':')
}

export function sourceOptions(sources, links) {
  const existing = new Set(links.map(sourceKey))
  const choices = sources.filter(source => !existing.has(sourceKey(source)))
  const baselines = new Set(eligibleBaselines(choices))
  return [...baselines, ...choices.filter(source => !baselines.has(source))].map(source => {
    const usage = source.type === 'quality_objective' ? (baselines.has(source) ? 'Pode servir de valor inicial' : 'Apenas para contexto') : null
    return {
      label: source.reference + ' · ' + source.title, optionDetail: [source.detail, source.state, usage].filter(Boolean).join(' · '),
      value: sourceKey(source), source, usage,
    }
  })
}

export function observationFrom(source, current = '', previous = null) {
  const snapshot = row => row ? [row.reference + ' · ' + row.title, row.detail || row.state].filter(Boolean).join('\n') : ''
  return !current.trim() || current === snapshot(previous) ? snapshot(source) : current
}

export function sourceFields(source) {
  return source ? {
    source_type: source.type, source_id: source.id, source_stamp: source.stamp,
    ...(source.period_start ? { period_start: source.period_start } : {}),
  } : {}
}

export function eligibleBaselines(links) {
  return links.filter(row => row.type === 'quality_objective' && row.active && row.can_measure !== false && row.ready && row.metric.met === false)
    .sort((a, b) => b.period_start.localeCompare(a.period_start))
}

export function independentReviewers(people, coordinator, actions) {
  const involved = new Set([coordinator, ...actions.flatMap(row => [row.owner_id, row.completed_by_id])])
  return people.filter(person => !involved.has(person.id))
}

export function nextStep(item, { canWork, canManage, operatorId, today }) {
  const manager = canManage && canWork
  const step = (text, operation, label, action = null) => ({ text, operation: operation || null, label, action })
  if (!item.open) return step(item.stage === 'effective' ? 'Eficácia confirmada. Consulte o resultado e as medidas a manter.' : 'A proposta não avançou. Consulte o motivo no histórico.')
  if (['proposed', 'rework'].includes(item.stage)) {
    if (!manager) return step(item.stage === 'rework' ? 'A equipa de qualidade vai rever o plano.' : 'A proposta aguarda avaliação pela equipa de qualidade.')
    if (item.links.some(row => row.missing)) return step('Reveja as origens indisponíveis antes de aprovar o plano.')
    return step(item.stage === 'rework' ? 'Use a última decisão para ajustar a meta e as acções.' : 'Defina a meta, a equipa e o prazo de cada acção.',
      'plan', item.stage === 'rework' ? 'Rever plano' : 'Preparar plano')
  }
  if (item.baseline_changed) return step('O valor inicial mudou. Reveja o plano antes de avaliar o resultado.',
    manager && (item.stage === 'recheck' ? 'reopen' : 'revise'), 'Rever plano')
  if (item.unavailable && manager) {
    const absent = item.actions.find(row => row.cycle === item.cycle && !row.completed_at && row.unavailable)
    return step('Há pessoas sem acesso à melhoria. Actualize as atribuições.', absent && item.verify_on >= today ? 'reassign' : 'reschedule', 'Reatribuir', absent)
  }
  if (item.stage === 'implementing') {
    const mine = item.actions.find(row => row.cycle === item.cycle && !row.completed_at && row.owner_id === operatorId)
    if (mine && canWork) return step(mine.description.length > 110 ? mine.description.slice(0, 107) + '…' : mine.description, 'complete', 'Registar execução', mine)
    return step('Aguarda execução por ' + (item.assigned || 'responsável a designar') + '. Cada pessoa regista a sua acção.')
  }
  if (item.objective_id && !item.confirmations.length) {
    return step(item.read_on && item.read_on > today ? 'A primeira medição após a execução estará disponível a partir de ' + formatDate(item.read_on) + '.'
      : 'Aguarda um período completo do objectivo com resultado após a execução.')
  }
  if (item.verify_on > today) return step('Verificação por ' + (item.reviewer || 'atribuir') + ' a partir de ' + formatDate(item.verify_on) + '.')
  const review = canWork && operatorId === item.reviewer_id
  if (item.blocked) return step('Há condições por cumprir. Resolva-as na origem ou registe a necessidade de rever o plano.', review && 'verify', 'Avaliar resultado')
  return step(item.stage === 'recheck' ? 'A evidência mudou. Confirme se a conclusão se mantém.'
    : 'Acções concluídas. ' + (item.reviewer || 'O revisor') + ' deve confirmar o resultado.', review && 'verify', 'Verificar eficácia')
}

export function measureFields(data) {
  return data.measure === 'objective'
    ? { measure: 'objective', metric_link_id: data.metric_link_id }
    : { measure: 'manual', indicator: data.indicator, unit: data.unit, direction: data.direction, baseline: data.baseline, target: data.target }
}

export function verificationFields(item, data) {
  const period = item.confirmations.find(point => point.period_start === data.confirmation_start)
  return {
    outcome: data.outcome, next_steps: data.next_steps, evidence_stamp: item.evidence_stamp,
    ...(item.objective_id ? { confirmation_start: period?.period_start ?? null, confirmation_revision: period?.proof ?? null } : { result: data.result }),
  }
}
