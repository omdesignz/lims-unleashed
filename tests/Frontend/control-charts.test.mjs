import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import {
  attention, awaitingActions, byUrgency, judgeReading, matchesNeed, decimalsOf, distance, entryValue, figure, judge, judgeNext, limitImpact, limitWindow, limitsOf, parseFigure, pointReviewFields, pointsBehind, proposedLimits, refreshPointReview, signalReadings,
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
  const corrected = chart({ source_issues: 1 })
  assert.equal(attention(corrected, '2026-01-02'), 'source')
  assert.equal(matchesNeed(corrected, 'steady', '2026-01-02'), false)
  assert.equal(matchesNeed({ ...corrected, open_actions: 2 }, 'source', '2026-01-02'), true)
})

test('backdated previews use the preceding measurements and flag insufficient chart history', () => {
  const limits = limitsOf(false, 10, 0.5)
  const points = [
    { value: 10, measured_at_time: '2026-03-01 10:00:00' },
    { value: 11.2, measured_at_time: '2026-03-03 14:00:00' },
  ]
  assert.deepEqual(judgeReading(points, limits, 11.3, '2026-03-03').rules, [])
  assert.equal(judgeReading(points, limits, 11.3, '2026-03-03').backdated, true)
  assert.deepEqual(judgeReading(points, limits, 11.3, '2026-03-04').rules, ['two_of_three'])
  assert.equal(judgeReading(points, limits, 11.3, '2026-03-02', 80).incomplete, true)
  assert.equal(judgeReading(points, limits, null, '2026-03-03'), null)
  assert.equal(judgeReading(points, limits, 0, ''), null)
  assert.equal(judgeReading(points, limits, 0, '2026-03-04').state, 'out_of_control')
  assert.equal(parseFigure('1 2,3'), null)
  assert.equal(parseFigure('0x15'), null)
})

test('filters include every matching chart and action rows start from the oldest measurement', () => {
  const later = { id: 2, measured_at_time: '2026-03-03 09:00:00' }
  const earlier = { id: 1, measured_at_time: '2026-03-02 09:00:00' }
  const chart = { id: 4, control_due_at: '2026-03-04', open_actions: 1, awaiting_action: [later], state: 'warning', has_limits: true }
  assert.equal(matchesNeed(chart, 'late', '2026-03-06'), true)
  assert.equal(matchesNeed(chart, 'action', '2026-03-06'), true)
  assert.equal(matchesNeed(chart, 'warning', '2026-03-06'), true)
  assert.equal(matchesNeed(chart, 'steady', '2026-03-06'), false)
  const actions = awaitingActions([chart, { id: 6, awaiting_action: [earlier] }])
  assert.deepEqual(actions.map(action => [action.chart.id, action.point.id]), [[6, 1], [4, 2]])
})

test('limits use the exact last included readings even with multiple on one date', () => {
  const points = [1, 2, 3, 4, 5].map(value => ({ value, excluded: value === 4, measured_at_iso: value === 1 ? '2026-03-03' : '2026-03-04' }))
  assert.deepEqual(limitWindow(points, '', 2).map(p => p.value), [3, 5])
  assert.deepEqual(limitWindow(points, '2026-03-04').map(p => p.value), [2, 3, 5])
  assert.equal(limitWindow(points).length, 4)
})

test('the preview keeps earlier actions and counts only newly outstanding signals', () => {
  const points = [
    { value: 10, sequence: 1, needs_action: true },
    { value: 20, sequence: 2, needs_action: true },
    { value: 18, sequence: 3, corrective_action: 'Revisto' },
    { value: 19, sequence: 4, excluded: true },
    { value: 17, sequence: 5 },
  ]
  assert.deepEqual(limitImpact(points, limitsOf(false, 10, 1)), { open: 2, out: 3, newSignals: [5], pending: 3 })
})

test('reviewing a historical signal uses the captured window, regardless of current order and exclusions', () => {
  const points = [18, 19, 20, 33, 22].map((id, i) => ({ id, sequence: i + 1, excluded: id === 20 }))
  const point = { id: 22, first_signal: { window: [18, 19, 20, 22], window_sequences: [1, 2, 4, 5], rules: ['two_of_three'] }, rules: [] }
  const original = signalReadings(points, point)
  assert.deepEqual(original.map(row => [row.id, row.sequence]), [[19, 2], [20, 4], [22, 5]])
  assert.equal(original[1].reading.excluded, true)
  assert.deepEqual(signalReadings(points, { id: 22, rules: ['two_of_three'] }).map(row => row.id), [19, 33, 22])
  assert.deepEqual(signalReadings(points, { id: 22, rules: ['action'] }), [])
})

test('a changing source keeps a review draft and requires the current revision', () => {
  const initial = pointReviewFields({ revision: 'before', excluded: false })
  const draft = { ...initial, corrective_action: 'Revisto', excluded: true, exclusion_reason: 'Valor corrigido' }
  const current = { ...initial, revision: 'after', source_issue: 'Valor alterado.' }
  assert.deepEqual(refreshPointReview(initial, draft, current), { values: { ...draft, revision: 'after' }, conflicts: [] })
})

test('refreshing never overwrites a concurrent action or reinstates a point excluded by another reviewer', () => {
  const initial = pointReviewFields({ revision: 'before', excluded: false })
  const draft = { ...initial, corrective_action: 'Investigado' }
  const current = { ...initial, revision: 'after', excluded: true, exclusion_reason: 'Erro', corrective_action: 'Corrigido' }
  assert.deepEqual(refreshPointReview(initial, draft, current), { values: current, conflicts: ['Investigado'] })
  const independent = { ...current, corrective_action: '' }
  assert.deepEqual(refreshPointReview(initial, draft, independent), {
    values: { ...independent, corrective_action: 'Investigado' }, conflicts: [],
  })
  const overlapping = { ...draft, excluded: true, exclusion_reason: 'Duplicado', reason: 'Confirmado' }
  assert.deepEqual(refreshPointReview(initial, overlapping, current), {
    values: current, conflicts: ['Investigado', 'Duplicado', 'Confirmado'],
  })
})
