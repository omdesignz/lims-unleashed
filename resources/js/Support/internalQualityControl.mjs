import { finalDecisionLabels } from '../Utils/samplePresentation.js'

export const disciplines = {
  chemistry: 'Química / físico-química',
  microbiology: 'Microbiologia',
  microbiology_and_chemistry: 'Microbiologia + química',
}
export const purposes = {
  raw_material_release: 'Libertação de matéria-prima',
  supplier_qualification: 'Qualificação do fornecedor',
  process_validation: 'Validação do processo',
  stability_follow_up: 'Acompanhamento de estabilidade',
  investigation: 'Investigação interna',
  other: 'Outro',
}
export const plans = {
  hold_until_release: 'Reter até libertação',
  release_if_compliant: 'Libertar se conforme',
  investigate_before_release: 'Investigar antes de libertar',
  trend_only: 'Apenas tendência',
}
export const decisionNames = { ...finalDecisionLabels, pending: 'Por decidir', review_due: 'Reavaliação pendente', review_completed: 'Revisão técnica concluída' }
export const decisionTones = {
  released: 'ok', review_due: 'bad', rejected: 'bad', quarantined: 'wait', investigation_required: 'bad', trend_recorded: 'done', review_completed: 'run',
}
export const stageNames = {
  no_analysis: 'Sem análise', counter: 'Contra-análise', pending_results: 'Sem resultados', insertion: 'Por inserir', verification: 'Por verificar', approval: 'Por aprovar', approved: 'Aprovados',
}
export const gateTones = {
  ready_for_release: 'ok', requires_review: 'wait', awaiting_approval: 'run', inactive: 'done', trend_only: 'neutral',
}

export function disposition(sample) {
  if (sample.status === 'CANCELADO') return { label: 'Cancelada', tone: 'done' }
  if (sample.retention_status === 'discarded') return { label: 'Descartada', tone: 'done' }
  return { label: decisionNames[sample.decision] || 'Por decidir', tone: decisionTones[sample.decision] || 'neutral' }
}

export function decisionOptions(gate) {
  if (!gate.can_change) return []
  const allowed = new Set(gate.allowed_decisions || [])
  const options = Object.entries(finalDecisionLabels).map(([value, label]) => ({ value, label, disabled: !allowed.has(value) }))
  if (allowed.has('review_completed')) options.unshift({ value: 'review_completed', label: 'Concluir revisão técnica' })
  return options
}

export function resultTotal(totals) {
  return Math.max(totals?.expected || 0, (totals?.results || 0) + (totals?.missing || 0))
}

export function missingByProfile(missing = []) {
  const groups = new Map()
  for (const { profile, parameter } of missing) {
    if (!groups.has(profile)) groups.set(profile, [])
    groups.get(profile).push(parameter)
  }
  return Array.from(groups, ([profile, parameters]) => ({ profile, parameters }))
}

export function progressSteps(totals) {
  const total = resultTotal(totals)
  return [['inserted', 'Inseridos'], ['verified', 'Verificados'], ['approved', 'Aprovados']].map(([key, label]) => {
    const count = totals?.[key] || 0
    return { key, label, total, count, percent: total > 0 ? Math.min(100, 100 * count / total) : 0, complete: total > 0 && count === total }
  })
}
