export const roundLabels = {
  proficiency: 'Proficiência', interlaboratory: 'Interlaboratorial',
  participant: 'Participante', organizer: 'Organizador',
  planned: 'Planeado', in_progress: 'Em curso', completed: 'Concluído', reviewed: 'Revisto', closed: 'Fechado',
  pending: 'Pendente', enrolled: 'Inscrito', submitted: 'Submetido', requires_action: 'Requer acção',
  satisfactory: 'Satisfatório', questionable: 'Questionável', unsatisfactory: 'Insatisfatório',
}
export const outcomes = ['pending', 'satisfactory', 'questionable', 'unsatisfactory']

export function deadlineLabel({ deadline_state: state, days_until_deadline: days }) {
  if (state === 'due_soon') {
    if (days === 0) return 'Termina hoje'
    if (days === 1) return 'Termina amanhã'
    return `${days} dias restantes`
  }
  return { closed: 'Encerrado', sent: 'Resultados enviados', overdue: 'Vencido', on_track: 'No prazo' }[state] ?? 'Sem prazo'
}

const measured = /^-?\d+(?:[.,]\d+)?$/

/** Ways of scoring a round (ISO 13528), with what each one needs. */
export const scoring = {
  z: { symbol: 'z', label: 'z', note: 'Desvio do valor atribuído em desvios-padrão do ensaio.', limit: 3, warning: 2 },
  z_prime: { symbol: 'z′', label: 'z′', note: 'Como o z, contando com a incerteza do valor atribuído.', limit: 3, warning: 2 },
  zeta: { symbol: 'ζ', label: 'zeta', note: 'Desvio em relação às incertezas padrão. Precisa da incerteza do resultado.', limit: 3, warning: 2 },
  en: { symbol: 'En', label: 'En', note: 'Desvio em relação às incertezas expandidas. Usado em calibração.', limit: 1, warning: null },
}
export const outcomeTones = { satisfactory: 'ok', questionable: 'wait', unsatisfactory: 'bad', pending: 'neutral' }

export function parseFigure(value) {
  const text = String(value ?? '').replace(/[\s\u00a0\u202f]/g, '').replace(',', '.')
  return text !== '' && Number.isFinite(Number(text)) ? Number(text) : null
}

/** A number in the notation a person writes, with at most this many decimals. */
export const showFigure = (value, decimals = 4) => {
  const number = parseFigure(value)
  return number === null ? (value == null || value === '' ? '—' : String(value)) : new Intl.NumberFormat('pt-PT', { maximumFractionDigits: decimals }).format(number)
}
export const showScore = value => (parseFigure(value) === null ? '—' : new Intl.NumberFormat('pt-PT', { minimumFractionDigits: 2, maximumFractionDigits: 2, signDisplay: 'exceptZero' }).format(parseFigure(value)))

/** The score a result has, worked out like the server does, or null while something is missing. */
export function scoreOf(cell, parameter = {}, method = 'z') {
  const value = parseFigure(cell.value)
  const assigned = parseFigure(cell.assigned_value) ?? parseFigure(parameter.assigned_value)
  if (value === null || assigned === null) return null
  const deviation = parseFigure(parameter.standard_deviation)
  const reference = parseFigure(parameter.assigned_uncertainty)
  const expanded = parseFigure(cell.uncertainty)
  const scale = {
    z: deviation > 0 ? deviation : null,
    z_prime: deviation > 0 && reference !== null ? Math.hypot(deviation, reference) : null,
    zeta: expanded > 0 ? Math.hypot(expanded / 2, reference ?? 0) : null,
    en: expanded > 0 ? Math.hypot(expanded, 2 * (reference ?? 0)) : null,
  }[method]
  if (!scale) return null
  // Halves are rounded away from zero, as on the server, so both sides of the assigned value match.
  const score = (value - assigned) / scale
  return (Math.sign(score) * Math.round(Math.abs(score) * 100)) / 100 || 0
}

export function outcomeOf(score, method = 'z') {
  if (score === null || score === undefined) return null
  const size = Math.abs(score)
  if (method === 'en') return size > 1 ? 'unsatisfactory' : 'satisfactory'
  return size >= 3 ? 'unsatisfactory' : size >= 2 ? 'questionable' : 'satisfactory'
}

/** What a result stands at: a score somebody wrote wins over the one worked out. */
export function standing(cell, parameter, method) {
  const written = parseFigure(cell.z_score)
  const score = written ?? scoreOf(cell, parameter, method)
  return { score, written: written !== null, outcome: outcomeOf(score, method) ?? cell.outcome ?? 'pending' }
}

const severity = ['pending', 'satisfactory', 'questionable', 'unsatisfactory']
/** The worst of several outcomes, once every result has one. */
export function overall(list) {
  if (!list.length || list.includes('pending')) return 'pending'
  return list.reduce((worst, item) => (severity.indexOf(item) > severity.indexOf(worst) ? item : worst), 'satisfactory')
}

/** The row of this laboratory: marked as its own or, when it takes part alone in the list, the only one. */
export function ownIndex(participants, role) {
  const marked = participants.findIndex(person => person.own)
  return marked >= 0 ? marked : role !== 'organizer' && participants.length === 1 ? 0 : -1
}

/**
 * Robust mean and standard deviation of the participants' results: Algorithm A of ISO 13528.
 * A result far from the others pulls the value very little, so nobody has to be removed first.
 */
export function robust(values) {
  if (values.length < 3) return null
  const median = list => { const sorted = [...list].sort((a, b) => a - b); const half = sorted.length >> 1; return sorted.length % 2 ? sorted[half] : (sorted[half - 1] + sorted[half]) / 2 }
  let centre = median(values)
  let deviation = 1.483 * median(values.map(value => Math.abs(value - centre)))
  for (let round = 0; round < 200 && deviation > 0; round++) {
    const reach = 1.5 * deviation
    const kept = values.map(value => Math.min(Math.max(value, centre - reach), centre + reach))
    const mean = kept.reduce((sum, value) => sum + value, 0) / kept.length
    const spread = 1.134 * Math.sqrt(kept.reduce((sum, value) => sum + (value - mean) ** 2, 0) / (kept.length - 1))
    const settled = Math.abs(mean - centre) < 1e-9 * deviation && Math.abs(spread - deviation) < 1e-9 * deviation
    centre = mean
    deviation = spread
    if (settled) break
  }
  return { mean: centre, deviation, uncertainty: (1.25 * deviation) / Math.sqrt(values.length), count: values.length }
}

const identity = (code, name) => (String(code ?? '').trim() || String(name ?? '').trim()).toLowerCase()

// Resolve saved identifiers once. A change to a label or code must never move a value to another row.
export function roundDraft(test = {}) {
  const participants = (test.participants ?? []).map(person => ({ ...person, results: [] }))
  const parameters = (test.parameters ?? []).map(parameter => ({ ...parameter }))
  const people = new Map(participants.map(person => [identity(person.code, person.name), person]))
  const columns = new Map(parameters.map((parameter, i) => [identity(parameter.code, parameter.name), i]))
  let conflict = people.size !== participants.length || columns.size !== parameters.length
  const seen = new Set()
  for (const group of test.participant_results ?? []) {
    const key = identity(group.code, group.name)
    if (seen.has(key)) conflict = true
    seen.add(key)
    if (!people.has(key)) {
      const person = { code: group.code, name: group.name, status: 'pending', results: [] }
      people.set(key, person)
      participants.push(person)
    }
    const { results } = people.get(key)
    for (const cell of group.results ?? []) {
      const parameterKey = identity(cell.parameter_code, cell.parameter)
      if (!columns.has(parameterKey)) {
        columns.set(parameterKey, parameters.length)
        parameters.push({ code: cell.parameter_code, name: cell.parameter, unit: cell.unit })
      }
      const index = columns.get(parameterKey)
      if (results[index]) conflict = true
      // What was already handed in cannot be rewritten once the round is past submission.
      results[index] = { ...cell, recorded: true, handed: ['value', 'uncertainty'].filter(field => cell[field] != null && cell[field] !== '') }
    }
  }
  const method = test.scoring_method ?? 'z'
  for (const person of participants) {
    person.results = parameters.map((parameter, index) => {
      const cell = person.results[index] ?? { outcome: 'pending' }
      // A score that only repeats the sum is worked out again as the figures change; one that differs was given.
      const worked = scoreOf(cell, parameter, method)
      const given = parseFigure(cell.z_score)
      if (given === null) return cell
      // The classification follows the score, so it is only chosen by hand where there is none.
      return { ...cell, outcome: 'pending', z_score: given === worked ? null : cell.z_score }
    })
  }
  return {
    participants, parameters, conflict, scoring_method: method, revision: test.revision ?? null,
    z_score: test.z_score ?? '', outcome: test.outcome ?? 'pending',
    corrective_actions: test.corrective_actions ?? '', notes: test.notes ?? '',
  }
}

/** A round this laboratory takes part in always has a row for it, even before anyone is listed. */
export function ownDraft(test, laboratory) {
  const draft = roundDraft(test)
  if (test.role !== 'organizer' && !draft.participants.length) {
    draft.participants.push({ code: '', name: laboratory || 'Laboratório', contact: '', status: 'enrolled', own: true, results: draft.parameters.map(() => ({ outcome: 'pending' })) })
  }
  // On screen figures are written with a comma; they go back with a point when saved.
  const written = (row, fields) => fields.forEach(field => { if (row[field] != null && measured.test(String(row[field]).trim())) row[field] = String(row[field]).trim().replace('.', ',') })
  draft.parameters.forEach(parameter => written(parameter, ['assigned_value', 'assigned_uncertainty', 'standard_deviation']))
  draft.participants.forEach(person => person.results.forEach(cell => written(cell, ['value', 'uncertainty', 'z_score'])))
  return draft
}

/** What the results say of the whole round: of this laboratory when it has a row, otherwise of everybody. */
export function evaluation({ participants, parameters, scoring_method: method = 'z' }, role) {
  const own = ownIndex(participants, role)
  const people = own >= 0 ? [participants[own]] : participants
  const cells = people.flatMap(person => person.results.map((cell, index) => ({ ...standing(cell, parameters[index], method), name: parameters[index].name || parameters[index].code })))
  const scored = cells.filter(cell => cell.score !== null)
  const worst = scored.reduce((found, cell) => (found === null || Math.abs(cell.score) > Math.abs(found.score) ? cell : found), null)
  return { suggested: overall(cells.map(cell => cell.outcome)), worst, scored: scored.length, total: cells.length, waiting: cells.filter(cell => cell.outcome === 'pending').length }
}

/** What each stage of a round waits for, and the stage that follows. */
export const stages = {
  planned: { label: 'Planeado', tone: 'neutral', note: 'Inscrição e calendário', next: 'in_progress', action: 'Receber a amostra', text: 'Passe a ronda a «Em curso» quando a amostra chegar ao laboratório.' },
  in_progress: { label: 'Em curso', tone: 'run', note: 'Ensaiar e enviar resultados', next: 'completed', action: 'Resultados enviados', text: 'Escreva os resultados e envie-os ao provedor dentro do prazo.' },
  completed: { label: 'Concluído', tone: 'wait', note: 'À espera do relatório', next: 'reviewed', action: 'Dar por avaliada', text: 'Com o relatório do provedor, escreva os valores atribuídos e o resultado global.' },
  reviewed: { label: 'Revisto', tone: 'ok', note: 'Avaliar e agir', next: 'closed', action: 'Fechar a ronda', text: 'Trate os resultados que falharam antes de fechar a ronda.' },
  closed: { label: 'Fechado', tone: 'done', note: 'Arquivo de evidência' },
}
export const stageOrder = Object.keys(stages)

export const alerts = {
  unsatisfactory: { label: 'Último resultado insatisfatório', tone: 'bad', text: 'Precisa de causa e de acção correctiva.' },
  repeated: { label: 'Dois avisos seguidos', tone: 'bad', text: 'Duas rondas seguidas fora de ±2 valem como um resultado insatisfatório.' },
  one_sided: { label: 'Sempre do mesmo lado', tone: 'wait', text: 'Nenhuma ronda falhou, mas as últimas cinco leram todas para o mesmo lado: procure um viés do método.' },
  questionable: { label: 'Último resultado questionável', tone: 'wait', text: 'Confirme os cálculos e siga a próxima ronda de perto.' },
}

/** Judged results by year, oldest first, ready to be drawn. */
export function outcomesByYear(parameters) {
  const years = {}
  for (const round of parameters.flatMap(parameter => parameter.rounds)) {
    if (!round.date || !['satisfactory', 'questionable', 'unsatisfactory'].includes(round.outcome)) continue
    const year = (years[round.date.slice(0, 4)] ??= { satisfactory: 0, questionable: 0, unsatisfactory: 0 })
    year[round.outcome]++
  }
  return Object.entries(years).sort(([a], [b]) => a.localeCompare(b)).map(([year, counts]) => ({ year, ...counts }))
}

export function hasResult(cell) {
  return Boolean(cell.recorded) || [cell.value, cell.uncertainty, cell.z_score, cell.unit, cell.assigned_value, cell.notes]
    .some(value => value != null && value !== '') || (cell.outcome ?? 'pending') !== 'pending'
}

// Figures are written with a comma; a result can also be words, such as "não detectado" or "<0,05".
const plain = (row, fields) => {
  for (const field of fields) {
    if (typeof row[field] === 'string' && measured.test(row[field].trim())) row[field] = row[field].trim().replace(',', '.')
  }
  return row
}

const figureOrNothing = value => plain({ value }, ['value']).value

export function roundPayload({ conflict, participants, parameters: columns, ...rest }) {
  if (conflict) throw new Error('A ronda contém resultados repetidos.')
  const method = rest.scoring_method ?? 'z'
  const parameters = columns.map(parameter => plain({ ...parameter }, ['assigned_value', 'assigned_uncertainty', 'standard_deviation']))
  const participant_results = []
  const roster = participants.map(({ results, ...person }) => {
    const entries = []
    results.forEach(({ recorded, handed, ...cell }, index) => {
      if (!recorded && !hasResult(cell)) return
      const parameter = parameters[index]
      const { score, outcome } = standing(cell, parameter, method)
      entries.push({
        ...plain({ ...cell }, ['value', 'uncertainty', 'assigned_value', 'z_score']),
        ...(score === null ? {} : { z_score: score, outcome }),
        parameter_code: parameter.code, parameter: parameter.name,
        unit: recorded && 'unit' in cell ? cell.unit : cell.unit ?? parameter.unit,
        assigned_value: figureOrNothing(recorded && 'assigned_value' in cell ? cell.assigned_value : cell.assigned_value ?? parameter.assigned_value),
      })
    })
    if (entries.length) participant_results.push({ code: person.code, name: person.name, results: entries })
    return person
  })
  return { ...rest, participants: roster, parameters, participant_results }
}

export function editRoster(form, type, removeIndex) {
  const rows = form[type]
  if (removeIndex !== undefined) {
    rows.splice(removeIndex, 1)
    if (type === 'parameters') {
      for (const person of form.participants) person.results.splice(removeIndex, 1)
    }
    return
  }

  const prefix = type === 'participants' ? 'LAB-' : 'P-'
  const codes = new Set(rows.map(row => identity(row.code, row.name)))
  let next = rows.length + 1
  while (codes.has((prefix + String(next).padStart(2, '0')).toLowerCase())) next++
  const code = prefix + String(next).padStart(2, '0')
  if (type === 'participants') {
    rows.push({ code, name: '', contact: '', status: 'pending', results: form.parameters.map(() => ({ outcome: 'pending' })) })
  } else {
    rows.push({ code, name: '', unit: '', assigned_value: '', assigned_uncertainty: '', standard_deviation: '' })
    for (const person of form.participants) person.results.push({ outcome: 'pending' })
  }
}

/** How each line of the participation plan stands. */
export const planTones = { missing: 'bad', overdue: 'bad', due_soon: 'wait', scheduled: 'run', covered: 'ok', alternative: 'neutral', paused: 'neutral' }
export const planGaps = entries => entries.filter(entry => ['missing', 'overdue', 'due_soon'].includes(entry.state))
export const everyMonths = months => (months === 1 ? 'Todos os meses' : `A cada ${months} meses`)

/** A round that starts from lines of the plan: its parameters, and this laboratory already enrolled. */
export function plannedRound(entries, laboratory, role = 'participant') {
  const names = entries.map(entry => entry.parameter.trim().toLowerCase())
  return {
    parameters: entries.map((entry, index) => ({
      code: `P-${String(index + 1).padStart(2, '0')}`,
      // The same parameter in two matrices needs two names, or their results would be read as one.
      name: names.filter(name => name === names[index]).length > 1 && entry.matrix ? `${entry.parameter} (${entry.matrix})` : entry.parameter,
      unit: entry.unit ?? '', plan_id: entry.id,
    })),
    participants: role === 'organizer' ? [] : [{ code: '', name: laboratory || 'Laboratório', contact: '', status: 'enrolled', own: true }],
  }
}

export const followUpTones = { open: 'bad', escalate: 'bad', investigating: 'wait', verification: 'run', case: 'wait', verified: 'ok', treated: 'ok', corrected: 'ok' }

/** What a result that did not go well asks for now, and the form that answers it. */
export function nextFollowUp(row) {
  if (row.settled) return null
  if (row.state === 'case') return { text: 'As causas e as acções correctivas são tratadas no dossier. O resultado fica concluído quando a eficácia for confirmada.' }
  if (!row.steps.length) return { text: 'A ronda está fechada. Reabra-a para continuar o seguimento.' }
  if (row.state === 'escalate') return { operation: 'reopen', label: 'Reabrir', text: 'O resultado passou a insatisfatório depois de verificado. Reabra o seguimento e trate-o numa não conformidade.' }
  if (row.state === 'open') return { operation: 'assess', label: 'Avaliar o impacto', text: 'Avalie se os resultados já emitidos podem estar errados e escolha quem segue o caso.' }
  if (row.must_escalate) {
    return { operation: 'report', text: row.outcome === 'unsatisfactory' ? 'Um resultado insatisfatório trata-se numa não conformidade.' : 'Dois avisos seguidos valem como um resultado insatisfatório e tratam-se numa não conformidade.' }
  }
  return row.state === 'investigating'
    ? { operation: 'investigate', label: 'Registar causa e correcção', text: 'Procure a causa, corrija e diga porque não é precisa uma não conformidade.' }
    : { operation: 'verify', label: 'Verificar a eficácia', text: recoveryOptions(row).length > 1 ? 'Já há evidência posterior à correcção. Confirme que o problema não voltou.' : 'Confirme com uma ronda posterior, com a carta de controlo ou com um documento.' }
}

/** What can show that a correction worked, the strongest evidence first. */
export const recoveryOptions = row => [
  ...row.laterRounds.map(round => ({ kind: 'round', id: round.id, label: `Ronda ${round.reference}`, note: `${round.score === null ? 'Satisfatória' : showScore(round.score)}, posterior à correcção` })),
  ...row.charts.filter(chart => chart.since?.clear).map(chart => ({ kind: 'chart', id: chart.id, label: `Carta ${chart.name}`, note: `${chart.since.count} pontos sob controlo desde a correcção` })),
  { kind: 'document', id: null, label: 'Documento', note: 'Ensaio repetido, material de referência ou outra evidência em anexo' },
]

/** What the internal control said while the round was being tested. */
export function controlReading({ count, signals }) {
  if (!count) return 'Sem pontos nesse período'
  const points = `${count} ${count === 1 ? 'ponto' : 'pontos'}`
  return signals ? `${points}, ${signals} fora de controlo` : `${points} sob controlo`
}
