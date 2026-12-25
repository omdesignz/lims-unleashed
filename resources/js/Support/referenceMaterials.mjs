import { daysUntil } from '../Utils/presentation.mjs'

export function materialStage(lot, today) {
  const expiry = lot.monitor_expiry ?? lot.effective_expiry
  const days = daysUntil(expiry, today)
  const decision = lot.certificate?.decision
  if (lot.release_state === 'withdrawn') return { label: 'Lote retirado', tone: 'neutral' }
  if (!Number(lot.qty_remaining)) return { label: 'Sem saldo', tone: 'neutral' }
  if (days !== null && days < 0 && decision === 'pending' && (!lot.effective_expiry || lot.effective_expiry >= today)) {
    return { label: 'Documento vencido', tone: 'bad' }
  }
  if (days !== null && days < 0) return { label: 'Vencido', tone: 'bad' }
  if (decision === 'withdrawn') return { label: 'Certificado retirado', tone: 'bad' }
  if (decision === 'returned') return { label: 'A corrigir', tone: 'wait' }
  if (decision === 'pending') return { label: 'Por verificar', tone: 'wait' }
  if (decision !== 'approved') return { label: 'Sem documento', tone: 'wait' }
  if (lot.release_state === 'held') return { label: 'Quarentena', tone: 'wait' }
  if (lot.issue_block || !expiry || lot.release_state !== 'released') return { label: 'Indisponível', tone: 'bad' }
  if (days === 0) return { label: 'Vence hoje', tone: 'wait' }
  if (days === 1) return { label: 'Vence amanhã', tone: 'wait' }
  if (days !== null && days <= 30) return { label: 'Vence em ' + days + ' dias', tone: 'wait' }
  return { label: 'Disponível', tone: 'ok' }
}

export function materialProperty(row = {}) {
  const value = raw => String(raw ?? '').replace('.', ',')
  return {
    name: row.name ?? '', value: value(row.value), unit: row.unit ?? '',
    uncertainty: value(row.uncertainty), coverage: row.coverage ?? '',
  }
}

export function certificateDraft(version, lab, revision) {
  const previous = version?.decision === 'returned' ? version : null
  return {
    revision, context_lab_id: lab, kind: version?.kind ?? 'certified', number: previous?.number ?? '',
    producer: version?.producer ?? '', producer_lot: previous?.producer_lot ?? '',
    matrix: version?.matrix ?? '', issued_on: previous?.issued_on ?? '', expires_on: previous?.expires_on ?? '',
    intended_use: version?.intended_use ?? '', storage: version?.storage ?? '',
    traceability: previous?.traceability ?? '', evidence_reference: previous?.evidence_reference ?? '',
    reference_ids: [], attachment: null,
    properties: previous?.properties?.map(materialProperty) ?? [materialProperty()],
  }
}

export function materialLimit(lot, expiry) {
  return [lot.effective_expiry, expiry].filter(Boolean).sort()[0] ?? null
}

export function matchingLot(lot, number) {
  return !number.trim() || number.trim().toLowerCase() === lot.batch_number.toLowerCase()
}

export function certificateDecision(form, checks) {
  const { revision, context_lab_id, decision, review_note } = form
  const data = { revision, context_lab_id, decision, review_note }
  if (decision !== 'approved') return data
  return { ...data, release: !!form.release, ...Object.fromEntries(Object.keys(checks).map(key => [key, !!form[key]])) }
}
