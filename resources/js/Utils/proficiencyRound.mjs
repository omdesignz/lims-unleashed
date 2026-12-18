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
  return { closed: 'Encerrado', overdue: 'Vencido', on_track: 'No prazo' }[state] ?? 'Sem prazo'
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
      results[index] = { ...cell, recorded: true }
    }
  }
  for (const person of participants) {
    person.results = parameters.map((_, index) => person.results[index] ?? { outcome: 'pending' })
  }
  return {
    participants, parameters, conflict, revision: test.revision ?? null,
    z_score: test.z_score ?? '', outcome: test.outcome ?? 'pending',
    corrective_actions: test.corrective_actions ?? '', notes: test.notes ?? '',
  }
}

export function hasResult(cell) {
  return Boolean(cell.recorded) || [cell.value, cell.z_score, cell.unit, cell.assigned_value, cell.notes]
    .some(value => value != null && value !== '') || (cell.outcome ?? 'pending') !== 'pending'
}

export function roundPayload({ conflict, participants, parameters, ...rest }) {
  if (conflict) throw new Error('A ronda contém resultados repetidos.')
  const participant_results = []
  const roster = participants.map(({ results, ...person }) => {
    const entries = []
    results.forEach(({ recorded, ...cell }, index) => {
      if (!recorded && !hasResult(cell)) return
      const parameter = parameters[index]
      entries.push({
        ...cell,
        parameter_code: parameter.code, parameter: parameter.name,
        unit: recorded && 'unit' in cell ? cell.unit : cell.unit ?? parameter.unit,
        assigned_value: recorded && 'assigned_value' in cell ? cell.assigned_value : cell.assigned_value ?? parameter.assigned_value,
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
    rows.push({ code, name: '', unit: '', assigned_value: '', standard_deviation: '' })
    for (const person of form.participants) person.results.push({ outcome: 'pending' })
  }
}
