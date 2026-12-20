import { formatDate } from '../Utils/presentation.mjs'

export const likelihoods = ['Rara', 'Pouco provável', 'Possível', 'Provável', 'Quase certa']
export const impacts = ['Mínimo', 'Pequeno', 'Moderado', 'Grande', 'Muito grande']
export const levels = {
  low: { label: 'Baixo', tone: 'neutral' },
  medium: { label: 'Médio', tone: 'run' },
  high: { label: 'Alto', tone: 'wait' },
  critical: { label: 'Crítico', tone: 'bad' },
}

/** The same thresholds as App\Models\QualityRisk::level(). */
export function levelOf(likelihood, impact) {
  const score = likelihood * impact
  return score >= 15 ? 'critical' : score >= 10 ? 'high' : score >= 5 ? 'medium' : 'low'
}
/** An opportunity is worth more the higher it rates, so it never reads as an alarm. */
export const levelFor = record => (record.kind === 'opportunity' ? { label: { low: 'Pequena', medium: 'Média', high: 'Boa', critical: 'Muito boa' }[record.level], tone: 'run' } : levels[record.level])

/** Rows from the most to the least likely; each cell knows how it rates. */
export const matrix = [5, 4, 3, 2, 1].map(likelihood => ({ likelihood, cells: [1, 2, 3, 4, 5].map(impact => ({ likelihood, impact, level: levelOf(likelihood, impact) })) }))

/** Where a record stands now, or where it should end; without a target it stays where it is. */
export const placeOf = (record, aim = false) => (aim && record.target_likelihood ? [record.target_likelihood, record.target_impact] : [record.likelihood, record.impact])

export const issueText = {
  plan_late: record => `Tratamento em atraso desde ${formatDate(record.due_at)}`,
  review_late: record => `Avaliação em atraso desde ${formatDate(record.next_review_at)}`,
  no_plan: () => 'Sem tratamento definido',
  no_owner: () => 'Sem responsável',
}

/** What to do next about one record. */
export function riskStep(risk) {
  if (risk.status === 'closed') return { text: `Encerrado a ${formatDate(risk.closed_at)}.`, action: 'reopen' }
  if (risk.issues.includes('no_owner')) return { text: 'Escolha quem acompanha este registo.', action: 'edit' }
  if (risk.issues.includes('no_plan')) return { text: 'É um risco alto e ainda não tem tratamento. Escreva o que se vai fazer.', action: 'edit' }
  if (risk.issues.includes('plan_late')) return { text: `O tratamento devia estar feito a ${formatDate(risk.due_at)}. Avalie de novo quando estiver.`, action: 'rate' }
  if (risk.issues.includes('review_late')) return { text: `Devia ter sido avaliado a ${formatDate(risk.next_review_at)}.`, action: 'rate' }
  if (risk.has_plan && !risk.plan_done_at) return { text: risk.due_at ? `O tratamento está previsto até ${formatDate(risk.due_at)}. Avalie de novo quando estiver feito.` : 'Avalie de novo quando o tratamento estiver feito.', action: 'rate' }
  return null
}
