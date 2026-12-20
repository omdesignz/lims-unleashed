import assert from 'node:assert/strict'
import { test } from 'node:test'
import { complaintJourney, describeComplaintEntry, isUnanswered, nextMove } from '../../resources/js/Support/complaints.mjs'
import { byYear, decisionLines, missingToConclude } from '../../resources/js/Support/managementReviews.mjs'
import { describeOccurrenceEntry, nextEvidence, occurrenceJourney, occurrenceStages } from '../../resources/js/Support/occurrences.mjs'
import { bySupplier, performanceNote, supplierScopes, totalScore } from '../../resources/js/Support/supplierAssessments.mjs'

const same = value => value

test('a complaint always names its next move and what is missing for it', () => {
  const empty = { root_cause: '', corrective_action: '' }
  assert.equal(nextMove({ status: 'open' }, empty).to, 'in_review')
  const answering = nextMove({ status: 'in_review' }, empty)
  assert.equal(answering.to, 'resolved')
  assert.equal(answering.missing.length, 2)
  assert.deepEqual(nextMove({ status: 'in_review' }, { root_cause: 'Etiqueta trocada', corrective_action: 'Reemitido' }).missing, [])
  assert.equal(nextMove({ status: 'resolved' }, { root_cause: 'x', corrective_action: 'y' }).to, 'closed')
  assert.equal(nextMove({ status: 'closed' }, empty), null)
  assert.equal(isUnanswered({ status: 'in_review' }), true)
  assert.equal(isUnanswered({ status: 'resolved' }), false)
})

test('the complaint journey highlights the stage it is in and the history reads as words', () => {
  const steps = complaintJourney({ status: 'in_review', received_at: '2026-12-01' }, [], same)
  assert.equal(steps.filter(step => step.state === 'current').length, 1)
  assert.ok(complaintJourney({ status: 'closed', received_at: '2026-12-01' }, [], same).every(step => step.state === 'done'))
  for (const entry of [{ created: true }, { from: 'open', status: 'in_review' }, { from: 'closed', status: 'in_review' }, { from: 'open', status: 'open', owner: 'Ana' }]) {
    assert.ok(describeComplaintEntry(entry).title)
  }
})

test('a management review cannot be concluded while something is missing', () => {
  assert.equal(missingToConclude({ summary: '', decisions: ' ', approved_by_id: null }).length, 3)
  assert.equal(missingToConclude({ summary: 'Adequado', decisions: 'Contratar', approved_by_id: 4 }).length, 0)
  assert.deepEqual(decisionLines('Contratar\n\n Calibrar \n'), ['Contratar', 'Calibrar'])
  assert.deepEqual(byYear([{ id: 1, review_date: '2027-01-02' }, { id: 2, review_date: '2026-12-30' }, { id: 3, review_date: '2026-01-01' }]).map(({ year, records }) => [String(year), records.length]), [['2027', 1], ['2026', 2]])
})

test('an occurrence asks for one piece of evidence at a time, in order', () => {
  const steps = [
    [{}, 'identificacao'],
    [{ user_id: 3 }, 'investigacao'],
    [{ cause_corrective_actions: 'Sem luz' }, 'accao'],
    [{ corrective_action: 'Gerador' }, 'accao'],
    [{ implementation_date: '2026-12-20' }, 'estado'],
    [{ date_resolved: '2026-12-19' }, 'accao'],
    [{ was_effective: true }, 'estado'],
  ]
  let occurrence = { was_effective: null }
  const texts = new Set()
  for (const [evidence, section] of steps) {
    occurrence = { ...occurrence, ...evidence }
    const next = nextEvidence(occurrence)
    assert.equal(next.section, section)
    texts.add(next.text)
  }
  assert.equal(texts.size, steps.length)
  assert.equal(nextEvidence({ ...occurrence, was_effective: false }).action, 'Rever a acção')
  assert.equal(nextEvidence({ ...occurrence, date_closed: '2026-12-20' }), null)
})

test('the occurrence journey and history follow the stage', () => {
  const journey = stage => occurrenceJourney({ stage, date_reported: '2026-12-01' }, same).map(({ state }) => state)
  assert.deepEqual(journey('new'), ['current', 'todo', 'todo', 'todo'])
  assert.deepEqual(journey('verify'), ['done', 'done', 'current', 'todo'])
  assert.deepEqual(journey('closed'), ['done', 'done', 'done', 'done'])
  assert.match(describeOccurrenceEntry({ from: 'new', stage: 'treating' }).title, new RegExp(`Passou a .*${occurrenceStages.treating.label}`))
  assert.match(describeOccurrenceEntry({ from: 'closed', stage: 'verify' }).title, /Voltou a/)
  assert.equal(describeOccurrenceEntry({ from: 'treating', stage: 'treating' }).title, 'Actualizou o dossier')
  assert.equal(describeOccurrenceEntry({ created: true }).title, 'Registou a ocorrência')
})

test('suppliers are read by the assessment in force, the late reviews first and the unassessed last', () => {
  const today = new Date('2026-12-19T10:00:00Z')
  const assessment = (id, supplier, extra) => ({ id, inventory_item_supplier_id: supplier, supplier: { name: `F${supplier}` }, status: 'approved', risk_level: 'low', total_score: 80, is_active: true, next_review_at: '2027-12-01', ...extra })
  const rows = bySupplier([
    assessment(9, 1, { is_active: false, total_score: 20 }),
    assessment(8, 1, { total_score: 90, next_review_at: '2027-01-05' }),
    assessment(7, 1, { total_score: 60 }),
    assessment(6, 2, { status: 'suspended', risk_level: 'critical', next_review_at: '2026-12-01' }),
  ], [{ id: 1, name: 'F1' }, { id: 3, name: 'F3' }], today)

  assert.deepEqual(rows.map(({ id }) => id), [2, 1, 3])
  assert.equal(rows[1].current.id, 8)
  assert.deepEqual(rows[1].scores, [60, 90, 20])
  const count = scope => rows.filter(supplierScopes[scope]).length
  assert.deepEqual(['all', 'due', 'risk', 'blocked', 'unassessed'].map(count), [3, 2, 1, 1, 1])
})

test('the score follows the server rule and the orders are summed up in one sentence', () => {
  assert.equal(totalScore({ delivery_score: 3, quality_score: 4, compliance_score: 2, responsiveness_score: 3 }), 60)
  assert.equal(totalScore({ delivery_score: 5 }), 100)
  assert.equal(totalScore({}), null)
  assert.equal(performanceNote({ deliveries: 1, on_time_rate: null, deviations: 0 }), '1 entrega no último ano, nenhuma com não conformidade.')
  assert.equal(performanceNote({ deliveries: 4, on_time_rate: 75, deviations: 1 }), '4 entregas no último ano, 75% a tempo, 1 com não conformidade.')
  assert.equal(performanceNote(undefined), '')
})
