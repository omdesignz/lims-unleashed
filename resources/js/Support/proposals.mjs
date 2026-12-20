import { counted, formatCurrency, formatDate, formatQuantity, laboratoryInstant } from '../Utils/presentation.mjs'

/**
 * The words, tones and order of a proposal, shared by its pipeline, list and dossier.
 */
const tones = { PENDING: 'neutral', REVISED: 'wait', SENT: 'run', VIEWED: 'run', ACCEPTED: 'ok', REJECTED: 'bad', EXPIRED: 'bad' }

export const stages = {
  ready: { label: 'Por enviar', tone: undefined, filter: 'READY' },
  sent: { label: 'Enviadas', tone: 'run', filter: 'SENT' },
  viewed: { label: 'Vistas pelo cliente', tone: 'run', filter: 'VIEWED' },
  accepted: { label: 'Aceites', tone: 'ok', filter: 'ACCEPTED' },
  lost: { label: 'Perdidas', tone: 'bad', filter: 'LOST' },
}

/** The state people read: a proposal past its validity is expired whatever its record says. */
export function proposalState(proposal) {
  if (proposal.is_expired) return { label: 'Expirada', tone: 'bad' }
  return { label: proposal.status_badge?.text || proposal.status, tone: tones[proposal.status] ?? 'neutral' }
}

const wholeDays = (from, now) => {
  const instant = laboratoryInstant(from)
  return instant ? Math.max(0, Math.round((now.setHours(12, 0, 0, 0) - new Date(instant).setHours(12, 0, 0, 0)) / 86400000)) : 0
}

/** Why a proposal needs somebody's attention, in one line. Empty when it does not. */
export function followUpNote(proposal, now = new Date()) {
  const still = counted(wholeDays(proposal.stage_at, new Date(now)), 'dia')
  const left = proposal.days_until_expiry
  return {
    expiring: left === 0 ? 'Expira hoje' : `Expira em ${counted(left, 'dia')}`,
    unsent: `Por enviar há ${still}`,
    unopened: `Sem resposta nem consulta há ${still}`,
    undecided: `Vista, sem decisão há ${still}`,
  }[proposal.signal] ?? ''
}

/** What matters about the dates of a proposal in the stage it is in. */
export function proposalDeadline(proposal) {
  if (proposal.status === 'ACCEPTED') return `Aceite a ${formatDate(proposal.stage_at)}`
  if (proposal.status === 'REJECTED') return `Rejeitada a ${formatDate(proposal.stage_at)}`
  if (!proposal.expiry_date) return 'Sem validade definida'
  return `${proposal.is_expired ? 'Expirou a' : 'Válida até'} ${formatDate(proposal.expiry_date)}`
}

const movements = {
  created_by_staff: { title: 'Proposta criada' },
  sent: { title: 'Enviada ao cliente', tone: 'run' },
  reminded: { title: 'Lembrete enviado ao cliente', tone: 'run' },
  viewed_by_client: { title: 'Aberta pelo cliente', tone: 'run', byCustomer: true },
  accepted: { title: 'Aceite pelo cliente', tone: 'ok', byCustomer: true },
  rejected: { title: 'Rejeitada pelo cliente', tone: 'bad', byCustomer: true },
  revised: { title: 'Proposta revista', tone: 'wait' },
}

/** One entry of the history, ready to read. Old entries may lack their author, reason or values. */
export function describeMovement(entry, customer) {
  const kind = movements[entry.event] ?? { title: entry.description }
  const { reason = '', client_ip: address, old_values: before = {}, new_values: after = {} } = entry.properties ?? {}
  const changes = [
    { label: 'Total', from: before.total, to: after.total, show: formatCurrency },
    { label: 'Serviços', from: before.items_count, to: after.items_count, show: String },
  ].filter(({ from, to }) => from != null && to != null && Number(from) !== Number(to))
    .map(({ label, from, to, show }) => ({ label, from: show(from), to: show(to) }))
  const actor = kind.byCustomer ? [customer || 'Cliente', address && `IP ${address}`].filter(Boolean).join(' · ') : entry.causer?.name || 'Sistema'

  return { id: entry.id, at: entry.created_at, title: kind.title, tone: kind.tone, actor, reason, changes }
}

/** A line of the editor in one sentence: "4 × 265 000,00 Kz". */
export const lineSummary = (line, unit) => [`${formatQuantity(line.qty || 0)} ${unit || ''}`.trim(), formatCurrency(line.unit_price)].join(' × ')
