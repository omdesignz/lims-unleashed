export function parameterCoverage(profiles) {
  const unique = new Map();
  let total = 0;
  for (const profile of profiles) {
    for (const parameter of profile.parameters ?? []) {
      unique.set(Number(parameter.id), parameter);
      total++;
    }
  }
  return { parameters: [...unique.values()], overlap: total - unique.size };
}

export function analysisChoices(details, { products, matrixes, profiles, profileDetails }) {
  const product = products.find(item => item.id === details.product_id);
  const matrix = matrixes.find(item => item.id === (product?.matrix_id ?? details.matrix_id));
  const ids = new Set(matrix?.profile_ids ?? []);
  const selectedIds = new Set(details.requested_profiles ?? []);
  const available = profiles.filter(item => !matrix || ids.has(item.id));
  const selected = available.filter(item => selectedIds.has(item.id))
    .map(item => ({ ...item, ...profileDetails[item.id] }));
  const departments = new Set(selected.map(item => item.department_id).filter(Boolean));
  const staleIds = [...selectedIds].filter(id => !selected.some(item => item.id === id));
  const coverage = parameterCoverage(selected);
  const matrixChanged = Boolean(product && details.matrix_id && product.matrix_id !== details.matrix_id);
  const mixed = departments.size > 1;
  const reusable = Boolean(product && matrix && selected.length && !staleIds.length && !mixed && !matrixChanged);
  return { product, matrix, available, selected, staleIds, mixed, matrixChanged, reusable, ...coverage };
}

export function analysisTitle(details, title, defaultTitle) {
  if (title?.trim() && title !== defaultTitle) return title.trim();
  const product = details.product_name?.trim() || details.sample_name?.trim() || details.samples?.[0]?.sample_name?.trim();
  return [...(product ? "Análises · " + product : "Pedido de análises")].slice(0, 255).join("");
}

export function analysisIssue(form, choices, packaging) {
  const details = form.details;
  if (details.product_id && !choices.product) return ["details.product_id", "O produto já não está disponível. Escolha outro produto."];
  if (choices.matrixChanged) return ["details.matrix_id", "A matriz deste produto mudou. Confirme a matriz actual e os perfis."];
  if ((details.product_id || details.matrix_id) && !choices.matrix) return ["details.matrix_id", "Confirme a matriz do produto."];
  if (!details.product_id && !details.product_name?.trim() && !details.matrix?.trim() && !details.sample_name?.trim() && !details.samples.length) {
    return ["details.product_id", "Escolha um produto ou descreva a amostra para a equipa do laboratório."];
  }
  if (choices.staleIds.length || choices.mixed) return ["details.requested_profiles", "Reveja os perfis incompatíveis com a matriz ou o departamento."];
  if (!choices.selected.length) return ["details.requested_profiles", "Seleccione pelo menos um perfil de análise."];
  if (details.packaging_id && !packaging.some(item => item.id === details.packaging_id)) {
    return ["details.packaging_id", "Seleccione uma embalagem disponível."];
  }
  const common = { product_name: choices.product?.name || details.product_name, matrix: choices.matrix?.description || details.matrix };
  for (const [index, sample] of details.samples.entries()) {
    const key = "details.samples." + index + ".";
    if (!sample.sample_name?.trim() && !sample.lot?.trim()) {
      return [key + "sample_name", "Indique o nome ou o lote da amostra na linha " + (index + 1) + "."];
    }
    for (const field of ["product_name", "matrix"]) {
      const current = sample[field]?.trim();
      if (!current) continue;
      if (!common[field]?.trim()) common[field] = current;
      if (common[field].trim().toLowerCase() !== current.toLowerCase()) {
        return [key + field, "Verifique o produto e a matriz da linha " + (index + 1) + ". Separe produtos diferentes em pedidos distintos."];
      }
    }
  }
  if (!form.email?.trim()) return ["email", "Confirme o seu correio electrónico."];
  if (!form.contact?.trim()) return ["contact", "Indique o seu telefone."];
  return null;
}

function searchText(text) {
  return String(text ?? "").normalize("NFD").replace(/\p{M}/gu, "").toLowerCase().trim();
}

// A legacy receipt without an original row number cannot safely be matched by name or lot.
export function matchSampleReceipts(rows, receipts, intake) {
  if (!intake?.received || intake.total !== rows.length || receipts.length !== intake.received) return null;
  const byIndex = new Map();
  for (const receipt of receipts) {
    if (!/^(0|[1-9]\d*)$/.test(String(receipt.batch_index))) return null;
    const index = Number(receipt.batch_index);
    if (index >= rows.length || byIndex.has(index)) return null;
    byIndex.set(index, receipt);
  }
  return rows.map((row, index) => ({ ...row, received: byIndex.has(index), receipt: byIndex.get(index) }));
}

export function sampleWindow(samples, page, size = 10, query = "", delivery = "all") {
  const tokens = searchText(query).split(/\s+/).filter(Boolean);
  const indexed = samples.map((sample, index) => ({ index, sample }));
  const matches = indexed.filter(({ sample }) => {
    if (delivery !== "all" && Boolean(sample.received) !== (delivery === "received")) return false;
    if (!tokens.length) return true;
    const text = searchText([sample.sample_name, sample.name, sample.lot, sample.receipt?.code].join(" "));
    return tokens.every(token => text.includes(token));
  });
  const pages = Math.max(1, Math.ceil(matches.length / size));
  const current = Math.min(Math.max(1, page), pages);
  const start = (current - 1) * size;
  const rows = matches.slice(start, start + size);
  return { current, pages, rows, matches, first: start + 1, last: start + rows.length };
}

export function receiptSelection(matches, selected, limit = 50) {
  const added = new Set(selected);
  const available = matches
    .filter(({ sample, index }) => !sample.received && !added.has(index))
    .map(({ index }) => index);
  const indexes = available.slice(0, Math.max(0, limit - added.size));
  return { indexes, limited: available.length > indexes.length };
}

export function requestCompletion(intake) {
  if (intake?.can_complete === false) return null;
  if (intake?.received > 0 && intake.received < intake.total) {
    return {
      action: "Encerrar entrega parcial",
      question: "Terminar a entrega com estas amostras?",
      description: intakeSummary(intake) + ". O laboratório será avisado de que não vai entregar as restantes. As amostras recebidas mantêm-se registadas. A conversa será encerrada.",
      count: intake.received,
    };
  }
  return {
    action: "Concluir pedido",
    question: "Concluir este pedido?",
    description: "Confirme que recebeu a resposta de que precisava. Depois de concluir, não poderá enviar mais mensagens neste pedido.",
    count: null,
  };
}

export function intakeSummary({ received, total }) {
  if (total === 1) return received ? "Amostra recebida" : "Aguarda recepção da amostra";
  return received + " de " + total + " amostras recebidas";
}

const columns = ["sample_name", "lot", "quantity", "packaging", "notes", "matrix", "product_name"];

export function readSamples(text) {
  const csv = text.replace(/^\uFEFF/, "").replace(/\r\n?/g, "\n").trim();
  const header = csv.split("\n", 1)[0];
  const delimiter = [",", ";", "\t"].sort((a, b) => header.split(b).length - header.split(a).length)[0];
  const rows = [];
  let value = "";
  let row = [];
  let quoted = false;
  for (let index = 0; index <= csv.length; index++) {
    const character = csv[index] ?? "\n";
    if (character === '"') {
      if (quoted && csv[index + 1] === '"') {
        value += '"';
        index++;
      } else {
        quoted = !quoted;
      }
    } else if (!quoted && (character === delimiter || character === "\n")) {
      row.push(value.trim());
      value = "";
      if (character === "\n") {
        if (row.some(Boolean)) rows.push(row);
        row = [];
      }
    } else {
      value += character;
    }
  }
  if (quoted) throw new Error("O ficheiro contém aspas por fechar. Verifique a última linha editada.");
  const headers = rows.shift()?.map(key => key.toLowerCase()) ?? [];
  if ((!headers.includes("sample_name") && !headers.includes("lot")) || headers.some(key => !columns.includes(key)) || new Set(headers).size !== headers.length) {
    throw new Error("Cabeçalhos inválidos. Utilize as colunas do modelo CSV.");
  }
  if (!rows.length) throw new Error("O ficheiro não contém amostras.");
  return rows.map((cells, index) => {
    if (cells.length !== headers.length) throw new Error("Verifique o número de colunas na linha " + (index + 2) + ".");
    const sample = Object.fromEntries(headers.map((key, position) => [key, cells[position]]));
    if (!sample.sample_name && !sample.lot) throw new Error("Indique o nome ou o lote na linha " + (index + 2) + ".");
    return sample;
  });
}
