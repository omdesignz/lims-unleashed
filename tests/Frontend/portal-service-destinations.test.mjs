import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import { compileScript, compileTemplate, parse } from '@vue/compiler-sfc'
import { detailsForService, requestDetailLines } from '../../resources/js/Support/requestDetails.mjs'

const filename = 'resources/js/Pages/ClientPortal/Requests/Index.vue'
const source = readFileSync(filename, 'utf8')
const initial = source.slice(source.indexOf('function initialFormData('), source.indexOf('const form = useForm'))
const selection = source.slice(source.indexOf('function destinationLab()'), source.indexOf('async function loadOrigins('))

function bindings(form, props = {}) {
  const review = { value: false }
  const confirmed = { value: false }
  const origin = { value: props.prefill?.about ?? null }
  return new Function('form', 'computed', 'props', 'origin', 'reviewDestination', 'recipientConfirmed',
    selection + '; return { selectedDestination, chooseOrigin, origin, reviewDestination, recipientConfirmed }')(
    form, value => value, { invitations: [], ...props }, origin, review, confirmed,
  )
}

function defaults(labs, invitations) {
  return new Function('props', 'buildDefaultDetails', `${initial}; return initialFormData();`)({
    established_laboratories: labs, invitations, warehouse: {}, prefill: {}, service_catalog: [],
  }, () => ({}))
}

test('portal request form compiles with established and invited destinations', () => {
  const { descriptor, errors } = parse(source, { filename })
  assert.deepEqual(errors, [])
  compileScript(descriptor, { id: filename })
  assert.deepEqual(compileTemplate({ source: descriptor.template.content, filename, id: filename }).errors, [])
})

test('existing account chooses its lab without consuming an unrelated invitation', () => {
  assert.equal(defaults([{ id: 7 }], []).request_type, 'general_support')
  assert.equal(defaults([{ id: 7 }], [{ token: 'one-use' }]).destination_lab_id, 7)
  assert.equal(defaults([{ id: 7 }], [{ token: 'one-use' }]).invitation, '')
  assert.equal(defaults([], [{ token: 'one-use' }]).invitation, 'one-use')
  assert.equal(defaults([], []).destination_lab_id, null)
  assert.equal(defaults([], []).invitation, '')
})

test('changing destination clears the other identity path and stale errors', () => {
  const form = { invitation: '', destination_lab_id: 7, clearErrors(...keys) { this.cleared = keys } }
  const binding = bindings(form).selectedDestination
  assert.equal(binding.get(), 'lab:7')
  binding.set('invitation:one-use')
  assert.equal(form.invitation, 'one-use')
  assert.equal(form.destination_lab_id, null)
  binding.set('lab:12')
  assert.equal(form.invitation, '')
  assert.equal(form.destination_lab_id, 12)
  assert.deepEqual(form.cleared, ['invitation', 'destination_lab_id'])
  binding.set('')
  assert.equal(form.destination_lab_id, null)
  assert.equal(binding.get(), '')
})

test('a linked complaint keeps its origin only for the same lab and clears the original title on a switch', () => {
  const form = { invitation: '', destination_lab_id: 7, subject_request_id: 3, title: 'Relatório de ensaio', clearErrors() {} }
  const props = { prefill: { about: { title: form.title } } }
  const binding = bindings(form, props).selectedDestination
  binding.set('lab:7')
  assert.equal(form.subject_request_id, 3)
  binding.set('lab:12')
  assert.equal(form.subject_request_id, null)
  assert.equal(form.title, '')
  form.subject_request_id = 9
  form.title = 'Assunto introduzido pelo cliente'
  binding.set('invitation:one-use')
  assert.equal(form.subject_request_id, null)
  assert.equal(form.title, 'Assunto introduzido pelo cliente')
})

test('selecting a service suggests a title without overwriting the customer and protects a populated draft on lab changes', () => {
  const form = { invitation: '', destination_lab_id: 7, subject_request_id: null, request_type: 'complaint', title: '', description: '', attachment_files: [{}], clearErrors() {} }
  const context = bindings(form, { invitations: [{ token: 'same', lab_id: 7 }, { token: 'other', lab_id: 8 }] })
  context.chooseOrigin({ id: 21, title: 'Entrega' })
  assert.equal(form.subject_request_id, 21)
  assert.equal(form.title, 'Entrega')
  context.selectedDestination.set('invitation:same')
  assert.equal(form.subject_request_id, 21)
  assert.equal(context.reviewDestination.value, false)
  form.title = 'Entrega incompleta'
  context.chooseOrigin(null)
  assert.equal(form.title, 'Entrega incompleta')
  context.chooseOrigin({ id: 32, title: 'Facturação' })
  assert.equal(form.title, 'Entrega incompleta')
  context.recipientConfirmed.value = true
  context.selectedDestination.set('invitation:other')
  assert.equal(form.subject_request_id, null)
  assert.equal(context.origin.value, null)
  assert.equal(context.reviewDestination.value, true)
  assert.equal(context.recipientConfirmed.value, false)
})

test('multi-lab requests and stale contact links require an explicit destination', () => {
  const labs = [{ id: 8 }, { id: 11 }]
  assert.equal(defaults(labs, []).destination_lab_id, null)
  assert.equal(defaults([], [{ token: 'one' }, { token: 'two' }]).invitation, '')
  const prefill = { lab: 11, request_type: 'certificate_support', reference: 'QC-42' }
  const get = new Function('props', 'buildDefaultDetails', `${initial}; return initialFormData();`)
  const props = { established_laboratories: labs, invitations: [], warehouse: {}, prefill }
  const chosen = get(props, () => ({}))
  assert.equal(chosen.destination_lab_id, 11)
  assert.deepEqual(chosen.details, { certificate_reference: 'QC-42' })
  assert.equal(get({ ...props, established_laboratories: [labs[0]] }, () => ({})).destination_lab_id, null)
})

test('switching services never submits fields from a hidden section or erases draft rows', () => {
  const draft = {
    sample_name: 'Sample', samples: [{ lot: '24' }, { sample_name: '   ' }], requested_profiles: [8],
    items: [{ name: 'Parcel', quantity: 2 }, { name: '', quantity: 1 }], collection_address: 'Location',
    invoice_reference: 'FT-24', certificate_reference: 'QC-42', document_type: 'Guide', document_reference: 'GD-1',
  }
  for (const service of ['general_support', 'complaint']) assert.deepEqual(detailsForService(service, draft), {})
  assert.deepEqual(detailsForService('billing_support', draft), { invoice_reference: 'FT-24' })
  assert.deepEqual(detailsForService('certificate_support', draft), { certificate_reference: 'QC-42' })
  assert.deepEqual(detailsForService('document_request', draft), { document_reference: 'GD-1', document_type: 'Guide' })
  const collection = detailsForService('collection_request', draft)
  assert.deepEqual(collection.items, [draft.items[0]])
  assert.equal(collection.collection_address, 'Location')
  assert.ok(!('samples' in collection))
  const analysis = detailsForService('analysis_request', draft)
  assert.deepEqual(analysis.samples, [draft.samples[0]])
  assert.deepEqual(analysis.requested_profiles, [8])
  assert.ok(!('items' in analysis))
  assert.equal(draft.samples.length, 2)
  assert.equal(draft.items.length, 2)
})

test('conversation summaries distinguish requested profiles, collection items and sample rows', () => {
  assert.deepEqual(requestDetailLines({ requested_profiles: [8], profile_names: ['Controlo'], collection_required: true }),
    ['Perfis: Controlo', 'Recolha pelo laboratório solicitada'])
  assert.deepEqual(requestDetailLines({ requested_profiles: [8], sample_count: 2 }), ['Perfis: 1', 'Amostras em lote: 2'])
  assert.deepEqual(requestDetailLines({ name: 'Frasco', quantity: 0 }), ['Item: Frasco', 'Quantidade: 0'])
  assert.deepEqual(requestDetailLines({ sample_name: 'A', lot: '24', notes: 'Teste' }), ['Amostra: A', 'Lote: 24', 'Observações: Teste'])
})
