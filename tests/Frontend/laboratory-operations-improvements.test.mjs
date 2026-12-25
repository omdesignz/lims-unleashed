import assert from 'node:assert/strict'
import { readdirSync, readFileSync, statSync } from 'node:fs'
import test from 'node:test'
import { effectScope, reactive, ref, watch } from 'vue'
import { compileScript, compileTemplate, parse } from '@vue/compiler-sfc'
import { guideTracks, guideTopics } from '../../resources/js/Support/laboratory-guide.mjs'
import { laboratorySetupSteps } from '../../resources/js/Support/laboratory-setup.mjs'

test('setup guide cannot show coverage for an empty lab and resumes at the first missing register', () => {
  const empty = laboratorySetupSteps()
  assert.equal(empty.length, 5)
  assert.equal(empty.filter(step => step.recorded).length, 0)
  const equipment = empty.find(step => step.id === 'equipment')
  assert.equal(equipment.route, 'vap-inventory.items.index')
  assert.equal(equipment.permission, 'view_iequipments')
  assert.deepEqual(equipment.params, { inventory_type: 'equipment' })
  const partial = laboratorySetupSteps({ active_staff: 2, staff_without_valid_qualification: 1, equipment_records: 3, effective_controlled_documents: 0 }, { responsibility_assignments: 2 })
  assert.equal(partial.find(step => !step.recorded).id, 'competence')
  assert.deepEqual(partial.filter(step => step.recorded).map(step => step.id), ['equipment', 'responsibility'])
  const populated = laboratorySetupSteps({ active_staff: 2, staff_without_valid_qualification: 0, equipment_records: 3, effective_controlled_documents: 2 }, { responsibility_assignments: 2, uncertainty_sources: 4 })
  assert.equal(populated.filter(step => step.recorded).length, 5)
  assert.ok(populated.find(step => step.id === 'uncertainty').tasks.some(task => task.includes('amostra piloto')))
})

function intakeValidation() {
  const source = readFileSync('resources/js/Pages/VAPSamples/Index.vue', 'utf8')
  const origin = source.slice(source.indexOf('const isInternalRequest ='), source.indexOf('const getProposalLabel ='))
  const selection = source.slice(source.indexOf('const missingFields ='), source.indexOf('const isDiscardFormValid ='))
  const form = { name: 'Amostra QA', sample_type: 'AGUA', customer_id: 1, lab_id: 2, department_id: 3, warehouse_id: 4,
    client_submitted_info: { decision_rule: 'results_only' } }
  const issued = { value: false }
  const retained = { value: null }
  const allowed = { value: true }
  const available = { value: [] }
  const repeatedPlan = { value: null }
  const validity = new Function('availableProfiles', 'canValidate', 'computed', 'form', 'isIssuedIntake', 'retainedRuleAgreement', 'repeatedPlan', `${origin}\n${selection}; return { get value(){return isFormValid.value}, get fields(){return missingFields.value} };`)(
    available, () => allowed.value, getter => ({ get value() { return getter() } }), form, issued, retained, repeatedPlan,
  )
  return { allowed, available, form, issued, retained, repeatedPlan, validity }
}

test('intake requires a complete agreement before a conformity request can be queued', () => {
  const { allowed, available, form, issued, retained, validity } = intakeValidation()
  assert.equal(Boolean(validity.value), true)
  allowed.value = false
  assert.deepEqual(validity.fields, [{ step: 1, id: 'sample-department', label: 'Departamento com autorização' }])
  allowed.value = true
  form.client_submitted_info.product_id = 4
  assert.deepEqual(validity.fields, [{ step: 1, id: 'sample-product', label: 'Produto com perfis neste departamento' }])
  available.value = [{ id: 1 }]
  assert.equal(validity.value, true)
  form.name = ' '
  assert.deepEqual(validity.fields, [{ step: 0, id: 'sample-name', label: 'Nome da amostra' }])
  form.name = 'Amostra QA'
  form.client_submitted_info.decision_rule = 'guard_band_expanded_uncertainty'
  assert.deepEqual(validity.fields.map(field => field.id), ['rule-reference', 'rule-agreed-with', 'rule-date', 'rule-confirmed'])
  assert.equal(Boolean(validity.value), false)
  Object.assign(form.client_submitted_info, { decision_rule_reference: 'Contrato QA', decision_rule_agreed_with: 'Cliente QA', decision_rule_agreed_on: '2026-11-01', decision_rule_confirmed: false })
  assert.equal(Boolean(validity.value), false)
  form.client_submitted_info.decision_rule_confirmed = true
  assert.equal(Boolean(validity.value), true)
  form.client_submitted_info.decision_rule_reference = '  '
  assert.equal(Boolean(validity.value), false)
  retained.value = { reference: 'Already recorded agreement' }
  assert.equal(Boolean(validity.value), true)
  retained.value = null
  issued.value = true
  assert.equal(Boolean(validity.value), true)
})

test('internal raw material intake requires a product and reconfirmation when the repeated plan changed', () => {
  const { available, form, repeatedPlan, validity } = intakeValidation()
  form.sample_type = 'MATERIA_PRIMA'
  assert.equal(validity.value, true)
  form.client_submitted_info.request_origin = 'internal'
  assert.deepEqual(validity.fields.map(field => field.id), ['sample-product'])
  form.client_submitted_info.product_id = 4
  available.value = [{ id: 8 }]
  repeatedPlan.value = { scope_changed: false }
  assert.equal(validity.value, true)
  form.sample_type = 'RAW_MATERIAL'
  repeatedPlan.value.scope_changed = true
  assert.deepEqual(validity.fields.map(field => field.id), ['sample-profiles'])
  form.client_submitted_info.requested_profile_ids = [8]
  assert.equal(validity.value, true)
})

for (const filename of ['resources/js/Components/LaboratorySetupGuide.vue', 'resources/js/Pages/QMS/Index.vue', 'resources/js/Pages/VAPSamples/Index.vue', 'resources/js/Pages/LaboratoryWorkflow/Index.vue', 'resources/js/Components/base/BaseInput.vue']) {
  test(`${filename} compiles with the operational improvements`, () => {
    const { descriptor, errors } = parse(readFileSync(filename, 'utf8'), { filename })
    assert.deepEqual(errors, [])
    const script = compileScript(descriptor, { id: filename })
    assert.deepEqual(compileTemplate({ source: descriptor.template.content, filename, id: filename, compilerOptions: { bindingMetadata: script.bindings } }).errors, [])
  })
}

test('production startup graph excludes specialist bundles and stays below one megabyte', () => {
  const manifest = JSON.parse(readFileSync('public/build/manifest.json', 'utf8'))
  const seen = new Set()
  function visit(key) {
    if (seen.has(key)) return
    seen.add(key)
    for (const dependency of manifest[key].imports || []) visit(dependency)
  }
  visit('resources/js/app.js')
  const files = [...seen].map(key => manifest[key].file)
  assert.ok(files.every(file => !/charts-apex|editor-collab|spreadsheets|studio-workbench/.test(file)), files.join(', '))
  const size = files.reduce((sum, file) => sum + statSync(`public/build/${file}`).size, 0)
  assert.ok(size < 1000000, `Startup JavaScript: ${size} bytes`)
  visit('resources/js/Pages/LaboratoryWorkbench.vue')
  const dashboard = [...seen].map(key => manifest[key].file)
  assert.ok(dashboard.every(file => !/apexcharts|motion-v|pusher-js|studio-workbench|spreadsheet|axios-|backend-modal/.test(file)), dashboard.join(', '))
  const total = dashboard.reduce((sum, file) => sum + statSync(`public/build/${file}`).size, 0)
  assert.ok(total < 720000, `Dashboard JavaScript: ${total} bytes`)
})

test('production chunks preserve an acyclic static import graph for editor initialization', () => {
  const manifest = JSON.parse(readFileSync('public/build/manifest.json', 'utf8'))
  const checked = new Set()
  function visit(key, path = []) {
    assert.ok(!path.includes(key), `Circular chunk initialization: ${[...path, key].join(' → ')}`)
    if (checked.has(key)) return
    for (const dependency of manifest[key].imports || []) visit(dependency, [...path, key])
    checked.add(key)
  }
  for (const key of Object.keys(manifest)) visit(key)
})

test('document tools stay on demand and no JavaScript chunk crosses the production warning size', () => {
  const manifest = JSON.parse(readFileSync('public/build/manifest.json', 'utf8'))
  // ApexCharts 8 ships its chart engine as one module that cannot be split. It gets its own ceiling,
  // provided only the on-demand chart modules load it, so no page pays for it before drawing a chart.
  const chartEngine = Object.keys(manifest).filter(key => manifest[key].name === 'core.esm')
  assert.equal(chartEngine.length, 1, 'one ApexCharts engine chunk')
  const engineImporters = Object.entries(manifest).filter(([, chunk]) => chunk.imports?.includes(chartEngine[0]))
  assert.ok(engineImporters.length > 0)
  for (const [key, chunk] of engineImporters) {
    assert.ok(chunk.isDynamicEntry && !chunk.isEntry && /node_modules\/(vue3-)?apexcharts\//.test(key), key)
  }
  for (const [key, { file }] of Object.entries(manifest)) {
    if (file.endsWith('.js')) assert.ok(statSync('public/build/' + file).size <= (key === chartEngine[0] ? 650000 : 500000), file)
  }
  const editor = 'resources/js/Components/tiptap-textarea.vue'
  const cropper = 'resources/js/Components/image-cropper-modal.vue'
  assert.ok(manifest[editor].isDynamicEntry)
  assert.ok(manifest[editor].dynamicImports.includes(cropper))
  assert.ok(!Object.values(manifest).some(chunk => chunk.imports?.some(dep => dep === editor || dep === cropper)))
})

test('every image and font under resources is published in the build, so Vite::asset can version it', () => {
  const manifest = JSON.parse(readFileSync('public/build/manifest.json', 'utf8'))
  const published = ['resources/images', 'resources/fonts'].flatMap(folder =>
    readdirSync(folder, { recursive: true, withFileTypes: true })
      .filter(entry => entry.isFile() && !entry.name.startsWith('.'))
      .map(entry => `${entry.parentPath}/${entry.name}`))
  assert.ok(published.length > 0)
  for (const path of published) assert.ok(manifest[path]?.file, path)
  assert.match(readFileSync('vite.config.mjs', 'utf8'), /assets: \['resources\/images\/\*\*', 'resources\/fonts\/\*\*'\]/)
  assert.doesNotMatch(readFileSync('resources/js/app.js', 'utf8'), /import\.meta\.glob\(\[?[^)]*(?:images|fonts)/)
})

test('staff and quality screens describe renewal readiness, evidence and expiry consistently', async () => {
  const { expiryHint, followUpBadge, readinessBadge, statusBadge, supplierDecisions, supplierRisks } =
    await import('../../resources/js/Utils/qualityPresentation.js')
  assert.equal(expiryHint({ days_until_expiry: -1 }), 'Expirada há 1 dia.')
  assert.equal(expiryHint({ days_until_expiry: 0 }), 'Expira hoje.')
  assert.equal(expiryHint({ days_until_expiry: 1 }), 'Expira em 1 dia.')
  assert.equal(expiryHint({ days_until_expiry: 3 }), 'Expira em 3 dias.')
  assert.equal(expiryHint({}), 'Sem data final definida.')
  assert.equal(statusBadge('expired').className, 'ds-badge-danger')
  assert.equal(followUpBadge('overdue').className, 'ds-badge-danger')
  assert.equal(readinessBadge('ready_for_review').label, 'Pronta para revisão')
  assert.equal(readinessBadge('future').label, 'Por confirmar')
  assert.equal(supplierDecisions.conditional, 'Condicional')
  assert.equal(supplierRisks.critical, 'Risco crítico')
})

test('quality matters open their own record and the setup guide reports actual register coverage', () => {
  const page = readFileSync('resources/js/Pages/QMS/Index.vue', 'utf8')
  assert.match(page, /row\.url \?\? \(!row\.permission \|\| hasPermission\(row\.permission\) \? route\(\.\.\.row\.to\) : null\)/)
  assert.match(page, /:aria-pressed="tool === item\.key"/)
  const step = laboratorySetupSteps({ active_staff: 3, staff_with_valid_qualification: 1, staff_without_valid_qualification: 2 })[0]
  assert.equal(step.detail, '1/3 com qualificação válida')
  assert.equal(step.recorded, false)
  assert.doesNotMatch(page, /Em conformidade|follow-up|\.length \}\} registos/)
})

test('every authorised guide step has a real topic and a practice scenario with distinct answers', () => {
  const service = readFileSync(new URL('../../app/Services/LaboratoryGuide.php', import.meta.url), 'utf8')
  const tracks = service.slice(service.indexOf('$paths ='), service.indexOf('return $paths;'))
  const identifiers = new Set([...tracks.matchAll(/'(?!view')([a-z]+)'/g)].map(match => match[1]))
  const allTopics = [...Object.keys(guideTopics), ...laboratorySetupSteps().map(step => step.id)]
  assert.deepEqual(identifiers, new Set([...Object.keys(guideTracks), ...allTopics]))
  for (const track of Object.values(guideTracks)) {
    assert.ok(track.title && track.question && track.explanation && track.choices[track.correct])
    assert.ok(track.exercise)
    assert.equal(new Set(Object.values(track.example)).size, 2)
    assert.ok(new Set(track.choices).size >= 2)
  }
  for (const [id, topic] of Object.entries(guideTopics)) {
    assert.ok(topic.title && topic.lead && topic.tasks.length >= 2)
    if (id !== 'laboratory') assert.ok(topic.route && topic.action)
  }
})

test('onboarding uses the shared controls, persists in the active laboratory and stays reachable after dismissal', () => {
  const guide = readFileSync(new URL('../../resources/js/Pages/User/Guide.vue', import.meta.url), 'utf8')
  assert.match(guide, /lab_id: lab.value.id, revision: props.guide.revision/)
  assert.match(guide, /<BaseSelect/)
  assert.match(guide, /<RadioInput/)
  assert.match(guide, /role="status"/)
  assert.match(guide, /:aria-current=/)
  assert.match(guide, /laboratorySetupSteps\(props.coverage/)
  assert.match(guide, /route\(step.route, \{ \.\.\.step.params, guia: 1 \}\)/)
  assert.match(guide, /:max="guide.total" :value="guide.read"/)
  assert.match(guide, /admin: Settings2/)
  assert.match(guide, /setup\.verified }} de {{ setup\.active/)
  assert.match(guide, /setup\.defaults/)
  assert.equal(guideTopics.signing.params.area, 'seguranca')
  assert.equal(guideTopics.recovery.route, 'systembackups.backups')
  assert.match(guide, /guide-example[\s\S]*track.example/)
  assert.match(guide, /confirmsTwoFactorAuthentication \? 'Activa' : user.two_factor_secret \? 'Por confirmar'/)
  assert.match(guide, /hasPermission\('view_samples'\)[\s\S]*Explore as suas áreas/)
  assert.doesNotMatch(guide.slice(guide.indexOf('async function openPage'), guide.indexOf('function change')), /router\.|\.patch\(|\.post\(/)
  assert.doesNotMatch(guide, /localStorage|sessionStorage/)
  for (const file of ['Pages/User/Help.vue', 'Pages/LaboratoryWorkbench.vue', 'Shared/Layouts/Layout.vue']) {
    const source = readFileSync(new URL('../../resources/js/' + file, import.meta.url), 'utf8')
    assert.match(source, /route\('users.guide'\)/)
  }
})

test('draft protection intercepts destructive navigation once, allows saves and detaches after leaving', async () => {
  const source = readFileSync('resources/js/Components/DraftGuard.vue', 'utf8')
  const { descriptor } = parse(source)
  assert.ok(compileScript(descriptor, { id: 'draft-guard' }))
  const { effectScope, reactive, nextTick, watch } = await import('vue')
  const scope = effectScope()
  const props = reactive({ dirty: false })
  const window = Object.assign(new EventTarget(), { location: new URL('https://example.test/edit') })
  const other = new URL('/other?filter=3', window.location)
  const visits = []
  let approve, unsubscribe, before
  const confirmation = () => ({ confirm: () => new Promise(resolve => { approve = resolve }) })
  const navigate = (url, options = {}) => {
    const event = Object.assign(new Event('before', { cancelable: true }), { detail: { visit: { method: 'get', url, ...options } } })
    before?.(event)
    return !event.defaultPrevented
  }
  const router = {
    on(name, guard) {
      assert.equal(name, 'before')
      before = guard
      return () => { before = null }
    },
    visit(url, options) {
      assert.equal(navigate(url, options), true)
      visits.push([url.href, options.replace])
    },
  }
  const setup = new Function('props', 'router', 'watch', 'window', 'useConfirmation', 'onMounted', 'onBeforeUnmount',
    descriptor.scriptSetup.content.slice(descriptor.scriptSetup.content.indexOf('const { decision')))
  scope.run(() => setup(props, router, watch, window, confirmation, fn => fn(), fn => { unsubscribe = fn }))
  const unload = () => window.dispatchEvent(new Event('beforeunload', { cancelable: true }))
  assert.equal(navigate(other), true)
  assert.equal(unload(), true)
  props.dirty = true
  await nextTick()
  assert.equal(unload(), false)
  assert.equal(navigate(other, { method: 'post' }), true)
  const switchLab = new URL('/laboratory-context/2', window.location)
  assert.equal(navigate(switchLab, { method: 'post', preserveState: false }), false)
  approve(false)
  await nextTick()
  assert.deepEqual(visits, [])
  assert.equal(navigate(other, { prefetch: true }), true)
  assert.equal(navigate(window.location, { preserveState: true }), true)
  const search = new URL('?candidate=NC', window.location)
  props.preservedPartial = 'linkable'
  assert.equal(navigate(search, { preserveState: true, only: ['linkable'] }), true)
  for (const [url, options] of [[other, { preserveState: true, only: ['linkable'] }], [search, { preserveState: false, only: ['linkable'] }], [search, { preserveState: true, only: ['linkable', 'record'] }]]) {
    assert.equal(navigate(url, options), false)
    approve(false)
    await nextTick()
  }
  assert.deepEqual(visits, [])
  assert.equal(navigate(other), false)
  approve(false)
  await nextTick()
  assert.deepEqual(visits, [])
  assert.equal(navigate(other, { replace: true }), false)
  approve(true)
  await nextTick()
  assert.deepEqual(visits, [[other.href, true]])
  assert.equal(navigate(switchLab, { method: 'post', preserveState: false }), false)
  approve(true)
  await nextTick()
  assert.deepEqual(visits, [[other.href, true], [switchLab.href, undefined]])
  props.dirty = false
  await nextTick()
  assert.equal(unload(), true)
  props.dirty = true
  await nextTick()
  unsubscribe()
  scope.stop()
  assert.equal(navigate(other), true)
  assert.equal(unload(), true)
})

test('session reminders survive tab suspension, preserve drafts and accept only a confirmed continuation', async () => {
  const source = readFileSync('resources/js/Components/SessionWarning.vue', 'utf8')
  const { descriptor } = parse(source)
  const script = compileScript(descriptor, { id: 'session-warning' })
  assert.deepEqual(compileTemplate({ source: descriptor.template.content, filename: 'SessionWarning.vue', id: 'session-warning',
    compilerOptions: { bindingMetadata: script.bindings } }).errors, [])
  assert.match(source, /target="_blank" rel="noopener noreferrer"/)
  assert.doesNotMatch(source, /location\.reload|setInterval|mousemove|localStorage/)
  for (const portal of [false, true]) {
    const layout = readFileSync('resources/js/Shared/Layouts/' + (portal ? 'PortalLayout' : 'Layout') + '.vue', 'utf8')
    assert.ok(layout.includes(portal ? '<SessionWarning portal />' : '<SessionWarning />'))
    let now = 0, reply = 204, nextDelay, unmount
    const listeners = new Map()
    const events = {
      addEventListener: (event, fn) => listeners.set(event, fn),
      removeEventListener: event => listeners.delete(event),
    }
    const visits = []
    const api = {
      Date: { now: () => now }, document: events, window: events, route: name => name,
      defineProps: () => ({ portal }), ref: value => ({ value }), computed: fn => ({ get value() { return fn() } }),
      setTimeout: (_, delay) => { nextDelay = delay }, clearTimeout: () => { nextDelay = null },
      onMounted: fn => fn(), onUnmounted: fn => { unmount = fn },
      usePage: () => ({ props: { auth: { user: { id: 7 }, session_lifetime: 180 }, laboratory: portal ? undefined : { active_lab: { id: 9 } } } }),
      router: { on(event, fn) { listeners.set(event, fn); return () => listeners.delete(event) } },
      http: { getClient: () => ({ request: async options => {
        visits.push(options)
        return reply >= 400 ? Promise.reject({ response: { status: reply } }) : { status: reply }
      } }) },
    }
    const logic = descriptor.scriptSetup.content.replace(/^import .*$/gm, '')
    const view = new Function(...Object.keys(api), logic + '\nreturn { locked, visible, problem, checkDeadline, confirmSession, dismiss, seconds }')(...Object.values(api))
    assert.equal(nextDelay, 135000)
    now = 136000
    listeners.get('visibilitychange')()
    assert.equal(view.visible.value, true)
    assert.equal(view.seconds.value, 44)
    view.dismiss()
    assert.equal(view.visible.value, false)
    assert.equal(visits.length, 0)
    now += 45000
    listeners.get('pageshow')()
    assert.equal(view.locked.value, true)
    view.dismiss()
    assert.equal(view.visible.value, true)
    for (const [status, error] of [[409, 'account'], [419, 'expired'], [200, 'connection'], [503, 'connection'], [204, '']]) {
      const count = visits.length
      reply = status
      view.confirmSession()
      view.confirmSession()
      await new Promise(resolve => setImmediate(resolve))
      assert.equal(visits.length, count + 1)
      assert.equal(visits.at(-1).url, portal ? 'portal.session.renew' : 'session.renew')
      assert.equal(visits.at(-1).method, 'post')
      assert.deepEqual(visits.at(-1).data, { account_id: 7, lab_id: portal ? null : 9 })
      assert.equal(view.problem.value, error)
      assert.equal(view.visible.value, status !== 204)
    }
    assert.equal(view.seconds.value, 180)
    now += 135000
    view.checkDeadline()
    assert.equal(view.visible.value, true)
    listeners.get('success')()
    assert.equal(view.visible.value, false)
    unmount()
    assert.equal(listeners.size, 0)
    assert.equal(nextDelay, null)
  }
})

test('the shell registers page loaders once and scopes the realtime subscription to the mounted account', () => {
  const app = readFileSync('resources/js/app.js', 'utf8')
  assert.equal(app.match(/import\.meta\.glob\(\[?["']\.\/Pages/g)?.length, 1)
  // The pieces of a page are no pages: listing them would weigh on every visit.
  assert.match(app, /!\.\/Pages\/\*\*\/\{partials,Partials\}\/\*\*/)
  assert.doesNotMatch(readFileSync('resources/js/bootstrap.js', 'utf8'), /axios|pusher-js|laravel-echo/)
  const layout = readFileSync('resources/js/Shared/Layouts/Layout.vue', 'utf8')
  assert.match(layout, /VITE_REVERB_APP_KEY[\s\S]+VITE_REVERB_HOST[\s\S]+import\('@\/lib\/echo'\)/)
  assert.match(layout, /onCleanup\(\(\) => \{\s*active = false\s*leave\?\.\(\)/)
  assert.match(layout, /if \(!active\) return/)
  const events = []
  class Echo {
    constructor(options) { events.push(options.broadcaster) }
    private(name) { events.push(name); return { notification: callback => callback('notice'), subscribed: callback => callback() } }
    leave(channel) { events.push('left ' + channel) }
    disconnect() { events.push('disconnected') }
  }
  const script = readFileSync('resources/js/lib/echo.js', 'utf8')
    .replace(/^import .*$/gm, '').replace('export function subscribe', 'return function subscribe').replaceAll('import.meta.env.', 'env.')
  const subscribe = new Function('Echo', 'Pusher', 'env', script)(Echo, {}, {})
  const stop = subscribe(71, message => events.push(message), () => events.push('ready'))
  stop()
  assert.deepEqual(events, ['reverb', 'users.71', 'notice', 'ready', 'left users.71', 'disconnected'])
})

test('realtime notices disconnect on pagehide and resume once for the current account on pageshow', async () => {
  const source = readFileSync('resources/js/Shared/Layouts/Layout.vue', 'utf8')
  const setup = source.slice(source.indexOf('const pageActive ='), source.indexOf('watch(() => props.auth?.user,'))
  const teardown = source.slice(source.lastIndexOf('onUnmounted(() =>'), source.indexOf('</script>'))
  const listeners = new Map()
  const events = []
  const props = reactive({ auth: { user: { id: 7, notification_session: 'first' } } })
  const cleared = []
  const scope = effectScope()
  let unmount
  const api = {
    props, ref, watch, handleCommandPaletteShortcut() {},
    toast: { clearNotifications: session => cleared.push(session) },
    route: name => { assert.equal(name, 'notifications.live'); return '/notifications/live' },
    notificationInbox: () => ({ stop() {}, receive() {}, refresh() {} }),
    onMounted: fn => fn(), onUnmounted: fn => { unmount = fn },
    window: {
      addEventListener: (type, fn) => listeners.set(type, fn),
      removeEventListener: (type, fn) => { if (listeners.get(type) === fn) listeners.delete(type) },
    },
    load: async () => ({ subscribe(id) { events.push('start ' + id); return () => events.push('stop ' + id) } }),
  }
  const body = (setup + teardown).replaceAll(/import\.meta\.env\.VITE_REVERB_\w+/g, 'true').replace("import('@/lib/echo')", "load()")
  scope.run(() => new Function(...Object.keys(api), body)(...Object.values(api)))
  const send = type => listeners.get(type)({ type })
  await Promise.resolve()
  assert.deepEqual(events, ['start 7'])
  send('pagehide')
  assert.deepEqual(events, ['start 7', 'stop 7'])
  props.auth.user.id = 11
  send('pageshow')
  send('pageshow')
  await Promise.resolve()
  assert.deepEqual(events, ['start 7', 'stop 7', 'start 11'])
  props.auth.user.id = 12
  send('pagehide')
  await Promise.resolve()
  assert.deepEqual(events, ['start 7', 'stop 7', 'start 11', 'stop 11'])
  send('pageshow')
  await Promise.resolve()
  scope.stop()
  unmount()
  assert.deepEqual(events.slice(4), ['start 12', 'stop 12'])
  assert.deepEqual(cleared, ['first', 'first', 'first', 'first'])
  assert.equal(listeners.size, 0)
})
