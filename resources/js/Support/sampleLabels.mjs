export function canPrintSampleLabels(request) {
  return request.can_contact !== false && ['pending', 'in_progress'].includes(request.status)
    && Boolean(request.intake?.approved_at) && request.intake.received < request.intake.total
}

export function printSelection(sheet, selected, format, start, perSheet) {
  if (!sheet || !selected.length) return null
  const positions = new Set(selected)
  const rows = sheet.rows.filter(row => positions.has(row.position))
  if (rows.length !== selected.length) return null
  const offset = format === 'A4' ? Number(start) - 1 : 0
  if (!Number.isInteger(offset) || offset < 0 || offset >= perSheet) return null
  return {
    preview: rows[0],
    pages: format === 'A4' ? Math.ceil((offset + rows.length) / perSheet) : rows.length,
    query: {
      format,
      edition: sheet.edition,
      ...(offset ? { start: offset + 1 } : {}),
      ...(rows.length === sheet.rows.length ? {} : { rows: rows.map(row => row.position).join(',') }),
    },
  }
}

export const deliveryLimit = 50

export function normalizeSampleCode(code) {
  return String(code ?? '').replace(/\s+/g, '').toUpperCase()
}

export function scanEntryIssue(code, waiting, samples) {
  if (!/^L1-[1-9]\d{0,17}-[1-9]\d{0,8}-[A-F0-9]{20}$/.test(code)) {
    return 'Código inválido. Leia a etiqueta do pedido ou introduza o código impresso.'
  }
  if (waiting.includes(code) || samples.some(sample => sample.code === code)) {
    return 'Esta etiqueta já faz parte da entrega.'
  }
  if (waiting.length + samples.length >= deliveryLimit) return 'Confirme as 50 amostras antes de continuar.'
  return null
}

export function scanIssue(ticket, samples, result) {
  if (ticket && ticket.id !== result.ticket.id) {
    if (!ticket.revision) return 'Esta etiqueta não pertence ao pedido seleccionado. Abra o leitor na entrada de amostras para iniciar outra entrega.'
    return 'Esta etiqueta é de outro pedido. Termine ou limpe a entrega actual antes de mudar de pedido.'
  }
  if (ticket?.revision && ticket.revision !== result.ticket.revision) {
    return 'O laboratório reviu a aprovação. Limpe a selecção e leia as novas etiquetas.'
  }
  if (samples.some(sample => sample.index === result.sample.index)) {
    return 'A amostra ' + (result.sample.index + 1) + ' já está nesta entrega.'
  }
  if (samples.length >= deliveryLimit) return 'Confirme as 50 amostras antes de continuar.'
  return null
}

export function deliveryProgress(ticket, samples) {
  const received = new Set(ticket?.received_indexes)
  const conflicts = samples.filter(sample => received.has(sample.index))
  const incoming = samples.length - conflicts.length
  return { received: received.size, conflicts, incoming, remaining: Math.max(0, (ticket?.total ?? 0) - received.size - incoming) }
}

export function scannedDelivery(data, ticket, samples) {
  return {
    ...data,
    revision: ticket.revision,
    rows: samples.map(sample => sample.index),
    codes: samples.map(sample => sample.code),
    received: true,
  }
}
