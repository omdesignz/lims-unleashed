import assert from 'node:assert/strict'
import { test } from 'node:test'
import { balanceAfter, consumptionPayload, lotChoice, lotProblem, preparationNumber, previousControlUse, reagentLabels } from '../../resources/js/Support/reagentPreparation.mjs'
import { navigationAreas, activeNavigationHref } from '../../resources/js/Support/navigationAreas.js'
import { usageFor } from '../../resources/js/Support/calibrationTrace.mjs'

const date = '2026-12-22'
const source = {
  id: 33, item: 'Material de referência', number: 'MR-2026', quantity: '5.1255', unit: 'un',
  warehouse: 'Central', received: date, expiry: '2026-12-23',
}

test('reagent quantities preserve exact four-place ledger balances and local decimal commas', () => {
  assert.deepEqual(balanceAfter('0,6255', '5.1255'), { quantity: '0,6255', remaining: '4,5' })
  assert.deepEqual(balanceAfter('0.0001', '0.0001'), { quantity: '0,0001', remaining: '0' })
  assert.deepEqual(balanceAfter('99999999999999,9998', '99999999999999.9999'), { quantity: '99999999999999,9998', remaining: '0,0001' })
  assert.deepEqual(balanceAfter(' 12,300 '), { quantity: '12,3' })
  for (const bad of ['', null, undefined, ' ', '0', '-1', '1e3', '0,00001', '100000000000000', '0.1001.1']) {
    assert.ok(balanceAfter(bad).error)
  }
  assert.ok(balanceAfter('1.0001', '1.0000').error)
  assert.ok(balanceAfter('1', null).error)
})

test('the lot picker includes warehouse and expiry, honours the selected date and prevents double counting', () => {
  const valid = lotChoice(source, date)
  assert.equal(valid.value, 33)
  assert.match(valid.label, /MR-2026 · Material de referência/)
  assert.match(valid.optionDetail, /Central · 5,1255 un · Val. 23\/12\/2026/)
  assert.equal(valid.disabled, false)
  assert.equal(lotChoice(null), null)
  assert.ok(lotProblem(null, date))
  assert.equal(lotProblem(source, source.expiry), '')
  assert.ok(lotChoice(source, '2026-12-20').disabled)
  assert.ok(lotChoice(source, '2026-12-24').disabled)
  assert.ok(lotChoice(source, date, [33]).disabled)
  const blocked = lotChoice({ ...source, blocked: 'Quarentena' }, date)
  assert.ok(blocked.disabled)
  assert.match(blocked.optionDetail, /Quarentena/)
})

test('the proposed label number is stable across retries and honours a supplied reference', () => {
  assert.equal(preparationNumber('', date, 'deca10ff-4444'), 'PR-20261222-DECA10FF')
  assert.equal(preparationNumber('  RV-012 ', date, 'abc'), 'RV-012')
  assert.equal(preparationNumber(' ', null, ''), '')
  assert.equal(preparationNumber(' ', date, ''), '')
})

test('print links accept a bounded whole number of reagent labels', () => {
  assert.deepEqual(reagentLabels(33, '2'), { ids: 33, format: 'reagent', copies: 2 })
  assert.equal(reagentLabels(33, 50).copies, 50)
  for (const count of [0, '01', '-1', 1.5, '2e1', '', 51, 101]) assert.equal(reagentLabels(33, count), null)
})

test('certificate history includes reagent preparations through the selected chain only', () => {
  const data = {
    children: [{ id: 99, roots: [3] }], lots: [], jobs: [], issued: [], equipment: [],
    reagents: [{ id: 1, reference_id: 3 }, { id: 2, reference_id: 99 }, { id: 3, reference_id: 4 }],
  }
  assert.deepEqual(usageFor(data, [], 3).reagents.map(row => row.id), [1, 2])
  assert.deepEqual(usageFor(data, [], 4).reagents.map(row => row.id), [3])
})

test('consumptions and preparation stay separately reachable in inventory navigation', () => {
  const reagent = 'https://lab.test/vap-inventory/reagents'
  const [inventory] = navigationAreas([{ label: 'Reagentes', href: reagent }, { label: 'Consumos', href: reagent + '/consumption' }])
  assert.equal(inventory.key, 'inventory')
  assert.deepEqual(inventory.sections[0].items.map(item => item.label), ['Reagentes', 'Consumos'])
  assert.equal(activeNavigationHref(inventory, '/vap-inventory/reagents/prepare'), reagent)
  assert.equal(activeNavigationHref(inventory, '/vap-inventory/reagents/consumption/30'), reagent + '/consumption')
})

test('consumption from stock distinguishes a signed control from other work without losing decimal precision', () => {
  const data = {
    reagent_id: 18, warehouse_id: 9, batch_id: 33, equipment_id: 17, usage_type: 'qc', date,
    quantity_used: ' 0,0255 ', used_by: 'Responsável', remarks: ' Conferência do registo ', project: 'P-18',
  }
  assert.deepEqual(consumptionPayload(data, 118, null), { ...data, quantity_used: '0.0255' })
  const linked = { ...data, usage_type: 'internal_qc' }
  assert.deepEqual(consumptionPayload(linked, 118, { revision: 'v1' }), {
    context_lab_id: 118, revision: 'v1', batch_id: 33, quantity: '0.0255', used_on: date,
    purpose: 'Conferência do registo', equipment_id: 17, open_control: true,
  })
  assert.equal(consumptionPayload({ ...linked, equipment_id: '' }, 118, { revision: 'v2' }).equipment_id, null)
  assert.equal(consumptionPayload({ ...data, quantity_used: '99999999999999,9999' }).quantity_used, '99999999999999.9999')
})

test('a same-day control reminder counts only non-reversed use from the selected physical lot', () => {
  const entry = { batch: 9, date, quantity: '0.0055' }
  const uses = [
    entry, { ...entry, quantity: '0.0001' }, { ...entry, reversed: true },
    { ...entry, batch: 5 }, { ...entry, date: '2026-12-21' },
  ]
  assert.match(previousControlUse(uses, '9', date, 'un'), /0,0056 un deste lote em 22\/12\/2026/)
  assert.equal(previousControlUse(uses, 10, date, 'un'), '')
  assert.equal(previousControlUse(uses, 9, '2026-12-23', 'un'), '')
  assert.equal(previousControlUse([{ ...entry, reversed: true }], 9, date, 'un'), '')
  assert.equal(previousControlUse(null, 9, date), '')
})
