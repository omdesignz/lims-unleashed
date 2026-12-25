import assert from 'node:assert/strict'
import { test } from 'node:test'
import { activeNavigationHref, navigationAreas } from '../../resources/js/Support/navigationAreas.js'
import {
  afterDays, checkPayload, checkVerdict, equipmentEditDates, equipmentTone, evaluateCheck, freshChecks, impactStart, maintenanceRows, newCheck, nextEquipmentAction, nextEquipmentDeadline,
} from '../../resources/js/Support/equipment.mjs'

const instrument = (state, status = {}, props = {}) => ({
  can: { verify: true, service: true, manage: true },
  status: { state, key: state, ready: state === 'available', ...status }, ...props,
})
const measurement = { ...newCheck('Ponto 1'), kind: 'measurement', target: '0,20', measured: '0.30', tolerance: '0,10', unit: 'mg' }

test('a verification uses inclusive decimal limits and never trusts a manual verdict on a measurement', () => {
  assert.deepEqual(evaluateCheck(measurement), { difference: 0.1, passed: true })
  assert.deepEqual(evaluateCheck({ ...measurement, measured: '0,10' }), { difference: -0.1, passed: true })
  const failed = { ...measurement, measured: '0.099999', outcome: 'pass' }
  assert.equal(evaluateCheck(failed).passed, false)
  assert.equal(checkVerdict([failed, newCheck()]), 'fail')
  assert.equal(checkVerdict([measurement, newCheck()]), 'pending')
  assert.equal(checkVerdict([{ ...newCheck(), outcome: 'pass' }, measurement]), 'pass')
  assert.equal('outcome' in checkPayload(failed), false)
  assert.equal('observation' in checkPayload({ ...failed, observation: 'old observation' }), false)
  assert.equal('target' in checkPayload({ ...failed, kind: 'observation' }), false)
})

test('incomplete or malformed readings never preview as passing', () => {
  for (const measured of ['', ' ', '-','1e-1','0.1111111','1,0.01','NaN', '1234567890']) {
    assert.equal(evaluateCheck({ ...measurement, measured }).passed, null)
  }
  assert.equal(evaluateCheck({ ...measurement, tolerance: '-1' }).passed, null)
  assert.equal(evaluateCheck({ ...measurement, target: '-0.05', measured: '-0,05', tolerance: '0' }).passed, true)
  assert.equal(checkVerdict([]), 'pending')
})

test('a repeat reuses the method without copying observations or decisions', () => {
  const prior = [{ ...measurement, observation: 'note', passed: true }, { ...newCheck('Visual'), observation: 'intacto', passed: true }]
  const next = freshChecks({ last_check: { details: { checks: prior } } }, {})
  assert.deepEqual(next, [{ ...measurement, measured: '' }, newCheck('Visual')])
  assert.equal(checkVerdict(next), 'pending')
  assert.equal(freshChecks({}, { acceptance_criteria: '± 1' })[0].label, '± 1')
  assert.equal(afterDays('2028-02-28', 1), '2028-02-29')
  assert.equal(afterDays('2028-02-28', null), '')
  assert.equal(afterDays('unknown', 10), '')
})

test('release requires a current passing verification and a different reviewer for critical work', () => {
  const action = record => nextEquipmentAction(record, true, true).operation
  assert.equal(action(instrument('commissioning')), 'configure')
  assert.equal(action(instrument('review')), 'release')
  assert.equal(action(instrument('review', {}, { independent_review: true })), null)
  assert.equal(action(instrument('review', { late: true })), 'verify')
  assert.equal(action(instrument('review', { calibration_issue: 'Expired' })), 'calibration')
  assert.equal(action(instrument('review', { calibration_issue: 'Traceability' }, { technical_issue: true })), 'technical')
  assert.equal(action(instrument('maintenance', { calibration_issue: 'Expired' }, { active_task_id: 3 })), 'complete')
  assert.equal(action(instrument('calibrating', { calibration_issue: 'Pending' }, { pending_certificate: { certificate: 'CM-55' } })), null)
  assert.equal(equipmentTone(instrument('calibrating').status), 'wait')
  assert.equal(action(instrument('retired')), 'reactivate')
  assert.equal(action(instrument('maintenance', {}, { active_task_id: null })), null)
  assert.equal(action(instrument('held', { calibration_issue: 'Pending' }, { calibration_disposition: 'pending', pending_calibration_id: null })), null)
  assert.equal(action(instrument('held', { calibration_issue: 'Pending' }, { pending_certificate: { certificate: 'CM-55' } })), 'assess')
  assert.equal(action(instrument('held', { calibration_issue: 'Pending' }, { pending_certificate: { certificate: 'CM-55' }, can: {} })), null)
  assert.equal(action(instrument('held', {}, { can: {} })), null)
  assert.equal(equipmentTone(instrument('available').status), 'ok')
  assert.equal(equipmentTone(instrument('held').status), 'bad')
})

test('an active task precedes the queue and completed tasks are latest first', () => {
  const rows = [
    { id: 8, is_executed: true, performed_on: '2026-03-01' }, { id: 9 }, { id: 11 },
    { id: 12, is_executed: true, performed_on: '2026-06-01' },
  ]
  assert.deepEqual(maintenanceRows({ tasks: rows, active_task_id: 11 }).map(row => row.id), [11,9,12,8])
})

test('pending decisions return to the performed intervention and respect service access', () => {
  const waiting = instrument('held', { calibration_issue: 'Pending' }, { pending_calibration_id: 8, tasks: [{ id: 8, is_executed: true }] })
  assert.equal(nextEquipmentAction(waiting, true, true).operation, 'assess')
  assert.equal(nextEquipmentAction({ ...waiting, can: {} }, false, false).operation, null)
  assert.equal(nextEquipmentAction({ ...waiting, active_task_id: 13 }, true, true).operation, 'complete')
})

test('instrument detail and edit belong to equipment and keep the generic catalogue independent', () => {
  const base = 'https://lims.test/vap-inventory/items'
  const instruments = base + '?inventory_type=equipment'
  const [area] = navigationAreas([{ href: base, label: 'Armazém' }, { href: instruments, label: 'Equipamentos' }])
  assert.equal(activeNavigationHref(area, '/vap-inventory/items/calibration/schedule?status=pending'), instruments)
  for (const suffix of ['82', '82/edit', 'create?inventory_type=equipment']) {
    assert.equal(activeNavigationHref(area, '/vap-inventory/items/' + suffix, 'equipment'), instruments)
  }
  assert.equal(activeNavigationHref(area, '/vap-inventory/items/82'), base)
})

test('the register uses the earliest active deadline and honours the selected queue', () => {
  const item = { equipment: { state: 'available', due_on: '2027-01-19', maintenance_due_on: '2027-01-07', metrology_review_on: '2027-01-12' }, next_calibration_date: '2027-01-22' }
  assert.equal(nextEquipmentDeadline(item).kind, 'Intervenção')
  assert.equal(nextEquipmentDeadline(item, 'calibration').kind, 'Revisão metrológica')
  assert.equal(nextEquipmentDeadline(item, 'verification').date, '2027-01-19')
  item.next_calibration_date = '2027-01-02'
  assert.equal(nextEquipmentDeadline(item).kind, 'Calibração')
  item.equipment.calibration_disposition = 'pending'
  assert.equal(nextEquipmentDeadline(item).kind, 'Intervenção')
  item.equipment.state = 'retired'
  assert.equal(nextEquipmentDeadline(item), null)
})

test('impact review starts on the lab day of the last good check or earlier calibration', () => {
  const item = { last_calibration_date: '2025-11-27T23:00:00.000000Z' }
  assert.equal(impactStart({}, item), '2025-11-28')
  assert.equal(impactStart({ verified_on: '2026-04-15' }, item), '2026-04-15')
  assert.equal(impactStart(null, { last_calibration_date: '2026-02-28' }), '2026-02-28')
  assert.equal(impactStart({}, {}), '')
})

test('editing inventory preserves the lab dates and omits dates controlled by a certificate', () => {
  const dates = { last_calibration_date: '2025-11-27T23:00:00.000000Z', next_calibration_date: '2026-11-28', metrology_review_due_at: '2026-03-31T23:00:00.000000Z' }
  assert.deepEqual(equipmentEditDates(dates), { last_calibration_date: '2025-11-28', next_calibration_date: '2026-11-28', metrology_review_due_at: '2026-04-01' })
  assert.deepEqual(equipmentEditDates(dates, true), { metrology_review_due_at: '2026-04-01' })
  assert.deepEqual(equipmentEditDates({}, true), { metrology_review_due_at: null })
})
