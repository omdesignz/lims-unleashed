export function parameterOption(item) {
  return {
    value: item.id,
    label: [item.code, item.name].filter(Boolean).join(" · "),
    code: item.code,
    active: Boolean(item.active),
    optimal_analysis_time: item.optimal_analysis_time,
    price: Number(item.price || 0),
  };
}

export function countedPrice(parameters) {
  return parameters.reduce((sum, item) => {
    if (!item.parameter_id?.value || item.parameter_id.active === false || item.count === false) return sum;
    return sum + Number(item.price || 0);
  }, 0);
}

export function missingFields(row) {
  const missing = [];
  if (!row.parameter_id?.value || row.parameter_id.active === false) missing.push("parâmetro activo");
  if (!row.unit_id?.value) missing.push("unidade");
  if (!row.category_id?.value) missing.push("categoria");
  if (row.min_ref_value === "" || row.min_ref_value == null) missing.push("limite mínimo");
  return missing;
}

export function fillMissingClassifications(rows) {
  const [first, ...others] = rows;
  if (!first?.unit_id?.value || !first?.category_id?.value) return;
  for (const row of others) {
    for (const key of ["unit_id", "category_id"]) {
      if (!row[key]?.value) row[key] = { ...first[key] };
    }
  }
}

export function matrixSelectionIssue(profiles) {
  if (profiles.some(item => item.deleted || !item.active_parameters_count || !item.category_id?.department)) {
    return "Seleccione apenas perfis com departamento e parâmetros activos.";
  }
  if (new Set(profiles.map(item => item.category_id.department_id)).size > 1) {
    return "Seleccione perfis do mesmo departamento.";
  }
  return "";
}

export function catalogueFilters(page) {
  const unavailable = {
    profiles: { id: "incomplete", label: "Por configurar" },
    parameters: { id: "inactive", label: "Inactivos" },
  };
  return [
    { id: null, label: "gestlab.filter.filter" },
    { id: "unlinked", label: { matrixes: "Sem produtos", profiles: "Sem matrizes", parameters: "Sem perfis" }[page] },
    ...(unavailable[page] ? [unavailable[page]] : []),
    { id: "trashed", label: "gestlab.filter.excluded" },
  ];
}

export function rangeInvalid(row) {
  return row.min_ref_value != null && row.max_ref_value != null && row.min_ref_value !== "" && row.max_ref_value !== ""
    && Number(row.max_ref_value) < Number(row.min_ref_value);
}

export function profileWindow(parameters, targetId, size = 5) {
  const rows = parameters.map((parameter, index) => ({
    index, parameter, pending: Boolean(missingFields(parameter).length || rangeInvalid(parameter)),
  }));
  const current = rows.findIndex(row => row.parameter.parameter_id?.value === targetId);
  const offset = Math.floor(Math.max(current, 0) / size) * size;
  const unfinished = rows.filter(row => row.pending);
  return {
    rows: rows.slice(offset, offset + size),
    previous: rows[offset - size],
    next: rows[offset + size],
    first: offset + 1,
    last: Math.min(offset + size, rows.length),
    pending: unfinished.length,
    nextPending: unfinished.find(row => row.index > current) ?? unfinished[0],
    options: rows.map(({ parameter, index, pending }) => ({
      id: parameter.parameter_id?.value, name: (index + 1) + ". " + parameter.parameter_id?.label,
      optionDetail: pending ? "Por configurar" : "Preenchido",
    })),
  };
}
