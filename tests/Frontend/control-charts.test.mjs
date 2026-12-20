import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import {
  attention, byUrgency, decimalsOf, distance, entryValue, figure, judge, judgeNext, limitsOf, parseFigure, pointsBehind, proposedLimits,
} from '../../resources/js/Support/controlCharts.mjs'

const cases = JSON.parse(readFileSync(new URL('./control-chart-cases.json', import.meta.url)))

for (const item of cases) {
  test(`the screen judges "${item.name}" like the server`, () => {
    const limits = limitsOf(item.type === 'range', item.centre_line, item.standard_deviation)
    assert.deepEqual(judge(item.points, limits).map(({ state, rules }) => ({ state, rules })), item.expected)
  })
}

test('a value being typed is judged after the points already on the chart', () => {
  const limits = limitsOf(false, 10, 0.5)
  const points = [{ value: 11.2 }, { value: 10 }]
  assert.deepEqual(judgeNext(points, limits, 11.3).rules, ['two_of_three'])
  assert.equal(judgeNext(points, limits, 10.2).state, 'in_control')
  assert.equal(judgeNext(points, limits, null), null)
  assert.equal(judgeNext(points, null, 10).state, 'not_evaluated')
})

test('an entry is read in Portuguese notation, and duplicates give their difference', () => {
  assert.equal(parseFigure(' 1 234,5 '), 1234.5)
  assert.equal(parseFigure('abc'), null)
  assert.equal(parseFigure(''), null)
  assert.equal(entryValue({ value: '10,2' }, false), 10.2)
  assert.ok(Math.abs(entryValue({ replicate_a: '3,1', replicate_b: '2,9' }, true) - 0.2) < 1e-9)
  assert.equal(entryValue({ replicate_a: '3,1', replicate_b: '' }, true), null)
})

test('figures keep the decimals they were recorded with', () => {
  assert.equal(decimalsOf([{ value: 94.26 }, { value: 94.3 }]), 2)
  assert.equal(figure(94.3, false, 2), '94,30')
  assert.equal(figure(null), '—')
  assert.equal(figure(0.04, true), '+0,04')
  assert.equal(distance(11, limitsOf(false, 10, 0.5), false), '+2,0 s')
  assert.equal(distance(0.4, limitsOf(true, 0.2), true), '2,0 × R̄')
  assert.equal(distance(11, null, false), null)
})

test('limits proposed from the points need enough of them, and some spread', () => {
  const values = [9.8, 10.1, 10, 10.2, 9.9, 10.1, 9.7, 10.3, 10, 9.9]
  const proposal = proposedLimits(false, values)
  assert.ok(Math.abs(proposal.centre - 10) < 1e-9)
  assert.ok(Math.abs(proposal.deviation - 0.18257) < 1e-4)
  assert.equal(proposedLimits(false, values.slice(1)), null)
  assert.equal(proposedLimits(false, Array(12).fill(10)), null)
})

test('the points behind a rule skip the excluded ones', () => {
  const points = Array.from({ length: 9 }, (_, index) => ({ value: index, excluded: index === 4 }))
  assert.deepEqual(pointsBehind(points, 8, ['trend']), [1, 2, 3, 5, 6, 7, 8])
  assert.deepEqual(pointsBehind(points, 4, ['trend']), [])
})

test('the wall puts first what needs somebody', () => {
  const chart = extra => ({ name: 'A', has_limits: true, open_actions: 0, state: 'in_control', control_due_at: null, ...extra })
  const wall = [chart({ name: 'ok' }), chart({ name: 'unset', has_limits: false }), chart({ name: 'late', control_due_at: '2026-01-01' }), chart({ name: 'action', open_actions: 2, control_due_at: '2026-01-01' })]
  assert.deepEqual(wall.sort(byUrgency('2026-01-02')).map(item => item.name), ['action', 'late', 'unset', 'ok'])
  assert.equal(attention(chart({ control_due_at: '2026-01-02' }), '2026-01-02'), 'steady')
})
