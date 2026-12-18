import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import { compileScript, compileTemplate, parse } from '@vue/compiler-sfc'

const filename = 'resources/js/Pages/ClientPortal/Requests/Index.vue'
const source = readFileSync(filename, 'utf8')
const initial = source.slice(source.indexOf('function initialFormData('), source.indexOf('const form = useForm'))
const selection = source.slice(source.indexOf('const selectedDestination ='), source.indexOf('const requests ='))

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
  const binding = new Function('form', 'computed', `${selection}; return selectedDestination;`)(form, value => value)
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
