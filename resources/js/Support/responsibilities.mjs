/** Who does what in the laboratory, read from the entries of the responsibility matrix. */
export const roles = {
  R: { label: 'Responsável', note: 'Executa a actividade', field: 'responsible_user_id' },
  A: { label: 'Aprovador', note: 'Responde pelo resultado', field: 'accountable_user_id' },
  S: { label: 'Substituto', note: 'Assume na ausência do responsável', field: 'deputy_user_id' },
  C: { label: 'Consultado', note: 'Dá parecer antes', field: 'consulted_user_ids' },
  I: { label: 'Informado', note: 'Fica a saber depois', field: 'informed_user_ids' },
}
export const issueLabels = {
  no_responsible: 'Sem responsável',
  no_accountable: 'Sem aprovador',
  no_deputy: 'Sem substituto',
  gone: 'Pessoa fora do laboratório',
  expired: 'Prazo terminado',
}
/** Without a deputy the activity still runs; the others leave it without an answer today. */
export const serious = ['no_responsible', 'no_accountable', 'gone', 'expired']
export const stateLabels = { live: 'Em vigor', scheduled: 'Agendada', expired: 'Expirada', inactive: 'Inactiva' }

const isList = role => role === 'C' || role === 'I'

export function holds(entry, person, role) {
  const value = entry[roles[role].field]
  return isList(role) ? (value ?? []).includes(person) : value === person
}

export function rolesOf(entry, person) {
  return Object.keys(roles).filter(role => holds(entry, person, role))
}

/**
 * What changes in the entry when a role is given to a person, or taken away when they already
 * hold it. One person is responsible, one approves, one steps in; the responsible person
 * cannot be their own deputy.
 */
export function toggleRole(entry, person, role) {
  const { field } = roles[role]
  if (isList(role)) {
    const people = entry[field] ?? []
    return { [field]: people.includes(person) ? people.filter(id => id !== person) : [...people, person] }
  }
  const patch = { [field]: entry[field] === person ? null : person }
  if (role === 'R' && patch[field] !== null && entry.deputy_user_id === person) patch.deputy_user_id = null
  if (role === 'S' && patch[field] !== null && entry.responsible_user_id === person) patch.responsible_user_id = null
  return patch
}

const fields = ['department_id', 'is_active', 'clause', 'process_area', 'activity', 'responsible_user_id', 'accountable_user_id', 'deputy_user_id', 'consulted_user_ids', 'informed_user_ids', 'consulted_roles', 'informed_roles', 'evidence_requirement', 'effective_from', 'effective_until']
/** The whole entry as the server takes it: it replaces, it does not patch. */
export function payload(entry = {}) {
  const blank = { is_active: true, process_area: '', activity: '', clause: '', consulted_roles: '', informed_roles: '', evidence_requirement: '', effective_from: '', effective_until: '', consulted_user_ids: [], informed_user_ids: [] }
  return Object.fromEntries(fields.map(key => [key, entry[key] ?? blank[key] ?? null]))
}

/** What each person carries among the activities in force, the most loaded first. */
export function workload(entries, people) {
  const live = entries.filter(entry => entry.state === 'live')
  return people.map(person => {
    const counts = Object.fromEntries(Object.keys(roles).map(role => [role, live.filter(entry => holds(entry, person.id, role)).length]))
    const alone = live.filter(entry => entry.responsible_user_id === person.id && !entry.deputy_user_id)
    return { ...person, counts, alone, load: counts.R + counts.A }
  }).sort((a, b) => b.load - a.load || b.counts.S - a.counts.S || a.name.localeCompare(b.name, 'pt'))
}

/** Entries by process area, areas in alphabetical order. */
export function byArea(entries) {
  const areas = new Map()
  for (const entry of entries) areas.set(entry.process_area, [...(areas.get(entry.process_area) ?? []), entry])
  return [...areas].sort(([a], [b]) => a.localeCompare(b, 'pt')).map(([area, rows]) => ({ area, rows: rows.sort((a, b) => compareClauses(a.clause, b.clause) || a.activity.localeCompare(b.activity, 'pt')) }))
}

/** 7.9 comes before 7.10; an activity without a clause goes last. */
export function compareClauses(a, b) {
  if (!a || !b) return a ? -1 : b ? 1 : 0
  const [left, right] = [a, b].map(clause => clause.split('.').map(Number))
  for (let index = 0; index < Math.max(left.length, right.length); index++) {
    const step = (left[index] ?? 0) - (right[index] ?? 0)
    if (step) return step
  }
  return 0
}

/** "Maria João Ferreira da Silva" fits a column header as "Maria Silva". */
export function shortName(name) {
  const parts = String(name ?? '').trim().split(/\s+/)
  return parts.length > 2 ? `${parts[0]} ${parts.at(-1)}` : parts.join(' ')
}
