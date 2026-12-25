import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import { byDepartment, controlState, materialCategories, planDraft, planState, sampleState, samplesNeeded } from '../../resources/js/Support/rawMaterialControl.mjs'
import { receiptHold } from '../../resources/js/Support/inventoryLots.mjs'
import { bySupplier, performanceNote, performanceSummary } from '../../resources/js/Support/supplierAssessments.mjs'

const read = path => readFileSync(new URL('../../resources/js/' + path, import.meta.url), 'utf8')
const options = {
  products: [{ id: 4, profiles: [{ id: 10, name: 'Coliformes', department: 'Microbiologia' }, { id: 11, name: 'Humidade', department: 'Físico-química' }] }],
  default: { customer_id: 2, warehouse_id: 3 },
}

test('a new plan starts active at the usual place, and an old one drops the profiles that left the matrix', () => {
  assert.deepEqual(planDraft(null, options), {
    active: true, product_id: null, customer_id: 2, warehouse_id: 3, profile_ids: [], material_category: 'raw_material', sampling_notes: '',
  })
  const saved = { active: false, product_id: 4, customer_id: 7, warehouse_id: 8, profile_ids: [10, 99], material_category: 'ingredient', sampling_notes: null }
  assert.deepEqual(planDraft(saved, options), { ...saved, profile_ids: [10], sampling_notes: '' })
  assert.equal(planDraft(null, options, { consumption_mode: 'reagent' }).material_category, 'reagent')
  assert.deepEqual(planDraft({ ...saved, product_id: 5 }, options).profile_ids, [])
  assert.equal(planDraft({ ...saved, product_id: 5 }, options).product_id, null)
})

test('the plan says how many samples each lot creates, one for each department', () => {
  assert.deepEqual(byDepartment(options.products[0].profiles).map(group => group.department), ['Físico-química', 'Microbiologia'])
  assert.deepEqual(byDepartment(), [])
  assert.match(samplesNeeded(0), /Escolha/)
  assert.match(samplesNeeded(1), /1 amostra\./)
  assert.match(samplesNeeded(2), /2 amostras/)
  assert.deepEqual([null, { active: false, complete: true }, { active: true, complete: false }, { active: true, complete: true }].map(plan => planState(plan).label),
    ['Sem controlo', 'Suspenso', 'Incompleto', 'Activo'])
})

test('a cancelled sample never looks approved, and a rejection stays visible after the cancellation', () => {
  assert.equal(sampleState({ status: 'CANCELADO', decision: 'released' }).label, 'Cancelada')
  assert.equal(sampleState({ status: 'CANCELADO', decision: 'rejected' }).tone, 'bad')
  assert.equal(sampleState({ status: 'POR_INICIAR', decision: 'pending' }).label, 'Por decidir')
  assert.equal(sampleState({ status: 'CONCLUIDO', decision: 'released' }).tone, 'ok')
  assert.equal(sampleState({ status: 'CONCLUIDO', decision: 'review_due' }).tone, 'bad')
})

test('one rejection decides the lot, whatever the other departments concluded', () => {
  assert.equal(controlState({ block: 'x', samples: [{ decision: 'released' }, { decision: 'rejected' }] }).label, 'Rejeitado')
  assert.equal(controlState({ block: 'x', samples: [] }).label, 'Pendente')
  assert.equal(controlState({ block: null, samples: [{ decision: 'released' }] }).label, 'Concluído')
})

test('the receipt announces the quarantine of a controlled material before it is confirmed', () => {
  const line = { item: { control_required: true, consumption_mode: 'stock' } }
  const today = '2026-12-25'
  assert.equal(receiptHold(line, {}, false, false, today), 'Controlo interno do lote pendente')
  assert.equal(receiptHold(line, { expiry_date: '2026-01-01' }, false, false, today), 'Validade ultrapassada')
  assert.equal(receiptHold({ item: { control_required: false, consumption_mode: 'stock' } }, {}, false, false, today), '')
  assert.match(receiptHold(line, { is_reference_material: true }, false, false, today), /certificado/)
})

test('a lot waiting for the laboratory cannot be released from the stock page', () => {
  const page = read('Pages/VAPInventory/Lot.vue')
  assert.match(page.match(/const mayRelease = .*/)[0], /!props\.control\?\.block/)
  assert.match(page, /if \(held\.value && props\.control\?\.block\) return props\.control\.block/)
  assert.match(page, /control: 'Controlo interno'/)
})

test('lots rejected by the laboratory show in the supplier record', () => {
  assert.equal(performanceSummary({ deliveries: 1, rejected_lots: 2 }), '1 linha recebida · 2 lotes rejeitados no controlo')
  assert.equal(performanceNote({ deliveries: 4, on_time_rate: 75, deviations: 0, rejected_lots: 1 }),
    '4 entregas no último ano, 75% a tempo, nenhuma com não conformidade. O controlo interno rejeitou 1 lote.')
  assert.equal(bySupplier([], [{ id: 1, name: 'A' }], '2026-12-25', { 1: { rejected_lots: 1 } })[0].alert, true)
})

test('the categories offered are the ones the server accepts', () => {
  const model = readFileSync(new URL('../../app/Models/RawMaterialPlan.php', import.meta.url), 'utf8')
  const accepted = [...model.match(/CATEGORIES = \[([\s\S]*?)\]/)[1].matchAll(/'(\w+)'/g)].map(match => match[1])
  assert.deepEqual(Object.keys(materialCategories).sort(), accepted.sort())
})
