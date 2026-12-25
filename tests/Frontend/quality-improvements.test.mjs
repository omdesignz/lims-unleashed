import assert from 'node:assert/strict'
import { test } from 'node:test'
import { readFileSync } from 'node:fs'
import { compileTemplate, parse } from '@vue/compiler-sfc'
import * as Vue from 'vue'
import { renderToString } from '@vue/server-renderer'
import {
  asFigure, deltaLabel, eligibleBaselines, figure, firstReading, independentReviewers, measureFields,
  meetsTarget, nextStep, observationFrom, sourceFields, sourceOptions, targetLabel, verificationFields,
} from '../../resources/js/Support/improvements.mjs'

const earlier = { id: 2, type: 'quality_objective', period_start: '2026-09-01', reference: 'OQ-2', active: true,
  title: 'Entregas', ready: true, stamp: 'period-revision', proof: 'initial', metric: { met: false, value: 76 } }
const later = { ...earlier, period_start: '2026-11-01', proof: 'new', metric: { met: true, value: 96 } }
const rating = { type: 'rating', id: 2, reference: 'SAT-2', period_start: null, stamp: 'feedback', title: 'Pontualidade' }
const owner = { canWork: true, canManage: false, operatorId: 7, today: '2026-12-01' }
const lead = { ...owner, canManage: true }
const reviewer = { ...owner, operatorId: 8 }
const dossier = {
  open: true, links: [rating, earlier], cycle: 2, actions: [
    { id: 10, cycle: 1, owner_id: 7 }, { id: 11, cycle: 2, owner_id: 6 }, { id: 12, cycle: 2, owner_id: 7, description: 'Confirmar datas' },
  ], assigned: 'Ana', reviewer: 'Miguel', reviewer_id: 8, verify_on: '2026-12-01', evidence_stamp: 'links',
  objective_id: 2, confirmations: [later], baseline: 76, direction: 'at_least', unit: '%', target: 95,
}

test('the source picker deduplicates by type, record and reporting period and sends only identifiers', () => {
  const options = sourceOptions([earlier, rating, later], [earlier])
  assert.deepEqual(options.map(row => row.source), [rating, later])
  assert.equal(new Set(options.map(row => row.value)).size, 2)
  assert.deepEqual(sourceFields(null), {})
  assert.deepEqual(sourceFields(rating), { source_type: 'rating', source_id: 2, source_stamp: 'feedback' })
  assert.deepEqual(sourceFields(earlier), { source_type: 'quality_objective', source_id: 2, source_stamp: 'period-revision', period_start: '2026-09-01' })
  assert.deepEqual(eligibleBaselines([rating, earlier, later, { ...earlier, active: false }, { ...earlier, ready: false }, { ...earlier, can_measure: false }]), [earlier])
  const miss = { ...later, metric: { met: false, value: 81 } }
  assert.deepEqual(eligibleBaselines([earlier, miss]), [miss, earlier])
  const open = { ...earlier, period_start: '2026-12-01', ready: false }
  const periods = sourceOptions([open, later, earlier], [])
  assert.deepEqual(periods.map(option => option.source), [earlier, open, later])
  assert.match(periods[0].optionDetail, /valor inicial/)
  assert.match(periods[1].optionDetail, /Apenas para contexto/)
  assert.equal(periods[2].usage, 'Apenas para contexto')
})

test('changing sources replaces only the suggested observation and preserves the author’s own work', () => {
  const suggestion = observationFrom({ ...rating, detail: 'Pontualidade 2/5', review: 'Comentário confidencial' })
  assert.equal(suggestion, 'SAT-2 · Pontualidade\nPontualidade 2/5')
  assert.equal(observationFrom(rating, observationFrom(earlier), earlier), observationFrom(rating))
  assert.equal(observationFrom(null, observationFrom(earlier), earlier), '')
  assert.equal(observationFrom(earlier, 'Texto da equipa', rating), 'Texto da equipa')
  assert.match(nextStep({ ...dossier, stage: 'proposed' }, owner).text, /aguarda avaliação/)
})

test('the first valid reading starts after execution and ends before verification across calendar boundaries', () => {
  assert.equal(firstReading('monthly', '2023-12-31'), '2024-02-01')
  assert.equal(firstReading('monthly', '2024-02-29'), '2024-04-01')
  assert.equal(firstReading('quarterly', '2026-07-01'), '2027-01-01')
  assert.equal(firstReading('quarterly', '2026-09-30'), '2027-01-01')
  assert.equal(firstReading('half_yearly', '2026-12-04'), '2027-07-01')
  assert.equal(firstReading('yearly', '2026-12-31'), '2028-01-01')
  assert.equal(firstReading('unknown', '2026-10-04'), null)
})

test('measurement labels and decisions preserve zeros, four decimals, lower targets and percentage points', () => {
  const time = { baseline: 10, unit: 'h', direction: 'at_most', target: 0 }
  assert.equal(asFigure('0,0001'), 0.0001)
  for (const invalid of ['', null, undefined, ' ', '3e2', '1,20003', 'NaN']) assert.equal(asFigure(invalid), null)
  assert.equal(figure(0, 'h'), '0 h')
  assert.equal(figure(null, 'h'), '—')
  assert.equal(meetsTarget(time, 0), true)
  assert.equal(meetsTarget(time, '0,1'), false)
  assert.equal(meetsTarget(dossier, '95'), true)
  assert.equal(meetsTarget(dossier, '101'), null)
  assert.equal(meetsTarget(dossier, ''), null)
  assert.equal(targetLabel(time), '≤ 0 h')
  assert.equal(deltaLabel(dossier, '96'), '+20 p.p.')
  assert.equal(deltaLabel(time, '0'), '-10 h')
  assert.equal(deltaLabel(time, '10'), 'Sem variação')
  assert.equal(deltaLabel(time, null), '')
})

test('changing measurement mode discards stale numbers and confirmation proofs', () => {
  assert.deepEqual(measureFields({ ...dossier, measure: 'objective', metric_link_id: 13 }), { measure: 'objective', metric_link_id: 13 })
  assert.equal('metric_link_id' in measureFields({ ...dossier, measure: 'manual', metric_link_id: 13 }), false)
  const data = { outcome: 'effective', result: 999, confirmation_start: later.period_start, next_steps: 'Manter' }
  assert.deepEqual(verificationFields(dossier, data), {
    outcome: 'effective', next_steps: 'Manter', evidence_stamp: 'links', confirmation_start: later.period_start, confirmation_revision: later.proof,
  })
  assert.deepEqual(verificationFields({ ...dossier, objective_id: null }, { ...data, result: 0 }), {
    outcome: 'effective', next_steps: 'Manter', evidence_stamp: 'links', result: 0,
  })
})

test('only independent people may verify and only the assigned person sees their current pending action', () => {
  const people = [7, 8, 9, 10].map(id => ({ id }))
  assert.deepEqual(independentReviewers(people, 7, [{ owner_id: 10, completed_by_id: 9 }]), [{ id: 8 }])
  const item = { ...dossier, stage: 'implementing' }
  assert.equal(nextStep(item, owner).action.id, 12)
  assert.equal(nextStep(item, reviewer).operation, null)
  assert.equal(nextStep(item, { ...owner, canWork: false }).operation, null)
  assert.equal(nextStep({ ...item, stage: 'proposed' }, lead).operation, 'plan')
  assert.equal(nextStep({ ...item, stage: 'rework' }, owner).operation, null)
  assert.equal(nextStep({ ...item, unavailable: true }, lead).operation, 'reschedule')
  assert.equal(nextStep({ ...item, baseline_changed: true }, lead).operation, 'revise')
})

test('guidance distinguishes a future review, a missing result, a reopened condition and an old baseline', () => {
  const item = { ...dossier, stage: 'verifying' }
  assert.equal(nextStep(item, reviewer).operation, 'verify')
  assert.equal(nextStep(item, lead).operation, null)
  assert.equal(nextStep({ ...item, verify_on: '2026-12-02' }, reviewer).operation, null)
  assert.equal(nextStep({ ...item, confirmations: [] }, reviewer).operation, null)
  assert.equal(nextStep({ ...item, stage: 'recheck', blocked: true }, reviewer).operation, 'verify')
  assert.equal(nextStep({ ...item, stage: 'recheck', baseline_changed: true }, lead).operation, 'reopen')
  assert.equal(nextStep({ ...item, stage: 'effective', open: false }, reviewer).operation, null)
})

async function render(file, setup) {
  const { descriptor } = parse(readFileSync(new URL('../../resources/js/' + file + '.vue', import.meta.url), 'utf8'))
  const template = compileTemplate({ id: file, source: descriptor.template.content, compilerOptions: { mode: 'function' } })
  assert.deepEqual(template.errors, [])
  const render = new Function('Vue', template.code)(Vue)
  const app = Vue.createSSRApp({ setup: () => ({ formatDate: String, figure, targetLabel, deltaLabel, ...setup }), render })
  app.component('RadioInput', { props: ['modelValue', 'value', 'disabled'], render() { return Vue.h('input', { type: 'radio', value: this.value, disabled: this.disabled }) } })
  app.component('Combobox', { render() { return Vue.h('input', { role: 'combobox' }) } })
  app.component('Link', { props: ['href'], render() { return Vue.h('a', { href: this.href }, this.$slots.default?.()) } })
  for (const component of ['TrendingUp', 'ArrowUpRight', 'Paperclip', 'BaseInput', 'BaseSelect', 'BaseTextarea']) {
    app.component(component, { render() { return null } })
  }
  app.config.warnHandler = message => { throw new Error(message) }
  return renderToString(app)
}

test('the confirmation choice is visibly disabled when evidence is blocked even if the numeric target is met', async () => {
  const view = { item: { ...dossier, blocked: true }, form: { outcome: '', errors: {} }, met: true, result: 96, canConfirm: false, period: later }
  const html = await render('Pages/QMS/partials/ImprovementVerification', view)
  assert.match(html, /Meta atingida/)
  assert.match(html, /Há condições por cumprir/)
  assert.match(html, /value="effective" disabled/)
  assert.doesNotMatch(html, /value="ineffective" disabled/)
})

test('a chosen source replaces the search input with one summary and an explicit switch', async () => {
  const view = { form: { lookup: 'rating', errors: {} }, types: {}, optional: true, load: () => {}, select: () => {} }
  const empty = await render('Pages/QMS/partials/ImprovementSource', view)
  assert.match(empty, /role="combobox"/)
  assert.doesNotMatch(empty, /Trocar registo/)
  view.form.candidate = { source: rating }
  const chosen = await render('Pages/QMS/partials/ImprovementSource', view)
  assert.doesNotMatch(chosen, /role="combobox"/)
  assert.match(chosen, /Trocar registo/)
  assert.match(chosen, /SAT-2/)
  assert.match(chosen, /Pontualidade/)
})

test('source panels link back to the existing improvement and hide the creation link for read-only access', async () => {
  const connected = await render('Components/LinkedImprovements', { related: [{ id: 7, url: '/improvements/7', reference: 'MC-7', done: 1, total: 3 }], canPropose: false })
  assert.match(connected, /href="\/improvements\/7"/)
  assert.match(connected, /1\/3 acções/)
  assert.doesNotMatch(connected, /Propor melhoria/)
  const hidden = await render('Components/LinkedImprovements', { related: [], canPropose: false })
  assert.doesNotMatch(hidden, /<section/)
})
