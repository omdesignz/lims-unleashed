import { formatDate } from '../Utils/presentation.mjs'

const fold = text => String(text ?? '').normalize('NFD').replace(/\p{M}/gu, '').trim().toLowerCase()
export const actionLabels = {
  identify: 'Registar necessidade', plan: 'Planear formação', complete: 'Registar formação', assess: 'Avaliar competência',
  authorize: 'Autorizar actividade', return: 'Pedir reforço', cancel: 'Encerrar sem autorizar', reschedule: 'Alterar avaliação',
  review: 'Confirmar impacto', documents: 'Alterar documentos', distribute: 'Enviar para leitura',
  suspend: 'Suspender autorização', resume: 'Reactivar autorização', withdraw: 'Revogar autorização',
  link: 'Associar registo', unlink: 'Retirar pedido',
}

export function attention(plan) {
  const working = plan.open || ['authorized', 'suspended'].includes(plan.status)
  if (working && plan.unavailable) return { trainee: 'Pessoa inactiva', trainer: 'Formador indisponível', assessor: 'Avaliador indisponível' }[plan.unavailable]
  if (working && plan.changed) return 'Revisão documental alterada'
  if (working && plan.unread) return 'Leitura por confirmar'
  if (plan.standing === 'expired' && plan.status === 'authorized') return 'Autorização caducada'
  if (plan.standing?.startsWith('expiring') && plan.status === 'authorized') return 'Renovação próxima'
  return null
}

export function trainingTone(plan) {
  if (plan.late || plan.unavailable || plan.status === 'suspended' || plan.status === 'withdrawn' || plan.standing === 'expired') return 'bad'
  if (attention(plan)) return 'wait'
  if (plan.status === 'authorized') return 'ok'
  if (plan.status === 'planned') return 'run'
  if (plan.open) return 'wait'
  return 'neutral'
}

export function nextTrainingStep(plan, today, operatorId) {
  const can = action => plan.actions.includes(action)
  const result = (text, action = null) => ({ text, action: action && can(action) ? action : null })
  if (!plan.active) return result('A pessoa já não está activa neste laboratório. Verifique a situação antes de prosseguir.')
  if (plan.status === 'cancelled') return result('Plano encerrado sem conceder autorização.')
  if (plan.status === 'withdrawn') return result('A autorização foi revogada. O histórico mantém-se disponível.')
  if (plan.status === 'replaced') return result('Este ciclo foi substituído por uma nova autorização.')
  const trainee = operatorId != null && operatorId === plan.person_id
  if (trainee && plan.unread && Array.isArray(plan.documents) && (plan.open || !plan.authorized_until || plan.authorized_until >= today)) {
    const row = plan.documents.find(item => item.can_confirm && item.current)
    if (row) return { text: 'Leia ' + (row.current.code || row.current.name) + ' · ' + row.current.revision + ' e confirme que compreendeu a revisão.', href: row.current.url }
    if (!plan.changed) return result('Aguarde a distribuição dos documentos para poder confirmar a leitura.')
  }
  if (plan.changed && plan.open) return result('Houve uma alteração documental. Confirme as revisões e actualize a formação antes de prosseguir.', 'documents')
  if (plan.unavailable === 'trainer' || plan.unavailable === 'assessor') {
    const operation = plan.status === 'planned' ? 'plan' : 'reschedule'
    if (can(operation)) return result(attention(plan) + '. Escolha outra pessoa para dar seguimento ao plano.', operation)
    if (!can('complete')) return result(attention(plan) + '. Aguarde a indicação de um substituto.')
  }
  if (plan.status === 'identified') return result(plan.cycle ? 'Defina o reforço de formação e os critérios da nova avaliação.' : 'Defina quem acompanha a formação e como será avaliada.', 'plan')
  if (plan.status === 'planned' && plan.scheduled_on > today) return result('Formação prevista para ' + formatDate(plan.scheduled_on) + ' com ' + plan.trainer + '.')
  if (trainee && plan.status === 'planned') return result('A sessão será registada por ' + plan.trainer + '. A avaliação será feita por ' + plan.assessor + '.')
  if (plan.status === 'planned') return result((plan.trainer || 'Formador') + ' · Registar o que foi realizado e a evidência da formação.', 'complete')
  if (!plan.open && plan.authorized_until && today > plan.authorized_until) return result('A autorização caducou. É necessário concluir uma renovação.')
  if (plan.changed && Array.isArray(plan.documents) && plan.documents.some(row => !row.current)) return result('Há documentos sem edição disponível. Confirme o acesso e reveja o âmbito antes de renovar a autorização.')
  if (plan.unread && can('distribute') && Array.isArray(plan.documents)) {
    const row = plan.documents.find(item => item.can_send)
    if (row) return { text: 'Envie ' + (row.current.code || row.current.name) + ' a ' + plan.name + ' para confirmar a leitura.', action: 'distribute', item: row }
  }
  if (plan.unread) return result('Falta confirmar a leitura dos documentos em vigor. Consulte a secção de documentos.')
  if (plan.status === 'trained') return result((plan.assessor || 'Avaliador') + ' · Compare o desempenho observado com os critérios acordados.', 'assess')
  if (plan.status === 'passed') return result('Avaliação favorável. A actividade ainda aguarda autorização para este âmbito.', 'authorize')
  if (plan.changed) return result('Avalie o impacto da nova revisão. Confirme a competência se o âmbito se mantiver ou inicie nova formação.', 'review')
  if (plan.status === 'suspended') return result('Actividade suspensa. Para retomar, confirme que a causa da suspensão foi resolvida.', 'resume')
  if (plan.standing === 'expired') return result('A autorização caducou. É necessário concluir uma renovação.')
  return result('Autorização válida até ' + formatDate(plan.authorized_until) + '.')
}

export const trainingFilters = {
  mine: row => row.mine && (row.open || Boolean(attention(row))),
  pending: row => row.open,
  assessment: row => row.status === 'trained',
  approval: row => row.status === 'passed',
  late: row => row.late,
  documents: row => row.changed && (row.open || ['authorized', 'suspended'].includes(row.status)),
  valid: row => row.status === 'authorized' && row.active && ['active', 'expiring_soon', 'expiring_critical'].includes(row.standing),
  history: row => !row.open,
}

export function initialCompetenceView({ personal, view, plans, capabilities }) {
  if (personal) return 'training'
  if (view) return view
  return !capabilities.length || plans.some(row => row.open || trainingFilters.documents(row)) ? 'training' : 'matrix'
}

export function visiblePlans(plans, filter, term) {
  const search = fold(term)
  const rank = item => {
    if (item.late) return 0
    if ((item.open && item.unavailable) || trainingFilters.documents(item)) return 1
    if (item.open && item.priority === 'high') return 2
    return item.open ? 3 : 4
  }
  return plans.filter(row => (!filter || trainingFilters[filter]?.(row)) &&
    fold([row.name, row.capability, row.scope, row.department, row.owner, row.reference, row.stage].join(' ')).includes(search))
    .sort((a, b) => rank(a) - rank(b) || (a.deadline || '9999').localeCompare(b.deadline || '9999') || b.id - a.id)
}

export function firstAssessmentDate(plan) {
  return [plan.trained_on, ...plan.documents.map(row => row.read_at?.slice(0, 10))].filter(Boolean).sort().at(-1)
}

export function assessScore(minimum, value) {
  if (value === '' || value == null) return minimum != null ? 'Indique a classificação obtida.' : ''
  const score = Number(value)
  if (!Number.isInteger(score) || score < 0 || score > 100) return 'Indique um número inteiro de 0 a 100.'
  return minimum != null && score < minimum ? 'Abaixo do mínimo de ' + minimum + '%. Indique o reforço necessário.' : ''
}

export function renewalRows(authorizations, plans, people, activities, term = '') {
  const byPerson = new Map(people.map(person => [person.id, person.name]))
  const pending = new Map(plans.filter(row => row.renewal_of_id && row.open).map(row => [row.renewal_of_id, row]))
  const priorities = { suspended: -1, expired: 0, expiring_critical: 1, expiring_soon: 2, active: 3, scheduled: 4 }
  return authorizations.map(row => ({ ...row, name: byPerson.get(row.user_id), label: row.capability === '*' ? 'Todas as actividades' : activities[row.capability] || row.capability, renewal: pending.get(row.id) }))
    .filter(row => fold([row.name, row.label, row.department?.name, row.training_reference, row.capability].join(' ')).includes(fold(term)))
    .sort((a, b) => priorities[a.monitoring_status] - priorities[b.monitoring_status] || (a.authorized_until || '9999').localeCompare(b.authorized_until || '9999'))
}

export function relevantSchedule(form) {
  const { trainer_id, assessor_id, programme, method, criteria, minimum_score, scheduled_on, due_on } = form
  return { trainer_id, assessor_id, programme, method, criteria, minimum_score: minimum_score === '' ? null : minimum_score, scheduled_on, due_on }
}

export function sourcePayload(record) {
  return record ? { source_type: record.type, source_id: record.id, source_revision: record.revision } : {}
}

export function trainingGap(scope, userId) {
  return { capability: scope.capability, department_id: scope.department_id, user_ids: userId ? [userId] : [] }
}

/** Warn about overlapping scopes as soon as the team is known. The server checks again under lock. */
export function trainingConflicts({ people, activities, plans, authorizations }, form, renewalId) {
  const clean = text => String(text ?? '').trim().toLowerCase()
  const entered = clean(form.activity === 'other' ? form.capability : form.activity)
  if (!entered || !form.user_ids.length) return []
  const scope = renewalId ? entered : Object.keys(activities).find(code => clean(activities[code]) === entered) || entered
  const overlaps = (capability, department) => (clean(capability) === scope || capability === '*')
    && (!form.department_id || !department || department === form.department_id)
  const selected = new Set(form.user_ids)
  const conflicts = new Map()
  const byId = new Map(plans.map(plan => [plan.id, plan]))
  for (const grant of authorizations) {
    if (!selected.has(grant.user_id) || grant.id === renewalId || grant.monitoring_status === 'expired') continue
    if (!overlaps(grant.capability, grant.department?.id)) continue
    conflicts.set(grant.user_id, { grant, plan: byId.get(grant.plan_id), department: grant.department?.name })
  }
  for (const plan of plans) {
    if (!plan.open || !selected.has(plan.person_id) || !overlaps(plan.scope, plan.department_id)) continue
    conflicts.set(plan.person_id, { plan, department: plan.department })
  }
  return people.filter(person => conflicts.has(person.id)).map(person => ({ person, ...conflicts.get(person.id) }))
}

export function linkChoice(record) {
  return { value: record.id, label: record.reference + ' · ' + record.name, optionDetail: [record.department, record.stage].filter(Boolean).join(' · '), record }
}

export function canIssueReadings(documents, people, operator) {
  return documents.length > 0 && documents.every(item => item.record.can_distribute) && !people.includes(operator)
}

export function documentChoice(record) {
  return { value: record.id, label: [record.code, record.name].filter(Boolean).join(' · '), optionDetail: record.revision + ' em vigor', record }
}

export function trainingJourney(plan) {
  const phase = plan.status === 'cancelled' ? (plan.assessed_on ? 3 : plan.trained_on ? 2 : 1)
    : { identified: 1, planned: 1, trained: 2, passed: 3 }[plan.status] ?? 4
  const day = value => value ? formatDate(value) : ''
  return [
    { label: 'Necessidade', title: plan.coordinator, note: day(plan.created_on) },
    { label: 'Formação', title: plan.trained_on ? 'Realizada' : plan.scheduled_on ? plan.trainer : plan.cycle ? 'Reforço' : 'Por planear', note: day(plan.trained_on || plan.scheduled_on) },
    { label: 'Avaliação', title: plan.assessed_on ? 'Favorável' : plan.assessor || 'Por definir', note: plan.score == null ? day(plan.assessed_on) : plan.score + '%' },
    { label: 'Autorização', title: plan.open ? 'Por decidir' : plan.stage, note: plan.authorized_until ? 'Até ' + day(plan.authorized_until) : '' },
  ].map((item, index) => ({ ...item, state: index < phase ? 'done' : index === phase && plan.open ? 'current' : 'todo' }))
}
