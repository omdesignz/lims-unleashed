import { formatDate } from '../Utils/presentation.mjs'

export const auditStates = {
  planned: { label: 'Planeada', tone: 'neutral' },
  in_progress: { label: 'A decorrer', tone: 'run' },
  closed: { label: 'Encerrada', tone: 'done' },
  cancelled: { label: 'Cancelada', tone: 'neutral' },
}
export const auditState = audit => (audit.late ? { label: audit.status === 'planned' ? 'Por iniciar' : 'Por encerrar', tone: 'bad' } : auditStates[audit.status])

/** The answers an auditor gives, with the short form used on the buttons. */
export const answers = {
  conform: { short: 'C', label: 'Conforme', tone: 'ok' },
  nonconform: { short: 'NC', label: 'Não conforme', tone: 'bad' },
  observation: { short: 'Obs.', label: 'Observação', tone: 'wait' },
  opportunity: { short: 'OM', label: 'Oportunidade de melhoria', tone: 'run' },
  not_applicable: { short: 'N/A', label: 'Não aplicável', tone: 'neutral' },
}
export const needsEvidence = verdict => ['nonconform', 'observation', 'opportunity'].includes(verdict)

const day = date => Date.parse(`${date}T00:00:00Z`) / 86400000
/** Where an audit falls on the line of its year, in percent; what spills over the year is cut. */
export function span(audit, year) {
  const start = day(`${year}-01-01`)
  const length = day(`${year + 1}-01-01`) - start
  const from = Math.max(0, day(audit.planned_from) - start)
  const until = Math.min(length, day(audit.planned_until) + 1 - start)
  return { left: (from / length) * 100, width: ((until - from) / length) * 100 }
}
export function todayOn(year, today) {
  return Number(today.slice(0, 4)) === year ? span({ planned_from: today, planned_until: today }, year).left : null
}

const compare = (a, b) => {
  const [left, right] = [a, b].map(clause => clause.split('.').map(Number))
  for (let index = 0; index < Math.max(left.length, right.length); index++) if ((left[index] ?? 0) !== (right[index] ?? 0)) return (left[index] ?? 0) - (right[index] ?? 0)
  return 0
}
/** The checklist by clause, in the order of the standard; what belongs to none comes last. */
export function byClause(checks, clauses) {
  const subjects = new Map(clauses.map(item => [item.clause, item.subject]))
  const groups = new Map()
  for (const check of checks) {
    const key = check.family ?? ''
    if (!groups.has(key)) groups.set(key, { clause: key, subject: subjects.get(key) ?? 'Outras questões', checks: [] })
    groups.get(key).checks.push(check)
  }
  return [...groups.values()].sort((a, b) => (a.clause === '') - (b.clause === '') || compare(a.clause, b.clause))
    .map(group => ({ ...group, checks: group.checks.sort((a, b) => a.position - b.position) }))
}

/** What the audit waits for, in one sentence, and the actions that answer it. */
export function auditStep(audit, checks, today) {
  const open = checks.filter(check => !check.verdict).length
  const loose = checks.filter(check => check.verdict === 'nonconform' && !check.non_conformity)
  if (audit.status === 'cancelled') return { text: 'A auditoria foi cancelada.', actions: ['reopen'] }
  if (audit.status === 'closed') {
    const pending = checks.filter(check => check.non_conformity && check.non_conformity.status !== 'closed').length
    return pending ? { text: pending === 1 ? 'Falta encerrar a não conformidade que saiu desta auditoria.' : `Falta encerrar ${pending} não conformidades que saíram desta auditoria.`, actions: [] } : null
  }
  if (!audit.lead) return { text: 'Indique quem faz a auditoria.', actions: ['edit'] }
  if (!checks.length) return { text: 'Prepare a lista de verificação: escolha as cláusulas e acrescente as suas questões.', actions: ['starter'] }
  if (audit.status === 'planned') return { text: audit.planned_from < today ? `Estava prevista para ${formatDate(audit.planned_from)} e ainda não começou.` : `Começa a ${formatDate(audit.planned_from)}. A lista tem ${checks.length} ${checks.length === 1 ? 'questão' : 'questões'}.`, actions: ['start'] }
  if (open) return { text: open === 1 ? 'Falta responder a uma questão.' : `Falta responder a ${open} questões.`, actions: [] }
  if (loose.length) return { text: `Abra ou ligue uma não conformidade para ${loose.map(check => check.reference).join(', ')}.`, actions: [] }
  return { text: 'Todas as questões têm resposta. Escreva a conclusão para encerrar.', actions: ['close'] }
}
