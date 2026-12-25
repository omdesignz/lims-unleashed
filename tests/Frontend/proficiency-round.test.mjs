import { test } from 'node:test'
import { readFileSync } from 'node:fs'
import assert from 'node:assert/strict'
import { compileScript, compileTemplate, parse } from '@vue/compiler-sfc'
import { alerts, controlReading, deadlineLabel, editRoster, everyMonths, followUpTones, hasResult, nextFollowUp, outcomeOf, overall, ownDraft, ownIndex, planGaps, plannedRound, planTones, recoveryOptions, robust, roundDraft, roundPayload, scoreOf, standing } from '../../resources/js/Utils/proficiencyRound.mjs'

const existing = {
  participants: [{ code: 'A', name: 'Alfa' }, { code: '', name: 'Beta' }],
  parameters: [{ code: 'X' }, { code: 'Y' }],
  participant_results: [
    { code: '', name: 'Beta', results: [{ parameter_code: 'Y', z_score: 0, value: 0 }] },
    { code: 'A', results: [{ parameter_code: 'Y', value: '9' }, { parameter_code: 'X', value: '3' }] },
  ],
}

test('editing both participant and parameter identifiers never erases or exchanges evidence', () => {
  const draft = roundDraft(existing)
  assert.equal(draft.participants[0].results[0].value, '3')
  draft.participants[1].name = 'Beta B'
  draft.parameters[1].code = 'Y2'
  const payload = roundPayload(draft)
  assert.equal(payload.participant_results[0].results[1].value, '9')
  assert.equal(payload.participant_results[1].name, 'Beta B')
  assert.equal(payload.participant_results[1].results.length, 1)
  const result = payload.participant_results[1].results[0]
  assert.equal(result.parameter_code, 'Y2')
  assert.equal(result.value, 0)
  assert.equal(result.z_score, 0)
  assert.ok(!('recorded' in result) && !('results' in payload.participants[0]))
  assert.equal(existing.participants[1].name, 'Beta')
  assert.equal(existing.parameters[1].code, 'Y')
})

test('removing a row or column preserves the other coordinates, including missing references', () => {
  const draft = roundDraft({ participant_results: existing.participant_results })
  assert.equal(draft.participants.length, 2)
  assert.equal(draft.parameters.length, 2)
  editRoster(draft, 'parameters', 1)
  editRoster(draft, 'participants', 0)
  assert.equal(draft.participants.length, 1)
  assert.equal(draft.participants[0].results.length, 1)
  assert.equal(roundPayload(draft).participant_results[0].results[0].value, '9')
})

test('empty cells remain unreported and new codes do not reuse existing numbers', () => {
  const draft = roundDraft({ parameters: [{ code: 'p-02' }] })
  editRoster(draft, 'participants')
  editRoster(draft, 'parameters')
  assert.equal(draft.parameters[1].code, 'P-03')
  assert.equal(draft.participants[0].results.length, 2)
  assert.deepEqual(roundPayload(draft).participant_results, [])
  draft.participants[0].results[1].value = 0
  assert.equal(roundPayload(draft).participant_results[0].results.length, 1)
})

test('ambiguous saved coordinates remain blocked instead of silently overwriting a result', () => {
  const draft = roundDraft({ participant_results: [existing.participant_results[0], existing.participant_results[0]] })
  assert.equal(draft.conflict, true)
  assert.throws(() => roundPayload(draft))
})

test('round list and detail distinguish today, tomorrow, past and missing deadlines', () => {
  const label = days => deadlineLabel({ deadline_state: 'due_soon', days_until_deadline: days })
  assert.equal(label(0), 'Termina hoje')
  assert.equal(label(1), 'Termina amanhã')
  assert.equal(label(14), '14 dias restantes')
  assert.equal(deadlineLabel({ deadline_state: 'overdue' }), 'Vencido')
  assert.equal(deadlineLabel({}), 'Sem prazo')
})

test('previously cleared fields do not inherit changed defaults when saving the next draft', () => {
  const draft = roundDraft({
    parameters: [{ code: 'X', unit: 'cm', assigned_value: 10 }],
    participant_results: [{ code: 'A', results: [{ parameter_code: 'X', value: '0', unit: null, assigned_value: null }] }],
  })
  editRoster(draft, 'participants')
  const cell = draft.participants[1].results[0]
  assert.equal(hasResult(cell), false)
  cell.value = 0
  const [previous, fresh] = roundPayload(draft).participant_results
  assert.equal(previous.results[0].assigned_value, null)
  assert.equal(previous.results[0].unit, null)
  assert.equal(fresh.results[0].assigned_value, 10)
  assert.equal(fresh.results[0].unit, 'cm')
})

test('ambiguous rosters and repeated participant groups with different columns block writes', () => {
  assert.equal(roundDraft({ parameters: [{ name: 'Altura' }, { code: ' altura ' }] }).conflict, true)
  const duplicate = roundDraft({ participant_results: [
    { name: 'Alfa', results: [{ parameter_code: 'X', value: '1' }] },
    { code: 'alfa', results: [{ parameter_code: 'Y', value: '2' }] },
  ] })
  assert.throws(() => roundPayload(duplicate))
})

test('the register and the direct editor use the same page, full filtered counts and one responsive row per result', () => {
  const index = readFileSync('resources/js/Pages/ProficiencyTest/Index.vue', 'utf8')
  assert.match(index, /if \(props\.editor\) openEdit\(props\.editor\)/)
  assert.match(index, /props\.record\.meta\.total/)
  assert.match(index, /props\.summary\.attention/)
  assert.equal(index.match(/v-for="item in records"/g).length, 1)
  assert.match(index, /current => \(\{ \.\.\.current, editor: null \}\)/)
})

const cases = JSON.parse(readFileSync('tests/Frontend/proficiency-score-cases.json', 'utf8'))

test('the screen scores a result exactly like the server does', () => {
  for (const { method, cell, parameter, score, outcome } of cases) {
    assert.equal(scoreOf(cell, parameter, method), score, JSON.stringify({ method, cell, parameter }))
    assert.equal(outcomeOf(score, method), outcome)
  }
})

test('a score given by the provider wins over the one worked out, and one that only repeats it follows the figures', () => {
  const parameter = { code: 'X', assigned_value: 10, standard_deviation: 0.5 }
  const draft = results => roundDraft({ parameters: [parameter], participant_results: [{ code: 'A', results: [{ parameter_code: 'X', value: '11', ...results }] }] })

  const given = draft({ z_score: 1.7 })
  assert.deepEqual(standing(given.participants[0].results[0], parameter, 'z'), { score: 1.7, written: true, outcome: 'satisfactory' })

  const repeated = draft({ z_score: 2, outcome: 'questionable' })
  assert.equal(repeated.participants[0].results[0].z_score, null)
  repeated.participants[0].results[0].value = '11,6'
  const [saved] = roundPayload(repeated).participant_results[0].results
  assert.deepEqual([saved.value, saved.z_score, saved.outcome], ['11.6', 3.2, 'unsatisfactory'])
})

test('a round we take part in starts with our own row, and words are a result too', () => {
  const draft = ownDraft({ role: 'participant', parameters: [{ code: 'P-01', name: 'E. coli', assigned_value: 3.5 }] }, 'Laboratório Central')
  assert.equal(ownIndex(draft.participants, 'participant'), 0)
  assert.equal(draft.parameters[0].assigned_value, '3,5')
  draft.participants[0].results[0].value = 'não detectado'
  const payload = roundPayload(draft)
  assert.equal(payload.participants[0].own, true)
  assert.equal(payload.parameters[0].assigned_value, '3.5')
  assert.equal(payload.participant_results[0].results[0].value, 'não detectado')
  assert.equal(payload.participant_results[0].results[0].z_score, undefined)
  assert.equal(ownDraft({ role: 'organizer' }, 'Laboratório Central').participants.length, 0)
})

test('the round is judged by its worst result, and only when none is missing', () => {
  assert.equal(overall(['satisfactory', 'questionable']), 'questionable')
  assert.equal(overall(['satisfactory', 'pending']), 'pending')
  assert.equal(overall([]), 'pending')
})

test('the robust mean resists a result far from the others', () => {
  const found = robust([10.1, 9.9, 10, 10.2, 9.8, 10.05, 9.95, 25])
  assert.ok(Math.abs(found.mean - 10.02) < 0.06, String(found.mean))
  assert.ok(found.deviation < 0.3, String(found.deviation))
  assert.equal(robust([1, 2]), null)
  assert.equal(robust([5, 5, 5]).deviation, 0)
})

test('every proficiency screen compiles and every alert says what to do', () => {
  for (const name of ['Index', 'Show', 'partials/OwnResults', 'partials/ParticipantGrid', 'partials/ProgrammeForm', 'partials/RankedScores', 'partials/ParameterRecord', 'partials/ScoreScale', 'partials/ScoreTrend']) {
    const path = `resources/js/Pages/ProficiencyTest/${name}.vue`
    const { descriptor, errors } = parse(readFileSync(path, 'utf8'), { filename: path })
    assert.deepEqual(errors, [], path)
    const script = compileScript(descriptor, { id: path })
    assert.deepEqual(compileTemplate({ source: descriptor.template.content, filename: path, id: path, compilerOptions: { bindingMetadata: script.bindings } }).errors, [], path)
  }
  for (const alert of Object.values(alerts)) assert.ok(alert.label && alert.text && ['bad', 'wait'].includes(alert.tone))
})

test('a round started from the plan keeps the line each parameter answers to', () => {
  const plan = [{ id: 4, parameter: 'Chumbo', matrix: 'Água', unit: 'µg/L' }, { id: 9, parameter: 'chumbo', matrix: 'Solo', unit: null }, { id: 11, parameter: 'pH', matrix: null, unit: null }]
  const { parameters, participants } = plannedRound(plan, 'Laboratório Central')
  assert.deepEqual(parameters.map(row => [row.code, row.name, row.plan_id]), [['P-01', 'Chumbo (Água)', 4], ['P-02', 'chumbo (Solo)', 9], ['P-03', 'pH', 11]])
  assert.deepEqual(participants.map(person => [person.name, person.own]), [['Laboratório Central', true]])
  assert.deepEqual(plannedRound(plan, 'Laboratório Central', 'organizer').participants, [])
  const draft = roundDraft({ parameters, participants })
  editRoster(draft, 'parameters', 0)
  assert.deepEqual(roundPayload(draft).parameters.map(row => row.plan_id), [9, 11])
})

test('the plan counts only the lines still waiting for a round', () => {
  const entries = Object.keys(planTones).map(state => ({ state }))
  assert.deepEqual(planGaps(entries).map(entry => entry.state), ['missing', 'overdue', 'due_soon'])
  assert.deepEqual([1, 6, 12].map(everyMonths), ['Todos os meses', 'A cada 6 meses', 'A cada 12 meses'])
})

test('values already handed in are told apart without reaching the server', () => {
  const draft = ownDraft({ role: 'participant', participants: [{ code: 'A', name: 'Alfa' }], parameters: [{ code: 'X' }], participant_results: [{ code: 'A', name: 'Alfa', results: [{ parameter_code: 'X', value: '3.5' }] }] })
  assert.deepEqual(draft.participants[0].results[0].handed, ['value'])
  draft.participants[0].results[0].uncertainty = '0,2'
  assert.deepEqual(draft.participants[0].results[0].handed, ['value'])
  const [cell] = roundPayload(draft).participant_results[0].results
  assert.ok(!('handed' in cell))
  assert.equal(cell.uncertainty, '0.2')
})

test('a failed result asks for one thing at a time', () => {
  const row = { settled: false, state: 'open', steps: ['assess', 'link'], must_escalate: false, outcome: 'questionable', laterRounds: [], charts: [] }
  assert.equal(nextFollowUp(row).operation, 'assess')
  assert.equal(nextFollowUp({ ...row, state: 'investigating' }).operation, 'investigate')
  assert.equal(nextFollowUp({ ...row, state: 'verification' }).operation, 'verify')
  assert.equal(nextFollowUp({ ...row, state: 'open', must_escalate: true, outcome: 'unsatisfactory' }).operation, 'assess')
  assert.match(nextFollowUp({ ...row, state: 'investigating', must_escalate: true, outcome: 'unsatisfactory' }).text, /insatisfatório trata-se numa não conformidade/)
  assert.match(nextFollowUp({ ...row, state: 'investigating', must_escalate: true }).text, /Dois avisos seguidos/)
  assert.equal(nextFollowUp({ ...row, state: 'case' }).operation, undefined)
  assert.match(nextFollowUp({ ...row, steps: [] }).text, /Reabra-a/)
  assert.equal(nextFollowUp({ ...row, settled: true }), null)
  for (const state of ['open', 'escalate', 'investigating', 'verification', 'case', 'verified', 'treated', 'corrected']) assert.ok(followUpTones[state])
})

test('recovery is shown first by a later round, then by a chart under control', () => {
  const row = { laterRounds: [{ id: 7, reference: 'R-2', score: 0.4 }], charts: [{ id: 3, name: 'Pb', since: { clear: true, count: 5 } }, { id: 4, name: 'Pb solo', since: { clear: false, count: 1 } }, { id: 5, name: 'Pb ar', since: null }] }
  assert.deepEqual(recoveryOptions(row).map(({ kind, id }) => [kind, id]), [['round', 7], ['chart', 3], ['document', null]])
  assert.equal(controlReading({ count: 0, signals: 0 }), 'Sem pontos nesse período')
  assert.equal(controlReading({ count: 1, signals: 0 }), '1 ponto sob controlo')
  assert.equal(controlReading({ count: 6, signals: 2 }), '6 pontos, 2 fora de controlo')
})
