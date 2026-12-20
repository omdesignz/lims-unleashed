import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { test } from 'node:test'
import { compileScript, compileTemplate, parse } from '@vue/compiler-sfc'
import * as Vue from 'vue'
import { renderToString } from '@vue/server-renderer'
import { useClipboardFeedback } from '../../resources/js/Composables/useClipboardFeedback.js'
import toast from '../../resources/js/Stores/toast.js'
import { describeMovement } from '../../resources/js/Support/proposals.mjs'

const read = path => readFileSync(new URL(`../../resources/js/Pages/${path}.vue`, import.meta.url), 'utf8')
const index = read('VAPProposals/Index')
const show = read('VAPProposals/Show')
const create = read('VAPProposals/Create')
const edit = read('VAPProposals/Edit')
const editor = read('../Components/documents/ProposalEditor')
const templateShow = read('VAPProposalTemplates/Show')

test('the proposal confirmation exposes a working submit button and the exact version under review', () => {
  assert.match(show, /import ConfirmDialog from '@\/Components\/confirm-dialog\.vue'/)
  assert.match(show, /<ConfirmDialog v-if="showSendModal && canSend"[^>]*:disabled="send\.processing"[^>]*@confirmed="confirmSend"/)
  assert.match(show, /if \(!props\.canSend \|\| send\.processing\) return/)
  assert.match(show, /send\.revision = props\.revision/)
  assert.match(show, /send\.post\(route\('vap-proposals\.send', props\.proposal\.id\)/)
  assert.doesNotMatch(show, /sendOptions|@confirm=/)
  assert.match(show, /itemableType === 'matrix'/)
  assert.match(show, /itemableType === 'parameter'/)
})

test('an expired proposal asks for a new validity instead of being sent', () => {
  assert.match(show, /expired \? 'Não enviada' : 'Por enviar'/)
  assert.match(show, /A validade terminou antes do envio ao cliente\./)
  assert.match(editor, /Number\(form\.tolerance_days\) < elapsed/)
  assert.match(editor, /value: renewing \? elapsed \+ days : days/)
  assert.match(editor, /:disabled="value > 365"/)
})

test('clipboard feedback follows the latest request and never echoes the copied text on failure', async t => {
  const scope = Vue.effectScope()
  const { copy, copied } = scope.run(useClipboardFeedback)
  const previous = Object.getOwnPropertyDescriptor(navigator, 'clipboard')
  const requests = []
  Object.defineProperty(navigator, 'clipboard', { configurable: true, value: {
    writeText: () => new Promise((resolve, reject) => requests.push({ resolve, reject })),
  } })
  t.after(() => {
    scope.stop()
    if (previous) Object.defineProperty(navigator, 'clipboard', previous)
    else delete navigator.clipboard
  })
  const earlier = copy('earlier', 'a')
  const current = copy('later', 'b')
  requests[1].resolve()
  assert.equal(await current, true)
  requests[0].reject()
  assert.equal(await earlier, false)
  assert.equal(copied.value, 'b')
  assert.equal(toast.items.length, 0)
  const denied = copy('private text')
  requests[2].reject(new Error('denied'))
  assert.equal(await denied, false)
  assert.equal(copied.value, false)
  assert.equal(toast.items.at(-1).variant, 'error')
  assert.doesNotMatch(JSON.stringify(toast.items), /private text/)
  const pending = copy('away')
  scope.stop()
  requests[3].resolve()
  assert.equal(await pending, false)
  assert.equal(copied.value, false)
})

async function renderFragment(source, state) {
  const compiled = compileTemplate({ id: 'staff-payload', source, compilerOptions: { mode: 'function' } })
  assert.deepEqual(compiled.errors, [])
  const render = new Function('Vue', compiled.code)(Vue)
  const app = Vue.createSSRApp({ setup: () => state, render })
  for (const name of ['ClockIcon', 'UserIcon', 'ArrowRightIcon', 'ArrowDownTrayIcon', 'EyeIcon']) {
    app.component(name, { render: () => Vue.h('svg') })
  }
  app.component('Link', { render() { return Vue.h('a', this.$attrs, this.$slots.default?.()) } })
  app.config.globalProperties.$t = value => value
  app.config.globalProperties.route = (name, id) => `/${name}/${id}`
  app.config.warnHandler = message => { throw new Error(message) }
  return renderToString(app)
}

test('row mutations rely on explicit boolean server capabilities, not status alone', () => {
  for (const [name, field] of [['canRevise', 'can_revise'], ['canDelete', 'can_archive']]) {
    const expression = index.match(new RegExp(`const ${name} = \\(proposal\\) => ([^\\n]+)`))[1]
    const allowed = new Function('proposal', `return ${expression}`)
    for (const value of [undefined, null, false, 0, 1, 'true']) {
      assert.equal(allowed({ status: 'PENDING', [field]: value }), false)
    }
    assert.equal(allowed({ [field]: true }), true)
  }
})

test('PDF availability renders from a boolean without exposing or relying on storage paths', async () => {
  for (const source of [index, show]) {
    const fragment = source.match(/<a v-if="proposal\.has_document"[\s\S]*?<\/a>/)[0]
    const visible = await renderFragment(fragment, { proposal: { id: 12, has_document: true } })
    assert.match(visible, /href="\/vap-proposals.download.pdf\/12"/)
    assert.equal(await renderFragment(fragment, { proposal: { id: 12, has_document: false, file_path: 'ignored-private-path' } }), '<!--v-if-->')
  }
})

test('deleted authors render a stable fallback in all author previews', async () => {
  for (const source of [editor, templateShow]) {
    const fragments = [...source.matchAll(/<(p|span)\b[^>]*>[^<]*\{\{ (?:selectedTemplate|template)\.user[^<]*<\/\1>/g)]
    assert.ok(fragments.length > 0)
    for (const [fragment] of fragments) {
      const missing = await renderFragment(fragment, { selectedTemplate: { user: null }, template: { user: null } })
      assert.match(missing, /—/)
      const known = await renderFragment(fragment, { selectedTemplate: { user: { name: 'Lab author' } }, template: { user: { name: 'Lab author' } } })
      assert.match(known, /Lab author/)
    }
  }
})

test('the history renders reasons and comparisons safely for incomplete and empty entries', async () => {
  const fragment = show.match(/<section v-if="movements.length > 0"[\s\S]*?<\/section>/)[0]
  const render = entries => renderFragment(fragment, {
    movements: entries.map(entry => describeMovement(entry, 'Refinaria')), formatDateTime: () => 'Hoje',
  })
  for (const properties of [{ reason: 'Earlier revision', old_values: { total: 10 } }, { old_values: {}, new_values: {} }, {}, null]) {
    const html = await render([{ id: 1, event: 'revised', description: 'revised', causer: null, properties }])
    assert.doesNotMatch(html, /NaN|undefined|null/)
    assert.match(html, /Proposta revista/)
    assert.match(html, /Sistema/)
    if (properties?.reason) assert.match(html, /Earlier revision/)
  }
  const html = await render([{ id: 2, event: 'revised', description: 'revised', causer: { name: 'Lab author' }, properties: { old_values: { total: 10, items_count: 1 }, new_values: { total: 25, items_count: 2 } } }])
  assert.match(html, /Lab author/)
  assert.match(html, /10,00/)
  assert.match(html, /25,00/)
  assert.equal(await render([]), '<!--v-if-->')
})

test('template activity links honor the existing proposal-view permission', async () => {
  const fragment = templateShow.match(/<Link\s+v-if="proposal.can_view"[\s\S]*?<\/Link>/)[0]
  assert.ok(fragment)
  assert.equal(await renderFragment(fragment, { proposal: { id: 12, can_view: false } }), '<!--v-if-->')
  assert.match(await renderFragment(fragment, { proposal: { id: 12, can_view: true } }), /href="\/vap-proposals.show\/12"/)
})

test('all changed staff pages compile with their actual script bindings', () => {
  for (const [filename, source] of Object.entries({ index, show, create, edit, editor, templateShow })) {
    const { descriptor, errors } = parse(source, { filename })
    assert.deepEqual(errors, [])
    const script = compileScript(descriptor, { id: filename })
    const template = compileTemplate({ id: filename, filename, source: descriptor.template.content, compilerOptions: { bindingMetadata: script.bindings } })
    assert.deepEqual(template.errors, [])
  }
})

test('the withholding control has a full touch row and a 24 pixel checkbox', () => {
  assert.match(editor, /<label class="[^"]*min-h-11[^"]*">\s*<CheckboxInput id="withhold_tax"[^>]*min-h-6 min-w-6/)
})
