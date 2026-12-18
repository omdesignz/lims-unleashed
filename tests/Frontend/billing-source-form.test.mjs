import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { test } from 'node:test'
import { compileScript, compileTemplate, parse } from '@vue/compiler-sfc'
import { computed, reactive, ref } from 'vue'

const source = readFileSync(new URL('../../resources/js/Components/certificates/TradeCertificateForm.vue', import.meta.url), 'utf8')
const initialize = new Function('source', 'isImport', 'existingItems', 'option', 'emptyItem', 'useForm', `${source.match(/const form = useForm\([\s\S]*?\);/)[0]}\nreturn form`)

for (const kind of ['import', 'export']) {
  test(`${kind} certificate payload excludes billing fields for new and issued records`, () => {
    for (const record of [{}, { id: 1, invoice_id: 2, invoiced: true, obs: 'Keep this' }]) {
      const form = initialize(record, { value: kind === 'import' }, [], () => null, () => ({ qty: 1 }), data => data)
      assert.equal(Object.hasOwn(form, 'invoice_id'), false)
      assert.equal(Object.hasOwn(form, 'invoiced'), false)
      assert.equal(Object.hasOwn(form, 'cert_no'), false)
      assert.equal(form.obs, record.obs || '')
      assert.equal(form.items.length, 1)
    }
  })
}

test('trade certificate rows identify the product, its errors and every editable value without a scrolling table', () => {
  const products = source.slice(source.indexOf('<fieldset v-for'), source.indexOf('id="certificate-add-product"'))
  assert.match(products, /:key="lineKeys\[index\]"/)
  assert.doesNotMatch(source, /<DataTable|fetchRecords|queryUrl\(/)
  assert.match(products, /<legend class="sr-only">Produto/)
  for (const field of ['product_id','qty','origin','validity','lot','bl_no']) {
    assert.ok(products.includes('items.${index}.' + field))
    assert.ok(products.includes('item.' + field + '"'))
  }
  for (const label of ['Quantidade','Origem','Validade','Lote','Conhecimento de embarque (BL)']) {
    assert.ok(products.includes('label="' + label + '"'))
  }
  assert.match(source, /:disabled="form\.items\.length >= 100"/)
  assert.match(source, /form\.items\.filter\(item => item\.product_id\?\.value\)\.length/)
  assert.match(source, /:for="`certificate-product-\${lineKeys\[index\]}`"/)
  assert.match(source, /:id="`certificate-product-\${lineKeys\[index\]}`"/)
})

test('the existing percentage on merchandise rounds half-cents consistently for the preview', () => {
  const setup = source.slice(source.indexOf('if (isImport.value) {\n  watch'), source.indexOf('const loadImporters'))
  const form = {}
  let update
  new Function('isImport', 'form', 'watch', setup)({ value: true }, form, (_, callback) => { update = callback })
  for (const [base, percentage, expected] of [[0.25, 14, '0.04'], [2.01, 50, '1.01'], ['0.50', '1.00', '0.01'], [10, 14, '1.40'], [99999999.99, 100, '99999999.99'], ['', 10, '0.00']]) {
    update([base, percentage])
    assert.equal(form.vat_cost, expected)
  }
})

test('certificate billing state is read-only and the actual Vue component compiles', () => {
  const { descriptor } = parse(source)
  const script = compileScript(descriptor, { id: 'billing-source-form' })
  const template = compileTemplate({ id: 'billing-source-form', source: descriptor.template.content, compilerOptions: { bindingMetadata: script.bindings } })
  assert.deepEqual(template.errors, [])
  assert.match(source, /Estado de facturação/)
  assert.match(source, /Factura associada #\$\{source.invoice_id\}/)
  assert.match(source, /Ainda não facturado/)
  assert.match(source, /vínculo histórico indisponível/)
  assert.match(source, /vínculo financeiro existente é preservado/)
  assert.doesNotMatch(source, /form\.(invoice_id|invoiced)|loadInvoices|CheckboxInput|form\.transform/)
  assert.match(source, /v-model="form.obs"/)
  assert.match(source, /<FinancialObservationForm v-if="observationsOnly"/)
  assert.match(source, /<form v-else/)
})

for (const kind of ['import', 'export']) {
  test(`${kind} certificate submission preserves input, blocks duplicates and never dispatches billed edits`, () => {
    const handler = source.match(/function submit\(\) \{[\s\S]*?\n\}/)[0]
    const initializeSubmit = new Function('form', 'observationsOnly', 'isEditing', 'config', 'source', 'route', `${handler}\nreturn submit`)
    const calls = []
    const form = { processing: false, obs: 'Draft', errors: {}, defaults() {}, reset() {},
      post(url, options) { this.processing = true; calls.push({ url, options }) },
      put(url, options) { this.processing = true; calls.push({ url, options }) },
      setError(field, message) { this.errors[field] = message },
    }
    const locked = { value: false }
    const submit = initializeSubmit(form, locked, { value: false }, { value: { routePrefix: `${kind}certificates` } }, {}, name => name)
    submit()
    submit()
    assert.equal(calls.length, 1)
    assert.equal(calls[0].options.preserveState, true)
    calls[0].options.onNetworkError()
    assert.equal(form.obs, 'Draft')
    assert.match(form.errors.request, /preservados/)
    calls[0].options.onHttpException()
    assert.match(form.errors.request, /Não foi possível guardar/)
    form.processing = false
    locked.value = true
    submit()
    assert.equal(calls.length, 1)
    locked.value = false
    form.post = () => { throw new Error('Dispatch failure') }
    submit()
    assert.match(form.errors.request, /iniciar o pedido/)
    assert.equal(form.obs, 'Draft')
  })
}

test('certificate detail offers only permitted, non-duplicate invoice actions', () => {
  const detail = readFileSync(new URL('../../resources/js/Components/certificates/TradeCertificateDetail.vue', import.meta.url), 'utf8')
  const bindings = detail.match(/const isBilled = computed\([\s\S]*?(?=const status =)/)[0]
  const handler = detail.match(/function openInvoice\(\) \{[\s\S]*?\n\}/)[0]
  const initializeDetail = new Function('certificate', 'config', 'hasPermission', 'computed', 'router', 'route', `${bindings}\n${handler}\nreturn { isBilled, canOpenInvoice, canIssueInvoice, openInvoice }`)
  const cases = [
    [{}, [], false, false],
    [{}, ['add_invoices', 'view_import_certificates'], false, true],
    [{ invoice_id: 7, invoiced: false }, ['add_invoices', 'view_import_certificates'], false, false],
    [{ invoice_id: 7 }, ['view_invoices'], true, false],
    [{ invoiced: true }, ['add_invoices', 'view_import_certificates'], false, false],
    [{ deleted: true }, ['add_invoices', 'view_import_certificates'], false, false],
  ]
  for (const [record, permissions, canOpen, canIssue] of cases) {
    const calls = []
    const state = initializeDetail({ value: { id: 1, ...record } }, { value: { permissionKey: 'import_certificates', routePrefix: 'importcertificates' } }, permission => permissions.includes(permission), computed, { get: (...args) => calls.push(args) }, name => name)
    assert.equal(state.canOpenInvoice.value, canOpen)
    assert.equal(state.canIssueInvoice.value, canIssue)
    state.openInvoice()
    assert.equal(calls.length, canOpen || canIssue ? 1 : 0)
    if (calls.length) assert.equal(calls[0][0], canOpen ? 'invoices.show' : 'importcertificates.getIssueInvoiceModal')
  }
  const { descriptor } = parse(detail)
  const script = compileScript(descriptor, { id: 'billing-source-detail' })
  const template = compileTemplate({ id: 'billing-source-detail', source: descriptor.template.content, compilerOptions: { bindingMetadata: script.bindings } })
  assert.deepEqual(template.errors, [])
  assert.match(detail, /v-if="canOpenInvoice \|\| canIssueInvoice"/)
})

test('quote line correction sends an explicit CL selection, preserves untouched identity and does not submit the parent form', () => {
  const quote = readFileSync(new URL('../../resources/js/Pages/Quotes/Edit.vue', import.meta.url), 'utf8')
  const editor = readFileSync(new URL('../../resources/js/Components/documents/CommercialDocumentForm.vue', import.meta.url), 'utf8')
  const handler = editor.slice(editor.indexOf('function correctLine('), editor.indexOf('function submit()'))
  const calls = []
  const busy = ref(false)
  const sameSite = ref(true)
  const stale = ref(false)
  const saved = ref({ revision: 'first' })
  const corrected = ref(null)
  const correction = {
    errors: {},
    clearErrors() { this.errors = {} },
    setError(key, value) { this.errors[key] = value },
    transform(serialize) { this.data = serialize(); return this },
    put(url, options) { busy.value = true; calls.push({ url, data: this.data, options }) },
  }
  const form = { defaults(key, data) { this[key] = data } }
  const submit = new Function('form', 'saved', 'correctedLine', 'correction', 'busy', 'sameSite', 'stale', 'newLine', 'saveCommercialForm', 'route', `${handler};return correctLine`)(
    form, saved, corrected, correction, busy, sameSite, stale, x => x, pricing.saveCommercialForm, (name, params) => name + '/' + params.item)
  const line = { id: 4, obs: 'Latest observation', unit_id: null, qty: 11, itemable_type: 'collectionproduct', itemable_id: { value: 2, label: 'Existing CL' } }
  submit({ ...line, id: null })
  sameSite.value = false
  submit(line)
  sameSite.value = true
  stale.value = true
  submit(line)
  assert.equal(calls.length, 0)
  stale.value = false
  submit(line)
  assert.equal(calls[0].url, 'quoteitems.update/4')
  assert.deepEqual(calls[0].data, { revision: 'first', obs: 'Latest observation', unit_id: null })
  assert.equal(calls[0].options.preserveState, true)
  submit(line)
  assert.equal(calls.length, 1)
  assert.equal(corrected.value, 4)
  busy.value = false
  line.itemable_id = { value: 2, label: 'Selected CL', lab_code_id: 800 }
  submit(line)
  assert.equal(calls[1].data.lab_code_id, 800)
  assert.equal(Object.hasOwn(calls[1].data, 'itemable_type'), false)
  calls[1].options.onSuccess({ props: { record: { revision: 'second', items: [{ id: 4, qty: 1, obs: 'Latest observation', itemable_id: { value: 2, label: 'Canonical CL' }, itemable_type: 'collectionproduct' }] } } })
  assert.deepEqual(line.itemable_id, { value: 2, label: 'Canonical CL' })
  assert.equal(line.itemable_type, 'collectionproduct')
  assert.equal(line.obs, 'Latest observation')
  assert.equal(line.qty, 11)
  assert.equal(form.items[0].qty, 1)
  assert.equal(Object.hasOwn(line.itemable_id, 'lab_code_id'), false)
  assert.equal(calls[1].options.onNetworkError(), false)
  assert.match(correction.errors.request, /Ligação interrompida/)
  busy.value = false
  line.itemable_id = null
  submit(line)
  assert.equal(calls[2].data.lab_code_id, null)
  assert.equal(calls[2].data.revision, 'second')
  busy.value = false
  correction.put = () => { throw new Error('Dispatch failed') }
  submit(line)
  assert.equal(busy.value, false)
  assert.match(correction.errors.request, /iniciar o pedido/)
  assert.match(editor, /value: code.collection_id, label: code.code, lab_code_id: code.id/)
  assert.match(editor, /const loadLineCodes[\s\S]*?warehouse_id: form.warehouse_id\?\.value/)
  assert.match(editor, /<button type="button"[^>]*:disabled="busy \|\| stale \|\| !sameSite"[^>]*@click="correctLine\(line\)"/)
  assert.match(editor, /correctedLine === line.id && correction.hasErrors/)
  assert.match(quote, /<CommercialDocumentForm/)
  const { descriptor } = parse(quote)
  assert.match(quote, /<FinancialObservationForm v-if="record.invoice_id \|\| record.converted_to_invoice" kind="quote"/)
  assert.match(editor, /useCustomerSiteOptions\(form\)/)
  assert.match(readFileSync(new URL('../../resources/js/Composables/useCustomerSiteOptions.js', import.meta.url), 'utf8'), /party = 'customer_id'[\s\S]*form\[party\]\?\.value/)
  const script = compileScript(descriptor, { id: 'quote-line-correction' })
  const template = compileTemplate({ id: 'quote-line-correction', source: descriptor.template.content, compilerOptions: { bindingMetadata: script.bindings } })
  assert.deepEqual(template.errors, [])
})

const billing = readFileSync(new URL('../../resources/js/Pages/Invoices/IssueFromSource.vue', import.meta.url), 'utf8')
const pricing = await import('../../resources/js/Composables/useCommercialAuthoring.js')
const initializeBilling = new Function(
  'props', 'computed', 'ref', 'useForm', 'prepareQuoteLine', 'selectQuoteCatalog', 'quoteLinePreview', 'quotePayload', 'quoteTotals',
  billing.slice(billing.indexOf('const { source }'), billing.indexOf('</script>')) + '\nreturn { form, total, canIssue, submit, blocked }'
)
function invoiceDialog(source) {
  const posts = []
  const useForm = data => reactive({
    ...data, processing: false,
    transform(callback) { this.payload = callback(this); return this },
    post(url, options) { this.processing = true; posts.push({ url, payload: this.payload, options }) },
  })
  const props = { source: { id: 12, customer: 'Cliente', customer_id: 4, warehouse_id: 9, ...source }, categories: [{id: 1}], services: [{value: 20}], url: '/issue' }
  return { posts, ...initializeBilling(props, computed, ref, useForm, pricing.prepareQuoteLine, pricing.selectQuoteCatalog, pricing.quoteLinePreview, pricing.quotePayload, pricing.quoteTotals) }
}

test('the shared invoice dialog compiles and posts only the chosen proforma and category once', () => {
  const { descriptor } = parse(billing)
  const script = compileScript(descriptor, { id: 'issue-invoice' })
  const template = compileTemplate({ id: 'issue-invoice', source: descriptor.template.content, compilerOptions: { bindingMetadata: script.bindings } })
  assert.deepEqual(template.errors, [])
  const { form, submit, total, posts } = invoiceDialog({ quote: true, total: '12.75' })
  assert.equal(total.value, '12.75')
  submit()
  assert.equal(posts.length, 0)
  form.type_id = 3
  submit()
  submit()
  assert.equal(posts.length, 1)
  assert.deepEqual(posts[0].payload, { type_id: 3, quote_id: 12 })
  assert.equal(posts[0].options.preserveScroll, true)
})

test('certificate issuance shows the checked price and serializes service inputs without client totals', () => {
  const { form, total, submit, posts } = invoiceDialog({ quote: false })
  form.type_id = 4
  submit()
  assert.equal(posts.length, 0)
  const line = form.items[0]
  Object.assign(line, { qty: '1.50', discount_value: '10.00', item_id: { value: 20, label: 'Serviço', catalog_type: 'paid_service', price: '25.00', charge_tax: true, tax_percentage: '14.00' } })
  pricing.selectQuoteCatalog(line)
  assert.equal(total.value, 38.48)
  line.discount_value = '101'
  assert.equal(total.value, null)
  submit()
  assert.equal(posts.length, 0)
  line.discount_value = '10.00'
  submit()
  assert.equal(posts[0].payload.items[0].catalog_type, 'paid_service')
  assert.equal(posts[0].payload.items[0].item_id, 20)
  assert.equal(posts[0].payload.certificate_id, 12)
  assert.equal(posts[0].payload.customer_id, 4)
  assert.equal(posts[0].payload.warehouse_id, 9)
  assert.equal(Object.hasOwn(posts[0].payload, 'total'), false)
  assert.equal(Object.hasOwn(posts[0].payload.items[0], 'key'), false)
  for (const state of [{ issued: true }, { customer_id: null }, { warehouse_id: null }]) {
    const dialog = invoiceDialog(state)
    assert.ok(dialog.blocked.value)
    dialog.submit()
    assert.equal(dialog.posts.length, 0)
  }
})
