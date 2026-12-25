import { formatDate } from '../Utils/presentation.mjs'
import { expiryHint, followUpBadge, readinessBadge, supplierRisks } from '../Utils/qualityPresentation.js'

/** Each tool of the system: its name and the clause of ISO/IEC 17025 it answers. */
export const tools = {
  audits: 'Auditorias',
  reviews: 'Revisões pela gestão',
  complaints: 'Reclamações',
  ratings: 'Satisfação dos clientes',
  improvements: 'Melhoria contínua',
  risks: 'Riscos',
  objectives: 'Objectivos',
  non_conformities: 'Não conformidades',
  documents: 'Documentos',
  competence: 'Competências',
  equipment: 'Equipamentos',
  environment: 'Condições ambientais',
  traceability: 'Rastreabilidade metrológica',
  validations: 'Métodos',
  budgets: 'Incerteza',
  rounds: 'Proficiência',
  suppliers: 'Fornecedores',
  inventory: 'Lotes e validade',
}

/**
 * One list of what is waiting, whichever tool it comes from. What is late comes first, then
 * what has no date at all, then what is coming. A competence that expires, waits for its
 * follow-up and for its renewal is one thing to do, not three.
 */
export function agendaRows({ agenda = [], qualifications = [], suppliers = [], receiving = [], documents = [], today }) {
  const people = new Map(qualifications.map(row => [row.id, row]))
  const known = new Set(agenda.map(row => row.url))
  const rows = [
    ...agenda.map(row => ({ ...row, key: `${row.tool}-${row.url}` })),
    ...[...people.values()].map((row) => {
      const followUp = ['overdue', 'due_soon'].includes(row.follow_up_state) ? row.follow_up_due_at : null
      const first = [followUp, row.authorized_until].filter(Boolean).sort()[0] ?? null
      // The date belongs to what comes first: the follow-up, or the end of the authorisation.
      const reason = first !== null && first === followUp ? followUpBadge(row.follow_up_state) : readinessBadge(row.renewal_readiness)
      return { key: `competence-${row.id}`, tool: 'competence', title: row.activity || row.capability, note: `${row.user?.name || 'Pessoa por identificar'} · ${reason.label}. ${expiryHint(row)}`, due: first, to: row.plan_id ? ['competence-plans.show', row.plan_id] : ['users.edit', row.user?.id], permission: row.plan_id ? null : 'edit_users' }
    }),
    ...suppliers.map(row => ({ key: `supplier-${row.id}`, tool: 'suppliers', title: row.supplier?.name || 'Fornecedor por identificar', note: `Avaliar de novo. ${supplierRisks[row.risk_level] ?? 'Risco por definir'}, ${row.total_score}/100`, due: row.next_review_at, to: row.inventory_item_supplier_id ? ['supplier-assessments.show', { supplier: row.inventory_item_supplier_id, assessment: row.id }] : ['supplier-assessments.index'], permission: 'view_isuppliers' })),
    ...receiving.filter(row => ![...known].some(url => url.endsWith(`/${row.id}`) && url.includes('non-conformit'))).map(row => ({ key: `receiving-${row.id}`, tool: 'non_conformities', reference: row.nc_number, title: row.title, note: `Desvio na recepção, aberto a ${formatDate(row.reported_at)}`, due: null, to: ['vap_non_conformities.show', row.id], permission: 'view_occurrences' })),
    ...documents.map(row => ({ key: `document-${row.id}`, tool: 'documents', title: row.name, note: `Rever o documento, ${row.owner?.name || 'sem responsável'}`, due: row.review_due_at, to: ['file-manager.show', row.id] })),
  ]
  return rows.map(row => ({ ...row, due: row.due ? String(row.due).slice(0, 10) : null }))
    .map(row => ({ ...row, state: row.due === null ? 'undated' : row.due < today ? 'late' : 'coming' }))
    .sort((a, b) => ['late', 'undated', 'coming'].indexOf(a.state) - ['late', 'undated', 'coming'].indexOf(b.state) || String(a.due).localeCompare(String(b.due)) || a.title.localeCompare(b.title, 'pt'))
}

const many = (count, one, other, none) => (count === 0 && none ? none : `${count} ${count === 1 ? one : other}`)
const open = (count, none) => many(count, 'em aberto', 'em aberto', `${none} em aberto`)
function environmentalSummary(summary) {
  const actions = []
  if (summary.environmental_open) actions.push(many(summary.environmental_open, 'desvio em aberto', 'desvios em aberto'))
  if (summary.environmental_due) actions.push(many(summary.environmental_due, 'ponto a medir', 'pontos a medir'))
  if (actions.length) return actions.join(' · ')
  if (summary.environmental_next_at) return 'Próxima leitura · ' + formatDate(summary.environmental_next_at, true)
  if (summary.environmental_entries_today == null) return 'Acesso reservado'
  return summary.environmental_entries_today ? many(summary.environmental_entries_today, 'registo hoje', 'registos hoje') : 'Sem registos hoje'
}

/**
 * The system by section of ISO/IEC 17025:2017: where each requirement is kept and how much
 * is there. `none` marks a tool with nothing recorded.
 */
export function systemMap({ counts, summary, coverage }) {
  const row = (clause, subject, count, text, to, permission) => ({ clause, subject, text, to, permission, none: count === 0 })
  return [
    { section: '4', title: 'Requisitos gerais', rows: [row('4.1', 'Imparcialidade', counts.impartiality, many(counts.impartiality, 'risco acompanhado', 'riscos acompanhados', 'Nenhum risco em aberto'), ['risks.index'], ['view_occurrences', 'manage_risks'])] },
    { section: '5', title: 'Estrutura', rows: [row('5.5', 'Responsabilidades', summary.responsibility_assignments, many(summary.responsibility_assignments, 'actividade atribuída', 'actividades atribuídas', 'Nenhuma actividade atribuída'), ['responsibility-matrix.index'], ['view_users', 'manage_responsibilities'])] },
    { section: '6', title: 'Recursos', rows: [
      row('6.2', 'Pessoas e competências', coverage.staff_with_valid_qualification, `${coverage.staff_with_valid_qualification} de ${many(coverage.active_staff, 'pessoa autorizada', 'pessoas autorizadas')}`, ['competence-matrix.index'], 'view_users'),
      row('6.3', 'Condições ambientais', null, environmentalSummary(summary), ['environmental-conditions.index'], 'view_temperatures'),
      row('6.4', 'Equipamento', coverage.equipment_records, many(coverage.equipment_records, 'equipamento', 'equipamentos', 'Nenhum equipamento'), ['vap-inventory.items.index', { inventory_type: 'equipment' }], 'view_iequipments'),
      row('6.5', 'Rastreabilidade metrológica', null, many(counts.standards, 'padrão activo', 'padrões activos', 'Nenhum padrão activo'), ['calibration.standards.index'], 'view_calibrations'),
      row('6.6', 'Fornecedores', null, many(summary.suppliers_high_risk, 'de risco elevado', 'de risco elevado', 'Nenhum de risco elevado'), ['supplier-assessments.index'], 'view_isuppliers'),
    ] },
    { section: '7', title: 'Processos', rows: [
      row('7.2', 'Validação de métodos', counts.validations, many(counts.validations, 'método aprovado', 'métodos aprovados', 'Nenhum método aprovado'), ['method-validations.index'], ['view_parameters', 'manage_method_validations']),
      row('7.6', 'Incerteza de medição', counts.budgets, many(counts.budgets, 'orçamento aprovado', 'orçamentos aprovados', 'Nenhum orçamento aprovado'), ['uncertainty-sources.index'], ['view_parameters', 'manage_uncertainty_sources']),
      row('7.7', 'Cartas de controlo', counts.charts, many(counts.charts, 'carta activa', 'cartas activas', 'Nenhuma carta activa'), ['control-charts.index'], 'view_control_charts'),
      row('7.7', 'Ensaios de proficiência', null, many(counts.rounds, 'ronda em curso', 'rondas em curso', 'Nenhuma ronda em curso'), ['proficiency_tests.index'], 'view_proficiency_tests'),
      row('7.9', 'Reclamações', null, open(summary.open_complaints, 'Nenhuma'), ['complaints.index'], 'view_occurrences'),
      row('7.10', 'Não conformidades', null, open(summary.open_non_conformities, 'Nenhuma'), ['vap_non_conformities.index'], 'view_occurrences'),
    ] },
    { section: '8', title: 'Sistema de gestão', rows: [
      row('8.2', 'Objectivos', counts.objectives, many(counts.objectives, 'objectivo activo', 'objectivos activos', 'Nenhum objectivo activo'), ['quality-objectives.index'], ['view_occurrences', 'manage_quality_objectives']),
      row('8.3', 'Documentos', coverage.effective_controlled_documents, coverage.controlled_documents ? `${coverage.effective_controlled_documents} de ${coverage.controlled_documents} em vigor` : 'Nenhum documento controlado', ['file-manager']),
      row('8.5', 'Riscos e oportunidades', counts.risks, open(counts.risks, 'Nenhum'), ['risks.index'], ['view_occurrences', 'manage_risks']),
      row('8.6', 'Melhoria contínua', counts.improvements, open(counts.improvements ?? 0, 'Nenhuma'), ['improvements.index'], ['view_occurrences', 'manage_improvements']),
      row('8.6', 'Satisfação dos clientes', null, 'Avaliações e seguimento', ['ratings.index'], 'view_ratings'),
      row('8.7', 'Ocorrências', null, open(counts.occurrences, 'Nenhuma'), ['occurrences.index'], 'view_occurrences'),
      row('8.8', 'Auditorias internas', counts.audits, many(counts.audits, 'no programa deste ano', 'no programa deste ano', 'Nenhuma no programa deste ano'), ['internal-audits.index'], ['view_occurrences', 'manage_audits']),
      row('8.9', 'Revisão pela gestão', counts.reviews, many(counts.reviews, 'revisão registada', 'revisões registadas', 'Nenhuma revisão registada'), ['management-reviews.index'], 'view_occurrences'),
    ] },
  ]
}
