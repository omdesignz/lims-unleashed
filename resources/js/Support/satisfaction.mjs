export const subjects = {
  service: 'Serviço geral', sample_entry: 'Entrada de amostra', proposal: 'Proposta', customer_request: 'Pedido concluído',
}
export const scoreLabels = ['', 'Muito insatisfeito', 'Insatisfeito', 'Razoável', 'Satisfeito', 'Muito satisfeito']
export const stages = {
  logged: ['Registada', 'neutral'], open: ['Por atribuir', 'wait'], active: ['Em análise', 'run'],
  waiting: ['Aguarda cliente', 'wait'], accepted: ['Cliente confirmou', 'ok'],
  escalated: ['Com reclamação', 'wait'], closed: ['Encerrada', 'done'], recheck: ['Rever encerramento', 'bad'],
}
export const customerStages = {
  logged: ['Recebida', 'ok', 'A sua avaliação foi entregue ao laboratório.'],
  active: ['Em análise', 'run', 'A equipa vai analisar a sua avaliação. Pode acrescentar informação aqui.'],
  waiting: ['Resposta disponível', 'wait', 'Leia a resposta e indique se o assunto ficou resolvido.'],
  accepted: ['Resposta aceite', 'ok', 'O laboratório recebeu a sua confirmação e vai concluir o seguimento.'],
  escalated: ['Com reclamação', 'run', 'Continue na reclamação para acompanhar a investigação e a resposta.'],
  closed: ['Encerrada', 'done', 'O laboratório concluiu o seguimento. Pode pedir uma nova análise se precisar.'],
}
export const operations = {
  assign: 'Responsável e prazo', note: 'Nota interna', reply: 'Resposta do laboratório', request: 'Pedido de seguimento',
  accept: 'Resposta aceite', complaint: 'Reclamação apresentada', link: 'Reclamação associada',
  close: 'Seguimento encerrado', reopen: 'Seguimento reaberto',
}
export const portalSubjects = item => (subjects[item.rateable_type] || 'Processo') + (item.rateable_id ? ' #' + item.rateable_id : '')
export const displayScore = value => value == null ? '—' : Number(value).toLocaleString('pt-PT', { maximumFractionDigits: 2, minimumFractionDigits: 1 })
export const percentage = value => value == null ? 'Sem dados' : Number(value).toLocaleString('pt-PT', { maximumFractionDigits: 1 }) + '%'
export const scoreTone = score => score == null ? 'neutral' : score <= 2 ? 'bad' : score < 4 ? 'wait' : 'ok'
export function comparison(current, previous, unit = 'p.p.') {
  if (current == null || previous == null) return ''
  const difference = Number((current - previous).toFixed(2))
  if (!difference) return 'Sem variação'
  return (difference > 0 ? '+' : '') + displayScore(difference) + ' ' + unit
}

export function complaintTitle({ criteria, subject }) {
  const issues = criteria.filter(item => item.score <= 2)
  const title = issues.length === 1 ? issues[0].name : subject
  return Array.from(title).slice(0, 255).join('')
}

export function surveyProgress(criteria, scores) {
  const values = criteria.map(item => scores[item.id])
  const missing = criteria.find(item => !scoreLabels[scores[item.id]])
  return {
    done: values.filter(value => scoreLabels[value]).length, missing: missing?.id ?? null,
    low: values.some(value => value === 1 || value === 2),
  }
}

export function nextStep(item, dependency, operator, today) {
  const state = item.follow_up_status
  if (item.channel !== 'portal') return { hint: 'Avaliação interna. Os indicadores de satisfação incluem apenas respostas do portal.' }
  if (state === 'closed') return dependency.outdated
    ? { hint: 'A reclamação ou as acções associadas mudaram. Reveja o seguimento.', action: 'reopen', label: 'Reabrir seguimento' }
    : { hint: 'Seguimento encerrado. A avaliação original mantém-se no cálculo da satisfação.' }
  if (state === 'logged') return { hint: 'Registo concluído. Pode iniciar o seguimento se o comentário o justificar.', action: 'assign', label: 'Iniciar seguimento' }
  if (!item.owner_id) return { hint: 'Defina quem acompanha o cliente e a data de seguimento.', action: 'assign', label: 'Atribuir seguimento' }
  if (state === 'escalated' && !dependency.ready) return { hint: 'Aguarde a conclusão da reclamação e a verificação das acções associadas.', action: 'complaint', label: 'Ver reclamação' }
  if (operator !== item.owner_id) return { hint: 'A resposta e a verificação cabem a ' + (item.owner || 'quem acompanha a avaliação') + '.', action: 'assign', label: 'Reatribuir' }
  if (state === 'waiting' && item.due_on > today) return { hint: 'Aguarde a confirmação do cliente ou a data de seguimento.' }
  if (['accepted', 'escalated', 'waiting'].includes(state)) return {
    hint: state === 'waiting' ? 'Documente a tentativa de contacto antes de concluir sem confirmação.' : 'Confirme se o problema ficou resolvido e registe a evidência.',
    action: 'close', label: 'Verificar e encerrar',
  }
  if (!item.can_reply) return { hint: 'A conta de origem já não está disponível. Confirme os dados de contacto antes de responder.' }
  return { hint: 'Registe a análise interna e explique ao cliente o que mudou.', action: 'reply', label: 'Responder ao cliente' }
}
