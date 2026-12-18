const qualificationStatus = {
  active: { label: 'Activa', className: 'ds-badge-success' },
  expiring_soon: { label: 'Renovação próxima', className: 'ds-badge-warning' },
  expiring_critical: { label: 'Renovação urgente', className: 'ds-badge-danger' },
  expired: { label: 'Expirada', className: 'ds-badge-danger' },
  inactive: { label: 'Inactiva', className: 'ds-badge-neutral' },
  scheduled: { label: 'Programada', className: 'ds-badge-info' },
}

const readinessStatus = {
  on_track: { label: 'Dentro do prazo', className: 'ds-badge-success' },
  ready_for_review: { label: 'Pronta para revisão', className: 'ds-badge-info' },
  training_pending: { label: 'Formação pendente', className: 'ds-badge-warning' },
  missing_evidence: { label: 'Falta evidência', className: 'ds-badge-danger' },
}

const followUpStatus = {
  scheduled: { label: 'Acompanhamento planeado', className: 'ds-badge-info' },
  due_soon: { label: 'Acompanhamento próximo', className: 'ds-badge-warning' },
  overdue: { label: 'Acompanhamento em atraso', className: 'ds-badge-danger' },
  unscheduled: { label: 'Sem plano definido', className: 'ds-badge-neutral' },
}

export function expiryHint({ days_until_expiry: days }) {
  if (days == null) return 'Sem data final definida.'
  if (days === 0) return 'Expira hoje.'
  const duration = Math.abs(days) === 1 ? '1 dia' : `${Math.abs(days)} dias`
  return days < 0 ? `Expirada há ${duration}.` : `Expira em ${duration}.`
}

const unknown = { label: 'Por confirmar', className: 'ds-badge-neutral' }
export const statusBadge = status => qualificationStatus[status] ?? unknown
export const followUpBadge = status => followUpStatus[status] ?? unknown
export const readinessBadge = status => readinessStatus[status] ?? unknown

export const supplierDecisions = {
  approved: 'Aprovado', conditional: 'Condicional', suspended: 'Suspenso', rejected: 'Rejeitado',
}
export const supplierRisks = {
  low: 'Risco baixo', medium: 'Risco médio', high: 'Risco elevado', critical: 'Risco crítico',
}
