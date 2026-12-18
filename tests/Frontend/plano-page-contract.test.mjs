import assert from 'node:assert/strict'
import { readFileSync, readdirSync, statSync } from 'node:fs'
import { dirname, join, normalize, relative } from 'node:path'
import test from 'node:test'
import { fileURLToPath } from 'node:url'
import { compileScript, compileTemplate, parse } from '@vue/compiler-sfc'
import { computed, nextTick, reactive, ref, watch } from 'vue'

const root = fileURLToPath(new URL('../../resources/js/', import.meta.url))
const read = (path) => readFileSync(join(root, path), 'utf8')

function vueFiles(directory) {
  return readdirSync(join(root, directory)).flatMap((entry) => {
    const path = join(directory, entry)
    if (statSync(join(root, path)).isDirectory()) return vueFiles(path)
    return entry.endsWith('.vue') ? [path] : []
  })
}

const sources = Object.fromEntries([...vueFiles('Pages'), ...vueFiles('Components')].map((path) => [path, read(path)]))

// A file carries the Plano page header when it renders it, or renders a component that does.
const headerTags = /<(PageHeader|ModuleHero|NotificationAdminHeader)\b/
const bearing = new Set(Object.keys(sources).filter((path) => headerTags.test(sources[path])))
const imports = (path) => [...sources[path].matchAll(/from\s+['"]([^'"]+\.vue)['"]/g)].map(([, target]) => (
  target.startsWith('@/') ? target.slice(2) : normalize(join(dirname(path), target))
))
for (let changed = true; changed;) {
  changed = false
  for (const path of Object.keys(sources)) {
    if (!bearing.has(path) && imports(path).some((target) => bearing.has(target))) {
      bearing.add(path)
      changed = true
    }
  }
}

// Screens that draw their whole canvas themselves (the Today band) or that are
// superseded prototypes kept only for their routes; they are not part of the contract.
const exempt = new Set([
  'Pages/LaboratoryWorkbench.vue',
  'Pages/Boards/Show.vue',
  'Pages/Files/Index.vue',
  'Pages/Folders/Index.vue',
  'Pages/Folders/Show.vue',
  'Pages/ModernFolders/Index.vue',
  'Pages/ModernFolders/Show.vue',
])

const controllers = fileURLToPath(new URL('../../app/', import.meta.url))
function phpFiles(directory) {
  return readdirSync(directory).flatMap((entry) => {
    const path = join(directory, entry)
    if (statSync(path).isDirectory()) return phpFiles(path)
    return entry.endsWith('.php') ? [path] : []
  })
}
const rendered = new Set(phpFiles(controllers).flatMap((path) => (
  [...readFileSync(path, 'utf8').matchAll(/(?:Inertia::render|inertia)\(\s*'([^']+)'/g)].map(([, name]) => `Pages/${name}.vue`)
)))

test('every staff screen a controller renders opens with the Plano page header', () => {
  const staffPages = Object.keys(sources).filter((path) => (
    path.startsWith('Pages/')
    && rendered.has(path)
    && !/^Pages\/(Auth|PortalAuth|ClientPortal|Public)\//.test(path)
    && !['Pages/Error.vue', 'Pages/RateForm.vue'].includes(path)
    && !exempt.has(path)
  ))

  assert.ok(staffPages.length > 200, `expected the staff screens, found ${staffPages.length}`)
  assert.deepEqual(staffPages.filter((path) => !bearing.has(path)), [])
})

test('the page header claims the canvas and the shell steps back', () => {
  const header = read('Components/plano/PageHeader.vue')
  const layout = read('Shared/Layouts/Layout.vue')

  assert.match(header, /const shell = inject\(planoShellKey, null\)/)
  assert.match(header, /shell\?\.claim\(\)/)
  assert.match(header, /onBeforeUnmount\(\(\) => shell\?\.release\(\)\)/)
  assert.match(layout, /provide\(planoShellKey, \{/)
  assert.match(layout, /<nav v-if="!ownsCanvas" class="pl-crumbs pl-page-crumbs"/)
  assert.match(layout, /'lims-backoffice-content': !ownsCanvas/)

  // Claim and release balance, so the shell returns to older screens after a visit.
  const body = layout.match(/const pageHeaders = ref\(0\)[\s\S]*?\n\}\)\n/)[0]
  const shell = new Function('ref', 'computed', 'provide', 'planoShellKey', 'planoPages', 'page', 'crumbs', 'isDark', 'navAreas', 'liveInbox', 'unreadNotificationCount', 'router', 'toast', 'refreshInbox', `${body}; return { pageHeaders, ownsCanvas, headerTitle }`)
  let provided
  const isDark = { value: false }
  const navAreas = { value: [{ key: 'home' }] }
  const liveInbox = { value: null }
  const unreadNotificationCount = { value: 0 }
  const visits = []
  const warnings = []
  const syncs = []
  const router = { visit(url, options) { visits.push({ url, ...options }); options.onStart() } }
  const { pageHeaders, ownsCanvas, headerTitle } = shell((value) => ({ value }), (getter) => ({ get value() { return getter() } }), (_, api) => { provided = api }, Symbol('shell'), [], { component: 'Countries/Index' }, { value: [] }, isDark, navAreas, liveInbox, unreadNotificationCount, router, { warning: text => warnings.push(text) }, change => syncs.push(change))
  assert.equal(provided.areas, navAreas)
  assert.equal(provided.liveInbox, liveInbox)
  assert.equal(provided.unreadNotificationCount, unreadNotificationCount)
  let opened = 0
  provided.changeNotifications('/read', { id: 'notice', onSuccess: () => opened++ })
  provided.changeNotifications('/read-all')
  assert.equal(visits.length, 1)
  assert.equal(visits[0].method, 'post')
  assert.equal(provided.notificationChange.value, 'notice')
  assert.equal(visits[0].onNetworkError(), false)
  visits[0].onFinish()
  assert.match(warnings[0], /Ligação interrompida/)
  assert.equal(opened, 0)
  assert.equal(provided.notificationChange.value, null)
  assert.equal(visits.length, 1, 'an uncertain write is never submitted twice')
  assert.deepEqual(syncs, [{ mutated: true }])
  provided.changeNotifications('/clear-read', { method: 'delete' })
  assert.equal(visits[1].method, 'delete')
  assert.equal(provided.notificationChange.value, '/clear-read')
  visits[1].onFinish()
  provided.changeNotifications('/read', { onSuccess: () => opened++ })
  visits[2].onSuccess()
  visits[2].onFinish()
  assert.equal(opened, 1)
  assert.equal(syncs.length, 3)
  assert.equal(provided.isDark, isDark)
  const reports = read('Pages/VAPSamples/Reports.vue')
  assert.match(reports, /<DateTimePicker v-model="form.date_from"/)
  assert.match(reports, /<DateTimePicker v-model="form.date_to"/)
  assert.doesNotMatch(reports, /useTheme\(\)/)
  assert.match(read('Pages/Analytics/Board.vue'), /inject\(planoShellKey, null\)\?\.isDark/)
  const picker = read('Components/base/DateTimePicker.vue')
  assert.doesNotMatch(picker, /MutationObserver|localStorage/)
  for (const source of [read('Pages/Analytics/Board.vue'), picker]) {
    assert.doesNotMatch(source, /useTheme\(\)/)
  }
  assert.equal(ownsCanvas.value, false)
  provided.claim()
  assert.equal(ownsCanvas.value, true)

  // The header names the page; the name leaves with the header.
  provided.setTitle('Países')
  assert.equal(headerTitle.value, 'Países')
  provided.release()
  provided.release()
  assert.equal(pageHeaders.value, 0)
  assert.equal(ownsCanvas.value, false)
  assert.equal(headerTitle.value, '')
})

test('the header path keeps the shell area and never repeats it', () => {
  const header = read('Components/plano/PageHeader.vue')
  const body = header.match(/const path = computed\(\(\) => \{([\s\S]*?)\n\}\)/)[1]
  const path = (props, shellCrumbs) => new Function('props', 'shell', body)(props, { crumbs: { value: shellCrumbs } })
  const shellCrumbs = [{ title: 'Comercial', url: '/dashboard' }, { title: 'Área comercial', current: true }]

  assert.deepEqual(path({ crumbs: [], trail: [] }, shellCrumbs), shellCrumbs)
  assert.deepEqual(path({ crumbs: [{ title: 'Inventário' }], trail: [] }, shellCrumbs), [{ title: 'Inventário' }])
  assert.deepEqual(
    path({ crumbs: [], trail: [{ title: 'Clientes', url: '/customers' }, { title: 'Novo' }] }, shellCrumbs).map((crumb) => crumb.title),
    ['Comercial', 'Clientes', 'Novo'],
  )
  assert.deepEqual(
    path({ crumbs: [], trail: [{ title: 'Comercial' }, { title: 'Facturas' }] }, shellCrumbs).map((crumb) => crumb.title),
    ['Comercial', 'Facturas'],
  )
})

test('registers are a Plano queue: filter row, one panel, a selection bar', () => {
  const table = read('Components/records-table.vue')
  const selection = read('Components/select-action.vue')
  const catalogue = read('Components/catalogs/ReferenceCatalogManager.vue')

  assert.match(table, /<form class="pl-filter" role="search"/)
  assert.match(table, /class="pl-filter-input"/)
  assert.match(table, /<section class="pl-panel"/)
  assert.match(table, /<DataTable v-if="record\.data\.length" class="pl-stack-table">/)
  assert.match(table, /:data-label="\$t\(field\.name\)"/)
  assert.doesNotMatch(table, /md:hidden|hidden md:block/)
  assert.match(selection, /class="pl-selection"/)
  assert.match(catalogue, /<div class="pl-page" data-template="queue">/)
  assert.match(catalogue, /<PageHeader :trail="\[\{ title: kicker \}, \{ title \}\]"/)
  assert.match(catalogue, /<SlideOver v-if="isPanelOpen" size="narrow"/)
  assert.doesNotMatch(catalogue, /const metrics = computed/)
})

test('an empty query string does not read as an active filter', () => {
  const table = read('Components/records-table.vue')
  const initial = table.match(/const currentFilters = [\s\S]*?const query = reactive\([\s\S]*?\n\}\);/)[0]
  const active = table.match(/const hasActiveQuery = computed\(.*\);/)[0]
  const check = new Function('props', 'page', 'reactive', 'computed', [initial, active, 'return hasActiveQuery'].join('\n'))
  const state = (query, url = '/warehouses') => check({ query }, { url }, values => values, fn => fn())

  // Laravel serialises an empty query as [], whose `filter` is Array.prototype.filter.
  assert.equal(state([]), false)
  assert.equal(state(undefined), false)
  assert.equal(state({ date: { start: null, end: null } }), false)
  assert.equal(state({ search: 'água' }), true)
  assert.equal(state({ filter: 'trashed' }), true)
  assert.equal(state([], '/warehouses?filter=trashed'), true)
  assert.equal(state([], '/warehouses?search=água'), true)
  assert.equal(state([], '/warehouses?page=2'), false)
  assert.equal(state({ date: { start: '2026-10-01', end: null } }), true)
})

test('bulk actions offer only what the selection allows and ignore repeat clicks while pending', () => {
  const selection = read('Components/select-action.vue')
  const { descriptor } = parse(selection)
  const script = compileScript(descriptor, { id: 'selection-bar' }).content
  assert.match(script, /if \(action\.id === 'restore'\) return hasArchived\.value/)
  assert.match(script, /if \(action\.id === 'delete'\) return hasLive\.value/)

  const body = selection.match(/function executeAction\(actionId\) \{([\s\S]*?)\n\}\n/)[1]
  const emitted = []
  const execute = (props, actionId) => new Function('props', 'emit', 'actionId', body)(props, (...args) => emitted.push(args), actionId)
  execute({ processing: true, recordIds: [1] }, 'delete')
  execute({ processing: false, recordIds: [] }, 'delete')
  assert.deepEqual(emitted, [])
  execute({ processing: false, recordIds: [1] }, 'delete')
  assert.deepEqual(emitted, [['execute', 'delete']])
})

test('forms keep a single submit, in the next-step bar', () => {
  for (const path of ['Pages/Customers/Create.vue', 'Pages/Matrixes/Create.vue', 'Pages/Matrixes/Edit.vue', 'Pages/Parameters/Create.vue', 'Pages/Profiles/Edit.vue', 'Pages/Standards/Create.vue', 'Pages/CustomerRequests/Create.vue']) {
    const source = sources[path]
    assert.match(source, /<form class="pl-page/, path)
    assert.match(source, /<NextStepBar>/, path)
    assert.equal((source.match(/type="submit"/g) || []).length, 1, path)
  }
})

test('billing dossiers follow the dossier template and keep their handlers', () => {
  for (const [path, handlers] of [
    ['Pages/Invoices/Show.vue', ['downloadPDF', 'sendEmail', 'duplicateInvoice', 'editInvoice', 'recordPayment']],
    ['Pages/Quotes/Show.vue', ['downloadPDF', 'sendEmail', 'duplicateQuote', 'convertToInvoice', 'viewInvoice']],
  ]) {
    const source = sources[path]
    assert.match(source, /<div class="pl-page" data-template="dossier">/, path)
    assert.match(source, /class="pl-dossier-grid"/, path)
    assert.match(source, /<NextStepBar>/, path)
    assert.doesNotMatch(source, /bg-gradient|rounded-xl|text-gray-|\$router/, path)
    for (const handler of handlers) assert.match(source, new RegExp(`@click="${handler}"`), `${path} ${handler}`)
  }
})

test('page navigation keeps the filter and rejects the current, fractional and out-of-range pages', async () => {
  const source = read('Components/pagination.vue')
  const body = source.slice(source.indexOf('const location'), source.indexOf('</script>'))
  const props = reactive({ current_page: 14, last_page: 120 })
  const url = '/proposals?filter%5BglobalFilter%5D=luanda&page=14'
  const calls = []
  const { pages, loadPage, target } = new Function('props', 'usePage', 'router', 'ref', 'watch', 'computed',
    body + '\nreturn {pages, loadPage, target}')(props, () => ({ url }), { get: (...args) => calls.push(args) }, ref, watch, computed)
  assert.deepEqual(pages.value, [1, null, 13, 14, 15, null, 120])
  for (const page of [14, 0, -1, 120.5, 121, 2.5, '', null, NaN]) loadPage(page)
  assert.equal(calls.length, 0)
  loadPage(120)
  assert.deepEqual(calls, [[url, { page: 120 }, { preserveScroll: true, preserveState: false, replace: true }]])
  props.current_page = 120
  await nextTick()
  assert.equal(target.value, 120)
  assert.deepEqual(pages.value, [1, null, 119, 120])
  props.preserveState = true
  loadPage(119)
  assert.deepEqual(calls[1], [url, { page: 119 }, { preserveScroll: true, preserveState: true, replace: true }])
  assert.match(source, /total === 1 \? \$t\('gestlab\.pagination\.record'\)/)
  assert.match(source, /@keydown\.enter\.stop\.prevent="loadPage\(target\)"/)
})

test('every screen and shared part touched by the Plano pass compiles', () => {
  for (const [path, source] of Object.entries(sources)) {
    if (!bearing.has(path) && !/Components\/(records-table|select-action|select-filter|slide-over|vap-table\/table)\.vue$/.test(path)) continue
    const { descriptor, errors } = parse(source, { filename: path })
    assert.deepEqual(errors, [], path)
    const script = descriptor.script || descriptor.scriptSetup ? compileScript(descriptor, { id: path }) : null
    const template = compileTemplate({ id: path, filename: path, source: descriptor.template.content, compilerOptions: { bindingMetadata: script?.bindings } })
    assert.deepEqual(template.errors, [], path)
  }
})

test('accessibility names and autocomplete values are unambiguous across the shared calculator page', () => {
  const inputs = ['ufc-calculation', 'water-uncertainty-calculator', 'confidence-interval'].map(name => sources[`Components/${name}.vue`]).join('\n')
  const ids = Array.from(inputs.matchAll(/ id="([^"]+)"/g), match => match[1])
  assert.ok(ids.length >= 9)
  assert.equal(ids.length, new Set(ids).size)
  assert.doesNotMatch(inputs, /\bautocomplete="(?!off")/)
  assert.equal(inputs.match(/:aria-label="`Remover valor /g).length, 2)
  assert.equal(inputs.match(/:aria-label="`Valor /g).length, 2)
  assert.match(sources['Pages/Formulas/IndexMB.vue'], /<PageHeader title=/)
})

test('KPI cells label facts with the kicker and pressable cells with the button label', () => {
  const offenders = []

  for (const [path, source] of Object.entries(sources)) {
    // A strip of facts: every label is a field label, never the button label.
    for (const [block] of source.matchAll(/<dl class="pl-cells[^"]*"[\s\S]*?<\/dl>/g)) {
      if (block.includes('pl-cell-label')) offenders.push(`${path}: dl.pl-cells uses .pl-cell-label`)
    }

    // The button label belongs to a cell that is a button or a link.
    for (const match of source.matchAll(/class="pl-cell-label"/g)) {
      const before = source.slice(Math.max(0, match.index - 400), match.index)
      const opener = before.lastIndexOf('class="pl-cell"') === -1 ? before.lastIndexOf('class="pl-cell ') : before.lastIndexOf('class="pl-cell"')
      const tag = before.slice(before.lastIndexOf('<', opener), opener)
      if (!/<(button|Link|a)\b/.test(tag)) offenders.push(`${path}: .pl-cell-label outside a pressable cell`)
    }
  }

  assert.deepEqual(offenders, [])
})
