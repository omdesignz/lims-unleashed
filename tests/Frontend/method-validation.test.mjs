import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import { criterionFields, criterionPayload, coverage, filterStudies, freshPlan, nextStep, observationPayload, observations, referenceFields, sourceFields, evaluateStudy, parseReadings, readingProblem, showLimits, showValue, studyPlot, writeReadings } from '../../resources/js/Support/methodValidation.mjs'

const cases = JSON.parse(readFileSync(new URL('./method-validation-cases.json', import.meta.url)))
for (const { name, study, figures, value, meets, issue } of cases) {
  test(`a study is worked out: ${name}`, () => {
    const result = evaluateStudy(study)
    assert.deepEqual([result.meets, result.issue], [meets, issue])
    if (value === null) assert.equal(result.value, null)
    else assert.ok(Math.abs(result.value - value) < 1e-9, `${result.value} != ${value}`)
    assert.deepEqual(Object.keys(result.figures).sort(), Object.keys(figures).sort())
    for (const [key, expected] of Object.entries(figures)) assert.ok(Math.abs(result.figures[key] - expected) < 1e-9, key)
  })
}

test('readings are read as people paste them', () => {
  assert.deepEqual(parseReadings('10,1 10.2\t9,9\n\n-0,5; 1e-3\r\n'), { rows: [[10.1, 10.2, 9.9], [-0.5, 0.001]], wrong: [] })
  assert.deepEqual(parseReadings('10.1, 10.2, n.d.'), { rows: [[10.1, 10.2]], wrong: ['n.d.'] })
  assert.deepEqual(parseReadings(writeReadings([[1.5, 2], [3]])).rows, [[1.5, 2], [3]])
  assert.deepEqual(parseReadings(null), { rows: [], wrong: [] })
})

test('worksheet limits prevent misleading results without truncating readings', () => {
  assert.equal(readingProblem(observations({ characteristic: 'selectivity' })), null)
  const issue = text => readingProblem(parseReadings(text))
  assert.match(issue('5.1 5.2 ?'), /não reconhecidos/)
  assert.match(issue('5.1\n5.2 -1.01e11'), /Linha 2, coluna 2/)
  assert.match(issue('5.1\n'.repeat(201)), /201 linhas/)
  assert.match(issue('5\n' + '5.1 '.repeat(201)), /linha 2 tem 201/)
  assert.equal(issue('-1e11 1e11'), null)
  const sheet = parseReadings(('5.1 '.repeat(200) + '\n').repeat(200))
  assert.equal(readingProblem(sheet), null)
  const study = { characteristic: 'repeatability', readings: sheet.rows, limit_max: 2, minimum_count: 40000 }
  const result = evaluateStudy(study)
  assert.equal(result.meets, true)
  assert.equal(studyPlot(study, result).points.length, 40000)
})

test('values and limits carry the right unit', () => {
  const study = { characteristic: 'detection_limit', readings: [[0.1, 0.2, 0.15]], limit_max: '0,5' }
  assert.equal(showValue(study, evaluateStudy(study), 'mg/L'), '0,5 mg/L')
  assert.equal(showLimits(study, 'mg/L'), '≤ 0,5 mg/L')
  assert.equal(showLimits({ characteristic: 'trueness', limit_min: 95, limit_max: 105 }), '95 a 105 %')
})

test('criterion payloads keep a deliberate zero and never carry irrelevant limits', () => {
  const row = criterionFields({ characteristic: 'repeatability', limit_min: -1, limit_max: 0, minimum_count: 3 })
  assert.equal(criterionPayload(row).limit_max, '0')
  assert.equal(criterionPayload(row).limit_min, null)
  assert.deepEqual(criterionPayload({ ...row, characteristic: 'selectivity' }), {
    characteristic: 'selectivity', title: null, criterion: null, minimum_count: null, limit_min: null, limit_max: null,
  })
})

test('the queue surfaces late and blocked approvals and searches by responsible person', () => {
  const rows = [
    { id: 2, stage: 'failed', responsible: 'João' }, { id: 4, stage: 'review', responsible: 'João' },
    { id: 3, stage: 'returned', late: true }, { id: 1, stage: 'approved', title: 'Comprimento' },
  ]
  assert.deepEqual(filterStudies(rows, null, '', false).map(row => row.id), [3, 4, 2, 1])
  assert.deepEqual(filterStudies(rows, 'action', 'joao', false).map(row => row.id), [2])
  assert.deepEqual(filterStudies(rows, null, '', true).map(row => row.id), [3])
  assert.deepEqual(rows.map(row => row.id), [2, 4, 3, 1])
})

test('next actions respect the phase, blocked sources and independent review', () => {
  const method = { status: 'draft', issues: [], canInspect: true }
  assert.equal(nextStep(method, []).action, 'add')
  assert.equal(nextStep(method, [{}]).action, 'start')
  method.status = 'running'
  assert.equal(nextStep(method, [{ problems: ['Falta uma leitura.'] }]).action, 'study')
  assert.equal(nextStep({ ...method, budget_issue: 'Revise.' }, [{ problems: [] }]).action, 'budget')
  assert.equal(nextStep(method, [{ problems: [] }]).action, 'submit')
  method.status = 'submitted'
  assert.equal(nextStep({ ...method, independent: true }, []).action, undefined)
  assert.equal(nextStep({ ...method, issues: ['Mudou.'] }, []).action, 'return')
  assert.equal(nextStep(method, []).action, 'approve')
  assert.equal(nextStep({ status: 'approved', stage: 'review' }, []).action, 'replan')
})

test('reusing a stock record retains the exact property and cannot submit a second debit', () => {
  const property = { value: '5.10', uncertainty: '0.01', coverage: 'k = 2' }
  const material = { id: 4, batch_id: 6, property, property_index: 2, certificate: { id: 7 }, factor: 2 }
  const fields = { ...sourceFields({ material }), characteristic: 'trueness', text: '5,10 5,11 5,13' }
  assert.equal(coverage(property), '2')
  assert.equal(coverage({ coverage: '95 %' }), '')
  assert.deepEqual(referenceFields(fields), { reference_value: '5.10', reference_uncertainty: 0.005 })
  const reuse = observationPayload(fields)
  assert.deepEqual([reuse.material_certificate_id, reuse.material_use_id, reuse.property_index], [7, 4, 2])
  assert.equal('quantity_used' in reuse || 'batch_id' in reuse || 'reference_value' in reuse || 'reference_uncertainty' in reuse, false)
  const fresh = observationPayload({ ...fields, origin: 'material', quantity_used: '0,5' })
  assert.deepEqual([fresh.batch_id, fresh.quantity_used, fresh.material_use_id], [6, '0,5', undefined])
})

test('a control preview uses one group per lot and sends only identifiers and revisions', () => {
  const controls = [[5, 6], [7, 8]].map((values, id) => ({ id, revision: 'r' + id, results: values.map(number => ({ number })), importable: true }))
  const data = { ...sourceFields({ controls, from_controls: true }), characteristic: 'intermediate_precision', text: '500' }
  assert.deepEqual(observations(data).rows, [[5, 6], [7, 8]])
  assert.deepEqual(observationPayload(data).controls, [{ id: 0, revision: 'r0' }, { id: 1, revision: 'r1' }])
  assert.equal(observationPayload(data).readings, null)
  assert.deepEqual(observationPayload({ ...data, from_controls: false }).readings, [[500]])
})

test('a new study reuses the plan across levels without copying people, evidence or decisions', () => {
  const given = freshPlan({
    id: 21, revision: 'v', reference: 'VM-0021', kind: 'validation', responsible_id: 7, parameter_id: 12, unit: 'mm', plan_due_at: '2026-03-01',
    status: 'approved', approval: { by: 'A' }, title: 'Title', budget: { id: 45 }, conclusion: 'OK', uncertainty_max: 0.02,
  }, [
    { id: 32, characteristic: 'repeatability', title: 'A', limit_max: 0.1, readings: [[2, 2]], notes: 'old', controls: [{ id: 82 }] },
    { characteristic: 'repeatability', title: 'B', limit_max: 0.2, material_use_id: 8, reference_value: 2 },
    { characteristic: 'other', title: 'Aspecto', criterion: 'Conforme o padrão.', judged: 'pass' },
  ])
  assert.equal(given.template_id, 21)
  assert.equal(given.template_revision, 'v')
  assert.equal(given.parameter_id, 12)
  assert.equal(given.uncertainty_max, 0.02)
  assert.deepEqual(given.programme.map(row => [row.title, row.limit_max]), [['A', '0,1'], ['B', '0,2'], ['Aspecto', '']])
  assert.equal(given.programme[2].criterion, 'Conforme o padrão.')
  for (const key of ['id', 'status', 'responsible_id', 'approval', 'budget', 'plan_due_at', 'conclusion', 'title']) assert.ok(!(key in given))
  for (const row of given.programme) for (const key of ['id', 'readings', 'notes', 'controls', 'material_use_id', 'reference_value', 'judged']) assert.ok(!(key in row))
})

test('rounding cannot turn a missed threshold into an apparent match', () => {
  assert.equal(showValue({ characteristic: 'linearity', limit_min: 1 }, { value: 0.9999994 }), '0,9999994')
  assert.equal(showValue({ characteristic: 'trueness', limit_min: 98 }, { value: 97.99999 }), '97,99999 %')
  assert.equal(showValue({ characteristic: 'repeatability', limit_max: '2,5' }, { value: 2.500001 }), '2,500001 %')
  assert.equal(showValue({ characteristic: 'linearity', limit_min: 0.9 }, { value: 0.987654322 }), '0,98765')
  assert.equal(showValue({ characteristic: 'linearity', limit_min: 1 }, { value: 1 }), '1,00000')
  assert.equal(nextStep({ archived_at: '2026-12-01', status: 'approved', stage: 'archived' }, []).action, undefined)
})

test('plots use the evaluated fit, retain series and distinguish a constant from a missing result', () => {
  const plot = row => studyPlot(row, evaluateStudy(row))
  const flat = plot({ characteristic: 'trueness', reference_value: 5.1, readings: [[5.1, 5.1, 5.1]] })
  assert.equal(flat.flat, true)
  assert.deepEqual(flat.points.map(point => point.y), [50, 50, 50])
  assert.equal(flat.reference, flat.start)
  assert.equal(plot({ characteristic: 'repeatability', readings: [[1]] }), null)
  const grouped = plot({ characteristic: 'intermediate_precision', readings: [[1, 2], [4, 5]] })
  assert.equal(grouped.means.length, 2)
  assert.deepEqual(grouped.points.map(point => point.horizontal), [1, 1, 2, 2])
  assert.ok(grouped.means[0].y > grouped.means[1].y)
  const linear = plot({ characteristic: 'linearity', readings: [[3, 10], [0, 1], [1, 4]] })
  assert.equal(linear.first, 0)
  assert.equal(linear.last, 3)
  assert.ok(Math.abs(linear.start - linear.points[1].y) < 1e-10)
  assert.ok(Math.abs(linear.end - linear.points[0].y) < 1e-10)
})
