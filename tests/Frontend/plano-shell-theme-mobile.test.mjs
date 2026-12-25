import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import { compileScript, compileTemplate, parse } from '@vue/compiler-sfc'
import { THEME_CHROME, applyThemeToDocument, resolveInitialDark } from '../../resources/js/Composables/useTheme.js'
import { activeNavigationHref, areaGlyphs, areaKeyForPath, bottomBarAreas, fitAreaStrip, navigationAreas } from '../../resources/js/Support/navigationAreas.js'

test('navigation highlights the actual route, including personal aliases and catalogue filters', () => {
  const links = [
    '/dashboard', '/users', '/users/help', '/notification-preferences', '/security',
    '/vap-inventory/orders', '/vap-inventory/transfers', '/vap-proposals', '/vap-proposals/templates',
    '/vap-inventory/items', '/vap-inventory/items?inventory_type=equipment', '/vap-inventory/items?inventory_type=material',
    '/counteranalysis', '/control-charts', '/occurrenceorigins', '/occurrencecategories', '/vap-samples/queue', '/vap-samples',
    '/vap-samples/internal-quality-control', '/vap-samples/reports', '/vap-samples/reports?sample_scope=internal_qc', '/maintenance/tasks',
  ]
  const areas = navigationAreas(links.map(href => ({ href: 'https://lims.test' + href, label: href })))
  for (const [key, url, target] of [
    ['home', '/users/profile?guia=1', '/security'],
    ['home', '/users/security?guia=1#two-factor', '/security'],
    ['home', '/users/help', '/users/help'],
    ['home', '/notification-preferences', '/notification-preferences'],
    ['admin', '/users/1/edit', '/users'],
    ['quality', '/occurrenceorigins/42/edit', '/occurrenceorigins'],
    ['quality', '/occurrencecategories', '/occurrencecategories'],
    ['quality', '/control-charts/21?point=163', '/control-charts'],
    ['quality', '/control-charts/21', '/control-charts'],
    ['analysis', '/counteranalysis', '/counteranalysis'],
    ['samples', '/vap-samples?edit=42', '/vap-samples'],
    ['samples', '/vap-samples/dashboard', '/vap-samples'],
    ['samples', '/vap-samples/queue?due=overdue', '/vap-samples/queue'],
    ['samples', '/vap-samples/internal-quality-control?sample=12', '/vap-samples/internal-quality-control'],
    ['samples', '/vap-samples/42', '/vap-samples/queue'],
    ['samples', '/vap-samples/reports?sample_scope=internal_qc', '/vap-samples/reports?sample_scope=internal_qc'],
    ['inventory', '/vap-inventory/items?guia=1&inventory_type=equipment', '/vap-inventory/items?inventory_type=equipment'],
    ['inventory', '/vap-inventory/items?inventory_type=material&page=2', '/vap-inventory/items?inventory_type=material'],
    ['inventory', '/vap-inventory/items?search=Luanda', '/vap-inventory/items'],
    ['inventory', '/maintenance-tasks/import', '/maintenance/tasks'],
    ['commercial', '/proposals/1/show', '/vap-proposals'],
    ['commercial', '/proposaltemplates', '/vap-proposals/templates'],
    ['commercial', '/proposalcomplianceagreements', '/vap-proposals'],
    ['inventory', '/iorders/2/show', '/vap-inventory/orders'],
    ['inventory', '/itransfers/7/edit', '/vap-inventory/transfers'],
  ]) {
    assert.equal(areaKeyForPath(url), key, url)
    assert.equal(activeNavigationHref(areas.find(area => area.key === key), url), 'https://lims.test' + target, url)
  }
  assert.equal(activeNavigationHref(areas[0], '/users/42'), null)
  assert.equal(areaKeyForPath('/proposals-old'), null)
  assert.equal(areaKeyForPath('/itransactiontypes'), 'inventory')
  assert.equal(areaKeyForPath('/messages/create'), 'home')
  assert.equal(activeNavigationHref(null, '/dashboard'), null)
  assert.equal(areas.flatMap(a => a.sections.flatMap(section => section.items)).length, links.length)
})

const read = (path) => readFileSync(new URL(`../../${path}`, import.meta.url), 'utf8')

const layout = read('resources/js/Shared/Layouts/Layout.vue')
const portalLayout = read('resources/js/Shared/Layouts/PortalLayout.vue')
const areaBar = read('resources/js/Shared/Navigation/area-bar.vue')
const sidebar = read('resources/js/Shared/Navigation/app-sidebar.vue')
const appBlade = read('resources/views/app.blade.php')
const appCss = read('resources/css/app.css')

const areas = ['home', 'samples', 'analysis', 'certificates', 'commercial', 'inventory', 'quality', 'admin'].map((key) => ({ key }))

test('shell files compile', () => {
  for (const [filename, source] of [['Layout.vue', layout], ['PortalLayout.vue', portalLayout], ['area-bar.vue', areaBar], ['app-sidebar.vue', sidebar]]) {
    const { descriptor, errors } = parse(source, { filename })
    assert.deepEqual(errors, [])
    compileScript(descriptor, { id: filename })
    assert.deepEqual(compileTemplate({ source: descriptor.template.content, filename, id: filename }).errors, [])
  }
})

test('the phone bar keeps the first four areas when the current area is among them', () => {
  assert.deepEqual(bottomBarAreas(areas, 'samples').map((area) => area.key), ['home', 'samples', 'analysis', 'certificates'])
  assert.deepEqual(bottomBarAreas(areas, null).map((area) => area.key), ['home', 'samples', 'analysis', 'certificates'])
})

test('the phone bar gives its last slot to the current area when it is further along', () => {
  assert.deepEqual(bottomBarAreas(areas, 'inventory').map((area) => area.key), ['home', 'samples', 'analysis', 'inventory'])
  assert.deepEqual(bottomBarAreas(areas, 'unknown').map((area) => area.key), ['home', 'samples', 'analysis', 'certificates'])
  assert.deepEqual(bottomBarAreas(areas.slice(0, 2), 'samples').map((area) => area.key), ['home', 'samples'])
})

test('every area has a glyph and a short name that fits the phone bar', () => {
  for (const { key } of areas) {
    assert.ok(areaGlyphs[key]?.icon, `${key} has a glyph`)
    assert.ok(areaGlyphs[key].short.length <= 10, `${key} short name fits`)
  }
})

test('light stays the default; dark is only an explicit choice', () => {
  assert.equal(resolveInitialDark(null, null), false)
  assert.equal(resolveInitialDark(null, 'dark'), true)
  assert.equal(resolveInitialDark('light', 'dark'), false)
  assert.equal(resolveInitialDark('dark', null), true)
})

test('applying a theme also recolours the browser chrome to the shell canvas', () => {
  const meta = { content: '#ffffff', setAttribute(name, value) { this[name] = value } }
  const root = { dataset: {}, classes: new Set(), classList: { toggle(name, on) { on ? root.classes.add(name) : root.classes.delete(name) } } }
  globalThis.document = { documentElement: root, querySelector: (selector) => (selector === 'meta[name="theme-color"]' ? meta : null) }

  try {
    applyThemeToDocument(true)
    assert.equal(root.dataset.theme, 'dark')
    assert.ok(root.classes.has('dark'))
    assert.equal(meta.content, THEME_CHROME.dark)

    applyThemeToDocument(false)
    assert.equal(root.dataset.theme, 'light')
    assert.equal(meta.content, THEME_CHROME.light)
  } finally {
    delete globalThis.document
  }

  assert.match(appCss, new RegExp(`--paper: ${THEME_CHROME.light};`))
  assert.match(appCss, new RegExp(`--ink: ${THEME_CHROME.dark};`))
  assert.match(appBlade, new RegExp(`dark \\? '${THEME_CHROME.dark}' : '${THEME_CHROME.light}'`))
})

test('the theme toggle is one tap away in the staff bar and the portal header', () => {
  assert.match(areaBar, /class="ds-icon-button pl-theme"[\s\S]*?:aria-pressed="props.isDark"[\s\S]*?@click="emit\('toggle-theme'\)"/)
  assert.match(portalLayout, /:aria-pressed="isDark"[\s\S]*?@click="toggleTheme"/)
  assert.match(portalLayout, /isThemeShortcut\(event\)/)
})

test('phones keep pinch-zoom and get 16px fields so focusing a field does not zoom the page', () => {
  assert.doesNotMatch(appBlade, /maximum-scale|user-scalable/)
  assert.match(appCss, /--type-lead: 1rem;/)
  assert.match(appCss, /@media \(pointer: coarse\) \{\n  :root \{[^}]*--ds-field-font-size: var\(--type-lead\);/)
  assert.match(appCss, /font-size: var\(--ds-field-font-size\) !important;/)
})

test('phone navigation carries glyphs, the primary action and room for the safe area', () => {
  assert.match(layout, /v-for="area in phoneAreas"/)
  assert.match(layout, /<component :is="areaGlyphs\[area\.key\]\?\.icon"/)
  assert.match(sidebar, /v-if="canReceiveSamples"[^>]*class="ds-button ds-button-primary pl-side-receive"/)
  assert.match(portalLayout, /<nav class="pl-bottom"/)
  assert.match(portalLayout, /ds-button ds-button-primary mx-4 mb-2 justify-between/)
  assert.match(appCss, /--bottombar-height: calc\(60px \+ env\(safe-area-inset-bottom\)\);/)
  assert.match(appCss, /\.pl-main \{ padding-bottom: var\(--bottombar-height\); \}/)
})

test('areas that do not fit move to a "more areas" list of links instead of a hidden scroll', () => {
  assert.match(areaBar, /<nav class="pl-areas" aria-label="Áreas">/)
  assert.match(areaBar, /:data-overflow="isKept\(index\) \? undefined : ''"/)
  assert.match(areaBar, /aria-controls="more-areas"/)
  assert.match(areaBar, /:aria-expanded="moreOpen \? 'true' : 'false'"/)
  assert.match(areaBar, /:aria-label="`Mais áreas \(\$\{overflowAreas\.length\}\)`"/)
  assert.match(areaBar, /<ul v-show="moreOpen" id="more-areas" class="ds-floating-panel pl-more-panel">/)
  assert.match(areaBar, /fitAreaStrip\(widths, roomWithMore \+ moreWidth, roomWithMore, activeIndex\)/)
  assert.match(areaBar, /watch\(\(\) => \[props\.activeAreaKey, props\.areas\.length\]/)
  // Navigation, not an application menu: plain links in the Tab order.
  assert.doesNotMatch(areaBar, /role="menu"|role="menuitem"/)
  assert.doesNotMatch(areaBar, /data-more-after|scrollLeft/)
  assert.match(appCss, /\.pl-top:not\(\.is-measuring-areas\) \.pl-area\[data-overflow\]/)
  assert.match(appCss, /\.pl-areas-strip \{[^}]*overflow-x: clip;/)
})

test('on phones the next-step bar keeps one row for a single action and drops back-to-list links', () => {
  assert.match(read('resources/js/Components/toast-list.vue'), /class="pl-toast-stack /)
  assert.match(appCss, /html:has\(\.pl-nextbar\) \.pl-toast-stack \{ bottom: calc\(var\(--nextbar-height\)/)
  assert.match(appCss, /html:has\(\.pl-nextbar\) \.pl-toast-stack \{ top: var\(--topbar-height\); bottom: auto;/)
  assert.match(appCss, /\.pl-nextbar \{ display: grid; grid-template-columns: minmax\(0, 1fr\) auto;/)
  assert.match(appCss, /\.pl-nextbar-text \{ display: -webkit-box; overflow: hidden; -webkit-box-orient: vertical; -webkit-line-clamp: 3;/)
  assert.match(appCss, /\.pl-nextbar \.pl-nextbar-back \{ display: none; \}/)
  assert.match(appCss, /\.pl-nextbar-actions:has\(> :nth-child\(2 of :not\(\.pl-nextbar-back\)\)\) \{ grid-column: 1 \/ -1; width: 100%; \}/)
  assert.match(read('resources/js/Pages/VAPSamples/Show.vue'), /class="ds-button ds-button-quiet pl-nextbar-back">Voltar à fila</)
  assert.match(read('resources/js/Pages/Inventory/Show.vue'), /class="ds-button ds-button-quiet pl-nextbar-back">Voltar ao registo</)
})

test('phone record cards leave out fields with nothing recorded', () => {
  const register = read('resources/js/Components/records-table.vue')
  assert.match(register, /:data-blank="index > 0 && isBlankCell\(field, row\) \? '' : undefined"/)
  assert.match(register, /if \(slots\[`cell-\$\{field\.value\}`\]\) \{\n {4}return false;/)
  assert.match(appCss, /\.pl-stack-table > tbody > tr > td\[data-blank\] \{ display: none; \}/)
})

test('the area strip keeps every area that fits, in order, and never hides the current one', () => {
  const widths = [60, 100, 80, 120, 110, 100, 100, 70]

  assert.deepEqual(fitAreaStrip(widths, 800, 750, 0), [0, 1, 2, 3, 4, 5, 6, 7])
  assert.deepEqual(fitAreaStrip(widths, 500, 452, 1), [0, 1, 2, 3])
  assert.deepEqual(fitAreaStrip(widths, 500, 452, -1), [0, 1, 2, 3])
  // The current area is past the fold: the areas just before it give way first.
  assert.deepEqual(fitAreaStrip(widths, 500, 452, 6), [0, 1, 2, 6, 7])
  assert.deepEqual(fitAreaStrip(widths, 500, 452, 7), [0, 1, 2, 3, 7])
  // Sub-pixel widths that only just fit still count as fitting.
  assert.deepEqual(fitAreaStrip([100.3, 100.3], 200.9, 160, 0), [0, 1])
  // A current area wider than the room still keeps its place.
  assert.deepEqual(fitAreaStrip([300, 300], 400, 250, 1), [1])
})

const cell = (text = '', { colSpan = 1, rowSpan = 1, hidden = '' } = {}) => ({
  textContent: `${text}${hidden}`,
  colSpan,
  rowSpan,
  dataset: {},
  querySelectorAll: (selector) => (selector === '.sr-only' && hidden ? [{ textContent: hidden }] : []),
})
const fakeTable = (headers, rows, classes = []) => ({
  classList: { contains: (name) => classes.includes(name) },
  tHead: { rows: headers ? [{ cells: headers }] : [] },
  tBodies: [{ rows: rows.map((cells) => ({ cells })) }],
})

test('a phone table labels each cell with its column and makes the first named column the title', async () => {
  const { labelStackedCells } = await import('../../resources/js/Support/stackedTable.js')
  const row = [cell(), cell('SMP-1'), cell('Água'), cell()]
  const table = fakeTable([cell('', { hidden: 'Seleccionar' }), cell('Código'), cell('Amostra'), cell('', { hidden: 'Consulta' })], [row])

  assert.equal(labelStackedCells(table), true)
  assert.deepEqual(row.map((item) => item.dataset.cell), ['action', 'title', 'field', 'action'])
  assert.deepEqual(row.map((item) => item.dataset.label), ['', 'Código', 'Amostra', ''])
})

test('a row spanning the table reads as a note, not a record', async () => {
  const { labelStackedCells } = await import('../../resources/js/Support/stackedTable.js')
  const empty = cell('Sem registos', { colSpan: 3 })

  assert.equal(labelStackedCells(fakeTable([cell('A'), cell('B'), cell('C')], [[empty]])), true)
  assert.equal(empty.dataset.cell, 'note')
})

test('matrices, self-stacking registers and headless tables keep their grid', async () => {
  const { labelStackedCells } = await import('../../resources/js/Support/stackedTable.js')
  const untouched = [cell('1'), cell('2')]

  assert.equal(labelStackedCells(fakeTable([cell('Leitura', { colSpan: 2 })], [untouched])), false)
  assert.equal(labelStackedCells(fakeTable([cell('A'), cell('B')], [untouched], ['pl-stack-table'])), false)
  assert.equal(labelStackedCells(fakeTable(null, [untouched])), false)
  assert.equal(labelStackedCells(null), false)
  assert.deepEqual(untouched.map((item) => item.dataset.cell), [undefined, undefined])

  for (const path of ['resources/js/Components/Calibration/scale-calibration-table.vue', 'resources/js/Components/Chemistry/microbial-count.vue', 'resources/js/Pages/Worksheets/Edit.vue']) {
    assert.match(read(path), /<DataTable[^>]*:stack="false"/, path)
  }
})

test('phone records reserve a selection column and keep the page checkbox visible to keyboard users', () => {
  const records = read('resources/js/Components/records-table.vue')
  assert.match(records, /<th scope="col" class="md:w-10">/)
  assert.match(appCss, /\.pl-stack-table input\.ds-checkbox[^}]*width: 24px !important; height: 24px !important;/)
  assert.match(records, /<label class="pl-stack-select">\s*<span class="md:sr-only">{{ \$t\("gestlab.general.buttons.select_all"\) }}/)
  assert.match(records, /:indeterminate="selectedRecordIds.length > 0 && !allVisibleSelected"/)
  assert.match(records, /<td class="pl-stack-check">\s*<label>\s*<CheckboxInput/)
  assert.doesNotMatch(appCss, /\.pl-stack-table > thead \{[^}]*clip-path:|td\.pl-stack-check \{[^}]*position: absolute/)
  assert.match(appCss, /\.pl-stack-table > tbody > tr \{[^}]*grid-template-columns: minmax\(0, 1fr\) 48px;/)
  assert.match(appCss, /td\.pl-stack-check \{[^}]*grid-area: 1 \/ 2;/)
  assert.match(appCss, /td\.pl-stack-check \+ td \{ grid-area: 1 \/ 1;/)
  assert.match(appCss, /\.pl-stack-check label \{[^}]*min-height: 44px;/)
})

test('stacked rows release the layered table and utility rules that would keep them in a grid', () => {
  assert.match(appCss, /@layer base \{\n  @media \(max-width: 639px\) \{\n    \.ds-data-table\[data-stack\] > tbody > tr > td \{ max-width: none !important;[^}]*padding: 0 !important;[^}]*white-space: normal !important; \}/)
  assert.match(appCss, /@media \(hover: none\) \{\n  \.pl-row-go \{ opacity: 1; \}/)
  assert.match(read('resources/js/Components/tables/DataTable.vue'), /:data-stack="stackable \|\| undefined"/)
})

test('breadcrumb links have a minimum target and field errors use legible sentence case', () => {
  assert.match(appCss, /\.pl-crumbs a \{[^}]*min-width: 24px; min-height: 24px/)
  assert.match(appCss, /\.ds-field-error \{[^}]*var\(--type-body\)[^}]*text-transform: none;[^}]*overflow-wrap: anywhere;/)
  for (const page of ['Media/Index', 'Media/Create']) {
    assert.match(read('resources/js/Pages/' + page + '.vue'), /<template>\s*<div class="pl-page">/)
  }
})

test('phone status filters wrap, preserve selection and never hide choices beyond the viewport', () => {
  assert.match(appCss, /\.pl-filters \{ display: flex; flex-wrap: wrap;/)
  assert.match(appCss, /\.pl-filters > button\.pl-cell \{[^}]+min-height: 44px/)
  const cells = read('resources/js/Components/plano/StateCells.vue')
  assert.match(cells, /:aria-pressed="props.modelValue === item.key"/)
  assert.doesNotMatch(cells, /scrollLeft|layout-id/)
})

test('the chart palette keeps neighbouring series apart; the builder flags confusable choices', async () => {
  const { categoricalPalette } = await import('../../resources/js/Support/charts.js')
  const { confusablePairs, colourDistance } = await import('../../resources/js/Support/colourDistance.js')

  for (const palette of [categoricalPalette.light, categoricalPalette.dark]) {
    assert.deepEqual(confusablePairs(palette.map((color, index) => ({ name: `s${index}`, color }))), [])
  }

  assert.deepEqual(confusablePairs([{ name: 'Entradas', color: '#008300' }, { name: 'Saídas', color: '#eb6834' }]), [{ first: 'Entradas', second: 'Saídas', reason: 'cvd' }])
  assert.deepEqual(confusablePairs([{ name: 'A', color: '#087cf0' }, { name: 'B', color: '#0a7ef2' }]), [{ first: 'A', second: 'B', reason: 'normal' }])
  assert.equal(Math.round(colourDistance('#000000', '#ffffff')), 100)
})

test('dossier steps stack within narrow panels and stay readable above the action bar', () => {
  assert.match(appCss, /\.pl-journey \{[^}]*container-type: inline-size/)
  assert.match(appCss, /@container \(width < 52rem\) \{\s*\.pl-step \{[^}]*grid-column: 1 \/ -1/)
  assert.match(appCss, /html:has\(\.pl-nextbar\) \{ scroll-padding-bottom: calc\(var\(--bottombar-height\)/)
})

test('first render uses the active language, local preloaded type and the chosen action colour', () => {
  const app = read('resources/js/app.js')
  assert.match(app, /await new Promise[\s\S]*app.use\(i18nVue[\s\S]*onLoad:[\s\S]*ready\(\)[\s\S]*\.mount\(el\)/)
  assert.match(app, /document.documentElement.lang = "pt-AO"/)
  assert.match(app, /progress: false/)
  assert.match(app, /document\.createElement\('progress'\)[\s\S]*progress\.className = 'pl-navigation-progress'/)
  assert.match(appCss, /\.pl-navigation-progress \{[^}]*color: var\(--pl-accent-text\);/)
  assert.match(appCss, /prefers-reduced-motion: no-preference\) \{\s*\.pl-navigation-progress:indeterminate/)
  for (const family of ['tasa-orbiter', 'geist-mono']) {
    assert.ok(appBlade.includes(`Vite::asset('resources/fonts/${family}/${family}-latin-wght-normal.woff2')`))
  }
})

test('sample shortcuts and tags distinguish the current task and keep scientific case', () => {
  assert.match(areaBar, /receiving \? route\('vap_samples.queue'\) : route\('vap_samples.index'\)/)
  assert.match(areaBar, /:aria-label="receiving \? 'Fila de amostras' : 'Receber amostra'"/)
  assert.match(sidebar, /lab-context.switch.*preserveState: false/)
  assert.match(appCss, /\.ds-chip \{[^}]*text-transform: none;[^}]*overflow-wrap: anywhere;/)
})

test('reduced motion removes entry animations, delayed transitions and smooth scrolling', () => {
  const overrides = appCss.slice(appCss.lastIndexOf('@media (prefers-reduced-motion: reduce)'))
  assert.match(overrides, /animation: none !important;/)
  assert.match(overrides, /transition: none !important;/)
  assert.match(overrides, /scroll-behavior: auto !important;/)
})
