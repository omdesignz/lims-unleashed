/**
 * The words, tones and order of a customer complaint, shared by its register, board,
 * dossier and form.
 */
export const complaintStages = {
  open: { label: 'Recebida', lane: 'Por confirmar', note: 'Falta confirmar a recepção e começar', tone: 'wait' },
  in_review: { label: 'Em análise', lane: 'Em análise', note: 'A apurar a causa e a resposta', tone: 'run' },
  resolved: { label: 'Respondida', lane: 'Respondidas', note: 'Falta o cliente aceitar a resposta', tone: 'ok' },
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

const reached = (history, statuses) => [...(history ?? [])].reverse().find(entry => statuses.includes(entry.status))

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
    { label: 'Em análise', title: complaint.owner || 'Sem responsável', note: complaint.acknowledged_at ? format(complaint.acknowledged_at) : undefined },
    { label: 'Respondida', ...(position >= 2 ? signed('resolved', complaint.resolved_at) : {}) },
    { label: 'Encerrada', ...(position >= 3 ? signed('closed') : {}) },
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
