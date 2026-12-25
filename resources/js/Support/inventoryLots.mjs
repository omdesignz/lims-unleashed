import { daysUntil, formatDate, laboratoryDate } from '../Utils/presentation.mjs'
import { usableLots, withUnit } from './inventory.mjs'

export function lotStatus(lot, today = laboratoryDate(new Date())) {
  const expiry = lot.effective_expiry ?? lot.expiry_date
  const days = daysUntil(expiry, today)
  if (lot.release_state === 'withdrawn') return { label: 'Retirado', tone: 'neutral' }
  if (Number(lot.qty_remaining) === 0) return { label: 'Sem saldo', tone: 'neutral' }
  if (days !== null && days < 0) return { label: 'Vencido', tone: 'bad' }
  if (lot.release_state === 'held') return { label: 'Quarentena', tone: 'wait' }
  if (lot.issue_block) return { label: 'Indisponível', tone: 'bad' }
  if (days === 0) return { label: 'Vence hoje', tone: 'wait' }
  if (days === 1) return { label: 'Vence amanhã', tone: 'wait' }
  if (days !== null && days <= 30) return { label: 'Vence em ' + days + ' dias', tone: 'wait' }
  return { label: 'Disponível', tone: 'ok' }
}

export function sources(position, date, today = laboratoryDate(new Date())) {
  if (!position) return []
  const rows = usableLots(position, today).map(lot => ({
    ...lot, value: lot.id, quantity: lot.qty_remaining,
    blocked: lot.issue_block || position.issue_block || (lot.blocked ? lotStatus(lot, today).label : '')
      || (date && lot.material_released_on && date < lot.material_released_on ? 'Libertado a ' + formatDate(lot.material_released_on) : '')
      || (date && lot.received_date && date < lot.received_date ? 'Recebido a ' + formatDate(lot.received_date) : ''),
  }))
  const loose = position.loose_quantity ?? (rows.length ? 0 : position.usable_quantity ?? position.qty_available ?? 0)
  if (Number(loose) > 0) rows.push({ value: '', quantity: loose, blocked: position.issue_block || position.loose_issue_block || '' })
  return rows
}

export function suggestedBatch(position, date, preferred = null, today) {
  const rows = sources(position, date, today)
  if (preferred) return rows.find(row => row.id === Number(preferred))?.id ?? Number(preferred)
  return rows.find(row => !row.blocked)?.value ?? ''
}

export function selectedSource(position, batchId, date, today) {
  const source = sources(position, date, today).find(row => String(row.value) === String(batchId ?? ''))
  if (!source) return { blocked: batchId ? 'O lote seleccionado já não está na origem.' : 'Escolha uma origem com saldo disponível.', max: 0 }
  return { ...source, max: source.blocked ? 0 : Number(source.quantity) }
}

export function sourceLabel(source, unit) {
  const expiry = source.effective_expiry ?? source.expiry_date
  return [source.batch_number ? source.batch_number + ' · #' + source.id : 'Sem lote', withUnit(source.quantity, unit),
    expiry ? 'até ' + formatDate(expiry) : '', source.blocked].filter(Boolean).join(' · ')
}

export function suggestedMaterialUse(category) {
  if (!category || category.inventory_type === 'equipment') return null
  if (/reagentes/i.test(category.name)) return 'reagent'
  return /^consum[ií]veis/i.test(category.name) ? 'consumable' : 'stock'
}

export function receiptHold(line, field, supplierBlocked, caseOpened, today = laboratoryDate(new Date())) {
  const limit = [field.expiry_date, laboratoryDate(line.item?.reagent_expiry_date)].filter(Boolean).sort()[0]
  if (limit && limit < today) return 'Validade ultrapassada'
  if (supplierBlocked) return 'Qualificação do fornecedor pendente'
  if (caseOpened) return 'Investigação de recepção'
  const reagent = line.item?.consumption_mode ? line.item.consumption_mode === 'reagent'
    : line.item?.category?.inventory_type !== 'equipment' && (line.item?.is_reagent || suggestedMaterialUse(line.item?.category) === 'reagent')
  if (field.is_reference_material || line.item?.consumption_mode === 'reference') return 'Material de referência com certificado por verificar'
  if (line.item?.control_required) return 'Controlo interno do lote pendente'
  if (!limit && reagent) return 'Falta confirmar a validade'
  return field.quarantine ? 'Inspecção pendente' : ''
}
