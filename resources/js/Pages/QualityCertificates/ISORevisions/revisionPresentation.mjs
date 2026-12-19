import { formatDate } from '../../../Utils/presentation.mjs'

export const revisionTypes = {
  CREATED: 'Criação', INITIAL: 'Inicial', UPDATED: 'Actualização', CORRECTED: 'Correcção',
  REISSUED: 'Reemissão', WITHDRAWN: 'Retirada', CORRECTION: 'Correcção', REISSUE: 'Reemissão',
  EMERGENCY: 'Emergência', REGULATORY: 'Exigência regulamentar', ROUTINE: 'Rotina',
}

export const fieldLabels = {
  code: 'Código', status: 'Estado', obs: 'Observações', extra_data: 'Dados adicionais', name: 'Nome', description: 'Descrição',
  address: 'Morada', id: 'Identificador', lab_id: 'Laboratório', validated_by: 'Validador',
  created_at: 'Criação', updated_at: 'Actualização', validated_at: 'Validação', start_date: 'Início', end_date: 'Fim',
  customer_id: 'Cliente', warehouse_id: 'Local', product_id: 'Produto', collection_id: 'Amostra', invoice_id: 'Factura',
  cl_id: 'Código laboratorial', change_reason: 'Motivo', change_type: 'Tipo de alteração', change_category: 'Categoria',
  changed_fields: 'Campos alterados', iso_section: 'Referência', risk_assessment: 'Risco', revision_number: 'Revisão',
  approval_workflow: 'Aprovação', previous_revision_id: 'Revisão anterior', restored_from_revision: 'Revisão reposta',
  certificate_id: 'Boletim', snapshot_sha256: 'SHA-256', version: 'Versão', user_id: 'Utilizador',
  attributes: 'Valores registados', old: 'Valores anteriores', timestamp: 'Data e hora',
}

const risk = { LOW: 'Baixo', MEDIUM: 'Médio', HIGH: 'Elevado', CRITICAL: 'Crítico' }

// Activitylog 5 keeps before and after values (attributes, old) apart from the other properties of an event.
export const auditValues = log => ({ ...(log.properties ?? {}), ...(log.attribute_changes ?? {}) })

export function revisionValue(field, value) {
  if (value === null || value === '' || value === undefined) return '—'
  if (typeof value === 'boolean') return value ? 'Sim' : 'Não'
  if (field === 'changed_fields' && Array.isArray(value)) return value.map(key => fieldLabels[key] ?? key).join(', ') || '—'
  if (typeof value === 'object') return JSON.stringify(value)
  if (field === 'change_type' || field === 'change_category') return revisionTypes[String(value).toUpperCase()] ?? value
  if (field === 'risk_assessment') return risk[value] ?? value
  if (field === 'approval_workflow' && value === 'DIRECT') return 'Directa'
  if (field === 'timestamp' || field.endsWith('_at') || field.endsWith('_date')) return formatDate(value, true)
  return String(value)
}
