const serviceFields = {
  analysis_request: [
    "sample_name", "matrix", "matrix_id", "product_name", "product_id", "lot", "packaging",
    "packaging_id", "quantity", "notes", "collection_required", "requested_profiles", "samples",
  ],
  collection_request: [
    "collection_location", "collection_address", "collection_contact_name", "collection_contact_phone",
    "preferred_time_window", "items",
  ],
  document_request: ["document_reference", "document_type"],
  billing_support: ["invoice_reference"],
  certificate_support: ["certificate_reference"],
};

export function detailsForService(type, draft) {
  const details = Object.fromEntries((serviceFields[type] ?? []).map(key => [key, draft[key]]));
  if (type === "collection_request") {
    details.items = (draft.items ?? []).filter(item => item.name?.trim() || item.lot?.trim());
  }
  if (type === "analysis_request") {
    if (draft.samples?.length) {
      delete details.sample_name;
      delete details.quantity;
      delete details.lot;
    }
    details.samples = (draft.samples ?? []).filter(sample =>
      ["sample_name", "product_name", "matrix", "lot"].some(key => sample[key]?.trim()),
    );
  }
  return details;
}

export function requestDetailLines(details = {}, header = {}) {
  const lines = [];

  if (details.name) lines.push(`Item: ${details.name}`);
  if (details.sample_name) lines.push(`Amostra: ${details.sample_name}`);
  if (details.product_name && details.product_name !== header.product_name) lines.push(`Produto: ${details.product_name}`);
  if (details.matrix && details.matrix !== header.matrix) lines.push(`Matriz: ${details.matrix}`);
  if (details.lot) lines.push(`Lote: ${details.lot}`);
  if (details.document_type) lines.push(`Documento: ${details.document_type}`);
  if (details.document_reference) lines.push(`Referência: ${details.document_reference}`);
  if (details.invoice_reference) lines.push(`Facturação: ${details.invoice_reference}`);
  if (details.certificate_reference) lines.push(`Certificado: ${details.certificate_reference}`);
  if (details.collection_location) lines.push(`Local: ${details.collection_location}`);
  if (details.profile_names?.length) lines.push(`Perfis: ${details.profile_names.join(", ")}`);
  else if (details.requested_profiles?.length) lines.push(`Perfis: ${details.requested_profiles.length}`);
  if (details.collection_required) lines.push("Recolha pelo laboratório solicitada");
  if (Number(details.sample_count) > 0) lines.push(`Amostras em lote: ${details.sample_count}`);
  if (details.item_count) lines.push(`Itens de colheita: ${details.item_count}`);

  if (details.collection_address) lines.push(`Endereço: ${details.collection_address}`);
  if (details.preferred_time_window) lines.push(`Horário: ${details.preferred_time_window}`);
  if (details.quantity || details.quantity === 0) lines.push(`Quantidade: ${details.quantity}`);
  if (details.packaging) lines.push(`Embalagem: ${details.packaging}`);
  if (details.notes) lines.push(`Observações: ${details.notes}`);
  return lines;
}
