export const laboratoryTimeZone = 'Africa/Luanda'
const date = { timeZone: laboratoryTimeZone, dateStyle: 'medium' }
const local = new Intl.DateTimeFormat('sv-SE', {
  timeZone: laboratoryTimeZone, year: 'numeric', month: '2-digit', day: '2-digit',
  hour: '2-digit', minute: '2-digit', hourCycle: 'h23',
})
const day = new Intl.DateTimeFormat('pt-AO', date)
const time = new Intl.DateTimeFormat('pt-AO', { ...date, timeStyle: 'short' })
const kwanza = new Intl.NumberFormat('pt-AO', { style: 'currency', currency: 'AOA' })
const quantity = new Intl.NumberFormat('pt-AO', { maximumFractionDigits: 6 })

export function formatQuantity(value) {
  if (value == null || value === '') return '—'
  const number = Number(value)
  return Number.isFinite(number) ? quantity.format(number) : '—'
}

// Unzoned form values and SQL timestamps are Angolan wall time. Laravel also sends UTC ISO strings.
export function laboratoryInstant(value) {
  if (value instanceof Date) return Number.isFinite(value.getTime()) ? value : null
  if (typeof value !== 'string') return null
  const parts = /^(\d{4})-(\d{2})-(\d{2})(?:[T ]((?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d(?:\.\d{1,6})?)?)(Z|[+-]\d{2}:?\d{2})?)?$/.exec(value)
  if (!parts) return null
  const [, year, month, day, clock = '00:00', zone = '+01:00'] = parts
  const calendar = `${year}-${month}-${day}`
  if (new Date(calendar).getUTCDate() !== Number(day)) return null
  const instant = new Date(`${calendar}T${clock}${zone}`)
  return Number.isFinite(instant.getTime()) ? instant : null
}

/** A Date for display formatters: laboratory wall time when unzoned, otherwise whatever the browser can read. */
export function laboratoryTime(value) {
  return laboratoryInstant(value) ?? new Date(value)
}

export function laboratoryDate(value, includeTime = false) {
  const instant = laboratoryInstant(value)
  if (!instant) return ''
  const { year, month, day, hour, minute } = Object.fromEntries(
    local.formatToParts(instant).map(({ type, value }) => [type, value]),
  )
  const date = `${year}-${month}-${day}`
  return includeTime ? `${date}T${hour}:${minute}` : date
}

// Month navigation should stay in February when the selected day was 29, 30 or 31.
export function shiftCalendarDay(day, days = 0, months = 0) {
  const calendar = new Date(day)
  if (months) {
    const preferred = calendar.getUTCDate()
    calendar.setUTCMonth(calendar.getUTCMonth() + months + 1, 0)
    calendar.setUTCDate(Math.min(preferred, calendar.getUTCDate()))
  }
  calendar.setUTCDate(calendar.getUTCDate() + days)
  if (calendar.getUTCFullYear() < 1) return '0001-01-01'
  if (calendar.getUTCFullYear() > 9999) return '9999-12-31'
  return calendar.toISOString().slice(0, 10)
}

export function daysUntil(value, today = new Date()) {
  if (!value) return null
  const day = laboratoryDate(value)
  const reference = laboratoryDate(today)
  return day && reference ? (Date.parse(day) - Date.parse(reference)) / 86400000 : null
}

export function formatDate(value, includeTime = false) {
  if (!value) return 'Sem data'
  const instant = laboratoryInstant(value)
  if (!instant) return 'Data inválida'
  return (includeTime ? time : day).format(instant)
}

const elapsed = new Intl.RelativeTimeFormat('pt', { numeric: 'always', style: 'short' })
// Only days have names that read well inside a sentence: "ontem", "amanhã".
const named = new Intl.RelativeTimeFormat('pt', { numeric: 'auto', style: 'short' })

/** "há 2 h", "há 3 dias", "amanhã": how far a moment is from now, in the largest whole unit. */
export function timeFromNow(value, now = new Date()) {
  const instant = laboratoryInstant(value)
  if (!instant) return 'Sem data'
  const seconds = (instant - now) / 1000
  if (Math.abs(seconds) < 60) return 'agora'
  for (const [unit, size] of [['year', 31536000], ['month', 2592000], ['day', 86400], ['hour', 3600], ['minute', 60]]) {
    if (Math.abs(seconds) >= size) return (unit === 'day' ? named : elapsed).format(Math.trunc(seconds / size), unit).replace(/\.(?=\s|$)/g, '')
  }
}

/** "3 dias", "1 dia": a count with its noun. */
export const counted = (count, singular, plural = `${singular}s`) => `${formatQuantity(count)} ${Number(count) === 1 ? singular : plural}`

export function formatCurrency(value) {
  if (value == null || value === '') return '—'
  const amount = typeof value === 'string' && value.startsWith('AOA ') ? value.slice(4).replaceAll(',', '') : value
  return Number.isFinite(Number(amount)) ? kwanza.format(amount) : '—'
}

export const requestStatuses = {
  pending: { label: 'Pendente', tone: 'neutral' },
  in_progress: { label: 'Em tratamento', tone: 'run' },
  completed: { label: 'Concluído', tone: 'ok' },
  cancelled: { label: 'Cancelado', tone: 'done' },
}

export const paymentStatuses = {
  unpaid: { label: 'Pagamento pendente', tone: 'warning' },
  paid: { label: 'Liquidada', tone: 'success' },
  canceled: { label: 'Anulada', tone: 'danger' },
}
