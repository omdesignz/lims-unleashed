import toast from '../Stores/toast.js'
import { laboratoryDate, shiftCalendarDay } from '../Utils/presentation.mjs'

/**
 * The words, tones and order of a non-conformity, shared by its register, board,
 * dossier and form.
 */
export const severities = {
  critical: { label: 'Crítica', tone: 'bad' },
  high: { label: 'Alta', tone: 'wait' },
  medium: { label: 'Média', tone: 'neutral' },
  low: { label: 'Baixa', tone: 'neutral' },
}

export const categories = {
  quality: 'Qualidade',
  safety: 'Segurança',
  environmental: 'Ambiental',
  regulatory: 'Regulatório',
  other: 'Outro',
}

export const stages = {
  opened: { label: 'Aberta', lane: 'Por tratar', note: 'À espera de responsável e prazo', tone: 'wait' },
  in_progress: { label: 'Em curso', lane: 'Em tratamento', note: 'Investigação e acções a decorrer', tone: 'run' },
  resolved: { label: 'Resolvida', lane: 'A verificar', note: 'Falta confirmar que a solução resultou', tone: 'run' },
  verified: { label: 'Verificada', lane: 'A encerrar', note: 'Eficácia confirmada, falta encerrar', tone: 'ok' },
  closed: { label: 'Encerrada', lane: 'Encerradas', note: 'As mais recentes primeiro', tone: 'done' },
}

export const recurrenceLabels = {
  equipment_id: 'Equipamento',
  batch_number: 'Lote',
  test_method: 'Método',
  occurrence_area: 'Área',
}

/** A resolved record that was already verified is a stage of its own. */
export const stageOf = record => record.status === 'resolved' && (record.is_verified || record.verified_at) ? 'verified' : record.status

export const isOpen = record => ['opened', 'in_progress'].includes(record.status)

/** What a dossier should hold before somebody signs its resolution. */
export function readiness(record) {
  const actions = (record.actions ?? []).filter(action => !action.deleted_at)
  return [
    { key: 'owner', label: 'Responsável e prazo', done: Boolean((record.assigned_to_id || record.assigned_to) && record.due_date) },
    { key: 'cause', label: 'Causa raiz', done: Boolean(record.root_cause?.trim()) },
    { key: 'actions', label: 'Correcção ou acção correctiva', done: actions.length > 0 || Boolean(record.corrective_actions?.trim()) },
    { key: 'prevention', label: 'Prevenção da repetição', done: Boolean(record.preventive_actions?.trim()) },
    { key: 'evidence', label: 'Evidências anexadas', done: Boolean(record.media_attachments?.length) },
  ]
}

const latest = (history, action) => [...(history ?? [])].reverse().find(entry => entry.action === action)

/** The dossier's journey, each step with who did it and when. */
export function journeyOf(record, verificationCloses, format) {
  const order = ['opened', 'in_progress', 'resolved', 'verified', 'closed']
  const reached = order.indexOf(stageOf(record))
  const owner = record.assigned_to_user?.name ?? record.assigned_to
  const signed = (action, at) => at ? { title: latest(record.workflow_history, action)?.actor_name ?? 'Registado', note: format(at) } : {}
  const steps = [
    { label: 'Registada', title: record.reported_by, note: format(record.reported_at), from: 0 },
    { label: 'Em tratamento', title: owner || 'Sem responsável', note: record.due_date ? `Prazo ${format(record.due_date)}` : 'Sem prazo', from: 1 },
    { label: 'Resolvida', ...signed('resolve', record.resolved_at), from: 2 },
    { label: verificationCloses ? 'Verificada e encerrada' : 'Verificada', ...signed('verify', record.verified_at), from: 3 },
    ...(verificationCloses ? [] : [{ label: 'Encerrada', ...signed('close', record.closed_at), from: 4 }]),
  ]
  // The current step is the one still to be signed: registered records wait for treatment, and so on.
  const current = record.status === 'closed' ? steps.length : Math.max(1, reached + (reached >= 2 ? 1 : 0))
  return steps.map(({ from, ...step }, index) => ({ ...step, state: index < current ? 'done' : index === current ? 'current' : 'todo' }))
}

/** What each severity means, so two people classify the same deviation the same way. */
export const severityGuidance = {
  critical: 'Resultados emitidos em causa ou risco para pessoas.',
  high: 'Compromete resultados em curso ou um requisito.',
  medium: 'Desvio ao procedimento sem efeito nos resultados.',
  low: 'Falha pontual ou documental.',
}

const WHY = /^Porquê (\d)\. (.+)$/

/** The five whys are kept as plain lines of the root cause, so reports and exports read them as they are. */
export const whysToText = answers => answers.map(answer => answer.trim()).filter(Boolean).map((answer, index) => `Porquê ${index + 1}. ${answer}`).join('\n')

/** The answers of a root cause written with the five whys, or null when it is free text. */
export function textToWhys(text) {
  const lines = String(text ?? '').split('\n').filter(line => line.trim())
  const answers = lines.map(line => WHY.exec(line.trim())?.[2])
  return lines.length && lines.length <= 5 && answers.every(Boolean) ? answers : null
}

export const actionStages = {
  draft: { label: 'Plano incompleto', tone: 'wait' },
  planned: { label: 'Por executar', tone: 'run' },
  implemented: { label: 'Executada', tone: 'run' },
  effective: { label: 'Eficaz', tone: 'ok' },
  ineffective: { label: 'Ineficaz', tone: 'bad' },
  withdrawn: { label: 'Retirada', tone: 'neutral' },
}

export function nextIntervention(record, plan, canEdit) {
  if (record.deleted_at || !isOpen(record) || !plan.tracked || plan.ready) return null
  const actions = (record.actions ?? []).filter(action => !action.deleted_at)
  const pending = key => plan.checks.some(check => check.key === key && !check.done)
  const failed = actions.find(action => action.stage === 'ineffective')
  const draft = actions.find(action => action.stage === 'draft')
  const assigned = actions.find(action => action.stage === 'planned' && action.can_implement)
  if (canEdit) {
    if (pending('owner')) return { triage: true, text: 'Indique o responsável e o prazo de resolução deste desvio.' }
    if (failed) return { work: 'plan', item: failed, label: 'Rever intervenção', text: 'A avaliação registou uma falha. Reveja a causa e o plano da acção #' + failed.id + '.' }
    if (pending('containment')) return { work: 'investigate', label: 'Registar contenção', text: 'Documente a resposta imediata e o que ficou protegido.' }
    if (pending('impact') || pending('cause')) return { work: 'investigate', label: 'Completar investigação', text: 'Avalie o impacto do desvio e documente a causa raiz.' }
    if (draft) return { work: 'plan', item: draft, label: 'Completar plano', text: 'Defina como será verificada a eficácia da acção #' + draft.id + '.' }
    if (!actions.length) return { work: 'plan', label: 'Planear acção', text: 'Defina a intervenção, o responsável e o critério de eficácia.' }
  }
  if (assigned) return { work: 'implement', item: assigned, label: 'Registar execução', text: 'Registe a evidência da acção #' + assigned.id + ' quando estiver concluída.' }
  if (canEdit) return { work: 'plan', label: 'Planear intervenção', text: 'O novo ciclo exige outra intervenção. Pode também rever uma acção anterior.' }
  return null
}

export function dismissStepMessage(recordId) {
  const prior = toast.items.find(item => !item.notificationSession && item.dedupeKey === 'nc-step-' + recordId)
  if (prior) toast.remove(prior.id)
}

export function triageDeadline(record, today) {
  const suggested = { critical: 2, high: 7, medium: 15, low: 30 }
  return laboratoryDate(record.due_date, true) || shiftCalendarDay(today, suggested[record.severity] ?? 15) + 'T18:00'
}

export function remainingAssessments(checks) {
  return checks.filter(check => !['effective', 'ineffective'].includes(check.outcome) || !check.evidence.trim())
}

export function assessmentSummary(checks) {
  const failed = checks.filter(check => check.outcome === 'ineffective').length
  const complete = checks.length - remainingAssessments(checks).length
  return { failed, complete, ready: checks.length > 0 && complete === checks.length }
}
