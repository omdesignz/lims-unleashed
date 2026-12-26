import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import { compileScript, compileTemplate, parse } from '@vue/compiler-sfc'

const layout = readFileSync(new URL('../../resources/js/Shared/Layouts/PortalLayout.vue', import.meta.url), 'utf8')
const dashboard = readFileSync(new URL('../../resources/js/Pages/ClientPortal/Dashboard.vue', import.meta.url), 'utf8')
const faq = readFileSync(new URL('../../resources/js/Pages/ClientPortal/FAQs/Index.vue', import.meta.url), 'utf8')

test('portal shell and overview compile after navigation repairs', () => {
  for (const [filename, source] of [['PortalLayout.vue', layout], ['Dashboard.vue', dashboard], ['FAQs/Index.vue', faq]]) {
    const { descriptor, errors } = parse(source, { filename })
    assert.deepEqual(errors, [])
    compileScript(descriptor, { id: filename })
    assert.deepEqual(compileTemplate({ source: descriptor.template.content, filename, id: filename }).errors, [])
  }
})

test('customer help uses the complete category list, named filters and a way out of empty searches', () => {
  assert.match(faq, /<BaseSelect[^>]+label="Categoria"[^>]+\.\.\.categories/)
  assert.match(faq, /<BaseInput[^>]+label="Pesquisar"/)
  assert.match(faq, /faq\.category\.name/)
  assert.match(faq, /route\('portal\.faqs'\).*Limpar filtros/)
  assert.match(faq, /<h3>\s*<DisclosureButton/)
})

test('all document families are reachable from shared desktop and mobile navigation', () => {
  for (const name of ['invoices', 'receipts', 'quotes', 'creditnotes', 'contractguides', 'qualitycertificates']) {
    assert.ok(layout.includes(`route('portal.${name}')`))
  }
  assert.equal((layout.match(/v-for="item in navigation"/g) ?? []).length, 2)
  assert.match(layout, /<DialogTitle/)
  assert.match(layout, /:aria-label="labels.closeNavigation"/)
})

test('portal account chrome unwraps resources and provides route-specific document titles', () => {
  assert.match(layout, /auth\?\.user\?\.data \?\? page\.props\?\.auth\?\.user/)
  assert.doesNotMatch(layout, /page\.props\?\.auth\?\.user\?\.(name|email|customer)/)
  assert.match(layout, /<Head :title="pageTitle"/)
  assert.match(layout, /navigation\.find\(isActive\)/)
  assert.match(dashboard, /Novo pedido/)
  assert.doesNotMatch(dashboard, /Nova pedido/)
})

test('compact portal header retains accessible branding without forcing mobile overflow', () => {
  assert.match(layout, /h-16[^"\n]*gap-2 px-4 sm:gap-4/)
  const mark = readFileSync(new URL('../../resources/js/Components/brand/BrandMark.vue', import.meta.url), 'utf8')
  assert.match(layout, /<BrandMark[^>]*:src="brandLogoUrl"[^>]+max-w-16 sm:max-w-40 \[&_img\]:max-h-6/)
  assert.match(mark, /\.brand-mark img \{[^}]*width: 100%;[^}]*object-fit: contain;/)
  assert.match(layout, /class="sr-only sm:not-sr-only"/)
  assert.match(layout, /flex min-w-0 items-center gap-2 sm:gap-3/)
})

test('the portal displays amounts in kwanzas, preserves cents and uses Luanda calendar dates', async () => {
  const { formatCurrency, formatDate, formatQuantity, paymentStatuses, requestStatuses } = await import('../../resources/js/Utils/presentation.mjs')
  assert.equal(formatCurrency('AOA 1,234.16').replaceAll(/\s/g, ' '), '1 234,16 Kz')
  assert.equal(formatCurrency(0).replaceAll(/\s/g, ' '), '0,00 Kz')
  assert.equal(formatCurrency(null), '—')
  assert.equal(formatQuantity(null), '—')
  assert.equal(formatQuantity('invalid'), '—')
  assert.equal(formatQuantity('0.20'), '0,2')
  assert.equal(formatQuantity('0'), '0')
  assert.equal(formatQuantity('1.234567'), '1,234567')
  assert.equal(formatCurrency('invalid'), '—')
  assert.equal(formatDate('2026-12-15T23:05:00Z'), formatDate('2026-12-16'))
  assert.match(formatDate('2026-12-15T23:05:00Z', true), /00:05/)
  assert.equal(formatDate('invalid'), 'Data inválida')
  assert.equal(formatDate(null), 'Sem data')
  assert.equal(paymentStatuses.canceled.label, 'Anulada')
  assert.equal(paymentStatuses.paid.label, 'Liquidada')
  assert.equal(paymentStatuses.unpaid.label, 'Pagamento pendente')
  assert.equal(requestStatuses.cancelled.label, 'Cancelado')
  const invoice = readFileSync(new URL('../../resources/js/Pages/ClientPortal/Invoices/Index.vue', import.meta.url), 'utf8')
  assert.match(invoice, /paymentStatuses\[invoice.payment_status\]/)
  assert.doesNotMatch(invoice, /amountDue > 0/)
})

test('the portal offers contextual onboarding and actionable summaries with account-scoped navigation', () => {
  assert.match(dashboard, /<details class="portal-guide group" :open="!requests.length"/)
  assert.match(dashboard, /:aria-pressed="step === number"/)
  assert.match(dashboard, /href="route\(selected.route\)"/)
  assert.match(dashboard, /status_filter: 'open'/)
  assert.match(dashboard, /:series="charts.request_trend.series"/)
  assert.match(dashboard, /v-if="activityOpen"/)
  assert.match(dashboard, /:href="item.href"/)
  assert.match(layout, /href="#portal-main"/)
  assert.match(layout, /<main id="portal-main" tabindex="-1"/)
})

test('Angolan forms and report dates share one calendar even at UTC month and year boundaries', async () => {
  const { laboratoryInstant, laboratoryDate, daysUntil, formatDate } = await import('../../resources/js/Utils/presentation.mjs')
  assert.equal(laboratoryDate('2026-12-31T22:59:59Z', true), '2026-12-31T23:59')
  assert.equal(laboratoryDate('2026-12-31T23:00:00.000000Z', true), '2027-01-01T00:00')
  assert.equal(laboratoryDate('2026-12-31T18:00:00-05:00'), '2027-01-01')
  assert.equal(laboratoryDate('2024-02-29 23:59:59', true), '2024-02-29T23:59')
  assert.equal(laboratoryDate('2024-02-29T23:00:00Z'), '2024-03-01')
  assert.equal(laboratoryInstant('2026-03-29T02:30').toISOString(), '2026-03-29T01:30:00.000Z')
  assert.equal(laboratoryDate('2026-03-29T02:30', true), '2026-03-29T02:30')
  assert.equal(laboratoryDate('2027-01-01T00:00:00+0100', true), '2027-01-01T00:00')
  assert.equal(formatDate('2027-01-01 00:00:00', true), formatDate('2026-12-31T23:00:00Z', true))
  assert.equal(daysUntil('2027-01-01', '2026-12-31T23:10:00Z'), 0)
  assert.equal(daysUntil('2026-12-31', '2026-12-31T23:10:00Z'), -1)
  assert.equal(daysUntil('2027-01-01T23:00:00Z', '2026-12-31T23:10:00Z'), 1)
  assert.equal(daysUntil(undefined), null)
  for (const value of [null, '', '2026-02-29', '2026-04-31', '2026-13-01', '2026-03-29T24:00', '2027-01-01next', new Date(NaN)]) {
    assert.equal(laboratoryInstant(value), null)
    assert.equal(laboratoryDate(value), '')
    assert.equal(daysUntil(value), null)
  }
})

test('times read the same on any computer and singular counts read as singular', async () => {
  const { counted, laboratoryTime, laboratoryTimeZone } = await import('../../resources/js/Utils/presentation.mjs')
  const shown = value => new Intl.DateTimeFormat('pt-PT', { dateStyle: 'short', timeStyle: 'short', timeZone: laboratoryTimeZone }).format(laboratoryTime(value))
  const zone = process.env.TZ
  const readings = ['UTC', 'America/Sao_Paulo', 'Asia/Tokyo'].map(name => {
    process.env.TZ = name
    return [shown('2026-12-26 00:30:00'), shown('2026-12-25T23:30:00Z')]
  })
  if (zone === undefined) delete process.env.TZ
  else process.env.TZ = zone
  for (const reading of readings.flat()) assert.match(reading, /26\/12\/2026, 00:30|26\/12\/26, 00:30/)
  assert.equal(counted(1, 'resposta'), '1 resposta')
  assert.equal(counted(0, 'resposta'), '0 respostas')
  assert.equal(counted(2, 'perfil', 'perfis'), '2 perfis')
})

test('a quote stays in force on its last day and expires the day after', async () => {
  const { daysUntil, formatDate, laboratoryDate, shiftCalendarDay } = await import('../../resources/js/Utils/presentation.mjs')
  const source = readFileSync(new URL('../../resources/js/Pages/ClientPortal/Quotes/Index.vue', import.meta.url), 'utf8')
  const mapQuote = new Function('daysUntil', 'formatDate', source.match(/function mapQuote[\s\S]*?\n}\n/)[0] + 'return mapQuote')(daysUntil, formatDate)
  const today = laboratoryDate(new Date())
  const status = due_date => mapQuote({ due_date }).status
  assert.equal(status(today), 'Em vigor')
  assert.equal(status(shiftCalendarDay(today, 1)), 'Em vigor')
  assert.equal(status(shiftCalendarDay(today, -1)), 'Expirada')
  assert.equal(status(null), 'Em vigor')
  assert.equal(mapQuote({ due_date: shiftCalendarDay(today, -1), invoice_id: 4 }).status, 'Convertida em factura')
})

test('calendar keys keep end-of-month navigation in the requested month', async () => {
  const { shiftCalendarDay } = await import('../../resources/js/Utils/presentation.mjs')
  assert.equal(shiftCalendarDay('2026-01-31', 0, 1), '2026-02-28')
  assert.equal(shiftCalendarDay('2024-03-31', 0, -1), '2024-02-29')
  assert.equal(shiftCalendarDay('2024-02-29', 0, 12), '2025-02-28')
  assert.equal(shiftCalendarDay('2026-12-29', 7), '2027-01-05')
  assert.equal(shiftCalendarDay('2027-01-01', -1), '2026-12-31')
  assert.equal(shiftCalendarDay('9999-12-31', 1), '9999-12-31')
  assert.equal(shiftCalendarDay('0001-01-01', -1), '0001-01-01')
})

test('the public agent examples, inboxes and request conversation compile and expose named actions', () => {
  for (const [file, patterns] of [
    ['Pages/Public/Landing', ['id="agentes"', 'id="clientes"', 'id="perguntas"', 'portalEnabled', '<WellPlate', '<AgentFlow', 'example.steps', 'example.rows', '«Completar pedido»', '«Corrigir dados»', '«Repetir análises»', '«Imprimir etiquetas»']],
    ['Pages/Public/AgentFlow', ['useIntersectionObserver', 'prefers-reduced-motion', 'Repetir animação', 'Exemplo ilustrativo']],
    ['Components/brand/WellPlate', ['aria-hidden="true"', 'prefersReducedMotion()', 'useIntersectionObserver', 'cancelAnimationFrame(frame)']],
    ['Pages/ClientPortal/Requests/Conversation', ['layout: PortalLayout', '<RequestConversation portal']],
    ['Pages/CustomerRequests/Conversation', ['layout: Layout', '<RequestConversation />']],
    ['Components/customer-requests/RequestConversation', ['messages.store', 'messages.read', 'aria-live="polite"', 'maxlength="3000"', 'reply.processing', 'usePoll(', 'portal.qualitycertificates.getQualityCertificatePDF']],
    ['Components/portal/LaboratoryContacts', ['lab: lab.id', 'mailto:', 'tel:']],
    ['Pages/ClientPortal/Dashboard', ['portal.requests.conversation', 'unread_requests', 'invitation_count', '«Completar pedido»']],
    ['Shared/Layouts/PortalLayout', ['page.props.unread_requests', 'labels.unread', 'labels.shortRequests', 'unread > 9', 'labels.certificates']],
    ['Pages/ClientPortal/Services/Index', ['Procurar serviço', 'LaboratoryContacts']],
    ['Components/portal/PortalDocumentLibrary', ['reference: document.reference']],
    ['Pages/ClientPortal/Collections/Index', ['reference: collection.cl']],
    ['Pages/CustomerRequests/Index', ['customerrequests.conversation', 'data.unread_messages', 'Mensagens por ler', ':filter-options="filters"', 'aria-controls="service-invitation"']],
  ]) {
    const filename = file + '.vue'
    const source = readFileSync(new URL('../../resources/js/' + filename, import.meta.url), 'utf8')
    const { descriptor, errors } = parse(source, { filename })
    assert.deepEqual(errors, [])
    const script = compileScript(descriptor, { id: filename })
    const template = compileTemplate({ source: descriptor.template.content, filename, id: filename, compilerOptions: { bindingMetadata: script.bindings } })
    assert.deepEqual(template.errors, [])
    for (const pattern of patterns) assert.ok(source.includes(pattern), file + ' — ' + pattern)
  }
})

test('the client profile shows the site whether or not the server wraps it', async () => {
  const Vue = await import('vue')
  const { renderToString } = await import('@vue/server-renderer')
  const { descriptor } = parse(readFileSync(new URL('../../resources/js/Pages/ClientPortal/Profile.vue', import.meta.url), 'utf8'))
  const render = new Function('Vue', compileTemplate({ id: 'Profile', source: descriptor.template.content, compilerOptions: { mode: 'function' } }).code)(Vue)
  const siteOf = descriptor.scriptSetup.content.match(/const site = computed\((.+)\);/)[1]
  const site = { name: 'Fábrica Norte', customer: 'Moagem do Sul', email: 'norte@example.test', address: 'Rua 1' }

  for (const warehouse of [site, { data: site }]) {
    const app = Vue.createSSRApp({ setup: () => ({ site: new Function('props', `return (${siteOf})()`)({ warehouse }), requestStats: {}, route: String }), render })
    app.config.warnHandler = () => {}
    const html = await renderToString(app)
    for (const value of Object.values(site)) assert.ok(html.includes(value), value)
  }
})
