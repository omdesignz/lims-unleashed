import { counted, formatQuantity, shiftCalendarDay, laboratoryDate } from '../Utils/presentation.mjs'

/**
 * How stock reads on every inventory screen. The thresholds are those of the
 * Inventory model's `stock_status`: none, at or below the minimum, at or below the
 * reorder point, available.
 */
export function stockStatus(position) {
  const available = Number(position.qty_available ?? 0)
  if (available <= 0) return 'out_of_stock'
  if (available <= Number(position.min_stock_level ?? 0)) return 'critical_stock'
  if (available <= Number(position.reorder_point ?? 0)) return 'low_stock'
  return 'in_stock'
}

export const stockStatuses = {
  out_of_stock: { label: 'Sem existências', tone: 'bad', level: 'out' },
  critical_stock: { label: 'Abaixo do mínimo', tone: 'bad', level: 'critical' },
  low_stock: { label: 'A repor', tone: 'wait', level: 'low' },
  in_stock: { label: 'Disponível', tone: 'ok', level: 'ok' },
}
const urgency = Object.keys(stockStatuses)

/** The stock of an item across its warehouses; the neediest position sets its status. */
export function itemStock(positions = []) {
  const sum = key => positions.reduce((total, position) => total + Number(position[key] ?? 0), 0)
  return {
    available: sum('qty_available'),
    minimum: sum('min_stock_level'),
    reorder: sum('reorder_point'),
    status: positions.map(stockStatus).sort((a, b) => urgency.indexOf(a) - urgency.indexOf(b))[0] ?? 'out_of_stock',
  }
}

/** Widths, in percent, of a stock meter. Twice the reorder point fills it. Null without a reorder point. */
export function stockMeter({ available, reorder }) {
  if (!(Number(reorder) > 0)) return null
  const scale = Number(reorder) * 2
  const percent = value => Math.round(Math.min(100, Math.max(0, (Number(value) / scale) * 100)) * 10) / 10
  return { fill: percent(available), mark: 50 }
}

export const withUnit = (quantity, unit) => `${formatQuantity(quantity)}${unit ? ` ${unit}` : ''}`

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
export const movementReason = reason => reasons[reason] ?? (reason || 'Sem motivo registado')

/** Exact difference between what was counted and what was recorded, to four decimals; null until counted. */
export function countDifference(line) {
  if (line.counted === '' || line.counted === null || line.counted === undefined) return null
  const counted = Number(String(line.counted).replace(',', '.'))
  if (!Number.isFinite(counted) || counted < 0) return NaN
  return (Math.round(counted * 10000) - Math.round(Number(line.expected) * 10000)) / 10000
}

/** Lots still holding stock, the first to expire first; expired ones stay last so they are never the default. */
export function usableLots(position, today = laboratoryDate(new Date())) {
  const day = batch => batch.expiry_date?.slice(0, 10) ?? '9999-12-31'
  return (position?.batches ?? [])
    .filter(batch => Number(batch.qty_remaining) > 0)
    .map(batch => ({ ...batch, expired: day(batch) < today }))
    .sort((a, b) => Number(a.expired) - Number(b.expired) || day(a).localeCompare(day(b)) || a.id - b.id)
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
  return lines.find(line => is(line.batch)) ?? lines.find(line => [line.item.barcode, line.item.code, line.item.internal_code].some(is)) ?? null
}
