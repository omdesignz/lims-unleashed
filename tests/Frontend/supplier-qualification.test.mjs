import assert from 'node:assert/strict'
import { test } from 'node:test'
import {
  bySupplier, evidenceAvailable, independent, isEditable, operationalLabel, performanceSummary, scopeNames, serviceScope, suggestedRecord, supplierScopes, totalScore, usage,
} from '../../resources/js/Support/supplierAssessments.mjs'

const date = '2026-10-04'
const decision = (id, fields = {}) => ({
  id, inventory_item_supplier_id: 1, assessment_date: date, phase: 'decided', status: 'approved', risk_level: 'low',
  next_review_at: '2027-01-02', is_active: true, total_score: 80, ...fields,
})
const directory = [{ id: 1, name: 'Calibra', qualification: { current: { id: 4 }, blocked: { calibration: 'Fora do âmbito.' } } }]
const active = decision(4)
const pending = decision(5, { phase: 'pending', is_active: false, total_score: 95 })

test('the register uses the laboratory decision, omits drafts from trends and selects the unfinished proposal', () => {
  const prior = decision(2, { total_score: 60 })
  const [entry] = bySupplier([pending, active, decision(3, { phase: 'cancelled', is_active: false }), prior], directory, date)
  assert.equal(entry.current, active)
  assert.equal(entry.work, pending)
  assert.deepEqual(entry.scores, [60, 80])
  assert.equal(suggestedRecord(entry), pending)
  assert.equal(operationalLabel(entry).label, 'Aprovado')
  assert.equal(supplierScopes.pending(entry), true)
  assert.equal(supplierScopes.due(entry), false)
  assert.equal(supplierScopes.alert(entry), false)
})

test('old measures are still discoverable after a new decision and an overdue one takes priority', () => {
  const action = decision(2, { action_state: 'verification', follow_up_due_at: '2026-10-03' })
  const [entry] = bySupplier([pending, active, action], directory, date, { 1: { overdue_lines: 1 } })
  assert.equal(entry.actionLate, true)
  assert.equal(suggestedRecord(entry), action)
  assert.equal(supplierScopes.actions(entry), true)
  assert.equal(supplierScopes.alert(entry), true)
  assert.equal(bySupplier([active, action], directory, '2026-10-03')[0].actionLate, false)
  assert.equal(suggestedRecord(bySupplier([active, { ...action, action_state: 'verified' }], directory, date)[0]), active)
})

test('the active list separates unqualified entries, archived profiles, suspensions and superseded records', () => {
  const rows = bySupplier([decision(1, { is_active: false }), decision(4, { inventory_item_supplier_id: 2, held_at: date }),
    decision(5, { inventory_item_supplier_id: 3, supplier: { name: 'Anterior', deleted_at: date } })],
  [{ ...directory[0], qualification: { current: null, reason: 'Aguarda aprovação.' } }, { id: 2, name: 'Suspenso' }], date)
  assert.equal(rows.filter(supplierScopes.all).length, 2)
  assert.equal(rows.filter(supplierScopes.archived).length, 1)
  assert.equal(rows.filter(supplierScopes.blocked).length, 2)
  assert.equal(rows.filter(supplierScopes.unassessed).length, 1)
  assert.equal(rows.find(row => row.id === 1).current, null)
  assert.equal(operationalLabel(rows.find(row => row.id === 2)).label, 'Suspenso')
  assert.equal(operationalLabel(rows.find(row => row.id === 3)).label, 'Arquivado')
})

test('the operational warning depends on the selected work and the server block always wins', () => {
  const card = { current: active, blocked: { supply: null, maintenance: null, calibration: 'Calibração fora do âmbito.' } }
  assert.equal(usage(card, 'supply').label, 'Aprovado')
  assert.equal(usage(card, serviceScope('MP_EQ')).blocked, false)
  assert.equal(usage(card, serviceScope('CAL_EXT')).tone, 'bad')
  assert.equal(usage(card, serviceScope('CAL_INT')).message, 'Calibração fora do âmbito.')
  assert.equal(usage({ ...card, reason: 'Qualificação suspensa.' }, 'supply').blocked, true)
  assert.equal(usage({ ...card, warning: 'Rever.' }, 'supply').tone, 'wait')
  assert.equal(usage(null), null)
  assert.equal(scopeNames(['supply', 'maintenance']), 'Artigos e materiais · Manutenção')
})

test('editing and independent verification are restricted to the appropriate person and step', () => {
  const can = { actor: 7, edit: true, otherReviewer: true }
  assert.equal(independent({ ...pending, assessed_by_user_id: 7 }, can), false)
  assert.equal(independent({ ...pending, assessed_by_user_id: 8 }, can), true)
  assert.equal(independent({ ...active, action_state: 'verification', followed_by_id: 7 }, can), false)
  assert.equal(independent({ ...pending, assessed_by_user_id: 7 }, { ...can, otherReviewer: false }), true)
  assert.equal(independent(active, { ...can, edit: false }), false)
  assert.equal(isEditable(pending, can), false)
  assert.equal(isEditable({ phase: 'draft', assessed_by_user_id: 7 }, { add: true, actor: 7 }), true)
  assert.equal(isEditable({ phase: 'returned', assessed_by_user_id: 8 }, { add: true, actor: 7 }), false)
})

test('missing data is separate from zero punctuality and cannot contribute a false score', () => {
  assert.equal(performanceSummary({}), 'Sem actividade nos últimos 12 meses')
  assert.equal(performanceSummary({ deliveries: 2, on_time_rate: 0, services: 1, cases: 1 }), '2 linhas recebidas · 0% no prazo · 1 serviço · 1 desvio')
  assert.equal(totalScore({ delivery_score: null, quality_score: 0, compliance_score: 5, responsiveness_score: 3 }), 80)
})

test('monitoring links use the permission of the source record', () => {
  for (const [area, metrics] of Object.entries({
    orders: ['deliveries', 'punctuality', 'overdue_lines'],
    services: ['services', 'failed_calibrations'],
    cases: ['reported', 'unresolved', 'deviations'],
  })) {
    for (const metric of metrics) {
      assert.equal(evidenceAvailable(metric, { [area]: true }), true)
      assert.equal(evidenceAvailable(metric, { orders: true, services: true, cases: true, [area]: false }), false)
      assert.equal(evidenceAvailable(metric, {}), false)
    }
  }
  assert.equal(evidenceAvailable('other', { orders: true, services: true, cases: true }), false)
})
