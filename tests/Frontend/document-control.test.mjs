import assert from 'node:assert/strict'
import test from 'node:test'
import { draftFilename, journey, nextStep, previewStep, previousRecipients, procedureTemplate, recipients, revisionGuard } from '../../resources/js/Support/documents.mjs'

const document = {
  lab_id: 8, version_id: 'draft', control_revision: 4, operator_id: 2, state: 'in_review', revision: 'R03',
  requires_review: true, can_decide: true, designated_approver: 'José',
  in_force: { id: 'public', revision_code: 'R02' },
}
const manager = { write: true, approve: true }
const mine = { current: true, mine: true, assignee: 'Ana', status: 'pending' }
const former = { ...mine, current: false, assignee: 'Bia' }

test('a formal release cannot skip review and only the designated approver can release after the current round', () => {
  const draft = { ...document, state: 'draft' }
  assert.deepEqual(nextStep({ document: draft, can: manager }).actions, ['submit'])
  assert.deepEqual(nextStep({ document, can: manager, tasks: [mine] }).actions, ['sendBack', 'agree'])
  const waiting = nextStep({ document, can: manager, tasks: [{ ...mine, mine: false }, former] })
  assert.deepEqual(waiting.actions, ['sendBack'])
  assert.match(waiting.text, /Ana/)
  assert.doesNotMatch(waiting.text, /Bia/)
  const tasks = [former, { ...mine, status: 'completed', completed_at: '2026-03-16' }]
  assert.deepEqual(nextStep({ document, can: manager, tasks }).actions, ['sendBack', 'approve'])
  const other = nextStep({ document: { ...document, can_decide: false }, can: manager, tasks })
  assert.deepEqual(other.actions, ['sendBack'])
  assert.match(other.text, /José/)
  assert.equal(journey(document, [{ working: true }], tasks)[1].title, 'Para aprovação')
})

test('old citations must open the intended edition before acknowledging, reviewing or approving', () => {
  const decision = { actions: ['sendBack', 'approve'] }
  const jump = previewStep(decision, document, { id: 'public', revision_code: 'R02' })
  assert.deepEqual(jump.actions, ['show'])
  assert.equal(jump.version, 'draft')
  assert.equal(previewStep(decision, document, { id: 'draft' }), decision)
  assert.equal(previewStep(decision, document, { id: 'draft' }, true), null)
  const read = { actions: ['acknowledge'] }
  assert.equal(previewStep(read, document, { id: 'draft' }).version, 'public')
  assert.equal(previewStep(read, document, { id: 'public' }), read)
  assert.deepEqual(revisionGuard(document), { context_lab_id: 8, version_id: 'draft', control_revision: 4 })
  assert.equal(revisionGuard(document, true).version_id, 'public')
})

test('named distribution omits the sender, active copies and previously acknowledged editions only', () => {
  const members = [1, 2, 3, 4, 5, 6].map(id => ({ id }))
  const deliveries = [
    { active: true, user_id: 1, version_id: 'public' },
    { active: false, user_id: 3, version_id: 'other', confirmed_at: '2026-05-01' },
    { active: false, user_id: 4, version_id: 'public', confirmed_at: '2026-05-01' },
    { active: false, user_id: 5, version_id: 'public', confirmed_at: null },
  ]
  const reading = { people: [{ id: 6, at: '2026-05-01' }] }
  assert.deepEqual(recipients(document, members, deliveries, reading), [{ id: 3 }, { id: 5 }])
})

test('the plain-text drafting editor retains Portuguese names and rejects unsafe or oversized filenames', () => {
  assert.equal(draftFilename('  Recepção de amostras.TXT  '), 'Recepção de amostras.txt')
  assert.equal(draftFilename('IT-03'), 'IT-03.txt')
  for (const invalid of ['', '.txt', ' .oculto', 'a/b', 'a\\b', 'a\nb', 'Õ'.repeat(125)]) assert.equal(draftFilename(invalid), null)
  assert.match(procedureTemplate, /2\. Âmbito/)
  assert.match(procedureTemplate, /5\. Registos e referências/)
})

test('reissuing suggests the last distribution, excluding withdrawn copies and inactive or ineligible members', () => {
  const deliveries = [
    { user_id: 1, revision: 'R09', version_id: 'a', eligible: true },
    { user_id: 2, revision: 'R10', version_id: 'b', eligible: true, withdrawn_at: '2026-10-10' },
    { user_id: 3, revision: 'R10', version_id: 'b', eligible: false },
    { user_id: 4, revision: 'R10', version_id: 'b', eligible: true },
    { user_id: 5, revision: 'R10', version_id: 'b', eligible: true },
    { user_id: 6, revision: 'R11', version_id: 'public', eligible: true },
  ]
  assert.deepEqual(previousRecipients(document, deliveries, [1, 2, 3, 5, 6].map(id => ({ id }))), { revision: 'R10', ids: [5] })
})
