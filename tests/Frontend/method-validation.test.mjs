import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import { evaluateStudy, parseReadings, showLimits, showValue, writeReadings } from '../../resources/js/Support/methodValidation.mjs'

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

test('values and limits carry the right unit', () => {
  const study = { characteristic: 'detection_limit', readings: [[0.1, 0.2, 0.15]], limit_max: '0,5' }
  assert.equal(showValue(study, evaluateStudy(study), 'mg/L'), '0,5 mg/L')
  assert.equal(showLimits(study, 'mg/L'), '≤ 0,5 mg/L')
  assert.equal(showLimits({ characteristic: 'trueness', limit_min: 95, limit_max: 105 }), '95 a 105 %')
})
