import { daysUntil } from '../Utils/presentation.mjs'

/** The words and tones of a supplier's qualification, shared by the register and the form. */
export const decisions = {
  approved: { label: 'Aprovado', tone: 'ok', guidance: 'Autoriza apenas o âmbito avaliado.' },
  conditional: { label: 'Condicional', tone: 'wait', guidance: 'Exige medidas, um prazo e verificação.' },
  suspended: { label: 'Suspenso', tone: 'bad', guidance: 'Interrompe a contratação até nova decisão.' },
  rejected: { label: 'Rejeitado', tone: 'bad', guidance: 'Impede novas compras e intervenções.' },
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

export const scopes = { supply: 'Artigos e materiais', maintenance: 'Manutenção', calibration: 'Calibração externa' }
export const phases = { legacy: 'Registo anterior', draft: 'Rascunho', pending: 'Por decidir', returned: 'A corrigir', decided: 'Decisão registada', cancelled: 'Cancelada' }
export const supplierEvidence = {
  deliveries: { label: 'Linhas recebidas', group: 'orders' },
  punctuality: { label: 'Entregas com prazo', group: 'orders' },
  overdue_lines: { label: 'Linhas em atraso', group: 'orders' },
  services: { label: 'Serviços executados', group: 'tasks' },
  failed_calibrations: { label: 'Calibrações rejeitadas', group: 'tasks' },
  deviations: { label: 'Desvios na recepção', group: 'cases' },
  reported: { label: 'NC registadas', group: 'cases' },
  unresolved: { label: 'NC por verificar', group: 'cases' },
}

export function evidenceAvailable(metric, can) {
  const group = supplierEvidence[metric]?.group
  return Boolean(group && can?.[group === 'tasks' ? 'services' : group])
}

export const measures = { open: 'Medidas por executar', verification: 'Eficácia por verificar', verified: 'Eficácia verificada' }

export const isPreparation = assessment => ['draft', 'pending', 'returned'].includes(assessment?.phase)
export const isEditable = (assessment, can) => ['draft', 'returned'].includes(assessment?.phase)
  && (can.edit || (can.add && can.actor === assessment.assessed_by_user_id))
export const independent = (assessment, can) => can.edit && (!can.otherReviewer ||
  can.actor !== (assessment?.action_state === 'verification' ? assessment.followed_by_id : assessment?.assessed_by_user_id))
export const awaitingAction = row => ['open', 'verification'].includes(row?.action_state)
export const scopeNames = list => (list ?? []).map(key => scopes[key]).filter(Boolean).join(' · ')
export const serviceScope = code => ['CAL_INT', 'CAL_EXT'].includes(code) ? 'calibration' : 'maintenance'

export function usage(card, scope) {
  if (!card) return null
  const blocked = card.blocked?.[scope] || card.reason
  const status = card.current?.status
  const warning = card.warning || (card.pending ? 'Existe uma reavaliação em curso.' : null)
  return {
    blocked: Boolean(blocked),
    tone: blocked ? 'bad' : warning ? 'wait' : decisions[status]?.tone || 'neutral',
    label: blocked ? 'Contratação bloqueada' : decisions[status]?.label || 'Sem avaliação',
    message: blocked || warning,
    scope: scopes[scope],
  }
}

export function operationalLabel(entry) {
  if (entry.archived) return { label: 'Arquivado', tone: 'neutral' }
  if (entry.current?.held_at) return decisions.suspended
  if (['rejected', 'suspended'].includes(entry.current?.status)) return decisions[entry.current.status]
  if (entry.isBlocked) return { label: 'Bloqueado', tone: 'bad' }
  return decisions[entry.current?.status] || { label: 'Sem avaliação', tone: 'neutral' }
}

/** Match the active decision supplied by the lab. Open work and cancelled drafts never enter the score trend. */
export function bySupplier(assessments, suppliers = [], today = new Date(), performance = {}) {
  const groups = new Map(suppliers.map(supplier => [supplier.id, { ...supplier, history: [] }]))
  for (const assessment of assessments) {
    const key = assessment.inventory_item_supplier_id
    if (!groups.has(key)) groups.set(key, { ...assessment.supplier, id: key, name: assessment.supplier?.name ?? 'Fornecedor removido', history: [] })
    groups.get(key).history.push(assessment)
  }
  return [...groups.values()].map(group => {
    const { history, qualification } = group
    const signed = history.filter(row => !row.phase || ['legacy', 'decided'].includes(row.phase))
    const current = (qualification ? signed.find(row => row.id === qualification.current?.id) : signed.find(row => row.is_active)) ?? null
    const work = history.find(isPreparation) ?? null
    const actions = history.filter(awaitingAction).sort((a, b) => String(a.follow_up_due_at).localeCompare(String(b.follow_up_due_at)))
    const action = actions[0] ?? null
    const days = daysUntil(current?.next_review_at, today)
    const remaining = daysUntil(action?.follow_up_due_at, today)
    const metrics = performance[group.id] ?? {}
    const archived = Boolean(group.deleted_at)
    const isBlocked = !archived && Boolean(qualification?.reason || current?.held_at || ['suspended', 'rejected'].includes(current?.status))
    const isLate = days !== null && days < 0
    const actionLate = remaining !== null && remaining < 0
    const isDue = days !== null && days <= REVIEW_AHEAD
    const alert = Boolean(metrics.unresolved || metrics.failed_calibrations || metrics.overdue_lines || metrics.deviations || metrics.rejected_lots ||
      (metrics.on_time_rate != null && metrics.on_time_rate < 85))
    const priority = archived ? 9 : actionLate || metrics.critical ? 0 : ['pending', 'returned'].includes(work?.phase) ? 1 :
      action || isLate ? 2 : isBlocked || alert ? 3 : isDue || work ? 4 : current ? 5 : 6
    return {
      ...group, current, work, action, actions, metrics, archived, alert, priority,
      previous: history.filter(({ id }) => id !== current?.id),
      scores: [...signed].reverse().map(({ total_score }) => total_score),
      signed, reviewDays: days, actionLate, isDue, isLate,
      isRisky: ['high', 'critical'].includes(current?.risk_level), isBlocked,
    }
  }).sort((a, b) => a.priority - b.priority || (a.reviewDays ?? Infinity) - (b.reviewDays ?? Infinity) || a.name.localeCompare(b.name, 'pt'))
}

export const supplierScopes = {
  all: row => !row.archived,
  pending: row => !row.archived && Boolean(row.work),
  actions: row => !row.archived && Boolean(row.action),
  due: row => !row.archived && row.isDue,
  risk: row => !row.archived && row.isRisky,
  blocked: row => !row.archived && row.isBlocked,
  unassessed: row => !row.archived && !row.current && !row.work,
  alert: row => !row.archived && row.alert,
  archived: row => row.archived,
}

export const suggestedRecord = entry => (entry.actionLate && entry.action) || entry.work || entry.action || entry.current || entry.history[0]

export function performanceSummary(metrics) {
  const { deliveries = 0, on_time_rate: rate, services = 0, cases = 0, rejected_lots: rejected = 0 } = metrics || {}
  return [
    deliveries ? deliveries + (deliveries === 1 ? ' linha recebida' : ' linhas recebidas') : null,
    rate != null ? rate + '% no prazo' : null,
    services ? services + (services === 1 ? ' serviço' : ' serviços') : null,
    cases ? cases + (cases === 1 ? ' desvio' : ' desvios') : null,
    rejected ? rejected + (rejected === 1 ? ' lote rejeitado no controlo' : ' lotes rejeitados no controlo') : null,
  ].filter(Boolean).join(' · ') || 'Sem actividade nos últimos 12 meses'
}

/** What the orders of the last year say, in one sentence; empty when there were none. */
export function performanceNote(performance) {
  if (!performance?.deliveries) return ''
  const deliveries = performance.deliveries === 1 ? '1 entrega no último ano' : `${performance.deliveries} entregas no último ano`
  const punctuality = performance.on_time_rate == null ? '' : `, ${performance.on_time_rate}% a tempo`
  const deviations = performance.deviations ? `, ${performance.deviations} com não conformidade` : ', nenhuma com não conformidade'
  const rejected = performance.rejected_lots
    ? `. O controlo interno rejeitou ${performance.rejected_lots === 1 ? '1 lote' : `${performance.rejected_lots} lotes`}` : ''
  return `${deliveries}${punctuality}${deviations}${rejected}.`
}
