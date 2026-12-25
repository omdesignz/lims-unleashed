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

export function auditEvidenceError(files) {
  if (files.length > 10) return 'Escolha até 10 ficheiros de cada vez.'
  if (files.some(file => file.size > 10 * 1024 * 1024)) return 'Cada ficheiro pode ter até 10 MB.'
  if (files.some(file => !file.size)) return 'Retire os ficheiros vazios.'
  return ''
}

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

export const findingTone = review => {
  if (review.done) return 'ok'
  if (review.late || review.stage === 'rework') return 'bad'
  if (['plan', 'link', 'confirm', 'review', 'verify'].includes(review.stage)) return 'wait'
  return 'run'
}

const fold = text => String(text ?? '').normalize('NFD').replace(/\p{M}/gu, '').toLowerCase()

export function matchesAudit(audit, only, search) {
  if (only === 'mine' && !audit.mine) return false
  if (only === 'late' && !audit.late) return false
  if (only === 'pending' && !audit.pending) return false
  if (only in auditStates && only !== audit.status) return false
  const fields = [audit.reference, audit.title, audit.department, audit.lead, audit.auditee, ...(audit.team || [])]
  return fold(fields.join(' ')).includes(fold(search.trim()))
}

export function matchesQuestion(check, only, search) {
  if (only && (only === 'open' ? check.verdict : check.verdict !== only)) return false
  return fold([check.reference, check.clause, check.question, check.evidence, check.answered_by, ...(check.files || []).map(file => file.name)].join(' ')).includes(fold(search.trim()))
}

/** Resume in checklist order, including questions skipped earlier. */
export function nextUnanswered(checks, currentId) {
  const index = checks.findIndex(check => check.id === currentId)
  return [...checks.slice(index + 1), ...checks.slice(0, Math.max(0, index))].find(check => !check.verdict) ?? null
}

/** Scheduling conflicts are useful warnings, since a team may work on several audits in a day. */
export function schedulingConflicts(plan, schedule, people) {
  if (!plan.planned_from) return []
  const end = plan.planned_until || plan.planned_from
  const team = item => [item.auditee_id, item.lead_auditor_id, ...(item.auditor_ids ?? [])].filter(Boolean).map(Number)
  const ids = team(plan)
  return schedule.flatMap(other => {
    if (other.id === plan.id || other.planned_from > end || other.planned_until < plan.planned_from) return []
    const overlap = team(other)
    const members = people.filter(person => ids.includes(person.id) && overlap.includes(person.id))
    return members.length ? [{ ...other, names: members.map(member => member.name).join(', ') }] : []
  })
}

/** Only planning information may be carried into the next cycle. */
export function repeatPlan(audit, people) {
  const active = id => people.some(person => person.id === Number(id))
  return {
    copy_from: audit.id, copy_revision: audit.revision, reference: audit.reference, questions: audit.questions,
    title: audit.title, kind: audit.kind, criteria: audit.criteria, scope: audit.scope, objectives: audit.objectives, agenda: audit.agenda,
    department_id: audit.department_id, external_auditor: audit.external_auditor,
    lead_auditor_id: active(audit.lead_auditor_id) ? audit.lead_auditor_id : null,
    auditee_id: active(audit.auditee_id) ? audit.auditee_id : null, auditor_ids: (audit.auditor_ids ?? []).map(Number).filter(active),
  }
}

export function auditStep(audit, checks, today) {
  const open = checks.filter(check => !check.verdict).length
  const loose = checks.filter(check => check.verdict === 'nonconform' && !check.non_conformity && !check.follow_up?.linked)
  const pending = checks.filter(check => check.follow_up && !check.follow_up.done)
  if (audit.status === 'cancelled') return { text: 'A auditoria foi cancelada.', actions: ['reopen'] }
  if (audit.status === 'closed') {
    if (pending.length) return {
      text: pending.length === 1 ? 'Relatório encerrado. Falta concluir o seguimento de uma constatação.' : 'Relatório encerrado. Faltam acompanhar ' + pending.length + ' constatações.',
      actions: ['follow'],
    }
    const waiting = checks.filter(check => !check.follow_up && check.non_conformity && check.non_conformity.status !== 'closed').length
    return waiting ? { text: waiting === 1 ? 'Falta encerrar a não conformidade que saiu desta auditoria.' : 'Falta encerrar ' + waiting + ' não conformidades que saíram desta auditoria.', actions: [] } : null
  }
  if (!audit.lead) return { text: 'Indique quem faz a auditoria.', actions: ['edit'] }
  if (!checks.length) return { text: 'Escolha as cláusulas e acrescente as questões da auditoria.', actions: ['starter'] }
  if (audit.status === 'planned') return { text: audit.planned_from < today ? 'Estava prevista para ' + formatDate(audit.planned_from) + ' e ainda não começou.' : 'Início previsto para ' + formatDate(audit.planned_from) + '.', actions: ['start'] }
  if (open) return { text: open === 1 ? 'Falta responder a uma questão.' : 'Falta responder a ' + open + ' questões.', actions: ['answer'] }
  if (loose.length) return { text: 'Abra ou ligue uma não conformidade para ' + loose[0].reference + '.', actions: ['follow'] }
  return { text: 'Todas as questões têm resposta. Registe a conclusão da auditoria.', actions: ['close'] }
}
