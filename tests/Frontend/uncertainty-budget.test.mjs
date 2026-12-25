import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import { varianceShare, replacementIssue, budgetState, profileScope, chooseUncertainty, manualUncertainty, resultOffers, uncertaintyFields, evaluateBudget, figure, offersFor, plain, readingSeries, replicates, statement, uncertaintyFor } from '../../resources/js/Support/uncertainty.mjs'

const cases = JSON.parse(readFileSync(new URL('./uncertainty-budget-cases.json', import.meta.url), 'utf8'))
const close = (actual, expected, label) => (typeof expected === 'number'
  ? assert.ok(Math.abs(actual - expected) <= Math.max(1e-12, Math.abs(expected) * 1e-9), `${label}: ${actual} != ${expected}`)
  : assert.equal(actual, expected, label))

for (const item of cases) {
  test(`the screen reaches the uncertainty the server does: ${item.name}`, () => {
    const result = evaluateBudget(item.budget, item.sources)
    for (const [key, value] of Object.entries(item.expected)) close(result[key], value, key)
    item.shares.forEach((share, index) => close(result.components[index].share, share, `share ${index}`))
  })
}

test('figures are written with two significant digits and a comma', () => {
  assert.equal(figure(0.12345), '0,12')
  assert.equal(figure(0.0996), '0,10')
  assert.equal(figure(1234), '1200')
  assert.equal(figure(null), null)
  assert.equal(plain('0.500000000000'), '0,5')
  assert.equal(statement({ absolute: 0.4321, relative: 4.321 }, 'mg/L', 'absolute'), '± 0,43 mg/L')
  assert.equal(statement({ absolute: 0.4321, relative: 4.321 }, 'mg/L', 'relative'), '± 4,3 %')
  assert.equal(statement({ absolute: null }, 'mg/L', 'absolute'), null)
})

test('repeated readings give their spread and the one of the mean', () => {
  const found = replicates('10,1 9,9\n10,0; 10,2', 2)
  assert.equal(found.count, 4)
  assert.equal(found.degrees, 3)
  assert.ok(Math.abs(found.mean - 10.05) < 1e-12)
  assert.ok(Math.abs(found.deviation - 0.1290994) < 1e-6)
  assert.ok(Math.abs(found.standard - 0.0912871) < 1e-6)
  assert.equal(replicates('10,1'), null)
})

test('an approved budget answers only for results inside its range', () => {
  const relative = { expression: 'relative', relative: 5, absolute: null, range_min: 1, range_max: 100 }
  assert.deepEqual(uncertaintyFor(relative, '20'), { value: 1, outside: false })
  assert.deepEqual(uncertaintyFor(relative, '0,5'), { value: null, outside: true })
  assert.deepEqual(uncertaintyFor({ expression: 'absolute', absolute: 0.3 }, '7,4'), { value: 0.3, outside: false })
  assert.equal(uncertaintyFor(null, '7,4'), null)
  assert.equal(uncertaintyFor(relative, 'não detectado'), null)
})

test('a result is offered the uncertainty of budgets in its unit, at the k the report states', () => {
  const budgets = [
    { id: 1, parameter_id: 7, approved_result: { expression: 'relative', relative: 6.15, absolute: 0.615, coverage_factor: 2.05, unit: 'μg/L', range_min: 1, range_max: 50 } },
    { id: 2, parameter_id: 7, approved_result: { expression: 'absolute', absolute: 0.3, coverage_factor: 2, unit: 'mg/kg' } },
    { id: 3, parameter_id: 8, approved_result: { expression: 'absolute', absolute: 0.3, coverage_factor: 2, unit: 'µg/L' } },
  ]
  const offered = (value, coverageFactor) => offersFor(budgets, { parameterId: 7, value, unit: 'µg/L', coverageFactor })
  assert.deepEqual(offered('12,4').map(item => [item.id, item.value, item.factor]), [[1, 0.76, 2.05]])
  assert.deepEqual(offered('12,4', 2).map(item => [item.value, item.factor]), [[0.74, 2]])
  assert.deepEqual(offered('80').map(item => [item.value, item.outside]), [[null, true]])
  assert.deepEqual(offered('não detectado'), [])
})

test('a worksheet cannot quietly lose tokens or change the denominator', () => {
  assert.match(readingSeries('5 5.2 ? 5.6').error, /leitura 3/)
  for (const invalid of [0, -1, 200.1, 201, 'n.d.']) assert.equal(replicates('4 5', invalid), null)
  for (const invalid of ['1 1e99', '1 0xff', '1 2x', '5 '.repeat(201)]) assert.equal(replicates(invalid), null)
  assert.equal(replicates('5,1 '.repeat(200), 3).standard, 0)
  assert.equal(replicates('4 6', 2).standard, 1)
  const result = evaluateBudget({ level: 20 }, [{ value: 6, is_relative: true, distribution: 'normal', coverage_factor: 3, sensitivity: -2 }])
  assert.equal(result.components[0].input_standard, 2)
  assert.equal(result.components[0].coefficient, -2)
  assert.equal(result.components[0].contribution, 0.8)
})

test('reported units, methods, matrices and the issued k constrain every offer', () => {
  const row = { parameter_id: { value: 4 }, unit_label: 'mm', protocol_label: 'DIM 01', standard_label: 'S1', uncertainty_matrix: { code: 'VD', description: 'Vidro' } }
  const offer = { id: 8, parameter_id: 4, method: 'DIM   01', matrix: 'vidro', reference: 'OI-0008', version: 3, revision: 'active', approved_result: { unit: 'mm', expression: 'relative', relative: 5, coverage_factor: 2.025 } }
  const forValue = (value, edits = {}) => resultOffers([offer], { ...row, ...edits }, value)
  for (const invalid of ['0', 'ND', '0x10', '1 2', '1e100', null]) assert.deepEqual(forValue(invalid), [])
  for (const edits of [{ unit_label: 'Mm' }, { unit_label: '' }, { protocol_label: 'DIM 02' }, { uncertainty_matrix: null }, { parameter_id: 5 }]) assert.deepEqual(forValue(10, edits), [])
  assert.equal(forValue('−10')[0].value, 0.5)
  assert.equal(forValue(10, { uncertainty_coverage_factor: 2 })[0].value, 0.49)
  assert.equal(forValue(10, { profile_factor: null, uncertainty_coverage_factor: 2 })[0].factor, 2.025)
  const [picked] = forValue(10)
  const manual = uncertaintyFields({ ...row, uncertainty_value: '0.50' })
  assert.equal(manual.uncertainty_budget_id, null)
  const fields = chooseUncertainty(manual, picked)
  assert.equal(fields.uncertainty_value, '0.50')
  assert.equal(fields.uncertainty_label, 'OI-0008 · v3')
  assert.equal(fields.uncertainty_revision, 'active')
  assert.equal(fields.uncertainty_coverage_factor, 2.025)
  assert.equal(manualUncertainty(fields).uncertainty_coverage_factor, null)
  assert.equal(manualUncertainty(fields).uncertainty_revision, null)
  assert.equal(chooseUncertainty(manual, { ...picked, outside: true }), null)
  assert.equal(figure(1.34e-22), '1,3e-22')
  assert.equal(plain(2.5e-9), '0,0000000025')
  assert.equal(uncertaintyFor({ expression: 'relative', relative: null }, 4), null)
})

test('using a profile preserves matching study and chart identifiers and fills missing scope', () => {
  const profile = { unit: 'mm', methods: ['DIM-08', 'PR-17'], matrices: [{ code: 'VD', description: 'Vidro' }] }
  assert.deepEqual(profileScope(profile, {}), { method: 'DIM-08 / PR-17', matrix: 'VD', unit: 'mm' })
  assert.deepEqual(profileScope(profile, { method: 'dim-08', matrix: 'Vidro' }), { unit: 'mm' })
  assert.deepEqual(profileScope(profile, { method: 'DIM-08 / PR-17', matrix: 'vd' }), { unit: 'mm' })
  assert.deepEqual(profileScope({ ...profile, matrices: [] }, { method: 'DIM-80' }), { method: 'DIM-08 / PR-17', unit: 'mm' })
})

test('a submitted successor, a suspended approval and a working draft have distinct next steps', () => {
  const version = { approved_result: { absolute: 2.3 }, released: false }
  assert.equal(budgetState({ ...version, status: 'submitted' }).key, 'submitted')
  assert.equal(budgetState({ ...version, status: 'returned' }).key, 'returned')
  assert.equal(budgetState({ ...version, status: 'approved' }).key, 'suspended')
  assert.equal(budgetState({ ...version, status: 'approved', released: true }).key, 'approved')
  assert.equal(budgetState({ status: 'draft', problems: ['Falta uma fonte'] }).next, 'Falta uma fonte')
  assert.equal(budgetState({ status: 'draft', problems: [] }).key, 'ready')
})

test('a review cannot replace the original version before entering a valid amount and reason', () => {
  const row = { uncertainty_snapshot: { reference: 'OI-54', version: 3 } }
  assert.equal(replacementIssue(row, { uncertainty_budget_id: 54 }), '')
  const draft = manualUncertainty(row)
  assert.match(replacementIssue(row, draft), /incerteza manual/)
  draft.uncertainty_value = '−0,1'
  assert.match(replacementIssue(row, draft), /incerteza manual/)
  draft.uncertainty_value = '0,32'
  draft.uncertainty_manual_reason = '   x   '
  assert.match(replacementIssue(row, draft), /5 caracteres/)
  draft.uncertainty_manual_reason = 'Cálculo individual confirmado.'
  assert.equal(replacementIssue(row, draft), '')
  assert.equal(replacementIssue({}, {}), '')
})

test('the list and worksheet show the same contribution percentages as the approved PDF', () => {
  assert.equal(varianceShare(0.979), '97,9 %')
  assert.equal(varianceShare(0.021), '2,1 %')
  assert.equal(varianceShare(1), '100,0 %')
  assert.equal(varianceShare(null), '')
})
