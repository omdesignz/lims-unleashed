/**
 * The words, tones and order of a customer complaint, shared by its register, board,
 * dossier and form.
 */
export const complaintStages = {
  open: { label: 'Recebida', lane: 'Por confirmar', note: 'Falta confirmar a recepção e começar', tone: 'wait' },
  in_review: { label: 'Em análise', lane: 'Em análise', note: 'A apurar a causa e a resposta', tone: 'run' },
  resolved: { label: 'Respondida', lane: 'Respondidas', note: 'Confirmar o resultado com o cliente', tone: 'ok' },
  closed: { label: 'Encerrada', lane: 'Encerradas', note: 'As mais recentes primeiro', tone: 'done' },
}

/** What each severity means, so two people classify the same complaint the same way. */
export const complaintSeverities = {
  critical: { label: 'Crítica', tone: 'bad', guidance: 'Resultados emitidos em causa ou risco para pessoas.' },
  high: { label: 'Alta', tone: 'wait', guidance: 'O cliente não pode usar o que recebeu.' },
  medium: { label: 'Média', tone: 'neutral', guidance: 'Atraso ou falha de serviço, com resultados válidos.' },
  low: { label: 'Baixa', tone: 'neutral', guidance: 'Sugestão ou incómodo pontual.' },
}

export const confidentiality = {
  public: 'Pública',
  internal: 'Interna',
  confidential: 'Confidencial',
  restricted: 'Restrita',
}

export const isUnanswered = complaint => ['open', 'in_review'].includes(complaint.status)

/**
 * The single next move of a complaint: where it goes, what the button says and what is
 * still missing before it can go there.
 */
export function nextMove(complaint, draft = complaint) {
  const missing = [
    !draft.root_cause?.trim() && 'a causa',
    !draft.corrective_action?.trim() && 'o que foi feito',
  ].filter(Boolean)

  return {
    open: { to: 'in_review', action: 'Confirmar recepção', text: 'Confirme ao cliente que a reclamação foi recebida e comece a análise.', missing: [] },
    in_review: {
      to: 'resolved',
      action: 'Dar por respondida',
      text: missing.length ? `Falta indicar ${missing.join(' e ')}.` : 'Causa e resposta registadas. Comunique ao cliente e marque como respondida.',
      missing,
    },
    resolved: { to: 'closed', action: 'Encerrar', text: missing.length ? `Falta indicar ${missing.join(' e ')}.` : 'Encerre quando o cliente aceitar a resposta.', missing },
  }[complaint.status] ?? null
}

const reached = (history, statuses) => (history ?? []).find(entry => statuses.includes(entry.status) && entry.status !== entry.from)

/** The complaint's journey, each step with who did it and when. */
export function complaintJourney(complaint, history, format) {
  const order = ['open', 'in_review', 'resolved', 'closed']
  const position = order.indexOf(complaint.status)
  const signed = (status, at) => {
    const entry = reached(history, [status])
    return at || entry ? { title: entry?.actor, note: format(at ?? entry.at) } : {}
  }
  const steps = [
    { label: 'Recebida', title: complaint.reported_by_name, note: format(complaint.received_at) },
    { label: 'Em análise', title: complaint.in_approval ? 'Em revisão · ' + (complaint.reviewer || 'Por atribuir') : complaint.owner || 'Sem responsável', note: complaint.acknowledged_at ? format(complaint.acknowledged_at) : undefined },
    { label: 'Respondida', ...(position >= 2 ? signed('resolved', complaint.resolved_at) : {}) },
    { label: 'Encerrada', ...(position >= 3 ? signed('closed', complaint.closed_at) : {}) },
  ]
  return steps.map((step, index) => ({ ...step, state: index < position || complaint.status === 'closed' ? 'done' : index === position ? 'current' : 'todo' }))
}

/** One line of the history: what changed, and in which tone. */
export function describeComplaintEntry(entry) {
  if (entry.created) return { ...entry, title: 'Reclamação registada', tone: 'wait', detail: entry.owner ? `Atribuída a ${entry.owner}` : '' }
  const moved = entry.status && entry.from && entry.status !== entry.from
  const back = moved && Object.keys(complaintStages).indexOf(entry.status) < Object.keys(complaintStages).indexOf(entry.from)
  const title = !moved
    ? (entry.owner ? 'Responsável alterado' : 'Tratamento actualizado')
    : back ? 'Reaberta' : { in_review: 'Recepção confirmada', resolved: 'Dada por respondida', closed: 'Encerrada' }[entry.status] ?? 'Estado alterado'

  return {
    ...entry,
    title,
    tone: back ? 'bad' : moved ? complaintStages[entry.status]?.tone : undefined,
    detail: entry.owner ? `Responsável: ${entry.owner}` : '',
  }
}

export const complaintCategories = {
  delay: 'Prazos', results: 'Resultados', report: 'Relatório ou certificado',
  service: 'Atendimento ou recolha', billing: 'Facturação', other: 'Outro assunto',
}

export const complaintOutcomes = {
  upheld: 'Procedente', partly: 'Parcialmente procedente',
  not_upheld: 'Não procedente', outside: 'Fora do âmbito do laboratório',
}

export const complaintEvents = {
  received: 'Reclamação recebida', acknowledge: 'Recepção confirmada', assign: 'Atribuição e prazo revistos',
  note: 'Nota interna', ask: 'Pedido de informação', message: 'Actualização', resume: 'Investigação retomada',
  draft: 'Investigação guardada', propose: 'Resposta proposta', return: 'Devolvida para revisão',
  approve: 'Resposta do laboratório', comment: 'Informação do cliente', accept: 'Resposta aceite',
  dispute: 'Nova análise pedida', follow_up: 'Contacto de seguimento', close: 'Reclamação encerrada',
  reopen: 'Reclamação reaberta', link: 'Ligação criada', unlink: 'Ligação retirada',
  legacy: 'Tratamento actualizado', import: 'Pedido incorporado no registo',
}

export function portalComplaintState(item) {
  if (item.status === 'closed') return { label: 'Encerrada', tone: 'done', hint: 'O histórico está disponível. Se o problema persistir, peça uma nova análise.' }
  if (item.status === 'resolved' && item.feedback === 'accepted') return { label: 'Resposta aceite', tone: 'ok', hint: 'O laboratório recebeu a sua confirmação e vai concluir o seguimento.' }
  if (item.status === 'resolved') return { label: 'Resposta para confirmar', tone: 'wait', hint: 'Leia a resposta e indique se o assunto ficou resolvido.' }
  if (item.awaiting_customer) return { label: 'Aguarda a sua resposta', tone: 'wait', hint: 'O laboratório pediu mais informação. Responda na conversa para a equipa prosseguir.' }
  if (item.feedback === 'disputed') return { label: 'Em nova análise', tone: 'run', hint: 'O laboratório recebeu o seu pedido de nova análise.' }
  if (item.status === 'in_review') return { label: 'Em investigação', tone: 'run', hint: 'A equipa está a analisar a reclamação. Pode juntar informação ou documentos.' }
  return { label: 'Recebida', tone: 'run', hint: 'A reclamação ficou registada. A equipa vai confirmar a recepção e indicar um prazo de resposta.' }
}

export function complaintNext(item, dependencies, disconnected = false) {
  if (disconnected) {
    const next = complaintNext(item, dependencies)
    if (!['draft', 'links'].includes(next.action)) return {
      action: null, title: 'Portal indisponível', detail: 'Confirme a conta de origem antes de retomar a comunicação com o cliente.',
    }
    return next
  }
  if (item.status === 'closed') return dependencies.outdated
    ? { action: 'reopen', title: 'Rever encerramento', detail: 'O trabalho associado mudou. Reabra a reclamação e confirme o resultado actual.' }
    : { action: 'reopen', title: 'Reclamação encerrada', detail: 'Se surgirem novos factos, retome a investigação com o histórico existente.' }
  if (item.status === 'open') return { action: 'acknowledge', title: 'Confirmar recepção', detail: 'Defina a gravidade, o responsável e a data prevista para a resposta.' }
  if (item.in_approval) return { action: 'approve', title: 'Rever resposta', detail: (item.reviewer || 'Outro membro da equipa') + ' deve rever os factos e a resposta antes da comunicação.' }
  if (item.status === 'resolved') {
    if (item.feedback !== 'accepted') return { action: 'follow_up', title: 'Acompanhar a resposta', detail: 'Confirme se o cliente recebeu a resposta e se o problema ficou resolvido.' }
    if (!dependencies.ready) return { action: 'links', title: 'Concluir o trabalho associado', detail: 'O cliente aceitou a resposta. Falta confirmar a eficácia das acções associadas.' }
    return { action: 'close', title: 'Encerrar reclamação', detail: 'O cliente aceitou a resposta. Registe o resultado do seguimento.' }
  }
  if (!item.assigned_to_id || !item.response_due_on) return { action: 'assign', title: 'Atribuir a investigação', detail: 'Confirme o responsável e estabeleça um prazo de resposta.' }
  if (item.awaiting_customer) return { action: 'resume', title: 'Aguarda informação do cliente', detail: 'Quando dispuser de informação suficiente, pode retomar a investigação.' }
  return { action: 'draft', title: item.feedback === 'disputed' ? 'Reavaliar a resposta' : 'Investigar e propor resposta', detail: 'Registe o que apurou e submeta a resposta a outra pessoa para revisão.' }
}

const fileSize = bytes => bytes < 1024 * 1024
  ? Math.floor(bytes / 1024) + ' KB'
  : (bytes / (1024 * 1024)).toLocaleString('pt-PT', { maximumFractionDigits: 2 }) + ' MB'

const defaultLimits = { count: 5, bytes: 10 * 1024 * 1024, total: 50 * 1024 * 1024 }

export function complaintFileHint(limits = defaultLimits) {
  const { count, bytes, total } = limits ?? defaultLimits
  const combined = total < bytes * count ? ' · ' + fileSize(total) + ' no total' : ''
  return (count === 1 ? '1 ficheiro' : 'Até ' + count + ' ficheiros') + ' de ' + fileSize(bytes) + ' cada' + combined
}

export function complaintFileError(files, limits = defaultLimits) {
  const { count, bytes, total } = limits ?? defaultLimits
  if (files.length > count) return 'Junte até ' + count + (count === 1 ? ' ficheiro' : ' ficheiros') + ' por envio.'
  if (files.some(file => file.size > bytes)) return 'Cada ficheiro pode ter até ' + fileSize(bytes) + '.'
  if (files.reduce((sum, file) => sum + file.size, 0) > total) return 'Os ficheiros excedem o limite total de ' + fileSize(total) + ' por envio.'
  if (files.some(file => !/\.(pdf|jpg|jpeg|png|webp|txt|csv)$/i.test(file.name))) return 'Utilize PDF, JPG, PNG, WebP, TXT ou CSV.'
  return ''
}
