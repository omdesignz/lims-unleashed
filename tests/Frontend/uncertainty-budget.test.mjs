import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import { evaluateBudget, figure, offersFor, plain, replicates, statement, uncertaintyFor } from '../../resources/js/Support/uncertainty.mjs'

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
