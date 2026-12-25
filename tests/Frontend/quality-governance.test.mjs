import assert from 'node:assert/strict'
import { test } from 'node:test'
import { complaintJourney, describeComplaintEntry, isUnanswered, nextMove } from '../../resources/js/Support/complaints.mjs'
import { byYear, changedDecisionSources, decisionDates, decisionLines, decisionOptions, inputsWithoutDecision, remainingInputs, missingForApproval, missingToConclude, reviewInputState, reviewTopics } from '../../resources/js/Support/managementReviews.mjs'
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

test('review preparation prioritises changed inputs, keeps prior numbers comparable and does not invent a baseline', () => {
  const inputs = [
    { key: 'audits', value: 0, previous_value: 2, alert: true },
    { key: 'internal_qc', value: 4, previous_value: 0 },
    { key: 'complaints', value: 2, changed: true, assessment: { assessment: 'reviewed' } },
  ]
  const rows = reviewTopics(inputs, { key: 'corrective_actions', value: 3, alert: true }, null)
  assert.deepEqual(rows.map(row => row.key), ['complaints', 'audits', 'corrective_actions', 'internal_qc'])
  assert.deepEqual(rows.map(row => row.delta), [null, -2, null, 4])
  assert.equal(reviewInputState(rows[0]).tone, 'bad')
  assert.equal(reviewInputState({ assessment: { assessment: 'attention' } }).tone, 'wait')
  assert.equal(reviewInputState({ assessment: { assessment: 'reviewed' } }).tone, 'ok')
  assert.equal(reviewInputState({}).label, 'Por analisar')
})

test('the minutes can contain a narrative, actionable decisions or both, and must be current before approval', () => {
  const review = { summary: 'Adequado', decisions: ' ', approved_by_id: 14, conducted_by_id: 5, review_date: '2026-12-20' }
  assert.deepEqual(missingForApproval(review, [{ state: 'proposed' }], [], '2026-12-20'), [])
  assert.deepEqual(missingForApproval(review, [{ state: 'withdrawn' }], [], '2026-12-20'), ['as decisões'])
  assert.deepEqual(missingForApproval({ ...review, decisions: 'Manter o plano.' }, [], [], '2026-12-20'), [])
  assert.equal(missingForApproval(review, [], [{ changed: true }], '2026-12-19').length, 3)
})

test('decision controls respect the owner, approval, blocked sources and the verification stage', () => {
  const editor = { canWork: true, canEdit: true, writable: true }
  assert.deepEqual(decisionOptions({ state: 'proposed' }, editor), ['edit', 'discard'])
  assert.deepEqual(decisionOptions({ state: 'proposed' }, { ...editor, writable: false }), [])
  assert.deepEqual(decisionOptions({ state: 'proposed', restricted: true }, editor), [])
  assert.deepEqual(decisionOptions({ state: 'open', mine: true }, { canWork: true }), ['implement', 'note'])
  assert.deepEqual(decisionOptions({ state: 'rework', mine: false }, { canWork: true }), [])
  assert.deepEqual(decisionOptions({ state: 'implemented', mine: true }, { canWork: true }), ['note'])
  assert.ok(!decisionOptions({ state: 'implemented', blocked: true }, editor).includes('verify'))
  assert.ok(decisionOptions({ state: 'implemented', blocked: false }, editor).includes('verify'))
  assert.deepEqual(decisionOptions({ state: 'verified' }, editor), ['reopen'])
  assert.deepEqual(decisionOptions({ state: 'open', mine: true }, { ...editor, canWork: false }), [])
})

test('a proposed decision is scheduled from the future meeting, or from today for an earlier meeting', () => {
  assert.deepEqual(decisionDates('2026-12-10', '2026-12-31', 7, 14), { due_on: '2027-01-07', verify_on: '2027-01-14' })
  assert.deepEqual(decisionDates('2028-02-22', '2028-02-01', 7, 14), { due_on: '2028-02-29', verify_on: '2028-03-07' })
})

test('guided assessment skips completed entries, repeats changed ones and points out interventions without a decision', () => {
  const pending = { key: 'audits' }
  const changed = { key: 'previous', changed: true, assessment: { assessment: 'reviewed' } }
  const reviewed = { key: 'samples', assessment: { assessment: 'not_applicable' } }
  const attention = { key: 'charts', assessment: { assessment: 'attention' } }
  const topics = [changed, pending, reviewed, attention]
  assert.deepEqual(remainingInputs(topics), [changed, pending])
  assert.deepEqual(remainingInputs(topics, 'previous'), [pending])
  assert.deepEqual(inputsWithoutDecision(topics, [{ state: 'withdrawn', input_key: 'charts' }]), [attention])
  assert.deepEqual(inputsWithoutDecision(topics, [{ state: 'proposed', input_key: 'charts' }]), [])
})

test('an approver can distinguish a change to an open proposal from a later follow-up or a restricted origin', () => {
  const before = { id: 8, state: 'proposed', source: { reference: 'NC-27', state: 'Aberta', title: 'Documentos' } }
  const current = { ...before, source: { ...before.source, state: 'Encerrada' } }
  assert.deepEqual(changedDecisionSources([before], [before]), [])
  assert.deepEqual(changedDecisionSources([before], [current]), [current])
  assert.equal(changedDecisionSources([before], [{ ...current, source: null }]).length, 1)
  assert.deepEqual(changedDecisionSources([before], [{ ...current, restricted: true }]), [])
  assert.deepEqual(changedDecisionSources([before], [{ ...current, state: 'open' }]), [])
})
