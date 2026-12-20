import { daysUntil } from '../Utils/presentation.mjs'

/** The words, tones and order of a management review, shared by its agenda and dossier. */
export const reviewStages = {
  planned: { label: 'Agendada', tone: 'neutral' },
  in_progress: { label: 'Em curso', tone: 'run' },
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
export const missingToConclude = draft => [
  !draft.summary?.trim() && 'a conclusão',
  !draft.decisions?.trim() && 'as decisões',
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
