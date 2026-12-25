import test from 'node:test'
import assert from 'node:assert/strict'
import { assessScore, attention, canIssueReadings, documentChoice, firstAssessmentDate, initialCompetenceView, nextTrainingStep, relevantSchedule, renewalRows, sourcePayload,
  trainingFilters, trainingConflicts, linkChoice, trainingGap, trainingJourney, trainingTone, visiblePlans } from '../../resources/js/Support/competence.mjs'
import { activeNavigationHref, navigationAreas } from '../../resources/js/Support/navigationAreas.js'
import { laboratorySetupSteps } from '../../resources/js/Support/laboratory-setup.mjs'
import { agendaRows } from '../../resources/js/Support/qualityAgenda.mjs'
import { staffAccountPayload } from '../../resources/js/Composables/useStaffAccountPayload.js'

const today = '2026-10-04'
const start = { id: 1, active: true, open: true, name: 'João', scope: 'insert_results', capability: 'Registo de resultados',
  reference: 'FC-0001', created_on: today, department: 'Química', coordinator: 'Maria', priority: 'normal', cycle: 0,
  actions: ['plan'], status: 'identified', deadline: '2026-10-09' }
const session = { ...start, status: 'planned', cycle: 1, trainer: 'Ana', assessor: 'Luísa', scheduled_on: today, actions: ['complete'] }
const assess = { ...session, status: 'trained', trained_on: today, actions: ['assess'] }
const passed = { ...assess, status: 'passed', assessed_on: today, actions: ['authorize'], score: 90 }
const issued = { ...passed, open: false, standing: 'active', status: 'authorized', authorized_until: '2027-10-04', actions: ['review'] }
const next = plan => nextTrainingStep(plan, today).action

test('each step is offered only when the actor can perform it on the scheduled date', () => {
  assert.deepEqual([start, session, assess, passed, issued].map(next), ['plan', 'complete', 'assess', 'authorize', null])
  for (const row of [start, session, assess, passed]) {
    assert.equal(next({ ...row, actions: [] }), null)
    assert.equal(next({ ...row, active: false }), null)
  }
  assert.equal(next({ ...session, scheduled_on: '2026-10-05' }), null)
  assert.equal(next({ ...session, scheduled_on: '2026-09-10' }), 'complete')
  assert.match(nextTrainingStep({ ...start, cycle: 2 }).text, /reforço/)
  assert.equal(next({ ...issued, status: 'suspended', actions: ['resume'] }), 'resume')
  assert.equal(next({ ...issued, status: 'suspended', actions: ['resume'], authorized_until: '2026-10-03' }), null)
})

test('required reading and document replacement take priority over assessment and authorization', () => {
  for (const plan of [assess, passed]) {
    assert.equal(next({ ...plan, unread: 2 }), null)
    assert.equal(next({ ...plan, changed: true, actions: ['documents'] }), 'documents')
  }
  const changed = { ...issued, changed: true }
  assert.equal(next(changed), 'review')
  assert.equal(next({ ...changed, documents: [{ current: null }] }), null)
  assert.equal(next({ ...changed, unread: 1 }), null)
  assert.equal(trainingFilters.documents(changed), true)
  assert.equal(trainingFilters.documents({ ...changed, status: 'replaced' }), false)
  assert.equal(attention({ ...changed, status: 'cancelled' }), null)
  assert.equal(trainingTone(changed), 'wait')
  assert.equal(trainingTone({ ...changed, standing: 'expired' }), 'bad')
  assert.equal(trainingTone(issued), 'ok')
})

test('the journey reflects completed work and does not imply a cancelled plan was approved', () => {
  const states = row => trainingJourney(row).map(step => step.state)
  assert.deepEqual(states(start), ['done', 'current', 'todo', 'todo'])
  assert.deepEqual(states(assess), ['done', 'done', 'current', 'todo'])
  assert.deepEqual(states(passed), ['done', 'done', 'done', 'current'])
  assert.equal(trainingJourney(passed)[2].note, '90%')
  assert.deepEqual(states(issued), ['done', 'done', 'done', 'done'])
  assert.deepEqual(states({ ...assess, open: false, status: 'cancelled' }), ['done', 'done', 'todo', 'todo'])
})

test('score boundaries allow the exact minimum and flag incomplete, failing and invalid results', () => {
  assert.equal(assessScore(80, '80'), '')
  assert.match(assessScore(80, '79'), /reforço/)
  assert.match(assessScore(80, 0), /reforço/)
  assert.match(assessScore(80, ''), /classificação/)
  assert.equal(assessScore(null, ''), '')
  assert.equal(assessScore(null, '0'), '')
  assert.equal(assessScore(100, 100), '')
  for (const invalid of [-1, 101, 70.5, 'no']) assert.match(assessScore(null, invalid), /inteiro/)
})

test('open training and revised procedures take priority over the grid while explicit destinations are respected', () => {
  const view = (plans, overrides) => initialCompetenceView({ plans, capabilities: [{}], ...overrides })
  assert.equal(view([issued]), 'matrix')
  assert.equal(view([issued, { ...issued, status: 'cancelled', changed: true }]), 'matrix')
  assert.equal(view([{ ...issued, changed: true }]), 'training')
  assert.equal(view([issued, start]), 'training')
  assert.equal(view([start], { view: 'renewals' }), 'renewals')
  assert.equal(view([], { capabilities: [] }), 'training')
  assert.equal(view([issued], { personal: true }), 'training')
})

test('queues prioritise overdue cases, then changed documents and high priority work without mutating input', () => {
  const rows = [start, { ...issued, id: 2 }, { ...assess, id: 3, priority: 'high', mine: true },
    { ...session, id: 4, late: true }, { ...issued, id: 5, changed: true, mine: true }]
  const filter = (key, term) => visiblePlans(rows, key, term).map(row => row.id)
  assert.deepEqual(filter(null, ' joAO '), [4, 5, 3, 1, 2])
  assert.deepEqual(filter('mine', 'quimica'), [5, 3])
  assert.deepEqual(filter('assessment', 'FC-0001'), [3])
  assert.deepEqual(filter('pending', 'insert_results'), [4, 3, 1])
  assert.deepEqual(filter('late'), [4])
  assert.deepEqual(filter('approval'), [])
  assert.deepEqual(rows.map(row => row.id), [1, 2, 3, 4, 5])
})

test('group planning flags the affected people, skips expired and unrelated grants and favours the open renewal', () => {
  const people = ['Ana', 'Rita', 'Miguel', 'Sónia', 'Sandra', 'Vítor'].map((name, id) => ({ id: id + 1, name }))
  const activities = { insert_results: 'Registo de resultados' }
  const grant = { capability: 'insert_results', monitoring_status: 'active', department: { id: 5, name: 'Arquivo' } }
  const authorizations = [
    { ...grant, user_id: 1, id: 7 }, { ...grant, user_id: 2, id: 8, monitoring_status: 'expired' },
    { ...grant, user_id: 3, id: 9, department: null, monitoring_status: 'suspended' },
    { ...grant, user_id: 4, id: 10, department: { id: 7 } }, { ...grant, user_id: 5, id: 11, capability: '*' },
    { ...grant, user_id: 6, id: 12 },
  ]
  const plans = [{ ...start, person_id: 1, renewal_of_id: 7, department_id: 5 }, { ...start, person_id: 4, department_id: 7 }]
  const form = { activity: 'insert_results', user_ids: [1, 2, 3, 4, 5], department_id: 5 }
  const find = (input, renewal) => trainingConflicts({ people, activities, plans, authorizations }, { ...form, ...input }, renewal)
  assert.deepEqual(find().map(row => row.person.id), [1, 3, 5])
  assert.equal(find()[0].plan.renewal_of_id, 7)
  assert.deepEqual(find({ department_id: null }).map(row => row.person.id), [1, 3, 4, 5])
  assert.deepEqual(find({ activity: 'other', capability: ' Registo de resultados ' }).map(row => row.person.id), [1, 3, 5])
  assert.deepEqual(find({ user_ids: [3] }, 9), [])
  assert.deepEqual(find({ activity: 'verify_results' }).map(row => row.person.id), [5])
  assert.deepEqual(find({ activity: '' }), [])
})

test('links identify the department and carry the precise plan revision into the decision', () => {
  const row = { ...start, revision: 'r27', stage: 'Formação planeada' }
  const choice = linkChoice(row)
  assert.equal(choice.label, 'FC-0001 · João')
  assert.equal(choice.optionDetail, 'Química · Formação planeada')
  assert.equal(choice.record.revision, 'r27')
  assert.equal(linkChoice({ stage: 'Aberta' }).optionDetail, 'Aberta')
})

test('renewal list links to the current cycle for the right person and honours the monitoring status', () => {
  const qualification = { user_id: 8, capability: 'insert_results', department: { name: 'Química' } }
  const rows = [{ ...qualification, id: 1, monitoring_status: 'active' }, { ...qualification, id: 2, monitoring_status: 'expiring_soon' },
    { ...qualification, id: 3, monitoring_status: 'expired' }, { ...qualification, id: 4, monitoring_status: 'expiring_critical' }]
  const list = renewalRows(rows, [{ ...session, renewal_of_id: 3 }, { ...issued, renewal_of_id: 3 }],
    [{ id: 8, name: 'Inês' }], { insert_results: 'Registo de resultados' }, 'ines')
  assert.deepEqual(list.map(row => row.id), [3, 4, 2, 1])
  assert.equal(list[0].renewal.id, session.id)
  assert.equal(list[0].renewal.open, true)
  assert.equal(list[0].label, 'Registo de resultados')
  assert.equal(list[1].renewal, undefined)
})

test('origin and document choices retain the selected revisions and omit unrelated fields', () => {
  assert.deepEqual(sourcePayload(null), {})
  const origin = { type: 'audit_check', revision: 'v3', id: 25, name: 'Conclusão' }
  assert.deepEqual(sourcePayload(origin), { source_type: 'audit_check', source_revision: 'v3', source_id: 25 })
  const document = { id: 'edition', file_id: 'file', code: 'IT-01', name: 'Registo', revision: 'R02' }
  assert.deepEqual(documentChoice(document), { value: 'edition', label: 'IT-01 · Registo', optionDetail: 'R02 em vigor', record: document })
  const fields = relevantSchedule({ ...session, method: 'observation', minimum_score: '', criteria: 'Sim', irrelevant: true })
  assert.equal(fields.minimum_score, null)
  assert.equal(fields.criteria, 'Sim')
  assert.equal('irrelevant' in fields, false)
  assert.equal('status' in fields, false)
})

test('staff account edits leave managed authorizations to the training workflow', () => {
  const data = { personnel_qualifications: [{ plan_id: 52, capability: 'insert_results' }, { capability: 'Outra' }] }
  const access = { qualifications: true }
  const payload = staffAccountPayload(data, access)
  assert.deepEqual(payload.personnel_qualifications.map(item => item.capability), ['Outra'])
  assert.deepEqual(staffAccountPayload({ personnel_qualifications: [{ capability: 'Outra' }] }, access, data), {})
})

test('a follow-up in the quality agenda opens the authorisation record or the legacy account editor as appropriate', () => {
  const item = { id: 5, user: { id: 2 }, plan_id: 47, activity: 'Registo de resultados', authorized_until: today, renewal_readiness: 'ready_for_review' }
  const [row] = agendaRows({ today, qualifications: [item] })
  assert.deepEqual(row.to, ['competence-plans.show', 47])
  assert.equal(row.title, item.activity)
  const [previous] = agendaRows({ today, qualifications: [{ ...item, plan_id: null }] })
  assert.deepEqual(previous.to, ['users.edit', 2])
  assert.equal(previous.permission, 'edit_users')
})

test('personal training is a direct item in the quality area even for staff without matrix access', () => {
  const href = 'https://lims.test/competence-plans/mine'
  const [area] = navigationAreas([{ href, label: 'A minha formação' }])
  assert.equal(area.label, 'Qualidade')
  assert.equal(area.sections[0].label, 'Competência técnica')
  assert.equal(activeNavigationHref(area, '/competence-plans/53'), href)
  const matrix = 'https://lims.test/competence-matrix'
  const [manager] = navigationAreas([{ href, label: 'A minha formação' }, { href: matrix, label: 'Matriz' }])
  assert.equal(activeNavigationHref(manager, '/competence-plans/mine'), href)
  assert.equal(activeNavigationHref(manager, '/competence-plans/53?view=history'), matrix)
})

test('the trainee opens the exact pending revision while a manager can issue a missing copy', () => {
  const current = { code: 'IT-23', revision: 'R02', url: '/file-manager/21?version=40' }
  const plan = { ...session, person_id: 20, unread: 2, documents: [{ current: null }, { current, can_confirm: true }] }
  assert.equal(nextTrainingStep(plan, today, 20).href, current.url)
  assert.equal(nextTrainingStep(plan, today, 21).action, 'complete')
  assert.match(nextTrainingStep({ ...plan, documents: [] }, today, 20).text, /distribuição/)
  const waiting = { ...assess, actions: ['distribute'], documents: [{ current, can_send: true }], unread: 1 }
  assert.equal(nextTrainingStep(waiting, today, 21).item.current.revision, 'R02')
  assert.equal(nextTrainingStep(waiting, today, 21).action, 'distribute')
  assert.equal(laboratorySetupSteps().find(item => item.id === 'competence').route, 'competence-matrix.index')
})

test('group distribution is opt-in and requires permission for the entire selection without self-distribution', () => {
  const copy = documentChoice({ id: 8, name: 'Folha', revision: 'R01', can_distribute: true })
  const other = documentChoice({ id: 9, name: 'Guia', revision: 'R02', can_distribute: false })
  assert.equal(canIssueReadings([copy], [3, 5], 1), true)
  assert.equal(canIssueReadings([copy, other], [3, 5], 1), false)
  assert.equal(canIssueReadings([copy], [3, 1], 1), false)
  assert.equal(canIssueReadings([], [3], 1), false)
})

test('unavailable staff prompt a replacement without assigning the assessor’s work to a manager', () => {
  const absent = { ...assess, unavailable: 'assessor', actions: ['reschedule'] }
  assert.equal(next(absent), 'reschedule')
  assert.equal(next({ ...absent, actions: [] }), null)
  assert.equal(next({ ...session, unavailable: 'trainer', actions: ['plan'] }), 'plan')
  assert.equal(trainingFilters.valid({ ...issued, active: false }), false)
  assert.equal(trainingFilters.valid(issued), true)
  assert.equal(firstAssessmentDate({ trained_on: today, documents: [] }), today)
  assert.equal(firstAssessmentDate({ trained_on: today, documents: [{ read_at: '2026-10-06 09:00:00' }, { read_at: '2026-10-05 15:00:00' }] }), '2026-10-06')
})

test('a coverage gap carries the exact department and optionally the person to the new plan', () => {
  const scope = { capability: 'insert_results', department_id: 14, holders: { 3: {} } }
  assert.deepEqual(trainingGap(scope, 9), { capability: 'insert_results', department_id: 14, user_ids: [9] })
  assert.deepEqual(trainingGap(scope).user_ids, [])
})
