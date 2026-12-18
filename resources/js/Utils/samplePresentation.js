import { formatDate } from './presentation.mjs'

export const sampleStatusLabels = { POR_INICIAR: 'Por iniciar', EN_PROGRESO: 'Em análise', EN_PAUSA: 'Em espera', COMPLETADO: 'Concluída', CANCELADO: 'Cancelada' }
export const sampleGroupLabels = { ...sampleStatusLabels, COMPLETADO: 'Concluídas', CANCELADO: 'Canceladas' }
export const sampleStatusTones = { POR_INICIAR: 'neutral', EN_PROGRESO: 'run', EN_PAUSA: 'wait', COMPLETADO: 'ok', CANCELADO: 'done' }
export const sampleTypeLabels = {
  ROTINA: 'Rotina', MATERIA_PRIMA: 'Matéria-prima', RAW_MATERIAL: 'Matéria-prima',
  PRODUTO_ACABADO: 'Produto acabado', ESTABILIDADE: 'Estabilidade', CONTRAPROVA: 'Contraprova',
  COUNTER_ANALYSIS: 'Contra-análise', INTERLABORATORIAL: 'Interlaboratorial', RETENCAO: 'Retenção', AGUA: 'Água',
}

export function sampleDate(value, includeTime = false) {
  return value ? formatDate(value, includeTime) : 'Por registar'
}

export function sampleText(value, fallback = 'Não registado') {
  if (Array.isArray(value)) return value.filter(item => typeof item === 'string' && item.trim()).join(', ') || fallback
  if (typeof value === 'number') return String(value)
  return typeof value === 'string' && value.trim() ? value : fallback
}

export function approvedResultCounts(analyses = []) {
  return analyses.reduce((counts, analysis) => ({
    approved: counts.approved + Number(analysis.results_summary?.approved || 0),
    total: counts.total + Number(analysis.results_summary?.total || 0),
  }), { approved: 0, total: 0 })
}

export const finalDecisionLabels = {
  released: 'Liberada para uso', rejected: 'Rejeitada', quarantined: 'Em quarentena',
  investigation_required: 'Investigação requerida', trend_recorded: 'Registada para tendência',
}
