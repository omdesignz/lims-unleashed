import { formatDate } from '../Utils/presentation.mjs'

/** Match the ledger's decimal(18,4) precision, including near its upper limit. */
function scaled(input) {
  const value = String(input ?? '').trim().replace(',', '.')
  if (!/^\d{1,14}(?:\.\d{1,4})?$/.test(value)) return null
  const [whole, fraction = ''] = value.split('.')
  return BigInt(whole + fraction.padEnd(4, '0'))
}

function decimal(quantity) {
  const value = quantity.toString().padStart(5, '0')
  const fraction = value.slice(-4).replace(/0+$/, '')
  return value.slice(0, -4) + (fraction ? ',' + fraction : '')
}

export function balanceAfter(value, available) {
  const amount = scaled(value)
  const stock = scaled(available)
  if (amount === null || amount === 0n) return { error: 'Indique uma quantidade positiva com até quatro casas decimais.' }
  if (available === undefined) return { quantity: decimal(amount) }
  if (stock === null || amount > stock) return { error: 'A quantidade ultrapassa o saldo deste lote.' }
  return { quantity: decimal(amount), remaining: decimal(stock - amount) }
}

export function lotProblem(lot, date, otherIds = []) {
  if (!lot) return 'Seleccione um lote de origem.'
  if (lot.blocked) return lot.blocked
  if (otherIds.includes(lot.id)) return 'Lote repetido. Registe a quantidade total numa só linha.'
  if (date && lot.released && lot.released > date) return 'O material ainda não estava libertado nesta data.'
  if (date && lot.received && lot.received > date) return 'O lote ainda não estava disponível nesta data.'
  if (date && lot.expiry && lot.expiry < date) return 'O lote já tinha vencido nesta data.'
  return ''
}

export function lotChoice(lot, date, otherIds) {
  if (!lot) return null
  const problem = lotProblem(lot, date, otherIds)
  const quantity = scaled(lot.quantity)
  const balance = quantity === null ? '' : decimal(quantity) + ' ' + lot.unit
  return {
    lot, value: lot.id, label: lot.number + ' · ' + lot.item,
    optionDetail: [lot.certificate && (lot.certificate.number + ' · v' + lot.certificate.version), lot.warehouse, balance, lot.expiry && 'Val. ' + formatDate(lot.expiry), problem].filter(Boolean).join(' · '),
    disabled: Boolean(problem),
  }
}

export function preparationNumber(number, date, requestId) {
  if (number?.trim()) return number.trim()
  if (!date || !requestId) return ''
  return 'PR-' + date.replaceAll('-', '') + '-' + requestId.slice(0, 8).toUpperCase()
}

export function reagentLabels(lot, copies) {
  return /^[1-9]\d?$/.test(String(copies)) && Number(copies) <= 50
    ? { ids: lot, format: 'reagent', copies: Number(copies) }
    : null
}

export function consumptionPayload(data, lab, control, certificate = null) {
  const evidence = certificate?.id ? { material_certificate_id: certificate.id } : {}
  const quantity = String(data.quantity_used).trim().replace(',', '.')
  if (data.usage_type !== 'internal_qc') return { ...data, ...evidence, quantity_used: quantity }
  return {
    context_lab_id: lab, revision: control?.revision, batch_id: data.batch_id, ...evidence,
    quantity, used_on: data.date, purpose: data.remarks.trim(),
    equipment_id: data.equipment_id || null, open_control: true,
  }
}

export function previousControlUse(uses, batch, date, unit) {
  if (!batch || !date) return ''
  const total = (uses ?? []).reduce((sum, use) => {
    if (use.reversed || Number(use.batch) !== Number(batch) || use.date !== date) return sum
    return sum + (scaled(use.quantity) ?? 0n)
  }, 0n)
  if (total === 0n) return ''
  const amount = [decimal(total), unit].filter(Boolean).join(' ')
  return 'Esta ficha já regista ' + amount + ' deste lote em ' + formatDate(date) + '. Confirme que se trata de outra saída.'
}
