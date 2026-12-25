import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { test } from 'node:test'
import { parse, compileScript, compileTemplate } from '@vue/compiler-sfc'

const staff = readFileSync(new URL('../../resources/js/Pages/CustomerRequests/Index.vue', import.meta.url), 'utf8')
const portal = readFileSync(new URL('../../resources/js/Pages/ClientPortal/Requests/Index.vue', import.meta.url), 'utf8')
const fields = readFileSync(new URL('../../resources/js/Components/portal/PortalRequestForm.vue', import.meta.url), 'utf8')

test('portal prefill handles wrapped resources and contact fields have linked labels', () => {
  const body = portal.match(/function initialFormData\([^\n]+\) \{([\s\S]*?)\n\}/)[1]
  for (const wrap of [false, true]) {
    const account = { email: 'demo@example.test', primary_phone: '900000000' }
    const props = { warehouse: wrap ? { data: account } : account, established_laboratories: [], invitations: [{ token: 'invitation-token' }] }
    const data = new Function('props', 'type', 'buildDefaultDetails', body)(props, 'general_support', () => ({}))
    assert.equal(data.email, account.email)
    assert.equal(data.contact, account.primary_phone)
    assert.equal(data.invitation, 'invitation-token')
  }
  for (const field of ['request-type', 'category-id', 'title', 'priority', 'preferred-date', 'description', 'email', 'contact']) {
    assert.ok(fields.includes(`for="portal-request-${field}"`))
    assert.ok(fields.includes(`id="portal-request-${field}"`))
  }
})

test('invitation issuance prevents duplicate sends and resets only on success', () => {
  const body = staff.match(/function issueInvitation\(\) \{([\s\S]*?)\n\}/)[1]
  const calls = []
  const form = { processing: true, post(url, options) { calls.push(options) }, reset() { calls.push('reset') } }
  const issue = new Function('invitationForm', 'route', body).bind(null, form, value => value)
  issue()
  assert.deepEqual(calls, [])
  form.processing = false
  issue()
  assert.equal(calls.length, 1)
  calls[0].onSuccess()
  assert.equal(calls[1], 'reset')
})

test('portal requires an established or invited destination and mutations use non-GET methods', () => {
  assert.match(portal, /if \(form.processing \|\| !selectedDestination.value \|\| !hasDestinations.value\) return/)
  assert.match(portal, /:disabled="form.processing \|\| !selectedDestination \|\| !hasDestinations"/)
  assert.match(portal, /Esta conta ainda não tem laboratórios associados nem convites disponíveis/)
  assert.match(portal, /<ConfirmDialog v-if="confirmation"/)
  assert.match(portal, /@confirmed="confirmAction"/)
  const body = portal.match(/function confirmAction\(\) \{([\s\S]*?)\n\}/)[1]
  const calls = []
  const actionForm = {
    processing: false,
    post: (url, options) => calls.push(['post', url, options]),
    delete: (url, options) => calls.push(['delete', url, options]),
  }
  const confirmation = { value: null }
  const confirm = new Function('confirmation', 'actionForm', 'route', body).bind(null, confirmation, actionForm, (name, id) => [name, id])
  confirm()
  confirmation.value = { id: 10, complete: true }
  actionForm.processing = true
  confirm()
  assert.deepEqual(calls, [])
  actionForm.processing = false
  confirm()
  assert.deepEqual(calls[0].slice(0, 2), ['post', ['portal.request.markAsDone', 10]])
  assert.equal(actionForm.end_delivery_after, null)
  calls[0][2].onSuccess()
  assert.equal(confirmation.value, null)
  confirmation.value = { id: 11, complete: false }
  confirm()
  assert.deepEqual(calls[1].slice(0, 2), ['delete', ['portal.request.destroy', 11]])
  calls[1][2].onSuccess()
  assert.equal(confirmation.value, null)
  confirmation.value = { id: 12, complete: true, completion: { count: 2 } }
  confirm()
  assert.equal(actionForm.end_delivery_after, 2)
  assert.match(portal, /request\.intake\?\.can_cancel !== false/)
  assert.match(portal, /props.status_counts.pending/)
  assert.ok(portal.indexOf('Histórico de pedidos') < portal.indexOf('Serviços disponíveis'))
  assert.match(staff, /:action-methods="\{ delete: 'delete', restore: 'post' \}"/)
})

for (const [name, source] of [['staff', staff], ['portal', portal], ['fields', fields]]) {
  test(`${name} service request page compiles with one root and accessible feedback`, () => {
    const { descriptor, errors } = parse(source)
    assert.deepEqual(errors, [])
    assert.equal(descriptor.template.ast.children.filter(node => node.type === 1).length, 1)
    const script = compileScript(descriptor, { id: name })
    const template = compileTemplate({ source: descriptor.template.content, filename: `${name}.vue`, id: name, compilerOptions: { bindingMetadata: script.bindings } })
    assert.deepEqual(template.errors, [])
    if (name !== 'fields') assert.match(source, /role="alert"/)
    assert.match(source, /:aria-invalid=/)
  })
}

test('portal service details keep labels connected after service and batch changes', () => {
  for (const [, key] of fields.matchAll(/<label for="(portal-request-[^"]+)"/g)) {
    assert.equal(fields.split('id="' + key + '"').length, 2, key)
  }
  for (const [, tag] of fields.matchAll(/(<(?:BaseInput|BaseSelect|textarea) [^>]*v-model="(?:form\.details|item|sample)\.[^>]+>)/g)) {
    assert.match(tag, /(?:\bid="portal-request-|aria-label=)/)
  }
  assert.match(fields, /:aria-label="`Nome da amostra · amostra \$\{index \+ 1\}`"/)
})

test('a prepared invitation overrides automatic laboratory selection and keeps the original preset unchanged', () => {
  const body = portal.match(/function initialFormData\([^\n]+\) \{([\s\S]*?)\n\}/)[1]
  const props = {
    established_laboratories: [{ id: 8 }], invitations: [{ token: 'prepared' }],
    prefill: { invitation: 'prepared', details: { product_id: 19, requested_profiles: [3, 5], collection_required: true } },
    warehouse: { email: 'site@example.test' },
  }
  const draft = new Function('props', 'type', 'buildDefaultDetails', body)(props, 'analysis_request', () => ({ samples: [] }))
  assert.equal(draft.invitation, 'prepared')
  assert.equal(draft.destination_lab_id, null)
  assert.equal(draft.details.product_id, 19)
  assert.equal(draft.details.collection_required, true)
  draft.details.requested_profiles.pop()
  assert.deepEqual(props.prefill.details.requested_profiles, [3, 5])
  assert.deepEqual(draft.details.samples, [])
})
