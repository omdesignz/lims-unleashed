import { formatDate, shiftCalendarDay } from '../Utils/presentation.mjs'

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

export const amount = (value, unit = '') => (value === null || value === undefined ? 'Sem valor' : `${Number(value).toLocaleString('pt-PT', { maximumFractionDigits: 4 })}${unit ? (unit === '%' ? ' %' : ` ${unit}`) : ''}`)
export const aim = objective => `${objective.direction === 'at_least' ? 'Pelo menos' : 'No máximo'} ${amount(objective.target, objective.unit)}`

/**
 * Where an objective stands: the last period that ended speaks for it. One still running
 * only shows how it is going, and an empty one asks for its figure.
 */
export function standing(objective, track) {
  const ended = track.filter(period => period.closed)
  const last = [...ended].reverse().find(period => period.value !== null) ?? null
  const running = track.find(period => !period.closed && period.value !== null) ?? null
  const missing = objective.source === 'manual' ? ended.filter(period => period.value === null && period.stage !== 'absent').length : 0
  if (objective.status === 'closed') return { key: 'closed', label: 'Encerrado', tone: 'done', last: last ?? running, missing: 0 }
  if (!last && !missing && ended.some(period => period.stage === 'absent')) return { key: 'absent', label: 'Sem avaliação', tone: 'neutral', last: null, missing }
  if (!last) return { key: 'empty', label: missing ? 'Por medir' : 'A começar', tone: missing ? 'wait' : 'neutral', last: running, missing }
  return last.met ? { key: 'met', label: 'Cumpre', tone: 'ok', last, missing } : { key: 'missed', label: 'Abaixo do pretendido', tone: 'bad', last, missing }
}
/** "Abaixo" only makes sense when more is better. */
export const standingLabel = (objective, state) => (state.key === 'missed' && objective.direction === 'at_most' ? 'Acima do pretendido' : state.label)

export function figure(value) {
  const clean = String(value ?? '').replaceAll(' ', '').replace(',', '.')
  return /^-?(?:\d+(?:\.\d{0,4})?|\.\d{1,4})$/.test(clean) && Number.isFinite(Number(clean)) ? Number(clean) : null
}

const rounded = value => Math.round(value * 10000) / 10000
export const difference = (value, unit) => amount(Math.abs(rounded(value)), unit === '%' ? 'p.p.' : unit)
export const plain = value => value == null ? '' : String(value).replace('.', ',')
export function comparison(objective, value) {
  if (value == null || objective.target == null) return ''
  const delta = rounded(value - objective.target)
  if (delta === 0) return 'Na meta'
  return difference(delta, objective.unit) + (delta > 0 ? ' acima da meta' : ' abaixo da meta')
}

export function changeSince(objective, value) {
  if (value == null || objective.baseline == null) return ''
  const delta = rounded(value - objective.baseline)
  if (delta === 0) return 'Sem variação'
  return (delta > 0 ? '+' : '−') + difference(delta, objective.unit)
}

export function objectiveCycle(item, today) {
  return {
    title: item.title, source: item.source, definition: item.definition, unit: item.unit, direction: item.direction,
    target: item.target, baseline: item.last?.value ?? item.baseline, frequency: item.frequency, owner_id: item.owner_id,
    previous_id: item.id, previous_revision: item.progress_revision,
    starts_on: item.ends_on ? shiftCalendarDay(item.ends_on, 1) : today, plan: item.plan, previous: item.reference,
  }
}

export function objectiveTone(stage) {
  if (['plan', 'recheck', 'rework', 'reopen'].includes(stage)) return 'bad'
  if (['missing', 'verify', 'unassigned', 'done'].includes(stage)) return 'wait'
  if (['met', 'verified'].includes(stage)) return 'ok'
  if (['implement', 'running'].includes(stage)) return 'run'
  return stage === 'closed' ? 'done' : 'neutral'
}

export function objectiveList(rows) {
  const rank = item => item.reopen ? 0 : item.stage === 'recheck' ? 1 : item.late ? 2 : item.pending ? 3 : item.missing ? 4 : item.status === 'closed' ? 7 : item.owner_missing ? 5 : 6
  return [...rows].sort((a, b) => rank(a) - rank(b) || (a.deadline || '9999').localeCompare(b.deadline || '9999') || a.title.localeCompare(b.title, 'pt'))
}

export function readingQueue(rows, skipped = []) {
  const available = rows.filter(item => item.next_reading && item.status === 'active' && !skipped.includes(item.id))
    .sort((a, b) => a.next_reading.end.localeCompare(b.next_reading.end) || a.title.localeCompare(b.title, 'pt') || a.id - b.id)
  return {
    next: available[0] ?? null, canSkip: available.length > 1,
    count: available.reduce((total, item) => total + item.missing, 0),
  }
}

export function objectiveReviewers(people, period, owner, reassign = false) {
  const follow = period?.follow_up
  return people.filter(person => person.reviewer && person.id !== owner
    && (!period?.sources?.length || person.can_view_cases)
    && (!reassign || (person.id !== follow?.implemented_by_id && person.id !== follow?.reviewer_id)))
}

export function verificationChoices(objective, period, track) {
  const executed = period.follow_up?.implemented_at
  if (!executed) return []
  return track.filter(row => row.closed && row.met && row.start > period.start && row.end >= executed.slice(0, 10)
    && (objective.source !== 'manual' || !row.recorded_at || Date.parse(row.recorded_at) >= Date.parse(executed)))
}

export function closingStatus(objective, track, today) {
  const current = track.find(row => !row.closed)
  const measured = track.filter(row => row.value != null)
  if (!track.length) return { error: 'O primeiro período ainda não começou.' }
  if (objective.pending || objective.missing) return { error: 'Conclua as medições em falta e o seguimento dos desvios.' }
  if (current?.met === false) return { error: 'O período em curso está fora da meta. Aguarde o fim do período para avaliar o desvio.' }
  if (!measured.length && (!objective.ends_on || objective.ends_on >= today)) return { error: 'Registe um resultado ou aguarde a data de fim para concluir sem avaliação.' }
  const last = current && current.value == null && objective.source === 'manual' ? track.findLast(row => row.closed) : track.at(-1)
  if (!last) return { error: 'Aguarde o fim do período.' }
  return { end: last.end < today ? last.end : today, measured: measured.length, met: measured.filter(row => row.met).length,
    ...(objective.absent || !measured.length ? { acknowledge: true } : {}) }
}

export function periodAction(row, objective, manage, work) {
  if (objective.status === 'closed' || !row || !work) return null
  if (row.unavailable && manage && ['verify', 'recheck'].includes(row.stage)) return ['reassign', 'Reatribuir verificação']
  if (row.unavailable && manage) return row.follow_up ? ['plan', 'Reatribuir plano'] : ['edit', 'Atribuir responsável']
  if (row.stage === 'missing' && objective.can_measure) return ['measure', 'Registar valor']
  if (['plan', 'rework'].includes(row.stage) && manage) return ['plan', row.stage === 'plan' ? 'Analisar desvio' : 'Rever plano']
  if (row.can_implement) return ['implement', 'Registar execução']
  if (row.can_verify && !row.blocked) return ['verify', 'Verificar eficácia']
  if (row.stage === 'running' && objective.can_measure && objective.source === 'manual' && row.value == null) return ['measure', 'Registar valor']
  return null
}

export function objectiveStep(objective, track, manage, work) {
  if (objective.reopen) return { text: 'Os dados ou as evidências mudaram após o encerramento. Reveja a conclusão.', action: manage && work ? ['reopen', 'Reabrir'] : null }
  if (objective.status === 'closed') return null
  const row = track.find(item => item.start === objective.focus)
  if (row?.pending || row?.stage === 'missing') {
    const title = periodName(row.start, objective.frequency)
    const instruction = row.unavailable ? 'Reveja a atribuição do trabalho'
      : row.blocked && row.can_verify ? 'Aguarde a conclusão dos registos associados'
        : ({
            plan: 'Analise a causa e atribua a resposta.', missing: 'Falta o resultado deste período.',
            implement: 'Registe a execução do plano.', verify: 'Verifique o resultado face ao critério definido.',
            rework: 'A resposta não foi eficaz. Reveja o plano.', recheck: 'A evidência mudou. Volte a verificar a eficácia.',
          })[row.stage]
    return { text: [title, instruction.replace(/\.$/, ''), row.assigned, row.deadline ? (row.late ? 'Em atraso desde ' : 'Até ') + formatDate(row.deadline) : ''].filter(Boolean).join(' · '), action: periodAction(row, objective, manage, work), row }
  }
  if (objective.owner_missing && manage) return { text: 'Escolha uma pessoa activa para acompanhar o objectivo.', action: ['edit', 'Atribuir responsável'] }
  if (objective.stage === 'done') return { text: 'O período de acompanhamento terminou. Registe a conclusão.', action: manage ? ['close', 'Encerrar objectivo'] : null }
  return null
}
