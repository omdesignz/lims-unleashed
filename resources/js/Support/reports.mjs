import { formatDate, formatQuantity } from '../Utils/presentation.mjs'

const decimals = digits => new Intl.NumberFormat('pt-AO', { maximumFractionDigits: digits })
const money = new Intl.NumberFormat('pt-AO', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
const short = new Intl.NumberFormat('pt-AO', { notation: 'compact', maximumFractionDigits: 1 })

/** A value of a report in words, the same way the PDF writes it. */
export function reportValue(value, format = 'text') {
  if (value === null || value === undefined || value === '') return '—'
  return {
    count: () => decimals(0).format(value), decimal: () => decimals(2).format(value), percent: () => `${decimals(1).format(value)} %`,
    days: () => `${decimals(1).format(value)} d`, currency: () => `${money.format(value)} AOA`, date: () => formatDate(value),
    trend: () => value.map(formatQuantity).join('; '),
  }[format]?.() ?? String(value)
}

/** Millions of kwanzas do not fit in a cell: the short form there, the full one on hover. */
export const headline = ({ value, format }) => (format === 'currency' && Math.abs(value ?? 0) >= 1_000_000 ? `${short.format(value)} AOA` : reportValue(value, format))

export function changeText({ value, before, change, format }) {
  if (value === null || before === null) return ''
  if (Number(change) === 0) return 'Igual ao período anterior'
  if (Number(before) === 0) return `${reportValue(before, format)} no período anterior`
  const size = format === 'percent' ? `${decimals(1).format(Math.abs(change))} p.p.` : headline({ value: Math.abs(change), format })
  return `${change > 0 ? '+' : '−'}${size} face a ${headline({ value: before, format })}`
}

export const isNumeric = format => !['text', 'date', 'trend'].includes(format)

/** The palette's second colour is a soft red: here two series are two facts, and neither is an alarm. */
export const plainSeries = series => series.map((one, index) => (one.tone ? one : { ...one, slot: [0, 2, 4, 3][index] }))

/** Cells of the figures in full rows: five or fewer in one, more in two. */
export const figureColumns = count => (count > 5 ? Math.ceil(count / 2) : count)

/** What goes in the address: a known period by name, any other by its dates. */
export const reportQuery = ({ preset, from, to }, customerId) => ({
  ...(preset ? { period: preset } : { from, to }), ...(customerId ? { customer_id: customerId } : {}),
})

/** Reports under the name of their group, groups in the order they first appear. */
export const grouped = reports => [...Map.groupBy(reports, report => report.group)].map(([name, list]) => ({ name, reports: list }))
