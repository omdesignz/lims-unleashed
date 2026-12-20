import { daysUntil } from '../Utils/presentation.mjs'

/** The words and tones of a supplier's qualification, shared by the register and the form. */
export const decisions = {
  approved: { label: 'Aprovado', tone: 'ok', guidance: 'Pode comprar sem restrições.' },
  conditional: { label: 'Condicional', tone: 'wait', guidance: 'Pode comprar, com acções por cumprir.' },
  suspended: { label: 'Suspenso', tone: 'bad', guidance: 'Bloqueia novos pedidos até nova avaliação.' },
  rejected: { label: 'Rejeitado', tone: 'bad', guidance: 'Bloqueia novos pedidos. Não volta à lista.' },
}

export const risks = {
  low: { label: 'Baixo', tone: 'ok' },
  medium: { label: 'Médio', tone: 'neutral' },
  high: { label: 'Elevado', tone: 'wait' },
  critical: { label: 'Crítico', tone: 'bad' },
}

export const scoreFields = [
  { key: 'delivery_score', label: 'Entrega', hint: 'Cumpre datas e quantidades.' },
  { key: 'quality_score', label: 'Qualidade', hint: 'O que chega está conforme.' },
  { key: 'compliance_score', label: 'Documentação', hint: 'Certificados e fichas a tempo.' },
  { key: 'responsiveness_score', label: 'Resposta', hint: 'Resolve quando algo falha.' },
]

/** Same rule as the server: the mean of what was scored, out of 100. */
export function totalScore(scores) {
  const given = scoreFields.map(({ key }) => Number(scores[key])).filter(value => value >= 1 && value <= 5)
  return given.length ? Math.round((given.reduce((sum, value) => sum + value, 0) / given.length) * 20) : null
}

/** Days before its date that a review starts asking for attention. */
export const REVIEW_AHEAD = 30

/**
 * One entry per supplier: the assessment in force, the ones before it and the trend.
 * Suppliers nobody assessed yet come last, so they are not forgotten.
 */
export function bySupplier(assessments, suppliers = [], today = new Date()) {
  const groups = new Map()
  for (const assessment of assessments) {
    const key = assessment.inventory_item_supplier_id
    if (!groups.has(key)) groups.set(key, { id: key, name: assessment.supplier?.name ?? 'Fornecedor removido', history: [] })
    groups.get(key).history.push(assessment)
  }

  const assessed = [...groups.values()].map(group => {
    // The assessments come newest first; the one in force is the newest still active.
    const current = group.history.find(({ is_active }) => is_active) ?? group.history[0]
    const days = daysUntil(current.next_review_at, today)
    return {
      ...group,
      current,
      previous: group.history.filter(({ id }) => id !== current.id),
      scores: [...group.history].reverse().map(({ total_score }) => total_score),
      reviewDays: days,
      isDue: days !== null && days <= REVIEW_AHEAD,
      isLate: days !== null && days < 0,
      isRisky: ['high', 'critical'].includes(current.risk_level),
      isBlocked: ['suspended', 'rejected'].includes(current.status),
    }
  })
  assessed.sort((a, b) => Number(b.isLate) - Number(a.isLate) || (a.reviewDays ?? Infinity) - (b.reviewDays ?? Infinity) || a.name.localeCompare(b.name, 'pt'))

  const unassessed = suppliers.filter(({ id }) => !groups.has(id)).map(({ id, name }) => ({ id, name, history: [], current: null, previous: [], scores: [] }))
  return [...assessed, ...unassessed]
}

export const supplierScopes = {
  all: () => true,
  due: supplier => Boolean(supplier.isDue),
  risk: supplier => Boolean(supplier.isRisky),
  blocked: supplier => Boolean(supplier.isBlocked),
  unassessed: supplier => !supplier.current,
}

/** What the orders of the last year say, in one sentence; empty when there were none. */
export function performanceNote(performance) {
  if (!performance?.deliveries) return ''
  const deliveries = performance.deliveries === 1 ? '1 entrega no último ano' : `${performance.deliveries} entregas no último ano`
  const punctuality = performance.on_time_rate == null ? '' : `, ${performance.on_time_rate}% a tempo`
  const deviations = performance.deviations ? `, ${performance.deviations} com não conformidade` : ', nenhuma com não conformidade'
  return `${deliveries}${punctuality}${deviations}.`
}
