import { counted, formatDate, formatQuantity, shiftCalendarDay, laboratoryDate } from '../Utils/presentation.mjs'

/**
 * How stock reads on every inventory screen. The thresholds are those of the
 * Inventory model's `stock_status`: none, at or below the minimum, at or below the
 * reorder point, available.
 */
export function stockStatus(position) {
  const available = Number(position.usable_quantity ?? position.qty_available ?? 0)
  if (available <= 0) return 'out_of_stock'
  if (available <= Number(position.min_stock_level ?? 0)) return 'critical_stock'
  if (available <= Number(position.reorder_point ?? 0)) return 'low_stock'
  return 'in_stock'
}

export const stockStatuses = {
  out_of_stock: { label: 'Sem saldo disponível', tone: 'bad', level: 'out' },
  critical_stock: { label: 'Abaixo do mínimo', tone: 'bad', level: 'critical' },
  low_stock: { label: 'A repor', tone: 'wait', level: 'low' },
  in_stock: { label: 'Disponível', tone: 'ok', level: 'ok' },
}
const urgency = Object.keys(stockStatuses)

/** The stock of an item across its warehouses; the neediest position sets its status. */
export function itemStock(positions = []) {
  const sum = key => positions.reduce((total, position) => total + Number(position[key] ?? 0), 0)
  return {
    available: positions.reduce((total, row) => total + Number(row.usable_quantity ?? row.qty_available ?? 0), 0),
    minimum: sum('min_stock_level'),
    reorder: sum('reorder_point'),
    status: positions.map(stockStatus).sort((a, b) => urgency.indexOf(a) - urgency.indexOf(b))[0] ?? 'out_of_stock',
  }
}

export function itemStockBadge({ status, available }) {
  const badge = stockStatuses[status]
  return status === 'out_of_stock' && available > 0 ? { ...badge, label: 'Rutura parcial' } : badge
}

/** Widths, in percent, of a stock meter. Twice the reorder point fills it. Null without a reorder point. */
export function stockMeter({ available, reorder }) {
  if (!(Number(reorder) > 0)) return null
  const scale = Number(reorder) * 2
  const percent = value => Math.round(Math.min(100, Math.max(0, (Number(value) / scale) * 100)) * 10) / 10
  return { fill: percent(available), mark: 50 }
}

export const withUnit = (quantity, unit) => `${formatQuantity(quantity)}${unit ? ` ${unit}` : ''}`

/** Show quantities only when every result has the same known unit. */
export function consumptionCards(stats, itemCount, activeDays) {
  const unit = stats.single_unit
  const frequent = stats.most_frequent_item
  const busiest = stats.busiest_day
  return [
    { label: 'Consumos', value: formatQuantity(stats.total_uses ?? 0), detail: counted(activeDays, 'dia com utilização', 'dias com utilização') },
    unit
      ? { label: 'Quantidade total', value: withUnit(stats.total_consumption, unit), detail: 'Média diária de ' + withUnit(stats.avg_daily_consumption, unit) }
      : { label: 'Itens', value: formatQuantity(itemCount), detail: 'Quantidades discriminadas por item' },
    { label: 'Uso mais frequente', value: frequent?.reagent_name || 'Sem dados', detail: counted(frequent?.usage_count ?? 0, 'registo') },
    { label: 'Dia mais activo', value: busiest ? formatDate(busiest.date) : 'Sem dados', detail: counted(busiest?.usage_count ?? 0, 'registo') },
  ]
}

/** "dura cerca de 23 dias": how long the stock lasts at the current pace. */
export function stockLasts(daysLeft) {
  if (daysLeft === null || daysLeft === undefined) return null
  if (daysLeft < 1) return 'acaba hoje'
  if (daysLeft > 365) return 'dura mais de um ano'
  return `dura cerca de ${counted(daysLeft, 'dia')}`
}

/** The day the stock runs out at the current pace. */
export const runsOutOn = (daysLeft, today = laboratoryDate(new Date())) => (daysLeft === null || daysLeft === undefined || daysLeft > 730
  ? null
  : shiftCalendarDay(today, daysLeft))

const itemStatuses = {
  active: ['Activo', 'ok'],
  inactive: ['Inactivo', 'neutral'],
  maintenance: ['Em manutenção', 'wait'],
  'calibration due': ['Calibração em falta', 'wait'],
  expired: ['Fora de validade', 'bad'],
  'out of stock': ['Sem existências', 'bad'],
  'low stock': ['Existências baixas', 'wait'],
}

/** The catalogue's own status, in Portuguese for the ones the application seeds. */
export function itemStatus(status) {
  const name = status?.name ?? ''
  const [label, tone] = itemStatuses[name.trim().toLowerCase()] ?? [name || 'Sem estado', 'neutral']
  return { label, tone: /^activo/i.test(label) ? 'ok' : tone }
}

/** A date that limits the use of an item: expiry or calibration. */
export function deadline(days, { late, today = 'hoje', soon = 30, notice = 60 }) {
  if (days === null || days === undefined) return null
  if (days < 0) return { tone: 'bad', text: `${late} há ${counted(-days, 'dia')}` }
  if (days === 0) return { tone: 'bad', text: today }
  return { tone: days <= soon ? 'wait' : days <= notice ? 'run' : 'ok', text: `em ${counted(days, 'dia')}` }
}

export const metrologyStatuses = {
  hold: { label: 'Metrologia bloqueada', tone: 'bad' },
  incomplete: { label: 'Metrologia incompleta', tone: 'wait' },
  review_due: { label: 'Revisão metrológica', tone: 'wait' },
  validated: { label: 'Metrologia validada', tone: 'ok' },
}

const reasons = {
  physical_count: 'Contagem física',
  damaged: 'Danificado ou perdido',
  found_extra: 'Excedente encontrado',
  quality_control: 'Rejeitado no controlo de qualidade',
  expired: 'Fora de validade',
  calibration: 'Ajuste de calibração',
  other: 'Outro motivo',
}
export const adjustmentReasons = Object.entries(reasons).map(([value, label]) => ({ value, label }))
export function movementReason(reason) {
  if (!reason) return 'Sem motivo registado'
  if (reason === 'Transfer quantity difference') return 'Diferença devolvida à origem'
  if (reason.startsWith('Transfer to ')) return 'Transferência para ' + reason.slice(12)
  if (reason.startsWith('Transfer from ')) return 'Transferência de ' + reason.slice(14)
  return Object.hasOwn(reasons, reason) ? reasons[reason] : reason
}

/** Exact difference between what was counted and what was recorded, to four decimals; null until counted. */
export function countDifference(line) {
  if (line.counted === '' || line.counted === null || line.counted === undefined) return null
  const counted = Number(String(line.counted).replace(',', '.'))
  if (!Number.isFinite(counted) || counted < 0) return NaN
  return (Math.round(counted * 10000) - Math.round(Number(line.expected) * 10000)) / 10000
}

/** Lots still holding stock, the first to expire first; expired ones stay last so they are never the default. */
export function usableLots(position, today = laboratoryDate(new Date())) {
  const day = batch => batch.effective_expiry ?? batch.expiry_date?.slice(0, 10) ?? '9999-12-31'
  return (position?.batches ?? [])
    .filter(batch => Number(batch.qty_remaining) > 0)
    .map(batch => ({
      ...batch,
      expired: day(batch) < today,
      blocked: Boolean(batch.issue_block || day(batch) < today || (batch.release_state && batch.release_state !== 'released')),
    }))
    .sort((a, b) => Number(a.blocked) - Number(b.blocked) || Number(a.expired) - Number(b.expired) || day(a).localeCompare(day(b)) || a.id - b.id)
}

/** The same day some months later, or the last day of a shorter month. */
export function addMonths(date, months) {
  const [year, month, day] = String(date ?? '').split('-').map(Number)
  if (!year || !month || !day) return ''
  const last = new Date(Date.UTC(year, month - 1 + months + 1, 0))
  last.setUTCDate(Math.min(day, last.getUTCDate()))
  return last.toISOString().slice(0, 10)
}

/** Where a purchase order stands, on every inventory screen. */
const orderStatuses = {
  PENDING: ['Por decidir', 'wait', true],
  DELAYED: ['Atrasado', 'bad', true],
  PLACED: ['Encomendado', 'run', true],
  APPROVED: ['Aprovado', 'run', true],
  ORDERED: ['Encomendado', 'run', true],
  PROCESS_IN_PROGRESS: ['Em processamento', 'run', true],
  PARTIALLY_RECEIVED: ['Recebido em parte', 'wait', true],
  DELIVERED: ['Entregue', 'ok', false],
  RECEIVED: ['Recebido', 'ok', false],
  COMPLETED: ['Concluído', 'ok', false],
  REJECTED: ['Rejeitado', 'done', false],
  CANCELLED: ['Cancelado', 'done', false],
  CANCELLED_BY_SUPPLIER: ['Cancelado pelo fornecedor', 'done', false],
  CANCELLED_BY_USER: ['Cancelado', 'done', false],
}
export function orderStatus(status) {
  const [label, tone, open] = orderStatuses[String(status ?? '').toUpperCase()] ?? [status || 'Sem estado', 'neutral', false]
  return { label, tone, open }
}

/** The line a read or typed code belongs to: a whole lot, barcode or item code, never a part of one. */
export function scannedLine(lines, code) {
  const wanted = String(code ?? '').trim().toLowerCase()
  if (!wanted) return null
  const is = text => String(text ?? '').trim().toLowerCase() === wanted
  if (/^batch:\d+$/.test(wanted)) return lines.find(line => is('batch:' + line.batch_id)) ?? null
  const lots = lines.filter(line => is(line.batch))
  const matches = lots.length ? lots : lines.filter(line => [line.item.barcode, line.item.code, line.item.internal_code].some(is))
  if (matches.length > 1 && matches.some(line => line.batch_id)) return null
  return matches[0] ?? null
}

/** Warehouse display objects and local row keys must never be submitted as stock evidence. */
export function openingStock(rows) {
  const keys = ['qty_available', 'min_stock_level', 'reorder_point']
  const emptyRow = rows.length === 1 && !rows[0].id && keys.every(key => Number(rows[0][key] || 0) === 0)
  if (emptyRow) return { warehouses: [], errors: {} }

  const errors = {}
  const seen = new Set()
  const warehouses = rows.map((row, index) => {
    const id = Number(row.id)
    const fields = {}
    if (!Number.isSafeInteger(id) || id < 1) fields.id = 'Escolha o armazém desta linha.'
    else if (seen.has(id)) fields.id = 'Este armazém já consta de outra linha.'
    else seen.add(id)
    const position = { id }
    for (const key of keys) {
      const value = row[key] === '' || row[key] == null ? (key === 'qty_available' ? '' : 0) : row[key]
      if (!/^\d{1,14}(?:\.\d{1,4})?$/.test(String(value))) fields[key] = 'Indique um valor não negativo com até quatro casas decimais.'
      position[key] = value
    }
    if (Object.keys(fields).length) errors[index] = fields
    return position
  })
  return { warehouses, errors }
}

export function warehouseFieldErrors(errors) {
  const result = {}
  for (const [path, message] of Object.entries(errors)) {
    const match = /^warehouses\.(\d+)(?:\.(id|qty_available|min_stock_level|reorder_point))?$/.exec(path)
    if (!match) continue
    const [, index, key = 'id'] = match
    result[index] ??= {}
    result[index][key] = message
  }
  return result
}
