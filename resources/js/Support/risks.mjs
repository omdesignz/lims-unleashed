import { formatDate } from '../Utils/presentation.mjs'

export const likelihoods = ['Rara', 'Pouco provável', 'Possível', 'Provável', 'Quase certa']
export const impacts = ['Mínimo', 'Pequeno', 'Moderado', 'Grande', 'Muito grande']
export const levels = {
  unrated: { label: 'Por avaliar', tone: 'neutral' },
  low: { label: 'Baixo', tone: 'neutral' },
  medium: { label: 'Médio', tone: 'run' },
  high: { label: 'Alto', tone: 'wait' },
  critical: { label: 'Crítico', tone: 'bad' },
}

/** The same thresholds as App\Models\QualityRisk::level(). */
export function levelOf(likelihood, impact) {
  if (!likelihood || !impact) return 'unrated'
  const score = likelihood * impact
  return score >= 15 ? 'critical' : score >= 10 ? 'high' : score >= 5 ? 'medium' : 'low'
}
/** An opportunity is worth more the higher it rates, so it never reads as an alarm. */
export const levelFor = record => (record.kind === 'opportunity' && record.level !== 'unrated' ? { label: { low: 'Pequena', medium: 'Média', high: 'Boa', critical: 'Muito boa' }[record.level], tone: 'run' } : levels[record.level])

/** Rows from the most to the least likely; each cell knows how it rates. */
export const matrix = [5, 4, 3, 2, 1].map(likelihood => ({ likelihood, cells: [1, 2, 3, 4, 5].map(impact => ({ likelihood, impact, level: levelOf(likelihood, impact) })) }))

/** Where a record stands now, or where it should end; without a target it stays where it is. */
export const placeOf = (record, aim = false) => (aim && record.target_likelihood ? [record.target_likelihood, record.target_impact] : [record.likelihood, record.impact])

export const issueText = {
  plan_late: record => `Tratamento em atraso desde ${formatDate(record.due_at)}`,
  review_late: record => `Avaliação em atraso desde ${formatDate(record.next_review_at)}`,
  no_plan: () => 'Sem tratamento definido',
  no_owner: () => 'Responsável por atribuir',
  no_reviewer: () => 'Substituir o verificador',
  measure_owner: () => 'Reatribuir medida',
  outdated: () => 'A origem mudou após a decisão',
  verify_late: () => 'Verificação em atraso',
  measure_late: () => 'Medida em atraso',
  ineffective: () => 'Eficácia não demonstrada',
}

/** What to do next about one record. */
export function riskStep(risk) {
  if (risk.outdated && risk.closed_at) return { text: 'A evidência mudou depois do encerramento. Reabra o registo para rever a decisão.', action: 'reopen' }
  if (risk.status === 'closed') return { text: `Encerrado a ${formatDate(risk.closed_at)}.`, action: 'reopen' }
  if (risk.stage === 'assess') return { text: 'Registe a probabilidade e ' + (risk.kind === 'risk' ? 'o impacto previsto.' : 'o benefício esperado.'), action: 'rate' }
  if (risk.issues.includes('no_reviewer')) return { text: 'Escolha um verificador com acesso a este laboratório.', action: 'edit' }
  if (risk.issues.includes('no_owner')) return { text: 'Escolha quem acompanha este registo.', action: 'edit' }
  if (risk.issues.includes('no_plan')) return { text: 'É um risco alto e ainda não tem tratamento. Escreva o que se vai fazer.', action: 'edit' }
  if (risk.stage === 'plan' || risk.missing?.length) {
    const fields = (risk.missing || []).map(key => risk.kind === 'opportunity' && key === 'target_impact' ? 'o benefício pretendido' : planFields[key]).filter(Boolean)
    return { text: fields.length ? 'Falta definir ' + fields.join(', ') + '.' : 'Complete o plano antes de avançar.', action: 'edit' }
  }
  if (risk.issues.includes('measure_owner')) return { text: 'Reatribua as medidas que ficaram sem responsável activo.', action: 'measures' }
  if (risk.pending_count) return { text: risk.pending_count === 1 ? 'Falta concluir uma medida do plano.' : 'Falta concluir ' + risk.pending_count + ' medidas do plano.', action: 'measures' }
  if (['verify', 'disposition', 'recheck'].includes(risk.stage)) {
    if (risk.blocked) return { text: risk.restricted ? 'A verificação requer acesso aos registos associados.' : 'Confirme o seguimento na origem antes de concluir.', action: 'sources' }
    if (['accept', 'decline'].includes(risk.treatment)) return { text: 'Registe o fundamento da decisão e o seguimento previsto.', action: 'decide' }
    return { text: risk.outdated ? 'A evidência na origem mudou. Confirme novamente a eficácia.' : 'Compare o resultado observado com a meta e o critério de eficácia.', action: 'verify' }
  }
  if (risk.stage === 'monitor') return { text: risk.issues.includes('review_late') ? issueText.review_late(risk) + '. Actualize a avaliação antes de encerrar.' : 'Próxima avaliação a ' + formatDate(risk.next_review_at) + '.', action: 'rate' }
  if (risk.stage === 'rework') return { text: 'Reveja o plano e apresente nova evidência de execução.', action: 'implement' }
  if (risk.stage === 'implement') return { text: 'Documente a execução do plano previsto até ' + formatDate(risk.due_at) + '.', action: 'implement' }
  if (risk.issues.includes('plan_late')) return { text: `O tratamento devia estar feito a ${formatDate(risk.due_at)}. Avalie de novo quando estiver.`, action: 'rate' }
  if (risk.issues.includes('review_late')) return { text: `Devia ter sido avaliado a ${formatDate(risk.next_review_at)}.`, action: 'rate' }
  if (risk.has_plan && !risk.plan_done_at) return { text: risk.due_at ? `O tratamento está previsto até ${formatDate(risk.due_at)}. Avalie de novo quando estiver feito.` : 'Avalie de novo quando o tratamento estiver feito.', action: 'rate' }
  return null
}

export const planFields = {
  owner_id: 'o responsável', treatment: 'a estratégia', plan: 'o plano', due_at: 'o prazo',
  target_likelihood: 'a probabilidade pretendida', target_impact: 'o impacto pretendido',
  criterion: 'o critério de eficácia', verify_on: 'a data de verificação',
}

export function targetMet(risk, likelihood, impact) {
  if (!likelihood || !impact || !risk.target) return null
  return risk.kind === 'opportunity' ? likelihood * impact >= risk.target : likelihood * impact <= risk.target
}

export function canTakeRiskStep(risk, action, canManage, canWork) {
  if (['sources', 'measures'].includes(action)) return true
  if (!canWork) return false
  if (action === 'implement') return risk.can_implement
  if (['verify', 'decide'].includes(action)) return risk.can_verify
  return canManage
}

export function riskSourceOptions(records, connections) {
  return records.filter(item => !connections.some(link => link.id === item.id && link.type === item.type))
    .map(source => ({ label: source.reference + ' · ' + source.title, optionDetail: source.state, value: source.id, source }))
}

export function riskJourney(risk, initial) {
  const disposition = ['accept', 'decline'].includes(risk.treatment)
  const stage = risk.stage
  const current = ({ assess: 0, plan: 1, implement: 1, rework: 1, verify: 2, recheck: 2, disposition: 2, monitor: 3, closed: 4 })[stage]
  const target = risk.target && ((risk.kind === 'opportunity' ? '≥ ' : '≤ ') + risk.target)
  const date = value => value ? formatDate(value) : 'Por definir'
  return [
    ['Avaliação', risk.score ? risk.score + ' / 25' : 'Por avaliar', initial ? 'Inicial ' + initial : 'Sem avaliação'],
    [risk.kind === 'opportunity' ? 'Aproveitamento' : 'Tratamento', disposition ? (risk.treatment === 'accept' ? 'Aceitar' : 'Não seguir') : risk.plan_done_at ? 'Executado' : risk.measure_count ? (risk.measure_count - risk.pending_count) + ' de ' + risk.measure_count + ' medidas' : risk.has_plan ? 'Em preparação' : 'Por definir', disposition ? risk.owner : date(risk.plan_done_at || risk.due_at)],
    [disposition ? 'Decisão' : 'Eficácia', risk.outdated ? 'Por rever' : risk.outcome === 'ineffective' ? 'Sem eficácia' : risk.verified_at ? 'Confirmada' : risk.outcome === 'accepted' ? 'Aceite' : risk.outcome === 'declined' ? 'Não prosseguir' : target ? 'Meta ' + target : 'Por decidir', disposition ? risk.reviewer : date(risk.verified_at || risk.verify_on)],
    ['Seguimento', stage === 'closed' ? 'Encerrado' : risk.outdated ? 'Rever origem' : 'Reavaliar', date(stage === 'closed' ? risk.closed_at : risk.next_review_at)],
  ].map(([label, title, note], index) => ({ label, title, note, state: index === current ? 'current' : index < current ? 'done' : 'future' }))
}

export function riskGroups(rows) {
  return [
    ['risk', 'Riscos', rows.filter(row => row.kind === 'risk' && row.status === 'open')],
    ['opportunity', 'Oportunidades', rows.filter(row => row.kind === 'opportunity' && row.status === 'open')],
    ['closed', 'Encerrados', rows.filter(row => row.status === 'closed')],
  ]
}

/** A task can be due to someone other than the person responsible for the overall plan. */
export function riskTaskOwner(row) {
  if (row.task === 'measure') return row.measure_owner
  if (row.task === 'verify' || row.stage === 'disposition') return row.reviewer || 'Gestor de riscos'
  return row.owner
}

function priority(row) {
  if (row.outdated || row.stage === 'rework') return 0
  if (row.kind === 'risk' && row.score >= 10 && (row.stage === 'plan' || row.issues?.includes('no_plan'))) return 0
  if (row.late) return 1
  if (['verify', 'disposition'].includes(row.stage)) return 2
  if (row.stage === 'assess') return 3
  return 4
}

export function riskList(rows, area, cell, aim, order) {
  const listed = rows.filter(row => (!area || row.area === area) && (!cell || placeOf(row, aim).join('-') === cell))
  const deadline = row => row.deadline || '9999-12-31'
  return listed.sort((a, b) => {
    if (order === 'deadline') return deadline(a).localeCompare(deadline(b))
    if (order === 'score') return b.score - a.score
    return priority(a) - priority(b) || b.score - a.score || deadline(a).localeCompare(deadline(b))
  })
}
