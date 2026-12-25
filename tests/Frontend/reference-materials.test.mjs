import assert from 'node:assert/strict'
import { test } from 'node:test'
import { certificateDecision, certificateDraft, matchingLot, materialLimit, materialProperty, materialStage } from '../../resources/js/Support/referenceMaterials.mjs'
import { receiptHold, sources } from '../../resources/js/Support/inventoryLots.mjs'
import { consumptionPayload, lotChoice, lotProblem } from '../../resources/js/Support/reagentPreparation.mjs'
import { usageFor } from '../../resources/js/Support/calibrationTrace.mjs'
import { navigationAreas, activeNavigationHref } from '../../resources/js/Support/navigationAreas.js'

const today = '2026-12-22'
const lot = { id: 8, batch_number: 'MR-402', qty_remaining: '2.4050', release_state: 'held', effective_expiry: '2027-01-03' }
const certificate = { decision: 'approved', number: 'C-244', version: 3, producer: 'Centro de referência' }

test('receipt previews quarantine even if quantity is available and the catalogue already has an expiry', () => {
  const item = { consumption_mode: 'reference', reagent_expiry_date: '2027-09-10' }
  assert.match(receiptHold({ item }, { is_reference_material: false }, false, false, today), /certificado/)
  assert.match(receiptHold({}, { is_reference_material: true }, false, false, today), /certificado/)
  assert.equal(receiptHold({}, {}, false, false, today), '')
})

test('expiry and stock restrictions take precedence over a successful verification', () => {
  const released = { ...lot, certificate, release_state: 'released' }
  assert.equal(materialStage(lot, today).label, 'Sem documento')
  assert.equal(materialStage({ ...lot, certificate }, today).label, 'Quarentena')
  assert.equal(materialStage({ ...released, issue_block: 'Retido' }, today).label, 'Indisponível')
  assert.equal(materialStage(released, today).label, 'Vence em 12 dias')
  assert.equal(materialStage(released, '2027-01-03').label, 'Vence hoje')
  assert.equal(materialStage(released, '2027-01-04').tone, 'bad')
  const expiredDocument = { ...lot, monitor_expiry: '2026-12-10', certificate: { decision: 'pending' } }
  assert.equal(materialStage(expiredDocument, today).label, 'Documento vencido')
  assert.equal(materialStage(expiredDocument, '2027-01-04').label, 'Vencido')
  assert.equal(materialStage({ ...released, qty_remaining: '0.0000' }, today).label, 'Sem saldo')
  assert.equal(materialStage({ ...lot, certificate: { decision: 'returned' } }, today).label, 'A corrigir')
  assert.equal(materialStage({ ...lot, certificate: { decision: 'withdrawn' } }, today).label, 'Certificado retirado')
  assert.equal(materialLimit(lot, '2027-03-19'), lot.effective_expiry)
  assert.equal(materialLimit(lot, today), today)
  assert.equal(materialLimit({}, null), null)
  assert.equal(matchingLot(lot, 'mr-402 '), true)
  assert.equal(matchingLot(lot, 'MR-402A'), false)
})

test('returned records carry precise values without copying decisions, evidence files or standard links', () => {
  const property = { name: 'Distância', value: '-1.00030', unit: 'mm', uncertainty: '0.0040', coverage: 'k = 2' }
  const old = { ...certificate, properties: [property], reference_ids: [7], files: [{ id: 8 }], decision: 'returned' }
  const draft = certificateDraft(old, 23, 'new')
  assert.deepEqual(draft.properties[0], { ...property, value: '-1,00030', uncertainty: '0,0040' })
  assert.equal(draft.number, old.number)
  assert.equal(draft.revision, 'new')
  assert.equal(draft.context_lab_id, 23)
  assert.equal(draft.decision, undefined)
  assert.equal(draft.attachment, null)
  assert.deepEqual(draft.reference_ids, [])
  const replacement = certificateDraft({ ...old, decision: 'withdrawn' }, 23, 'next')
  assert.equal(replacement.number, '')
  assert.deepEqual(replacement.properties, [materialProperty()])
  assert.equal(replacement.producer, old.producer)
})

test('returning or withdrawing never sends a stale decision to release inventory', () => {
  const form = { revision: 'v1', context_lab_id: 3, decision: 'approved', review_note: 'Verificado' }
  const checked = { ...form, identity: true, document: true, release: true }
  const checks = { identity: 'Lote', document: 'Documento' }
  assert.deepEqual(certificateDecision(checked, checks), checked)
  for (const decision of ['returned', 'withdrawn']) {
    assert.deepEqual(certificateDecision({ ...checked, decision }, checks), { ...form, decision })
  }
})

test('the inventory and QC pickers both reject use before release and show the applicable certificate', () => {
  const day = '2026-12-21'
  const source = { ...lot, release_state: 'released', certificate, released: today, material_released_on: today, quantity: '2.4050', unit: 'un' }
  assert.match(lotProblem(source, day), /libertado/)
  assert.match(lotChoice(source, today).optionDetail, /C-244 · v3/)
  assert.match(sources({ batches: [source] }, day, today)[0].blocked, /Libertado/)
  assert.equal(sources({ batches: [source] }, today, today)[0].blocked, '')
})

test('the calibration chain selects the right material versions and navigation opens its own inventory register', () => {
  const data = {
    children: [{ id: 91, roots: [3] }], lots: [], jobs: [], issued: [], equipment: [],
    materials: [{ id: 14, reference_id: 3 }, { id: 15, reference_id: 91 }, { id: 16, reference_id: 6 }],
  }
  assert.deepEqual(usageFor(data, [], 3).materials.map(row => row.id), [14, 15])
  const href = 'https://lab.test/vap-inventory/reference-materials'
  const [inventory] = navigationAreas([{ label: 'Materiais de referência', href }])
  assert.equal(inventory.key, 'inventory')
  assert.equal(activeNavigationHref(inventory, '/vap-inventory/reference-materials'), href)
})

test('stock and internal QC both submit the certificate the operator saw', () => {
  for (const usage_type of ['testing', 'internal_qc']) {
    const data = { usage_type, batch_id: 48, quantity_used: '0,355', remarks: 'Conferência' }
    const version = consumptionPayload(data, 7, { revision: 'r1' }, { ...certificate, id: 113 })
    assert.equal(version.material_certificate_id, 113)
    assert.equal(version.batch_id, 48)
    assert.equal(consumptionPayload(data, 7, null).material_certificate_id, undefined)
  }
})
