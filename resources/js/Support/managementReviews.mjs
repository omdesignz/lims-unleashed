import { daysUntil, shiftCalendarDay } from '../Utils/presentation.mjs'

/** The words, tones and order of a management review, shared by its agenda and dossier. */
export const reviewStages = {
  planned: { label: 'Agendada', tone: 'neutral' },
  in_progress: { label: 'Em curso', tone: 'run' },
  approval: { label: 'Para aprovação', tone: 'wait' },
  completed: { label: 'Concluída', tone: 'ok' },
}

/** "Hoje", "daqui a 3 dias", "há 12 dias": how far a review date is, in calendar days. */
export function reviewDistance(date, today = new Date()) {
  const days = daysUntil(date, today)
  if (days === null) return ''
  if (days === 0) return 'Hoje'
  if (days === 1) return 'Amanhã'
  if (days === -1) return 'Ontem'
  const span = Math.abs(days) >= 60 ? `${Math.round(Math.abs(days) / 30)} meses` : `${Math.abs(days)} dias`
  return days > 0 ? `Daqui a ${span}` : `Há ${span}`
}

/** A laboratory that goes more than a year without a concluded review has a gap to explain. */
export function reviewGap(lastReviewDate, today = new Date()) {
  if (!lastReviewDate) return null
  const days = daysUntil(lastReviewDate, today)
  return days !== null && days < -365 ? Math.abs(days) : null
}

/** What the conclusion still needs; an empty list means it can be signed. */
export const missingToConclude = (draft, tracked = 0) => [
  !draft.summary?.trim() && 'a conclusão',
  !draft.decisions?.trim() && !tracked && 'as decisões',
  !draft.approved_by_id && 'quem aprova',
].filter(Boolean)

/** Joins words the way a sentence does: "a conclusão, as decisões e quem aprova". */
export const listed = words => words.length < 2 ? words.join('') : `${words.slice(0, -1).join(', ')} e ${words.at(-1)}`

/** Each decision stands on its own line, so the next review can go through them one by one. */
export const decisionLines = text => String(text ?? '').split(/\r?\n/).map(line => line.replace(/^\s*[-•*]\s*/, '').trim()).filter(Boolean)

/** Reviews grouped by the year they belong to, in the order they came. */
export function byYear(reviews) {
  const years = new Map()
  for (const review of reviews) {
    const year = String(review.review_date ?? '').slice(0, 4) || 'Sem data'
    years.set(year, [...(years.get(year) ?? []), review])
  }
  return [...years].map(([year, records]) => ({ year, records }))
}

export const decisionTones = {
  proposed: 'neutral', open: 'run', implemented: 'wait', rework: 'bad', verified: 'ok', withdrawn: 'neutral',
}

export function reviewTopics(inputs, correctiveActions, previous) {
  const priority = ['internal_qc', 'charts', 'audits', 'non_conformities', 'corrective_actions', 'previous', 'risks']
  return [...inputs, correctiveActions, previous].filter(Boolean).map(topic => ({
    ...topic, primary: priority.includes(topic.key),
    delta: topic.previous_value == null ? null : topic.value - topic.previous_value,
  })).sort((a, b) => Number(Boolean(b.changed)) - Number(Boolean(a.changed)) || Number(b.primary) - Number(a.primary)
    || Number(Boolean(b.alert)) - Number(Boolean(a.alert)) || priority.indexOf(a.key) - priority.indexOf(b.key))
}

export function remainingInputs(topics, except = null) {
  return topics.filter(topic => topic.key !== except && (topic.changed || !topic.assessment))
}

export function inputsWithoutDecision(topics, decisions) {
  const linked = new Set(decisions.filter(item => item.state !== 'withdrawn').map(item => item.input_key))
  return topics.filter(topic => topic.assessment?.assessment === 'attention' && !linked.has(topic.key))
}

export function changedDecisionSources(captured = [], commitments = []) {
  const sources = new Map(captured.filter(item => item.source).map(item => [item.id, item.source]))
  return commitments.filter(item => {
    const source = sources.get(item.id)
    return item.state === 'proposed' && !item.restricted && source
      && ['reference', 'title', 'state'].some(key => source[key] !== item.source?.[key])
  })
}

export function reviewInputState(topic) {
  if (topic.changed) return { label: 'Rever alteração', tone: 'bad' }
  if (topic.assessment?.assessment === 'attention') return { label: 'Intervir', tone: 'wait' }
  if (topic.assessment?.assessment === 'not_applicable') return { label: 'Não aplicável', tone: 'neutral' }
  if (topic.assessment) return { label: 'Analisada', tone: 'ok' }
  return topic.alert ? { label: 'Atenção', tone: 'bad' } : { label: 'Por analisar', tone: 'neutral' }
}

export function decisionOptions(item, { canEdit, canWork, writable }) {
  if (!canWork) return []
  if (item.state === 'proposed') return canEdit && writable && !item.restricted ? ['edit', 'discard'] : []
  if (['verified', 'withdrawn'].includes(item.state)) return canEdit ? ['reopen'] : []
  if (!canEdit && !item.mine) return []
  const implementing = item.state === 'open' || item.state === 'rework'
  return [
    ...(implementing ? ['implement'] : []),
    ...(canEdit && item.state === 'implemented' ? [...(item.blocked ? [] : ['verify']), 'rework'] : []),
    'note', ...(canEdit ? ['reassign', 'withdraw'] : []),
  ]
}

export function decisionDates(today, meeting, dueIn, verifyIn) {
  const start = meeting > today ? meeting : today
  return { due_on: shiftCalendarDay(start, dueIn), verify_on: shiftCalendarDay(start, verifyIn) }
}

export function missingForApproval(review, decisions, topics, today) {
  const active = decisions.filter(item => item.state !== 'withdrawn')
  return [
    ...missingToConclude(review, active.length),
    !review.conducted_by_id && 'quem conduziu a reunião',
    topics.some(topic => topic.changed) && 'a revisão das entradas alteradas',
    (review.review_date > today || review.period_to > today) && 'a data da reunião ou o fim do período',
  ].filter(Boolean)
}

export function reviewErrors(form) {
  return {
    onHttpException: () => { form.setError('request', 'Não foi possível guardar. Confirme se ainda tem acesso e se o registo está actualizado.'); return false },
    onNetworkError: () => { form.setError('request', 'Ligação interrompida. Confirme se o registo foi guardado.'); return false },
  }
}
