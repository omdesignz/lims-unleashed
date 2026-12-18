import assert from 'node:assert/strict'
import { readFileSync, existsSync } from 'node:fs'
import { test } from 'node:test'
import { compileScript, compileTemplate, parse } from '@vue/compiler-sfc'
import * as Vue from 'vue'
import { renderToString } from '@vue/server-renderer'

const source = readFileSync(new URL('../../resources/js/Pages/Public/ThankYou.vue', import.meta.url), 'utf8')
const confirmation = new Function('props', source.match(/const confirmation = computed\(\(\) => \{([\s\S]*?)\n\}\)/)[1])
const { descriptor } = parse(source)
const compiled = compileTemplate({ id: 'proposal-confirmation', source: descriptor.template.content, compilerOptions: { mode: 'function' } })
const render = new Function('Vue', compiled.code)(Vue)

test('confirmation page compiles with native Inertia navigation and shared tokens', () => {
  const script = compileScript(descriptor, { id: 'proposal-confirmation' })
  assert.match(script.content, /layout:\s*false/)
  const template = compileTemplate({ id: 'proposal-confirmation', source: descriptor.template.content, compilerOptions: { bindingMetadata: script.bindings } })
  assert.deepEqual(template.errors, [])
  assert.match(source, /<main /)
  assert.match(source, /aria-labelledby="confirmation-title"/)
  assert.match(source, /<Link :href="proposalUrl"/)
  assert.match(source, /ds-button ds-button-primary[^\"]*min-h-11/)
  assert.doesNotMatch(source, /<style|prefetch|animate-|v-html|transition-all/)
})

test('accepted and rejected confirmations describe the recorded decision with a recovery link', async () => {
  for (const [status, title] of [['ACCEPTED', 'Aceitação registada'], ['REJECTED', 'Rejeição registada']]) {
    const proposal = { proposal_number: 'PROP 2026/001', status }
    const app = Vue.createSSRApp({ setup: () => ({ proposal, proposalUrl: '/proposal/token', confirmation: confirmation({ proposal }) }), render })
    app.component('Head', { render: () => null })
    app.component('Link', { props: ['href'], render() { return Vue.h('a', { href: this.href }, this.$slots.default()) } })
    app.config.warnHandler = message => { throw new Error(message) }
    const html = await renderToString(app)
    assert.match(html, new RegExp(`<h1[^>]*>${title}</h1>`))
    assert.match(html, /PROP 2026\/001/)
    assert.match(html, /<a[^>]*href="\/proposal\/token"[^>]*>\s*Voltar à proposta/)
  }
})

test('other statuses never claim acceptance or rejection; proposal text is escaped', async () => {
  for (const status of ['PENDING', 'SENT', 'VIEWED', 'REVISED', 'EXPIRED', 'unknown']) {
    const proposal = { proposal_number: '<script>private</script>', status }
    const app = Vue.createSSRApp({ setup: () => ({ proposal, proposalUrl: '/proposal/token', confirmation: confirmation({ proposal }) }), render })
    app.component('Head', { render: () => null })
    app.component('Link', { props: ['href'], render() { return Vue.h('a', { href: this.href }, this.$slots.default()) } })
    const html = await renderToString(app)
    assert.match(html, /Estado da proposta/)
    assert.doesNotMatch(html, /Aceitação registada|Rejeição registada|<script>/)
    assert.match(html, /&lt;script&gt;private&lt;\/script&gt;/)
  }
})

test('duplicate proposal authoring pages and write routes are absent', () => {
  for (const name of ['Create', 'Edit']) {
    assert.equal(existsSync(new URL(`../../resources/js/Pages/Proposals/${name}.vue`, import.meta.url)), false)
  }
  const routes = readFileSync(new URL('../../resources/js/ziggy.js', import.meta.url), 'utf8')
  assert.doesNotMatch(routes, /"proposals\.(store|update)"/)
  assert.match(routes, /"vap-proposals.store"/)
  assert.match(routes, /"vap-proposals.update"/)
})

test('duplicate template authoring is retired and archive routes require DELETE/PATCH', () => {
  for (const name of ['Create', 'Edit']) {
    assert.equal(existsSync(new URL(`../../resources/js/Pages/ProposalTemplates/${name}.vue`, import.meta.url)), false)
  }
  assert.equal(existsSync(new URL('../../app/Http/Requests/ProposalTemplateRequest.php', import.meta.url)), false)
  const routes = readFileSync(new URL('../../resources/js/ziggy.js', import.meta.url), 'utf8')
  assert.doesNotMatch(routes, /"proposaltemplates\.(store|update)"/)
  const definitions = JSON.parse(routes.match(/const Ziggy = (\{[^\n]*\});/)[1]).routes
  assert.deepEqual(definitions['proposaltemplates.destroy'].methods, ['DELETE'])
  assert.deepEqual(definitions['proposaltemplates.restore'].methods, ['PATCH'])
})

const publicPage = readFileSync(new URL('../../resources/js/Pages/Public/ProposalShow.vue', import.meta.url), 'utf8')
const decisionSource = publicPage.slice(publicPage.indexOf('const agreement = reactive('), publicPage.indexOf('</script>'))
function proposalClient(fetch, status = 'SENT', isExpired = false) {
  const navigation = []
  const submit = new Function('props', 'fetch', 'document', 'window', 'route', 'computed', 'reactive', 'ref',
    decisionSource + '\nreturn { agreement, busy, error, reason, submitDecision }')
  return {
    ...submit({ proposal: { unique_hash: 'token', status }, isExpired }, fetch,
      { querySelector: () => ({ content: 'csrf' }) }, { location: { assign: url => navigation.push(url) } },
      (name, token) => name + '/' + token, Vue.computed, Vue.reactive, Vue.ref),
    navigation,
  }
}

test('client gates decisions by expiry, status and all three acknowledgements, including on duplicate submit', async () => {
  const requests = []
  const post = async (url, options) => {
    requests.push({ url, ...options })
    return { ok: true, json: async () => ({ success: true }) }
  }
  for (const [status, expired] of [['PENDING', false], ['SENT', true], ['ACCEPTED', false], ['REJECTED', false], ['EXPIRED', false]]) {
    const client = proposalClient(post, status, expired)
    for (const key in client.agreement) client.agreement[key] = true
    client.reason.value = 'A data não serve.'
    await client.submitDecision(true)
    await client.submitDecision(false)
  }
  const client = proposalClient(post, 'VIEWED')
  for (const key of Object.keys(client.agreement)) {
    await client.submitDecision(true)
    client.agreement[key] = true
  }
  assert.equal(requests.length, 0)
  await Promise.all([client.submitDecision(true), client.submitDecision(true)])
  assert.equal(requests.length, 1)
  assert.equal(requests[0].url, 'proposals.api.accept/token')
  assert.equal(requests[0].method, 'POST')
  assert.equal(requests[0].headers['X-CSRF-TOKEN'], 'csrf')
  assert.deepEqual(JSON.parse(requests[0].body), { confidentiality: true, impartiality: true, nondisclosure: true })
  assert.deepEqual(client.navigation, ['vap-proposals.public.thankyou/token'])
})

test('rejection validates trimmed reasons, preserves failed input and never confirms an unsuccessful response', async () => {
  const requests = []
  const responses = [
    { ok: false, json: async () => ({ success: true, message: 'Expirada' }) },
    { ok: true, json: async () => ({ success: false, errors: { reason: ['Motivo inválido'] } }) },
    null,
    { ok: true, json: async () => ({ success: true }) },
  ]
  const client = proposalClient(async (url, options) => {
    requests.push({ url, body: JSON.parse(options.body) })
    const response = responses.shift()
    if (!response) throw new Error('offline')
    return response
  }, 'REVISED')
  client.reason.value = '      Curto       '
  await client.submitDecision(false)
  assert.equal(requests.length, 0)
  client.reason.value = '   A data não serve.   '
  for (const expected of [/Expirada/, /Motivo inválido/, /Verifique a ligação/]) {
    await client.submitDecision(false)
    assert.match(client.error.value, expected)
    assert.equal(client.reason.value, '   A data não serve.   ')
    assert.equal(client.busy.value, false)
    assert.deepEqual(client.navigation, [])
  }
  await client.submitDecision(false)
  assert.equal(requests.length, 4)
  assert.deepEqual(requests[3], { url: 'proposals.api.reject/token', body: { reason: 'A data não serve.' } })
  assert.deepEqual(client.navigation, ['vap-proposals.public.thankyou/token'])
})

test('public page uses one isolated preview of the server-rendered document', () => {
  const preview = readFileSync(new URL('../../resources/js/Components/documents/DocumentPreview.vue', import.meta.url), 'utf8')
  assert.match(publicPage, /<DocumentPreview [^>]*:content="parsedTemplateContent"/)
  assert.match(preview, /<iframe [^>]*sandbox=""/)
  assert.match(preview, /default-src 'none'/)
  assert.match(preview, /form-action 'none'/)
  assert.match(preview, /referrerpolicy="no-referrer"/)
  for (const path of ['VAPProposals/Show', 'VAPProposalTemplates/Show']) {
    const staff = readFileSync(new URL(`../../resources/js/Pages/${path}.vue`, import.meta.url), 'utf8')
    assert.match(staff, /<DocumentPreview /)
    assert.doesNotMatch(staff, /v-html="(?:formattedTemplateContent|resolvedTemplateContent)"/)
  }
  assert.doesNotMatch(publicPage, /v-html|parseTemplateContent\(|proposal\.template\b/)
})
