export function laboratorySetupSteps(coverage = {}, summary = {}) {
  return [
    { id: 'competence', title: 'Pessoas e autorizações', recorded: coverage.active_staff > 0 && coverage.staff_without_valid_qualification === 0,
      detail: `${coverage.staff_with_valid_qualification ?? 0}/${coverage.active_staff ?? 0} com qualificação válida`,
      route: 'users.index', permission: 'view_users', action: 'Rever pessoas e competências',
      tasks: ['Confirme a associação das pessoas ao laboratório.', 'Registe a evidência de formação e autorizações por departamento e função, incluindo recepção, inserção, verificação e aprovação.', 'Confirme datas de validade e substitutos. Uma autorização por pessoa é apenas um indicador mínimo de cobertura.'] },
    { id: 'equipment', title: 'Equipamentos e rastreabilidade', recorded: coverage.equipment_records > 0,
      detail: `${coverage.equipment_records ?? 0} equipamentos`,
      route: 'vap-inventory.items.index', params: { inventory_type: 'equipment' }, permission: 'view_iequipments', action: 'Abrir equipamentos',
      tasks: ['Registe os instrumentos na categoria Equipamento e no laboratório correcto.', 'Associe identificação, calibração, validade, incerteza e referência de rastreabilidade quando aplicáveis.', 'Reveja o estado metrológico antes de utilizar cada instrumento. A presença de um registo não comprova aptidão para o método.'] },
    { id: 'documents', title: 'Métodos e documentos em vigor', recorded: coverage.effective_controlled_documents > 0,
      detail: `${coverage.effective_controlled_documents ?? 0}/${coverage.controlled_documents ?? 0} documentos em vigor`,
      route: 'file-manager', action: 'Abrir controlo documental',
      tasks: ['Registe os procedimentos e métodos controlados aplicáveis.', 'Defina responsável, revisão, aprovação e data de entrada em vigor.', 'Confirme que os perfis e parâmetros do catálogo correspondem aos métodos aprovados. Pastas e rascunhos não contam como documentos em vigor.'] },
    { id: 'responsibility', title: 'Responsabilidades técnicas', recorded: summary.responsibility_assignments > 0,
      detail: `${summary.responsibility_assignments ?? 0} atribuições activas`,
      route: 'responsibility-matrix.index', permission: ['view_users', 'manage_responsibilities'], action: 'Abrir matriz de responsabilidades',
      tasks: ['Defina quem executa, verifica, aprova e autoriza a emissão.', 'Confirme a independência da revisão e os substitutos autorizados.', 'Atribua o responsável por cada trabalho no dossier da amostra.'] },
    { id: 'uncertainty', title: 'Incerteza e ensaio piloto', recorded: summary.uncertainty_sources > 0,
      detail: `${summary.uncertainty_sources ?? 0} fontes activas`,
      route: 'uncertainty-sources.index', permission: ['view_parameters', 'manage_uncertainty_sources'], action: 'Abrir incerteza de medição',
      tasks: ['Registe as fontes e os cálculos de incerteza aplicáveis a cada método.', 'Confirme as regras de decisão com o cliente quando for pedida uma declaração de conformidade.', 'Acompanhe uma amostra piloto desde a recepção até à emissão, incluindo o registo, revisão e aprovação dos resultados. Compare o boletim com os registos originais antes de iniciar trabalho real.'] },
  ]
}
