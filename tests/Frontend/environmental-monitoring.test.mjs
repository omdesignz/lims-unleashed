import assert from 'node:assert/strict'
import test from 'node:test'
import { assessReading, band, canMeasureAt, channels, configured, currentSchedule, dueForRound, frequency, nextRoundPoint, limitInputs, monitorPlanPayload, measurementIssue, nextEnvironmentalAction, originalAssessment, outside, planProblem, pointState, position, readingValues, recoveryHandoff, trendFor } from '../../resources/js/Support/environment.mjs'
import { counted, timeFromNow } from '../../resources/js/Utils/presentation.mjs'
import { planoChartOptions } from '../../resources/js/Support/charts.js'

test('a reading is assessed with the same rules as the server', () => {
  const limits = { temperature_min_c: '2,00', temperature_max_c: '8,00', humidity_min_percent: '30', humidity_max_percent: '70' }

  assert.equal(assessReading({ ...limits, temperature_c: '5', humidity_percent: '50' }).status, 'within_limits')
  assert.equal(assessReading({ temperature_c: '5' }).status, 'pending')
  // One measurement left to compare keeps the reading open, unless another one is already out.
  assert.equal(assessReading({ ...limits, temperature_c: '5' }).status, 'pending')
  assert.deepEqual(assessReading({ ...limits, temperature_c: '9,4' }), {
    status: 'critical',
    breaches: [{ label: 'Temperatura', unit: '°C', where: 'above', limit: 8, distance: 1.4 }],
  })
  assert.equal(assessReading({}).status, 'pending')
})

test('a limit on one side only is enough to place a value', () => {
  assert.equal(position('0', '2', null), 'below')
  assert.equal(position(8, null, 8), 'inside')
  assert.equal(position(null, 2, 8), null)
  assert.equal(position(5, null, null), null)
})

test('time and counts read as Portuguese sentences', () => {
  const now = new Date('2026-12-19T12:00:00Z')
  assert.equal(timeFromNow(new Date('2026-12-19T10:00:00Z'), now), 'há 2 h')
  assert.equal(counted(1, 'desvio'), '1 desvio')
  assert.equal(counted(3, 'área seguida', 'áreas seguidas'), '3 áreas seguidas')
})

test('long category labels get fewer ticks on a narrow chart', () => {
  const categories = Array.from({ length: 30 }, (_, index) => `05/12, ${String(index).padStart(2, '0')}:00`)
  const ticks = width => planoChartOptions({ kind: 'line', categories, series: [{ name: 'T', data: categories.map(() => 1) }], width }).xaxis.tickAmount

  assert.ok(ticks(320) < ticks(800))
  assert.ok(ticks(320) >= 1)
  assert.ok(ticks(4000) <= 8)
})

test('pressure and CO₂ retain decimal commas, zeroes, missing comparisons and the direction of excursions', () => {
  const values = { co2_max_ppm: '0,00', co2_ppm: '0,01', pressure_min_kpa: '89,5', pressure_kpa: 89 }
  assert.deepEqual(assessReading(values).breaches, [
    { label: 'Pressão', unit: 'kPa', where: 'below', limit: 89.5, distance: 0.5 },
    { label: 'CO₂', unit: 'ppm', where: 'above', limit: 0, distance: 0.01 },
  ])
  assert.equal(assessReading({ temperature_c: 20, temperature_max_c: 25, co2_ppm: 450 }).status, 'pending')
  assert.equal(assessReading({ pressure_kpa: '90', pressure_min_kpa: '90', co2_ppm: 0, co2_max_ppm: 0 }).status, 'within_limits')
  assert.equal(band(values, channels[3]), 'até 0 ppm')
  assert.equal(configured(values, channels[2]), true)
  assert.equal(outside(values, channels[2]), true)
})

test('plan revisions and interval conversion accompany only their own operation', () => {
  assert.deepEqual(frequency(90), { unit: 1, count: 90, label: '90 minutos' })
  assert.equal(frequency(60).label, '1 hora')
  assert.equal(frequency(2880).label, '2 dias')
  const data = { area: 'Sala A', interval: '6', unit: '60', reason: 'Mudança', instrument: { value: 3, revision: 'r' } }
  assert.deepEqual(monitorPlanPayload(data, null, 'configure', 4), {
    operation: 'configure', context_lab_id: 4, area: 'Sala A', interval_minutes: 360,
    equipment_id: 3, equipment_revision: 'r', reason: 'Mudança',
  })
  assert.deepEqual(monitorPlanPayload(data, { revision: 'v1', equipment: { revision: 'r' } }, 'pause', 4),
    { operation: 'pause', context_lab_id: 4, revision: 'v1', equipment_revision: 'r', reason: 'Mudança' })
  assert.ok(planProblem({}))
  assert.ok(planProblem({ co2_min_ppm: 21, co2_max_ppm: 20 }))
  assert.equal(planProblem({ humidity_min_percent: '0,00' }), null)
})

test('repeat readings keep limits and leave all measured values blank', () => {
  const before = { temperature_c: '7.5', temperature_min_c: '0.00', humidity_percent: '50', co2_ppm: '555' }
  const next = readingValues(null, before, '2026-10-12T23:15:00Z')
  assert.equal(next.recorded_at, '2026-10-13T00:15')
  assert.deepEqual(channels.map(field => next[field.value]), ['', '', '', ''])
  assert.equal(next.temperature_min_c, '0,00')
  assert.equal(limitInputs(before).co2_max_ppm, '')
  assert.equal(readingValues(before).temperature_c, '7,5')
})

test('changing a plan neither recasts historical points nor hides unresolved work', () => {
  const item = { plan_version: 2, latest: { status: 'within_limits' }, limits: { temperature_max_c: 26 },
    trend: [
      { temperature: 23, limits: { temperature_max_c: 22 } },
      { temperature: 24, limits: { temperature_max_c: 26 } },
    ],
  }
  const trend = trendFor(item, channels[0])
  assert.equal(trend.consistent, false)
  assert.deepEqual(trend.points, [{ index: 0, tone: 'bad' }])
  const plan = { active: true, version: 2 }
  assert.equal(pointState(plan, item), 'within_limits')
  assert.equal(pointState({ ...plan, open_count: 1 }, item), 'open')
  assert.equal(pointState({ ...plan, due: true }, item), 'late')
  assert.equal(pointState({ ...plan, due: true, version: 3 }, item), 'first')
  assert.equal(pointState({ ...plan, active: false }, item), 'paused')
  assert.equal(pointState({ ...plan, unavailable: true }, item), 'unavailable')
})

test('the next action respects containment, case escalation, equipment checks, reader permissions and a later measurement', () => {
  const action = (state, fields = {}, extra = {}) => nextEnvironmentalAction({
    deviation: { state, ...fields }, can: { manage: true, measure: true, report: true }, ...extra,
  })?.operation
  assert.equal(action('open'), 'contain')
  assert.equal(action('open', {}, { can: {} }), null)
  assert.equal(action('investigating'), 'investigate')
  assert.equal(action('verification', { disposition: 'escalate' }), 'report')
  assert.equal(action('verification', { disposition: 'escalate', has_case: true }), 'measure')
  assert.equal(action('verification', {}, { equipment: { blocked: true }, recovery: { id: 33 } }), null)
  assert.equal(action('verification', {}, { recovery: { id: 33 }, recoveryIssue: 'Inválida' }), 'measure')
  const restricted = { active: true, equipment_required: true, equipment: null }
  assert.equal(action('verification', {}, { plan: restricted }), 'plan')
  assert.equal(measurementIssue(restricted), 'Requer acesso ao instrumento')
  assert.equal(action('verification', {}, { plan: { ...restricted, equipment: { ready: false } } }), 'plan')
  assert.equal(action('verification', {}, { plan: { ...restricted, equipment: { ready: true } } }), 'measure')
  assert.equal(action('verification', {}, { plan: { active: false } }), 'plan')
  assert.equal(action('verification', {}, { recovery: { id: 33 } }), 'verify')
  assert.equal(action('verified'), undefined)
})

test('a follow-up displays the original assessment even after the plan drops or adds a channel', () => {
  const source = { temperature_max_c: 24, temperature_c: 25.2, humidity_max_percent: 60 }
  const measurement = { temperature_max_c: 30, temperature_c: '26,3', co2_ppm: '500', co2_max_ppm: 620, humidity_percent: 59, humidity_max_percent: 60 }
  assert.equal(assessReading(measurement).status, 'within_limits')
  assert.equal(originalAssessment(measurement, source).status, 'critical')
  assert.equal(originalAssessment({ ...measurement, temperature_c: '24,0' }, source).status, 'within_limits')
  assert.equal(originalAssessment({ ...measurement, temperature_c: 21, humidity_percent: '' }, source).status, 'pending')
  assert.equal(originalAssessment(measurement, null), null)
})

test('a round presents only points due now with a usable instrument and skips intervening revisions and readings', () => {
  const point = { id: 2, due_at: '2026-10-04T10:00:00+01:00', active: true, revision: 'v1', due: false }
  const plans = [point, { ...point, id: 3, equipment_required: true, equipment: { ready: true } },
    { ...point, id: 4, equipment_required: true }, { ...point, id: 5, active: false },
    { ...point, id: 6, unavailable: true }, { ...point, id: 7 }]
  const before = currentSchedule(plans, new Date('2026-10-04T08:59:59Z'))
  assert.deepEqual(dueForRound(before), [])
  const due = currentSchedule(plans, new Date('2026-10-04T09:00:00Z'))
  const slots = dueForRound([null, ...due])
  assert.deepEqual(slots.map(row => row.id), [2, 3, 7])
  assert.equal(canMeasureAt(due[2]), false)
  assert.equal(canMeasureAt(null), true)
  assert.equal(nextRoundPoint(slots, due).point.id, 2)
  assert.equal(nextRoundPoint(slots, [{ ...due[0], due: false }, ...due.slice(1)]).point.id, 3)
  assert.equal(nextRoundPoint(slots, [{ ...due[0], revision: 'v2' }, { ...due[1], unavailable: true }, due[5]]).point.id, 7)
  assert.equal(nextRoundPoint(slots, [{ ...due[0], due_at: '2026-10-04T10:30:00+01:00' }]), null)
  assert.equal(nextRoundPoint([], due), null)
})

test('verified recovery prioritises a linked case before returning staff to an active QC lot', () => {
  const lot = { decision: 'review_due', url: '/qc/3', lot: 'A-7', code: 'CQ-2026' }
  const pendingCase = { number: 'NC-1', verified: false, url: '/nc/1' }
  const props = { deviation: { state: 'verified', has_case: true }, lots: [lot] }
  assert.equal(recoveryHandoff({ ...props, deviation: { state: 'verification' } }), null)
  assert.equal(recoveryHandoff(props).url, undefined)
  assert.equal(recoveryHandoff({ ...props, linkedCase: pendingCase }).url, '/nc/1')
  assert.equal(recoveryHandoff({ ...props, linkedCase: { ...pendingCase, archived: true } }).url, null)
  const resolved = { ...props, linkedCase: { ...pendingCase, verified: true } }
  assert.equal(recoveryHandoff(resolved).url, '/qc/3')
  assert.equal(recoveryHandoff(resolved).label, 'Ver lote A-7')
  for (const changes of [{ excluded_at: '2026-01-03' }, { archived: true }, { decision: 'released' }, { decision: 'trend_recorded' }, { decision: 'rejected' }]) {
    assert.equal(recoveryHandoff({ ...resolved, lots: [{ ...lot, ...changes }] }), null)
  }
  const more = recoveryHandoff({ ...resolved, lots: [{ ...lot, lot: null, decision: 'pending' }, lot] })
  assert.equal(more.label, 'Ver lote CQ-2026')
  assert.match(more.text, /^2 lotes/)
})
