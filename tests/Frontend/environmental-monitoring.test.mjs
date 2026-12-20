import assert from 'node:assert/strict'
import test from 'node:test'
import { assessReading, position } from '../../resources/js/Support/environment.mjs'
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
