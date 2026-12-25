import test from 'node:test'
import assert from 'node:assert/strict'
import {
  blankRun, changeSince, composePieces, describePieces, dueState, equipmentPrefill, figuresIn, formatMeasure, formatRange, formatTolerance, instrumentFromEquipment, instrumentValues, jobJourney, nominalOf, piecesOf, samePiece, sheetOf,
} from '../../resources/js/Support/calibrationJobs.mjs'

const balance = { unit: 'g', range_min: 0, range_max: 200, resolution: 0.0001 }
const set = { id: 7, kind: 'set', values: [[1, null], [2, null], [2, '*'], [5, null], [10, null], [20, null], [20, '*'], [50, null], [100, null]].map(([nominal, mark]) => ({ nominal, mark })) }
const procedure = (configuration = {}, model = 'indication') => ({ model, configuration: { points: [{ value: 50, kind: 'percent' }, { value: 100, kind: 'percent' }], repetitions: 3, directions: 'up', checks: {}, ...configuration } })

test('figures are written in Portuguese notation, with the decimals asked for', () => {
  assert.equal(formatMeasure(1234567.5), '1\u202f234\u202f567,5')
  assert.equal(formatMeasure(0.1, 3), '0,100')
  assert.equal(formatMeasure(-0.00001, 3), '0,000')
  assert.equal(formatMeasure('1,5'), '1,5')
  assert.equal(formatMeasure(null), '—')
  assert.equal(formatTolerance({ absolute: 0.1, percent_span: '0,5' }, 'bar'), '± 0,1 bar + 0,5 % da escala')
  assert.equal(formatTolerance({ absolute: null }, 'bar'), null)
  assert.equal(formatRange({ unit: '°C', range_min: -20, range_max: 150 }), '-20 a 150 °C')
  assert.equal(formatRange({ unit: 'g', range_min: null, range_max: 220 }), 'até 220 g')
})

test('a percentage point follows the scale of the instrument', () => {
  assert.equal(nominalOf({ value: 50, kind: 'percent' }, { range_min: -20, range_max: 150 }), 65)
  assert.equal(nominalOf({ value: 50, kind: 'absolute' }, balance), 50)
  assert.equal(nominalOf({ value: 50, kind: 'percent' }, { range_max: null }), null)
})

test('the blank sheet has a row for each point, down as well when the procedure asks, and room for every reading', () => {
  const run = blankRun(procedure({ directions: 'up_down', checks: { eccentricity: { positions: 5, load: { value: 33, kind: 'percent' } } } }, 'comparison'), balance)
  assert.deepEqual(run.points.map(point => [point.nominal, point.direction]), [['100', 'up'], ['200', 'up'], ['200', 'down'], ['100', 'down']])
  assert.equal(run.points[0].readings.length, 3)
  assert.equal(run.points[0].reference_readings.length, 3)
  assert.deepEqual(run.checks.eccentricity, { load: '66', readings: ['', '', '', '', ''] })
  assert.deepEqual(blankRun(procedure(), balance).points[0].reference_readings, [])
})

test('saved readings come back as the display showed them, with room for the missing ones', () => {
  const saved = { points: [{ nominal: 100, direction: 'up', references: [{ standard_id: '7', nominal: 100, mark: null }], readings: [100.001, 100] }], checks: {} }
  const sheet = sheetOf(saved, procedure(), balance)
  assert.deepEqual(sheet.points[0].readings, ['100,0010', '100,0000', ''])
  assert.equal(sheet.points[0].references[0].standard_id, 7)
  // A pipette is weighed: what is written is the balance, not the pipette.
  assert.deepEqual(sheetOf(saved, procedure({}, 'measure'), balance).points[0].readings, ['100,001', '100', ''])
})

test('pieces are combined to make the load, the fewest first, and never a near miss', () => {
  const pieces = piecesOf([set, { id: 8, kind: 'scale', values: [{ nominal: 50 }] }])
  assert.equal(describePieces(composePieces(pieces, 150)), '100 + 50')
  assert.equal(describePieces(composePieces(pieces, '44')), '20 + 20* + 2 + 2*')
  assert.deepEqual(composePieces(pieces, 0.5), [])
  assert.deepEqual(composePieces(pieces, 999), [])
  assert.ok(samePiece({ standard_id: 1, nominal: 2, mark: null }, { standard_id: 1, nominal: 2, mark: '' }))
  assert.ok(!samePiece({ standard_id: 1, nominal: 2, mark: '*' }, { standard_id: 1, nominal: 2, mark: null }))
})

test('figures pasted from a spreadsheet or a balance are read, and words are left out', () => {
  assert.deepEqual(figuresIn('100,0001\t100.0002\nerro\n 99,9999 '), ['100,0001', '100.0002', '99,9999'])
})

test('the journey shows where the instrument is and who did each step', () => {
  const steps = jobJourney({ status: 'review', received_at: 'a', calibrated_at: 'b', submitted_at: 'c', measured_by: 'Ana' }, null, value => `dia ${value}`)
  assert.deepEqual(steps.map(step => step.state), ['done', 'done', 'current', 'todo', 'todo'])
  assert.equal(steps[1].note, 'Ana')
  assert.ok(jobJourney({ status: 'delivered', received_at: 'a' }, { number: 'C', issued_at: 'd' }, String).every(step => step.state === 'done'))
})

test('a point is compared with the same point and direction of the previous calibration', () => {
  const previous = { points: [{ nominal: 100, direction: 'up', error: 0.1 }, { nominal: 100, direction: 'down', error: null }] }
  assert.ok(Math.abs(changeSince(previous, { nominal: 100, direction: 'up', error: 0.3 }) - 0.2) < 1e-12)
  assert.equal(changeSince(previous, { nominal: 100, direction: 'down', error: 0.3 }), null)
  assert.equal(changeSince(null, { nominal: 100, direction: 'up', error: 0.3 }), null)
  assert.equal(dueState(null), null)
  assert.equal(dueState('x', () => -1, String).tone, 'bad')
  assert.equal(dueState('x', () => 200, String).tone, 'neutral')
})

test('the instrument form starts with the values of the record, never with stray fields', () => {
  const values = instrumentValues({ id: 3, name: 'Balança', resolution: 0.0001, customer: 'Cliente', tolerance: { absolute: 0.002 }, serial_number: null })
  assert.equal(values.resolution, '0,0001')
  assert.equal(values.tolerance.absolute, '0,002')
  assert.equal(values.serial_number, '')
  assert.ok(!('customer' in values))
  assert.equal(instrumentValues().status, 'active')
})

test('starting an internal order carries inventory identity and leaves the calibration interval to the lab', () => {
  const values = instrumentFromEquipment({ id: 8, name: 'Balança', brand: 'Métrica', model: 'X-400', serial_number: '0012', location: 'Sala 1', code: 'BA-51' })
  assert.equal(values.inventory_item_id, 8)
  assert.equal(values.id, null)
  assert.equal(values.code, '')
  assert.equal(values.name, 'Balança')
  assert.equal(values.manufacturer, 'Métrica')
  assert.equal(values.serial_number, '0012')
  assert.equal(values.location, 'Sala 1')
  assert.equal(values.model, 'X-400')
  assert.equal(values.interval_months, '')
  assert.equal(instrumentValues({ interval_months: null }).interval_months, '')
  assert.equal(instrumentValues({ interval_months: 6 }).interval_months, 6)
})

test('a change of inventory selection replaces the prior identity and preserves manual entries', () => {
  const a = { id: 2, name: 'Instrumento A', serial_number: 'T-12', model: 'X-400', location: 'Sala de ensaio' }
  const b = { id: 3, name: 'Instrumento B', serial_number: 'T-13', model: 'X-500' }
  const record = instrumentValues()
  Object.assign(record, equipmentPrefill(record, a))
  assert.equal(record.name, a.name)
  assert.equal(record.interval_months, '')
  record.location = 'Sala de referência'
  record.interval_months = '6'
  Object.assign(record, equipmentPrefill(record, b, a))
  assert.equal(record.inventory_item_id, b.id)
  assert.equal(record.name, b.name)
  assert.equal(record.serial_number, b.serial_number)
  assert.equal(record.model, b.model)
  assert.equal(record.location, 'Sala de referência')
  assert.equal(record.interval_months, '6')
  assert.deepEqual(equipmentPrefill({ ...record, id: 18 }, b), { inventory_item_id: b.id })
  Object.assign(record, equipmentPrefill(record, null, b))
  assert.equal(record.inventory_item_id, null)
  assert.equal(record.serial_number, '')
  assert.equal(record.location, 'Sala de referência')
})
