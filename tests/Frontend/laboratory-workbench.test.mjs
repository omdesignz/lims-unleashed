import assert from 'node:assert/strict'
import { existsSync, readFileSync } from 'node:fs'
import test from 'node:test'
import toast from '../../resources/js/Stores/toast.js'
import { notificationInbox, notificationTarget } from '../../resources/js/lib/notificationInbox.js'
import { buildBrandingCssVariables, contrastingText, hexColour, initials } from '../../resources/js/Utils/brandingPalette.js'

const read = (path) => readFileSync(new URL(`../../resources/js/${path}`, import.meta.url), 'utf8')

test('an inbox item and its live alert share the same local action destination', () => {
  const origin = 'https://lab.test'
  for (const key of ['action_url', 'need_url', 'analysis_url', 'collection_url', 'worksheet_url', 'url']) {
    assert.equal(notificationTarget({ [key]: '/review/12?step=3#notes' }, origin), origin + '/review/12?step=3#notes')
  }
  assert.equal(notificationTarget({ action_url: origin + '/dashboard', need_url: '/other' }, origin), origin + '/dashboard')
  for (const target of [null, '', 'https://other.test/', '//other.test/', 'javascript:void(0)', 'https://guest@lab.test/', 'https://[']) {
    assert.equal(notificationTarget({ action_url: target }, origin), null)
  }
})

function liveSession(t) {
  const values = new Map()
  const storage = { getItem: key => values.get(key), setItem: (key, value) => values.set(key, value) }
  for (const [key, value] of Object.entries({ window: new EventTarget(), document: new EventTarget(), sessionStorage: storage })) {
    const previous = Object.getOwnPropertyDescriptor(globalThis, key)
    Object.defineProperty(globalThis, key, { value, configurable: true })
    t.after(() => previous ? Object.defineProperty(globalThis, key, previous) : delete globalThis[key])
  }
  const received = []
  const discarded = []
  const updates = []
  const requests = []
  const responses = []
  const view = { page: 1, invalid: false }
  const snapshot = (alerts, extra = {}) => ({
    ok: true, status: 200, json: async () => ({ user_id: 81, session: 'visit', unread: alerts.length, alerts, ...extra }),
  })
  t.mock.method(globalThis, 'fetch', async (url, options) => {
    requests.push({ url: new URL(url), ...options })
    return responses.shift()
  })
  function open() {
    const inbox = notificationInbox({
      userId: 81, session: 'visit', endpoint: 'https://lab.test/notifications/live',
      currentPage: () => view.page, update: data => updates.push(data),
      notify: (message, display) => received.push({ ...message, display }),
      discard: ids => discarded.push(...ids),
      invalidate() { view.invalid = true; inbox.stop() },
    })
    t.after(inbox.stop)
    return inbox
  }
  return { open, view, received, discarded, updates, requests, responses, snapshot, values }
}

test('reconnect walks every recovery page and only acknowledges visible notifications across a reload', async t => {
  const { open, received, updates, requests, responses, snapshot, values } = liveSession(t)
  const messages = Array.from({ length: 7 }, (_, i) => ({ id: 'id-' + i, title: 'Mesmo título', message: 'Privado' }))
  const inbox = open()
  responses.push(snapshot(messages.slice(0, 4), { next: 'cursor' }), snapshot(messages.slice(4), { unread: 7 }))
  await inbox.refresh()
  assert.deepEqual(received.map(entry => entry.id), messages.map(entry => entry.id))
  assert.equal(requests[1].url.searchParams.get('cursor'), 'cursor')
  assert.equal(requests[1].url.searchParams.get('page'), '1')
  assert.equal(requests[1].cache, 'no-store')
  assert.deepEqual(updates.map(data => data.unread), [7])
  assert.equal(values.size, 0)
  received[0].display()
  received[1].display()
  assert.deepEqual([...values.values()], ['id-0,id-1'])
  for (const message of messages) inbox.receive(message)
  assert.equal(requests.length, 2)
  inbox.stop()
  received[2].display()
  const resumed = open()
  responses.push(snapshot(messages), snapshot(messages))
  await resumed.refresh()
  await resumed.refresh()
  assert.deepEqual(received.slice(7).map(entry => entry.id), messages.slice(2).map(entry => entry.id))
  assert.deepEqual(updates.map(data => data.unread), [7, 7, 7])
})

test('a stored notice waits for its database worker and a live-only notice never increments the inbox', async t => {
  const { open, received, updates, requests, responses, snapshot } = liveSession(t)
  t.mock.timers.enable({ apis: ['setTimeout'] })
  const inbox = open()
  const notice = { id: 'queued' }
  responses.push(snapshot([]), snapshot([notice]))
  inbox.receive(notice)
  inbox.receive(notice)
  await new Promise(resolve => setImmediate(resolve))
  assert.equal(requests.length, 1)
  assert.equal(received.length, 0)
  assert.equal(updates[0].unread, 0)
  t.mock.timers.tick(400)
  await new Promise(resolve => setImmediate(resolve))
  const ephemeral = { id: 'ephemeral', stored: false }
  responses.push(snapshot([notice, ephemeral], { unread: 1 }))
  inbox.receive(ephemeral)
  inbox.receive(ephemeral)
  await new Promise(resolve => setImmediate(resolve))
  assert.deepEqual(received.map(entry => entry.id), ['queued', 'ephemeral'])
  assert.deepEqual(updates.map(data => data.unread), [0, 1, 1])
  assert.equal(requests.length, 3)
})

test('navigation coalesces events during a slow response and ignores results for a detached account', async t => {
  const { open, view, received, updates, requests, responses, snapshot } = liveSession(t)
  const first = Promise.withResolvers()
  const inbox = open()
  responses.push(first.promise, snapshot([{ id: 'new' }]))
  const loading = inbox.refresh()
  view.page = 2
  inbox.pageChanged({ navigated: true })
  inbox.receive({ id: 'new' })
  window.dispatchEvent(new Event('online'))
  first.resolve(snapshot([{ id: 'stale' }]))
  await loading
  assert.deepEqual(requests.map(r => r.url.searchParams.get('page')), ['1', '2'])
  assert.deepEqual(received.map(entry => entry.id), ['new'])
  received[0].display()
  inbox.pageChanged({ navigated: false })
  assert.equal(requests.length, 2)
  const second = Promise.withResolvers()
  responses.push(second.promise)
  const detached = inbox.refresh()
  inbox.stop()
  second.resolve(snapshot([{ id: 'late' }]))
  await detached
  window.dispatchEvent(new Event('online'))
  document.dispatchEvent(new Event('visibilitychange'))
  assert.equal(requests.length, 3)
  assert.equal(requests[2].keepalive, true)
  assert.equal(requests[2].signal.aborted, true)
  assert.equal(received.length, 1)
  assert.equal(updates.length, 1)
})

test('expired or switched accounts invalidate the private channel without displaying the response', async t => {
  const { open, view, received, responses, snapshot, updates } = liveSession(t)
  for (const response of [{ status: 401 }, { status: 409 }, snapshot([{ id: 'other' }], { user_id: 9 }), snapshot([], { session: 'other' })]) {
    view.invalid = false
    responses.push(response)
    await open().refresh()
    assert.equal(view.invalid, true)
  }
  assert.equal(received.length, 0)
  assert.equal(updates.length, 0)
})

test('a read outside the inbox reconciles this badge and the other tab without rebroadcasting', async t => {
  const { open, view, requests, responses, snapshot, updates } = liveSession(t)
  view.page = null
  const messages = []
  const peer = new EventTarget()
  window.BroadcastChannel = class {
    constructor(name) { assert.equal(name, 'lims.notifications.81.visit') }
    addEventListener(...args) { peer.addEventListener(...args) }
    postMessage(value) { messages.push(value) }
    close() {}
  }
  const inbox = open()
  responses.push(snapshot([]), snapshot([]))
  inbox.pageChanged({ mutated: true })
  await new Promise(resolve => setImmediate(resolve))
  peer.dispatchEvent(new Event('message'))
  await new Promise(resolve => setImmediate(resolve))
  assert.deepEqual(messages, ['inbox'])
  assert.deepEqual(requests.map(request => request.url.search), ['', ''])
  assert.deepEqual(updates.map(data => data.unread), [0, 0])
})

test('only the presenting tab announces a live ID and the next tab picks up unshown cards', async t => {
  const { open, received, discarded, responses, snapshot, updates } = liveSession(t)
  let turn = Promise.resolve()
  window.navigator = { locks: { request: (name, { signal }, present) => {
    assert.equal(name, 'lims.notifications.81.visit')
    turn = turn.then(() => signal.aborted ? undefined : present())
    return turn
  } } }
  const first = open()
  const second = open()
  await new Promise(resolve => setImmediate(resolve))
  const notices = [{ id: 'one' }, { id: 'two' }]
  responses.push(snapshot(notices), snapshot(notices), snapshot(notices))
  await first.refresh()
  received[0].display()
  await second.refresh()
  assert.deepEqual(updates.map(data => data.unread), [2, 2])
  assert.deepEqual(received.map(item => item.id), ['one', 'two'])
  first.stop()
  await new Promise(resolve => setImmediate(resolve))
  assert.deepEqual(discarded, ['two'])
  assert.deepEqual(received.map(item => item.id), ['one', 'two', 'two'])
  received[2].display()
  responses.push(snapshot(notices))
  await second.refresh()
  assert.equal(received.length, 3)
})

test('a hidden tab defers presentation and a later read removes an unshown alert', async t => {
  const { open, received, discarded, responses, snapshot, updates } = liveSession(t)
  document.hidden = true
  const inbox = open()
  const notices = [{ id: 'one' }, { id: 'two' }]
  responses.push(snapshot(notices), snapshot(notices), snapshot([notices[0]]))
  await inbox.refresh()
  assert.equal(received.length, 0)
  assert.equal(updates[0].unread, 2)
  document.hidden = false
  document.dispatchEvent(new Event('visibilitychange'))
  await new Promise(resolve => setImmediate(resolve))
  assert.equal(received.length, 2)
  received[0].display()
  await inbox.refresh()
  assert.deepEqual(discarded, ['two'])
  assert.equal(updates.at(-1).unread, 1)
})

test('bursts keep distinct live IDs, preserve displayed cards and remove only the outgoing session', () => {
  toast.clear()
  const add = id => toast.add({ title: 'Aviso', notificationSession: 'visit', dedupeKey: id })
  const ids = Array.from({ length: 9 }, (_, i) => add('id-' + i))
  assert.equal(add('id-2'), ids[2])
  assert.deepEqual(toast.items.map(item => item.id), ids)
  assert.equal(toast.items[2].generation, 0)
  const saved = toast.success('Guardado')
  toast.remove(ids[0])
  assert.deepEqual(toast.items.slice(0, 2).map(item => item.id), ids.slice(1, 3))
  toast.clearNotifications('visit', new Set(['id-4']))
  assert.deepEqual(toast.items.map(item => item.id), [...ids.slice(1, 4), ...ids.slice(5), saved])
  toast.clearNotifications('visit')
  assert.deepEqual(toast.items.map(item => item.id), [saved])
  toast.clear()
})

test('messages from the server come from flash data, so going back or saving twice never hides or repeats one', () => {
  const stack = read('Components/toast-list.vue')
  assert.match(stack, /watch\(\(\) => page\.flash\?\.toast, item => \{\s+if \(item\) toast\.add\(item\)\s+\}, \{ immediate: true \}\)/)
  assert.doesNotMatch(stack, /page\.props/)
})

test('dismissed alerts stop accepting clicks before the next card appears and keep keyboard focus', () => {
  const stack = read('Components/toast-list.vue')
  assert.match(stack, /popover="manual"[\s\S]*role="region"\s+aria-label="Avisos"/)
  assert.match(stack, /showPopover\?\.\(\)/)
  assert.match(stack, /@leave="\(_card, done\) => done\(\)"/)
  assert.match(stack, /toast\.items\.slice\(0, 2\)/)
  assert.match(stack, /button === document\.activeElement/)
  assert.match(stack, /querySelector\('\[data-toast-close\]'\) \?\? priorFocus/)
  assert.match(stack, /next\.focus\(\{ preventScroll: true \}\)/)
  assert.match(read('Components/toast-list-item.vue'), /data-toast-close\s+[^>]*@mousedown\.prevent\s+@click="emit\('remove', \$event\.currentTarget\)/)
})

test('operational notices preserve urgent messages, coalesce repeated events and clear by local ID', () => {
  toast.clear()
  const urgent = toast.add({ id: 'server-key', priority: 'urgent', title: 'Rever', message: 'Verificação necessária' })
  assert.equal(toast.items[0].duration, 0)
  assert.equal(toast.add({ id: 'server-key', priority: 'urgent', title: 'Rever', message: 'Verificação necessária' }), urgent)
  assert.equal(toast.items[0].generation, 1)
  const saved = toast.success('Guardado')
  assert.equal(toast.success('Guardado'), saved)
  assert.notEqual(toast.error('Guardado'), saved)
  toast.warning('Prazo próximo')
  toast.info('Pedido recebido')
  toast.add({ title: 'Notificação', message: 'Local registado' })
  assert.equal(toast.items.length, 5)
  assert.equal(toast.items[0].id, urgent)
  assert.equal(toast.items[1].title, 'Local registado')
  assert.equal(toast.items[1].message, '')
  toast.remove(urgent)
  assert.equal(toast.items.length, 4)
  toast.clear()
  assert.doesNotMatch(read('app.js'), /vue-toastification/)
  assert.doesNotMatch(read('Components/toast-list-item.vue'), /setInterval|transition-\[width\]/)
  assert.match(read('Components/toast-list-item.vue'), /hovered \|\| focused \|\| document.hidden/)
  assert.match(read('Components/toast-list-item.vue'), /<div\s+class="pl-toast [^>]*:role="item.variant === 'error' \|\| item.priority === 'urgent' \? 'alert' : 'status'"/)
  assert.doesNotMatch(read('Components/toast-list.vue'), /router\.on|bottom-0/)
  assert.doesNotMatch(read('Components/toast-list.vue'), /opacity|transition-all/)
  assert.match(read('Components/toast-list.vue'), /motion-safe:transition-transform/)
  assert.match(read('Components/toast-list.vue'), /pl-toast-stack/)
  assert.match(read('../css/app.css'), /\.pl-toast-stack \{ bottom: var\(--bottombar-height\); \}/)
  const inbox = read('Pages/Notifications/Index.vue')
  assert.match(inbox, /flex-wrap" role="group" aria-label="Filtrar notificações nesta página"/)
  const filterButton = inbox.match(/<button\s+v-for="filter in filters"[^>]+>/)[0]
  assert.doesNotMatch(filterButton, /transition-(colors|all)/, 'theme changes must keep active filter text and background in sync')
})

test('brand colours choose readable foregrounds across the RGB colour space', () => {
  const luminance = (hex) => {
    const c = [1, 3, 5].map((offset) => parseInt(hex.slice(offset, offset + 2), 16) / 255).map((v) => v <= 0.04045 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4)
    return c[0] * 0.2126 + c[1] * 0.7152 + c[2] * 0.0722
  }
  for (let r = 0; r <= 255; r += 17) for (let g = 0; g <= 255; g += 17) for (let b = 0; b <= 255; b += 17) {
    const hex = `#${[r, g, b].map((n) => n.toString(16).padStart(2, '0')).join('')}`
    const background = luminance(hex)
    const foreground = luminance(contrastingText(hex))
    const ratio = (Math.max(background, foreground) + 0.05) / (Math.min(background, foreground) + 0.05)
    assert.ok(ratio >= 4.5, `${hex}: ${ratio}`)
  }
})

test('branding changes action colours but never semantic status colours', () => {
  const defaults = buildBrandingCssVariables()
  assert.equal(defaults['--brand-primary'], '#0757b5')
  assert.equal(defaults['--brand-accent'], defaults['--brand-primary'])
  assert.equal(defaults['--brand-secondary'], '#061f46')
  const variables = buildBrandingCssVariables({ primary_color: '#ffdd00' })
  assert.equal(variables['--brand-primary'], '#ffdd00')
  assert.equal(variables['--brand-on-primary'], '#000000')
  assert.equal(variables['--color-danger-500'], undefined)
})

test('collapsed navigation retains accessible names and current position', () => {
  const areaBar = read('Shared/Navigation/area-bar.vue')
  assert.match(areaBar, /aria-controls="area-column" aria-label="Abrir menu da área"/)
  assert.match(areaBar, /<nav class="pl-areas" aria-label="Áreas">/)
  assert.match(areaBar, /:aria-current="area\.key === props\.activeAreaKey \? 'page' : undefined"/)
  assert.match(read('Shared/Layouts/Layout.vue'), /<aside id="area-column" class="pl-side" :aria-label=/)
  assert.match(read('Shared/Navigation/side-nav.vue'), /:aria-expanded="isOpen\(section\)"/)
})

test('workbench and network use actual paginated records and explicit empty states', () => {
  assert.match(read('Pages/LaboratoryWorkbench.vue'), /Pagination[^>]+v-bind="samples"/)
  assert.match(read('Pages/LabNetwork/Index.vue'), /Pagination[^>]+v-bind="stock"/)
  assert.match(read('Pages/LabNetwork/Index.vue'), /Nenhum material encontrado/)
  assert.match(read('Pages/LaboratoryWorkbench.vue'), /Nenhuma amostra neste filtro/)
})

test('admin navigation matches the backend admin permission override', () => {
  assert.match(read('Composables/usePermissions.js'), /hasRole\('admin'\) \|\|/)
})

test('sample queue uses server pagination and a cancellable Inertia quick view', () => {
  const page = read('Pages/VAPSamples/Queue.vue')
  assert.match(page, /useHttp/)
  assert.match(page, /detail.cancel\(\)/)
  assert.match(page, /version === requestVersion/)
  assert.match(page, /samples.links.next/)
  assert.match(page, /samples.meta.total/)
  assert.match(page, /role="alert"/)
  assert.match(page, /aria-busy="filter.processing"/)
  assert.doesNotMatch(page, /Transition|transition-all|setTimeout/)
  assert.match(read('Shared/Layouts/Layout.vue'), /route\('vap_samples.queue'\)/)
})

test('sample intake leaves automatic numbering to the server', () => {
  const page = read('Pages/VAPSamples/Index.vue')
  assert.match(page, /v-model="form.code"/)
  assert.match(page, /placeholder="Gerado automaticamente"/)
  assert.doesNotMatch(page, /form\.code\s*=\s*`SMP-/)
})

test('approved Plano Today geometry is a production design contract', () => {
  const css = readFileSync(new URL('../../resources/css/app.css', import.meta.url), 'utf8')
  assert.equal(existsSync(new URL('../../resources/css/laboratory-workbench.css', import.meta.url)), false)
  assert.match(css, /\.pl-today-head[^{]*\{[^}]*flex-wrap: wrap;/)
  assert.match(css, /\.pl-specimen-name \{ white-space: normal; overflow-wrap: anywhere;/)
  assert.match(css, /\.pl-today \.pl-filters > button\.pl-cell \{ flex-basis: 42%/)
  assert.doesNotMatch(css, /gradient\(|\.pl-hero\b/)
  assert.doesNotMatch(css, /#lab-workbench|DM Sans|Manrope|fonts\.googleapis\.com|light-dark\(/)
  assert.match(css, /prefers-reduced-motion: reduce/)
  assert.match(css, /focus-visible/)
})

test('Today follows the Plano composition without mock data', () => {
  const page = read('Pages/LaboratoryWorkbench.vue')
  for (const element of ['pl-today-head', 'StateCells', 'pl-bench-title', 'pl-specimen-name', 'pl-bench-stock', 'pl-filter']) {
    assert.ok(page.includes(element), element)
  }
  assert.doesNotMatch(page, /AnimatedNumber|class="pl-hbar"/)
  assert.match(page, /Africa\/Luanda/)
  assert.match(page, /clearFilters/)
  assert.match(page, /watch\(\(\) => props.filters,[\s\S]*form.search = search \?\? ''[\s\S]*form.status = status \?\? ''/)
  assert.match(page, /sampleGroupLabels.COMPLETADO/)
  assert.match(read('Pages/VAPSamples/Queue.vue'), /sampleGroupLabels as states/)
  assert.match(page, /<LaboratoryIllustration[^>]*\/>[\s\S]*guide.read }} de {{ guide.total }}/)
  assert.match(read('Pages/User/Guide.vue'), /<LaboratoryIllustration \/>/)
  assert.match(read('Pages/User/Guide.vue'), /\.guide-index \{ position: sticky; top: var\(--topbar-height\)/)
  assert.match(read('Pages/User/Guide.vue'), /#guide-title \{ scroll-margin-top: calc\(64px \+ 32px\)/)
  assert.match(read('Components/plano/LaboratoryIllustration.vue'), /<svg [^>]*aria-hidden="true"/)
  assert.match(page, /<aside v-if="guide && guide\.read < guide\.total && !\$page\.props\.fromGuide && !guide\.dismissed" class="guide-invite">/)
  assert.match(page, /class="pl-bench-search">[\s\S]*id="today-search"[\s\S]*aria-label="Limpar filtros"[\s\S]*?<\/div>\s*<div [^>]*><BaseSelect/)
  assert.match(readFileSync('resources/css/app.css', 'utf8'), /\.pl-bench-search \{ flex-basis: 100%; \}/)
  assert.match(read('Shared/Navigation/area-bar.vue'), /:href="route\('security'\)"/)
  assert.match(page, /props\.metrics\.waiting/)
  assert.doesNotMatch(page, /ds-card|grid-cols-4|AM-26-0148|<svg/)
  assert.match(read('Pages/LabNetwork/Index.vue'), /pl-network-cards/)
})

test('notification areas name their channels, expose both time errors and reset edits together', () => {
  const page = read('Pages/Profile/NotificationPreferences.vue')
  assert.match(page, /<fieldset[\s\S]*:aria-labelledby=/)
  assert.match(page, /<CheckboxInput[^>]+:aria-label="[^"]+channel.label[^"]+preferences\[index\].label/)
  for (const key of ['quiet_hours_start', 'quiet_hours_end']) {
    assert.ok(page.includes('form.errors[`preferences.${index}.' + key + '`]'))
  }
  assert.match(page, /form.resetAndClearErrors\(\)/)
  assert.match(page, /onSuccess: \(\) => form.defaults\(\)/)
})

test('membership checks use the current Inertia user across permission changes and sign out', async () => {
  const { reactive, computed } = await import('vue')
  const source = read('Composables/usePermissions.js').split('export function usePermission()')[1]
  const page = reactive({ props: { auth: { user: { roles: [{ name: 'staff' }], permissions: [{ value: 'view_samples' }, 'view_analysis'] } } } })
  const access = new Function('computed', 'usePage', 'return function usePermission()' + source)(computed, () => page)()
  assert.equal(access.hasRole('staff'), true)
  assert.equal(access.hasPermission('view_samples'), true)
  assert.equal(access.hasPermission('view_analysis'), true)
  assert.equal(access.hasPermission('view_settings'), false)
  page.props.auth.user.permissions = [{ name: 'view_inventory' }]
  assert.equal(access.hasPermission('view_samples'), false)
  assert.equal(access.hasPermission('view_inventory'), true)
  assert.equal(access.canReadCatalogue.value, false)
  page.props.auth.user.permissions = ['add_samples', 'view_iequipments']
  assert.equal(access.canReadCatalogue.value, true)
  page.props.laboratory = { active_lab: { id: 7 } }
  assert.equal(access.canReceiveSamples.value, false)
  page.props.auth.user.permissions.push('view_samples')
  assert.equal(access.canReceiveSamples.value, true)
  page.props.laboratory.active_lab = null
  assert.equal(access.canReceiveSamples.value, false)
  page.props.auth.user.roles = ['admin']
  assert.equal(access.hasPermission('view_settings'), true)
  page.props.auth.user = null
  assert.equal(access.hasPermission('view_inventory'), false)
  assert.equal(access.hasRole('admin'), false)
})

test('the palette and workbench follow the same authorised destinations as the sidebar', () => {
  const shell = read('Shared/Layouts/Layout.vue')
  const desk = read('Pages/LaboratoryWorkbench.vue')
  assert.match(shell, /const navigation = computed/)
  assert.match(shell, /const commandGroups = computed\(\(\) => navAreas.value/)
  assert.match(shell, /areas: navAreas/)
  assert.match(shell, /inventory_type: 'equipment'/)
  assert.match(shell, /inventory_type: 'material'/)
  assert.doesNotMatch(shell, /category_id: [12] /)
  assert.match(desk, /v-if="metrics"[\s\S]*<StateCells[\s\S]*v-else aria-labelledby="area-heading"/)
  assert.match(desk, /shell.areas.value.filter/)
  assert.match(desk, /v-if="shortcuts.length"[\s\S]*v-else[\s\S]*ainda não tem acesso[\s\S]*route\('users.profile'\)/)
  assert.equal(initials('[DEMO] Laboratório Central de Luanda'), 'LC')
  assert.equal(initials('João Domingos'), 'JD')
  assert.equal(initials(null), '·')
})

test('colour inputs expand short values and never send incomplete text to the native swatch', () => {
  assert.equal(hexColour('#F05'), '#ff0055')
  assert.equal(hexColour(' C6eEF0 '), '#c6eef0')
  assert.equal(hexColour('#033', '#0757b5'), '#003333')
  for (const text of [null, undefined, '', '#1', '#abxy09', 'rgb(1, 2, 3)', '#ffffff22']) {
    assert.equal(hexColour(text, '#061f46'), '#061f46')
  }
})

test('settings preview accepts shorthand and light colours without losing the active preset', async () => {
  const { computed, reactive } = await import('vue')
  const source = read('Pages/SystemSettings/Index.vue')
  const code = source.slice(source.indexOf('const colourFields ='), source.indexOf('watch(activeBrandPalette'))
    + source.slice(source.indexOf('const brandPreview ='), source.indexOf('const securityCards ='))
  const preview = new Function('form', 'props', 'computed', 'hexColour', 'contrastingText',
    code + '\nreturn { activeBrandPalette, selectedThemePreset, brandPreview }')
  const form = reactive({ app_primary_color: '#0757B5', app_secondary_color: '#061F46', app_accent_color: '#0757B5' })
  const { activeBrandPalette, selectedThemePreset, brandPreview } = preview(form, {
    brandPalettes: [{ primary: '#0757b5', secondary: '#061f46', accent: '#0757b5', value: 'corporate', label: 'VAP' }],
  }, computed, hexColour, contrastingText)
  assert.equal(activeBrandPalette.value, 'corporate')
  assert.equal(selectedThemePreset.value, 'VAP')
  assert.match(brandPreview.value.link.color, /light-dark\(#0757b5, color-mix/)
  for (const primary of ['#fff', 'ff0', '#77ffbb']) {
    form.app_primary_color = primary
    assert.equal(activeBrandPalette.value, 'custom')
    assert.equal(selectedThemePreset.value, 'Cores próprias')
    assert.match(brandPreview.value.link.color, /light-dark\(color-mix/)
    assert.equal(brandPreview.value.button.backgroundColor, hexColour(primary))
  }
})

test('verified staff without a laboratory can check membership on both entry pages', () => {
  assert.match(read('Pages/LaboratoryWorkbench.vue'), /<PendingLaboratory v-if="!lab"/)
  assert.match(read('Pages/User/Guide.vue'), /<PendingLaboratory v-if="!guide"/)
  const pending = read('Components/PendingLaboratory.vue')
  assert.match(pending, /v-if="!page\.props\.impersonation"/)
  assert.match(pending, /page\.props\.auth\.user\.email/)
  assert.match(pending, /@click="copy\(email\)"/)
  assert.match(pending, /router\.reload\(/)
  assert.match(pending, /if \(!props\.laboratory\.active_lab\)/)
  assert.match(pending, /role="status"/)
  assert.match(pending, /route\('users\.security'\)/)
  assert.doesNotMatch(pending, /membership\.store|router\.(patch|put|post)/)
})

test('native progress handles overlapping visits, background fetches and immediate cancellation', () => {
  const handlers = {}
  const element = {
    setAttribute(key, value) { this[key] = value },
    removeAttribute(key) { delete this[key] },
    remove() { this.visible = false },
  }
  let fire
  const code = read('app.js').split('const pending = new Set()')[1].split("router.on('success'")[0]
  const setup = new Function('router', 'document', 'setTimeout', 'clearTimeout', 'const pending = new Set();' + code)
  setup({ on: (event, cb) => { handlers[event] = cb } }, {
    createElement(tag) { assert.equal(tag, 'progress'); return element },
    body: { append(bar) { bar.visible = true } },
  }, (callback, delay) => { assert.equal(delay, 250); fire = callback }, () => { fire = undefined })
  assert.equal(element['aria-label'], 'A carregar a página')
  const first = { detail: { visit: { showProgress: true } } }
  const second = { detail: { visit: { showProgress: true } } }
  const silent = { detail: { visit: { showProgress: false } } }
  handlers.start(silent)
  assert.equal(fire, undefined)
  handlers.start(first)
  handlers.finish(first)
  assert.equal(fire, undefined)
  handlers.start(first)
  fire()
  handlers.progress({ detail: { progress: { percentage: 45 } } })
  assert.equal(element.value, 45)
  handlers.start(second)
  handlers.finish(silent)
  handlers.finish(first)
  assert.equal(element.value, undefined)
  assert.equal(element.visible, true)
  handlers.finish(second)
  assert.equal(element.visible, false)
})
