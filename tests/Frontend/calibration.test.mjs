import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import { conformity, coverageFactor, evaluateRun, roundTo, toNumber, uncertaintyDecimals } from '../../resources/js/Support/calibration.mjs'

const cases = JSON.parse(readFileSync(new URL('./calibration-cases.json', import.meta.url), 'utf8'))

for (const item of cases) {
  test(`the screen solves the same case as the server: ${item.name}`, () => {
    const result = evaluateRun(item.procedure, item.instrument, item.run, item.standards)
    assert.equal(result.conformity, item.expected.conformity)
    item.expected.points.forEach((expected, index) => {
      for (const [key, value] of Object.entries(expected)) {
        const actual = result.points[index][key]
        if (typeof value === 'number') assert.ok(Math.abs(actual - value) <= Math.max(1e-12, Math.abs(value) * 1e-7), `${key}: ${actual} != ${value}`)
        else assert.deepEqual(actual, value, key)
      }
    })
  })
}

test('rounding and coverage behave as the server does', () => {
  assert.equal(roundTo(-0.00004, 3), 0)
  assert.equal(roundTo(1.005, 2), 1.01)
  assert.equal(roundTo(0.0000001234, 8), 0.00000012)
  assert.equal(uncertaintyDecimals(0.0996), 2)
  assert.equal(uncertaintyDecimals(590), -1)
  assert.equal(coverageFactor(2.9), 4.53)
  assert.equal(coverageFactor(null), 2)
  assert.equal(conformity('guard_conditional', 1.1, 0.3, 1), 'conditional_fail')
  assert.equal(toNumber('1 234,5'), 1234.5)
  assert.equal(toNumber('abc'), null)
})
