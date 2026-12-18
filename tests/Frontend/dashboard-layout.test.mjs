import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { dropIndex, moveBlock, moveBlockTo, normalizeOrder, positionAnnouncement, sameOrder } from '../../resources/js/Support/dashboardLayout.js'

const read = (path) => readFileSync(new URL(`../../${path}`, import.meta.url), 'utf8')
const grid = read('resources/js/Components/plano/DashboardGrid.vue')
const motion = read('resources/js/Support/motion.js')
const composable = read('resources/js/Composables/useDashboardLayout.js')
const css = read('resources/css/app.css')
const serverEnum = read('app/Enums/DashboardLayout.php')

test('a saved order keeps known blocks, drops retired ones and appends new ones in default order', () => {
  assert.deepEqual(normalizeOrder(null, ['flow', 'queue', 'stock']), ['flow', 'queue', 'stock'])
  assert.deepEqual(normalizeOrder(['stock', 'flow'], ['flow', 'queue', 'stock']), ['stock', 'flow', 'queue'])
  assert.deepEqual(normalizeOrder(['cost', 'queue', 'queue', 'flow'], ['flow', 'queue']), ['queue', 'flow'])
  assert.deepEqual(normalizeOrder('queue', ['flow', 'queue']), ['flow', 'queue'])
  assert.equal(sameOrder(['a', 'b'], ['a', 'b']), true)
  assert.equal(sameOrder(['a', 'b'], ['b', 'a']), false)
})

test('moving a block stays inside the dashboard', () => {
  const order = ['flow', 'queue', 'stock']
  assert.deepEqual(moveBlock(order, 'queue', -1), ['queue', 'flow', 'stock'])
  assert.deepEqual(moveBlock(order, 'queue', 1), ['flow', 'stock', 'queue'])
  assert.deepEqual(moveBlock(order, 'flow', -1), order)
  assert.deepEqual(moveBlock(order, 'stock', 5), order)
  assert.deepEqual(moveBlock(order, 'missing', 1), order)
  assert.deepEqual(moveBlockTo(order, 'flow', 2), ['queue', 'stock', 'flow'])
  assert.deepEqual(moveBlockTo(order, 'stock', 0), ['stock', 'flow', 'queue'])
})

test('the drop place follows the nearest block in reading order, in one column or two', () => {
  const column = [
    { left: 0, top: 0, width: 600, height: 100 },
    { left: 0, top: 124, width: 600, height: 100 },
  ]
  assert.equal(dropIndex({ x: 300, y: 20 }, column), 0)
  assert.equal(dropIndex({ x: 300, y: 80 }, column), 1)
  assert.equal(dropIndex({ x: 300, y: 150 }, column), 1)
  assert.equal(dropIndex({ x: 300, y: 400 }, column), 2)
  assert.equal(dropIndex({ x: 300, y: 10 }, []), 0)

  const twoColumns = [
    { left: 0, top: 0, width: 288, height: 200 },
    { left: 312, top: 0, width: 288, height: 200 },
    { left: 0, top: 224, width: 600, height: 120 },
  ]
  assert.equal(dropIndex({ x: 340, y: 100 }, twoColumns), 1)
  assert.equal(dropIndex({ x: 560, y: 100 }, twoColumns), 2)
  assert.equal(dropIndex({ x: 40, y: 100 }, twoColumns), 0)
  assert.equal(dropIndex({ x: 300, y: 330 }, twoColumns), 3)
})

test('each move is read out once, with the block and its new place', () => {
  assert.equal(positionAnnouncement('Na sua bancada', ['queue', 'flow'], 'queue'), 'Na sua bancada: posição 1 de 2.')
  assert.match(grid, /<p class="sr-only" role="status">\{\{ announcement \}\}<\/p>/)
  assert.match(grid, /announceTimer = setTimeout\(\(\) => \{ announcement.value = message \}, 500\)/)
  assert.match(grid, /announce\('Movimento cancelado\.'\)/)
})

test('arranging works without dragging: named move buttons, focus kept, content inert while arranging', () => {
  assert.match(grid, /:aria-label="`Mover \$\{blockByKey\[key\]\?\.label\} para cima`"/)
  assert.match(grid, /:aria-label="`Mover \$\{blockByKey\[key\]\?\.label\} para baixo`"/)
  assert.match(grid, /:disabled="index === 0"/)
  assert.match(grid, /:disabled="index === current.length - 1"/)
  assert.match(grid, /\(pressed && !pressed.disabled \? pressed : other\)\?\.focus\(\{ preventScroll: true \}\)/)
  assert.match(grid, /<div class="pl-dash-content" :inert="editing \? '' : undefined">/)
  assert.match(grid, /doneButton.value\?\.focus\(\{ preventScroll: true \}\)/)
  assert.match(grid, /arrangeButton.value\?\.focus\(\{ preventScroll: true \}\)/)
  assert.match(grid, /if \(editing\) document.addEventListener\('keydown', onDocumentKeydown\)/)
  assert.match(grid, /closest\('\[role="dialog"\], \[role="menu"\], \[role="listbox"\], \.ds-floating-panel'\)/)
})

test('the pointer drags the real block by its grip, captured, one pointer at a time', () => {
  assert.match(grid, /<span class="pl-dash-handle" aria-hidden="true"[^>]*@pointerdown="startDrag\(\$event, key\)"/)
  assert.match(grid, /event.button !== 0 \|\| dragging.value \|\| !props.editing/)
  assert.match(grid, /handle.setPointerCapture\?\.\(event.pointerId\)/)
  assert.match(grid, /event.pointerId !== drag.pointerId/)
  assert.match(grid, /drag.item.style.translate = `\$\{dx\}px \$\{dy\}px`/)
  assert.match(grid, /element.offsetLeft, top: element.offsetTop/)
  assert.match(grid, /requestAnimationFrame\(autoscroll\)/)
  assert.match(css, /\.pl-dash-handle \{[^}]*cursor: grab; touch-action: none; -webkit-user-select: none; user-select: none;/)
  assert.match(css, /\.is-dragging-block, \.is-dragging-block \* \{ cursor: grabbing;/)
  assert.match(css, /@media \(forced-colors: active\) \{\n  \.pl-dash-drop \{ background: Highlight; \}/)
})

test('blocks travel with Motion springs and stay still for reduced motion', () => {
  assert.match(motion, /import \{ animate \} from 'motion'/)
  assert.match(motion, /layout: \{ type: 'spring', visualDuration: 0\.32, bounce: 0\.12 \}/)
  assert.match(motion, /prefers-reduced-motion: reduce/)
  assert.match(motion, /if \(prefersReducedMotion\(\)\) return/)
  assert.match(motion, /animate\(element, \{ x: \[x, 0\], y: \[y, 0\] \}, transition\)/)
  assert.match(grid, /await animateReflow\(blockElements, async \(\) => \{/)
  assert.match(grid, /delay: stagger\(0\.03\)/)
  assert.match(css, /@media \(prefers-reduced-motion: reduce\) \{\n  \.pl-dash-block \{ transition: none; \}/)
})

test('a layout is saved per person and can be reset', () => {
  assert.match(composable, /fetch\(`\/user\/dashboard-layouts\/\$\{encodeURIComponent\(dashboard\)\}`/)
  assert.match(composable, /send\('PUT', dashboard, \{ order: next \}\)/)
  assert.match(composable, /send\('DELETE', dashboard\)/)
  assert.match(composable, /'X-CSRF-TOKEN': token/)
  assert.match(composable, /page.props.auth\?\.user\?\.dashboard_layouts\?\.\[dashboard\]/)
})

test('every arrangeable dashboard offers only the blocks the server accepts', () => {
  const serverBlocks = Object.fromEntries([...serverEnum.matchAll(/self::(\w+) => \[([^\]]*)\]/g)].map(([, name, list]) => [name, [...list.matchAll(/'([^']+)'/g)].map((match) => match[1])]))
  const pages = [
    ['resources/js/Pages/LaboratoryWorkbench.vue', 'today', 'TODAY'],
    ['resources/js/Pages/VAPMaintenance/Dashboard.vue', 'maintenance', 'MAINTENANCE'],
    ['resources/js/Pages/Admin/Notifications/Analytics.vue', 'notification-analytics', 'NOTIFICATION_ANALYTICS'],
  ]

  for (const [path, dashboard, enumCase] of pages) {
    const page = read(path)
    assert.match(page, new RegExp(`useDashboardLayout\\('${dashboard}'`), path)
    assert.match(serverEnum, new RegExp(`case ${enumCase} = '${dashboard}';`), path)
    const blocks = page.match(/const \w+Blocks = (?:computed\(\(\) => )?\[([\s\S]*?)\n\]/)?.[1] ?? ''
    const pageKeys = [...blocks.matchAll(/\{ key: '([^']+)', label: '[^']+'/g)].map((match) => match[1])
    assert.deepEqual(pageKeys, serverBlocks[enumCase], path)
    for (const key of pageKeys) assert.match(page, new RegExp(`<template #${key}>`), `${path} #${key}`)
    assert.match(page, /<DashboardGrid[\s\S]*v-model:editing="arranging"[\s\S]*@reorder="save\w+Layout"[\s\S]*@reset="reset\w+Layout"/, path)
  }
})

test('the analytics board arranges its charts through the board reorder route', () => {
  const board = read('resources/js/Pages/Analytics/Board.vue')
  assert.match(board, /<template v-for="\(chart, index\) in charts" :key="chart.id" #\[`chart-\$\{chart.id\}`\]>/)
  assert.match(board, /:resettable="false"/)
  assert.match(board, /router.patch\(route\('analytics.charts.reorder'\), \{ order: order.map\(\(key\) => Number\(key.replace\('chart-', ''\)\)\) \}/)
})
