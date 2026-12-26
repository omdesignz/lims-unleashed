import assert from 'node:assert/strict'
import { test } from 'node:test'
import { readFileSync } from 'node:fs'
import { compileTemplate, parse } from '@vue/compiler-sfc'
import * as Vue from 'vue'
import { renderToString } from '@vue/server-renderer'
import { comparison, complaintTitle, customerStages, displayScore, nextStep, percentage, portalSubjects, scoreLabels, surveyProgress, operations, subjects } from '../../resources/js/Support/satisfaction.mjs'
import { counted } from '../../resources/js/Utils/presentation.mjs'

const criteria = [{ id: 11 }, { id: 7 }, { id: 42 }]
const step = (status, data = {}, dependency = {}, operator = 16) => nextStep({
  channel: 'portal', follow_up_status: status, can_reply: true, owner_id: 16, due_on: '2026-12-24', ...data,
}, dependency, operator, '2026-12-21')

test('a survey flags individual lows, finds the first blank in display order and ignores stale fields', () => {
  assert.deepEqual(surveyProgress(criteria, { 11: null, 7: 2, 45: 5 }), { done: 1, missing: 11, low: true })
  assert.deepEqual(surveyProgress(criteria, { 11: 4, 7: 3, 42: 5, 45: 1 }), { done: 3, missing: null, low: false })
  assert.deepEqual(surveyProgress(criteria, { 7: 0, 11: 5, 42: 2 }), { done: 2, missing: 7, low: true })
  assert.equal(new Set(scoreLabels.slice(1)).size, 5)
  assert.equal(portalSubjects({ rateable_type: 'customer_request', rateable_id: 12 }), 'Pedido concluído #12')
})

test('a suggested complaint title reflects a single issue without putting the customer comment in the title', () => {
  const rating = { subject: 'Pedido de serviço · REQ-027', review: 'Comentário do cliente', criteria: [{ score: 2, name: 'Prazo' }, { score: 5, name: 'Qualidade' }] }
  assert.equal(complaintTitle(rating), 'Prazo')
  rating.criteria[1].score = 1
  assert.equal(complaintTitle(rating), rating.subject)
  assert.equal(complaintTitle({ ...rating, criteria: [] }), rating.subject)
  assert.equal(complaintTitle({ ...rating, criteria: [{ score: 1, name: 'á'.repeat(300) }] }).length, 255)
})

test('the next action respects ownership and the customer response window', () => {
  assert.equal(step('open', { owner_id: null }).action, 'assign')
  assert.equal(step('active').action, 'reply')
  assert.equal(step('active', { can_reply: false }).action, undefined)
  assert.equal(step('active', {}, {}, 28).action, 'assign')
  assert.equal(step('waiting').action, undefined)
  assert.equal(step('waiting', { due_on: '2026-12-21' }).action, 'close')
  assert.equal(step('accepted').action, 'close')
  assert.equal(step('closed').action, undefined)
  assert.equal(step('logged', { channel: 'internal' }).action, undefined)
  assert.match(customerStages.waiting[2], /resolvido/)
})

test('an active formal complaint or changed evidence prevents a premature close', () => {
  assert.equal(step('escalated', {}, { ready: false }).action, 'complaint')
  assert.equal(step('escalated', {}, { ready: true }).action, 'close')
  assert.equal(step('closed', {}, { outdated: true }).action, 'reopen')
  assert.equal(step('escalated', { owner_id: null }, { ready: true }).action, 'assign')
})

test('empty samples have no invented score or variation while true zeros are visible', () => {
  assert.equal(percentage(0), '0%')
  assert.equal(percentage(null), 'Sem dados')
  assert.equal(displayScore(null), '—')
  assert.equal(displayScore(4.25), '4,25')
  assert.equal(comparison(null, 24), '')
  assert.equal(comparison(50, null), '')
  assert.equal(comparison(0, 0), 'Sem variação')
  assert.equal(comparison(80, 66.67), '+13,33 p.p.')
  assert.equal(comparison(3.75, 4, 'pts'), '-0,25 pts')
})

async function renderPage(file, state) {
  const { descriptor } = parse(readFileSync(new URL('../../resources/js/Pages/' + file + '.vue', import.meta.url), 'utf8'))
  const template = compileTemplate({ id: file, source: descriptor.template.content, compilerOptions: { mode: 'function' } })
  assert.deepEqual(template.errors, [])
  const render = new Function('Vue', template.code)(Vue)
  const app = Vue.createSSRApp({ setup: () => ({
    comparison, percentage, operations, displayScore, subjects, counted, formatDate: String, ...state,
    route: (name, data) => '/' + name + '?' + new URLSearchParams(data).toString(),
  }), render })
  app.component('Link', { props: ['href'], render() { return Vue.h('a', { href: this.href }, this.$slots.default?.()) } })
  for (const component of ['Head', 'StatusChip', 'ArrowRight', 'ArrowLeft', 'Check', 'ShieldAlert', 'MessageSquareText', 'ArrowUpRight', 'FileDown', 'Target', 'PageHeader', 'RatingAnswers', 'ComplaintFiles', 'BaseTextarea', 'BaseSelect', 'BaseInput']) {
    app.component(component, { render() { return null } })
  }
  app.config.warnHandler = message => { throw new Error(message) }
  return renderToString(app)
}

test('the portal offers a response or a formal complaint, then directs the customer to the linked conversation', async () => {
  const rating = {
    id: 11, reference: 'SAT-123', status: 'waiting', laboratory: 'Laboratório', follow_up_on: '2026-12-25',
    events: [{ operation: 'reply', at: '2026-12-18', note: 'Privado', message: 'A resposta publicada.' }],
  }
  const state = { rating, mode: '', stage: customerStages.waiting, waiting: true, choose() {} }
  const open = await renderPage('ClientPortal/Ratings/Show', state)
  assert.match(open, /Aceitar resposta/)
  assert.match(open, /Pedir nova análise/)
  assert.match(open, /Apresentar reclamação/)
  assert.match(open, /2026-12-25/)
  assert.match(open, /A resposta publicada/)
  assert.doesNotMatch(open, /Privado/)
  const linked = { ...rating, status: 'escalated', linked: true, follow_up_on: null }
  for (const complaint of [null, { reference: 'CMP-25', title: 'Entrega', url: '/portal/requests/25' }]) {
    const html = await renderPage('ClientPortal/Ratings/Show', { ...state, rating: { ...linked, complaint }, waiting: false, stage: customerStages.escalated })
    assert.doesNotMatch(html, /Aceitar resposta|Apresentar reclamação|Pedir seguimento/)
    assert.match(html, complaint ? /Ver reclamação CMP-25/ : /Já existe uma reclamação associada/)
  }
})

test('the period and service travel with the report, low follow-up counts and named criterion', async () => {
  const period = { start_date: '2026-11-01', end_date: '2026-11-30', type: 'service' }
  const report = {
    from: period.start_date, to: period.end_date, previous: { from: '2026-10-01', to: '2026-10-31' },
    total: 4, satisfied: 3, satisfaction: 75, average: 4.1, issued: 5, answered: 4, response_rate: 80,
    low: 1, low_rate: 25, low_follow_up: { pending: 1, overdue: 1, closed: 0 }, trend: [], subjects: [],
    requested: 1, complaints: 0, criteria: [{ id: 5, type: 'service', name: 'Prazo de entrega', total: 4, low: 1, low_rate: 25, average: 3.25 }],
  }
  const records = (scope, extra) => '/ratings?' + new URLSearchParams({ ...period, scope, ...extra }).toString()
  const html = await renderPage('Ratings/SatisfactionTrends', { period, report, records, objectives: [], canSetTarget: false, delta: '' })
  assert.match(html, /ratings.report\?start_date=2026-11-01&amp;end_date=2026-11-30&amp;type=service/)
  assert.match(html, /scope=low&amp;criterion=5&amp;criterion_label=Prazo\+de\+entrega/)
  assert.match(html, /1 em atraso/)
  for (const scope of ['low_pending', 'low_overdue', 'low_closed', 'requested', 'linked']) assert.ok(html.includes('type=service&amp;scope=' + scope))
  assert.doesNotMatch(html, /Definir meta/)
})
