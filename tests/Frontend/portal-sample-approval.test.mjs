import { readFileSync } from 'node:fs'
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { analysisChoices, analysisIssue, analysisTitle, readSamples, sampleWindow, receiptSelection, intakeSummary, requestCompletion, matchSampleReceipts } from '../../resources/js/Support/analysisRequest.mjs'
import { detailsForService, requestDetailLines } from '../../resources/js/Support/requestDetails.mjs'

const catalogue = {
  products: [{ id: 8, name: 'Água', matrix_id: 3 }],
  matrixes: [{ id: 3, description: 'Águas', profile_ids: [4, 6] }],
  profiles: [{ id: 4, name: 'Aspecto' }, { id: 5, name: 'Outro produto' }, { id: 6, name: 'Física' }],
  profileDetails: {
    4: { department_id: 7, parameters: [{ id: 1, name: 'Cor' }] },
    6: { department_id: 7, parameters: [{ id: 1, name: 'Cor' }, { id: 2, name: 'Turbidez' }] },
  },
}
const details = { product_id: 8, requested_profiles: [4, 6], samples: [], packaging_id: null }
const form = { email: 'cliente@example.test', contact: '900000000', details }

test('a configured product narrows the available profiles and counts each active parameter once', () => {
  const choices = analysisChoices(details, catalogue)
  assert.deepEqual(choices.available.map(item => item.id), [4, 6])
  assert.deepEqual(choices.parameters.map(item => item.id), [1, 2])
  assert.equal(choices.overlap, 1)
  assert.equal(analysisIssue(form, choices, []), null)
})

test('incompatible, archived, mixed-department or empty selections cannot pass customer review', () => {
  const check = (changes, source = catalogue) => {
    const draft = { ...details, ...changes }
    return analysisIssue({ ...form, details: draft }, analysisChoices(draft, source), [])?.[0]
  }
  assert.equal(check({ requested_profiles: [] }), 'details.requested_profiles')
  assert.equal(check({ requested_profiles: [5, 6] }), 'details.requested_profiles')
  assert.equal(check({ product_id: 90 }), 'details.product_id')
  assert.equal(check({ packaging_id: 99 }), 'details.packaging_id')
  const mixed = structuredClone(catalogue)
  mixed.profileDetails[4].department_id = 11
  assert.equal(check({}, mixed), 'details.requested_profiles')
  assert.equal(check({ samples: [{ lot: '0' }, { notes: 'Pendente' }] }), 'details.samples.1.sample_name')
})

test('batch details omit the single sample identity and keep common packaging and notes', () => {
  const draft = { ...details, sample_name: 'Old', lot: 'Previous', quantity: '3 L', packaging: 'Vidro', notes: 'Entrega', samples: [{ lot: 'Novo' }] }
  const clean = detailsForService('analysis_request', draft)
  assert.deepEqual(clean.samples, [{ lot: 'Novo' }])
  for (const key of ['lot', 'quantity', 'sample_name']) assert.equal(key in clean, false)
  assert.equal(clean.notes, 'Entrega')
  assert.equal(clean.packaging, 'Vidro')
  assert.equal(draft.sample_name, 'Old')
})

test('sample import handles BOM, multiline quoted fields, regional separators and zero lots', () => {
  assert.deepEqual(readSamples('\uFEFFsample_name;lot;quantity;notes\r\n"Loja; A";0;1,5 L;"A ""zona""\r\nB"\r\n'), [
    { sample_name: 'Loja; A', lot: '0', quantity: '1,5 L', notes: 'A "zona"\nB' },
  ])
  assert.equal(readSamples('lot\tquantity\nQ-2\t3 L')[0].quantity, '3 L')
  assert.equal(readSamples('sample_name,product_name,matrix,lot,packaging,quantity,notes\nA,B,C,D,E,F,G')[0].matrix, 'C')
})

test('invalid CSV does not silently drop fields, override indexes or create partial samples', () => {
  for (const csv of ['lot,lot\n1,2', 'sample_name,batch_index\nA,7', 'lot,notes\n1,"unclosed', 'lot,notes\n,only note',
    'sample_name,lot\nA', 'sample_name,notes\n', 'sample_name,__proto__\nA,test']) {
    assert.throws(() => readSamples(csv))
  }
})

test('a reusable selection always matches the current product matrix and available profiles', () => {
  assert.equal(analysisChoices(details, catalogue).reusable, true)
  const mismatched = { ...details, matrix_id: 27 }
  const choices = analysisChoices(mismatched, catalogue)
  assert.equal(choices.reusable, false)
  assert.equal(choices.matrixChanged, true)
  assert.equal(analysisIssue({ ...form, details: mismatched }, choices, [])[0], 'details.matrix_id')
  assert.equal(analysisChoices({ ...details, requested_profiles: [22] }, catalogue).reusable, false)
})

test('analysis titles reflect the actual delivery and preserve explicit customer subjects', () => {
  const product = { product_name: 'Água mineral' }
  assert.equal(analysisTitle(product, 'Solicitar análise', 'Solicitar análise'), 'Análises · Água mineral')
  assert.equal(analysisTitle(product, 'Verificar a entrega'), 'Verificar a entrega')
  assert.equal(analysisTitle({ samples: [{ sample_name: 'Posto Sul' }] }), 'Análises · Posto Sul')
  assert.equal(analysisTitle({ product_name: 'a'.repeat(255) }).length, 255)
})

test('a conflicting product in a CSV is identified at review and can be fixed in place', () => {
  const draft = { ...details, samples: [{ lot: 'A', product_name: 'Água' }, { lot: 'B', product_name: 'Outra' }] }
  const issue = () => analysisIssue({ ...form, details: draft }, analysisChoices(draft, catalogue), [])
  assert.equal(issue()[0], 'details.samples.1.product_name')
  draft.samples[1].product_name = '  ÁGUA  '
  assert.equal(issue(), null)
})

test('large sample imports keep editable original rows, stable indexes and a valid page after removal', () => {
  const rows = Array.from({ length: 41 }, (_, index) => ({ lot: 'L' + index }))
  const page = sampleWindow(rows, 3)
  assert.equal(page.current, 3)
  assert.equal(page.pages, 5)
  assert.equal(page.first, 21)
  assert.equal(page.last, 30)
  assert.equal(page.rows[0].index, 20)
  page.rows[0].sample.lot = 'Corrected'
  assert.equal(rows[20].lot, 'Corrected')
  rows.pop()
  assert.equal(sampleWindow(rows, 5).current, 4)
  assert.equal(sampleWindow([], 6).current, 1)
})

test('receipt search preserves original indexes, skips received rows and limits a combined delivery to 50', () => {
  const samples = Array.from({ length: 60 }, (_, index) => ({ sample_name: 'Estação Norte', lot: 'LV-' + (100 + index), received: index === 23 }))
  const batch = sampleWindow(samples, 4, 10, '  estacao  LV-12 ')
  assert.equal(batch.current, 1)
  assert.equal(batch.rows[0].index, 20)
  assert.equal(batch.matches.length, 10)
  const first = receiptSelection(batch.matches, [21])
  assert.deepEqual(first, { indexes: [20, 22, 24, 25, 26, 27, 28, 29], limited: false })
  const rest = receiptSelection(sampleWindow(samples, 1).matches, first.indexes)
  assert.equal(rest.limited, true)
  assert.equal(rest.indexes.length, 42)
  assert.equal(rest.indexes.includes(23), false)
  assert.equal(new Set([...first.indexes, ...rest.indexes]).size, 50)
  assert.equal(sampleWindow(samples, 1, 10, 'absent').rows.length, 0)
  assert.equal(intakeSummary({ received: 1, total: 1 }), 'Amostra recebida')
  assert.equal(intakeSummary({ received: 1, total: 3 }), '1 de 3 amostras recebidas')
})

test('mobile approval puts the confirmation in the page and keeps receipt controls available', () => {
  const page = readFileSync(new URL('../../resources/js/Pages/VAPSamples/Review.vue', import.meta.url), 'utf8')
  assert.match(page, /page\.flash\?\.intake\?\.id === props\.ticket\.id/)
  assert.match(page, /v-if="notice" role="status"/)
  const fields = readFileSync(new URL('../../resources/js/Components/customer-requests/ReceiptFields.vue', import.meta.url), 'utf8')
  assert.ok(page.indexOf('notice.title') < page.indexOf('<ReceiptFields'))
  assert.match(fields, /id="receipt-condition"/)
  assert.match(page, /watch\(\(\) => receipt.rows, .*receipt.received = false/)
})

test('analysis requests stay open for delivery and partial closure identifies the confirmed count', () => {
  assert.equal(requestCompletion({ can_complete: false, received: 0, total: 3 }), null)
  for (const intake of [null, { can_complete: true, received: 3, total: 3 }]) {
    const action = requestCompletion(intake)
    assert.equal(action.action, 'Concluir pedido')
    assert.equal(action.count, null)
  }
  const action = requestCompletion({ can_complete: true, received: 2, total: 53 })
  assert.equal(action.action, 'Encerrar entrega parcial')
  assert.match(action.description, /2 de 53 amostras recebidas/)
  assert.equal(action.count, 2)
})

test('batch delivery tracking preserves source indexes across filters and resolves by receipt code', () => {
  const submitted = Array.from({ length: 53 }, () => ({ sample_name: 'Água', lot: 'L-1' }))
  const receipts = [{ batch_index: 52, code: 'SMP-053' }, { batch_index: '44', code: 'SMP-045' }]
  const intake = { received: 2, total: 53 }
  const rows = matchSampleReceipts(submitted, receipts, intake)
  assert.equal(submitted[44].receipt, undefined)
  const header = { product_name: 'Água', matrix: 'Bebidas' }
  assert.deepEqual(requestDetailLines({ ...rows[44], ...header }, header), ['Amostra: Água', 'Lote: L-1'])
  assert.deepEqual(requestDetailLines({ product_name: 'Outra', matrix: 'Líquidos' }, header), ['Produto: Outra', 'Matriz: Líquidos'])
  assert.equal(rows[44].receipt.code, 'SMP-045')
  assert.equal(rows[52].receipt.code, 'SMP-053')
  assert.equal(rows[51].received, false)
  const pending = sampleWindow(rows, 1, 10, 'Agua', 'pending')
  assert.equal(pending.matches.length, 51)
  assert.ok(pending.matches.every(item => ![44, 52].includes(item.index)))
  const received = sampleWindow(rows, 1, 10, 'L-1', 'received')
  assert.deepEqual(received.rows.map(item => item.index), [44, 52])
  assert.equal(sampleWindow(rows, 1, 10, 'agua smp-045').rows[0].index, 44)
  assert.equal(sampleWindow(rows, 1, 10, 'smp-045', 'pending').matches.length, 0)
  assert.deepEqual(receiptSelection(received.matches, []), { indexes: [], limited: false })
  assert.equal(matchSampleReceipts(submitted, [], intake), null)
  for (const batch_index of [null, undefined, '', '  ', false, true, '02', 52, 53, -1, 3.2, 'missing']) {
    assert.equal(matchSampleReceipts(submitted, [receipts[0], { batch_index }], intake), null)
  }
})
