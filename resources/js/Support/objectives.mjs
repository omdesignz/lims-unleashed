export const frequencies = {
  monthly: { label: 'Mensal', period: 'mês' },
  quarterly: { label: 'Trimestral', period: 'trimestre' },
  half_yearly: { label: 'Semestral', period: 'semestre' },
  yearly: { label: 'Anual', period: 'ano' },
}
const months = ['Jan', 'Fev', 'Mar', 'Abr', 'Mai', 'Jun', 'Jul', 'Ago', 'Set', 'Out', 'Nov', 'Dez']

/** "Mar 2026", "1.º trim. 2026", "2.º sem. 2026" or "2026". */
export function periodName(start, frequency) {
  const [year, month] = start.split('-').map(Number)
  if (frequency === 'yearly') return String(year)
  if (frequency === 'half_yearly') return `${month < 7 ? 1 : 2}.º sem. ${year}`
  if (frequency === 'quarterly') return `${Math.floor((month - 1) / 3) + 1}.º trim. ${year}`
  return `${months[month - 1]} ${year}`
}

export const amount = (value, unit = '') => (value === null || value === undefined ? 'Sem valor' : `${Number(value).toLocaleString('pt-PT', { maximumFractionDigits: 2 })}${unit ? (unit === '%' ? ' %' : ` ${unit}`) : ''}`)
export const aim = objective => `${objective.direction === 'at_least' ? 'Pelo menos' : 'No máximo'} ${amount(objective.target, objective.unit)}`

/**
 * Where an objective stands: the last period that ended speaks for it. One still running
 * only shows how it is going, and an empty one asks for its figure.
 */
export function standing(objective, track) {
  const ended = track.filter(period => period.closed)
  const last = [...ended].reverse().find(period => period.value !== null) ?? null
  const running = track.find(period => !period.closed && period.value !== null) ?? null
  const missing = objective.source === 'manual' ? ended.filter(period => period.value === null).length : 0
  if (objective.status === 'closed') return { key: 'closed', label: 'Encerrado', tone: 'done', last: last ?? running, missing: 0 }
  if (!last) return { key: 'empty', label: missing ? 'Por medir' : 'A começar', tone: missing ? 'wait' : 'neutral', last: running, missing }
  return last.met ? { key: 'met', label: 'Cumpre', tone: 'ok', last, missing } : { key: 'missed', label: 'Abaixo do pretendido', tone: 'bad', last, missing }
}
/** "Abaixo" only makes sense when more is better. */
export const standingLabel = (objective, state) => (state.key === 'missed' && objective.direction === 'at_most' ? 'Acima do pretendido' : state.label)
