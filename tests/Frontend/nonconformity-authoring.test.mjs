import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { test } from 'node:test'
import { parse, compileScript, compileTemplate } from '@vue/compiler-sfc'
import * as Vue from 'vue'
import { renderToString } from '@vue/server-renderer'
import toast from '../../resources/js/Stores/toast.js'
import { assessmentSummary, dismissStepMessage, remainingAssessments, triageDeadline, journeyOf, nextIntervention, readiness, textToWhys, whysToText } from '../../resources/js/Support/nonConformity.mjs'

const read = name => readFileSync(new URL(`../../resources/js/Pages/VAPNonConformities/${name}.vue`, import.meta.url), 'utf8')

for (const name of ['Index', 'Show', 'NonConformityForm', 'Create', 'Edit', 'NonConformityLifecycle', 'NonConformityObservations', 'NonConformityTriage', 'NonConformityWork', 'CorrectiveActionPlan', 'NonConformityPanel', 'QualityControlSource', 'AttachQualitySource']) {
  test(`${name} compiles with one root and persistent error feedback`, () => {
    const source = read(name)
    const { descriptor, errors } = parse(source)
    assert.deepEqual(errors, [])
    assert.equal(descriptor.template.ast.children.filter(node => node.type === 1).length, 1)
    const script = compileScript(descriptor, { id: name })
    assert.deepEqual(compileTemplate({ source: descriptor.template.content, filename: name, id: name, compilerOptions: { bindingMetadata: script.bindings } }).errors, [])
    if (['Create', 'Edit'].includes(name)) {
      assert.match(source, /<Head title=/)
    } else {
      assert.match(source, /role="alert"/)
    }
  })
}

test('lifecycle has explicit stages, request identity, retained errors and closed observations-only editing', () => {
  const source = read('NonConformityLifecycle')
  assert.match(source, /crypto.randomUUID\(\)/)
  assert.match(source, /workflow_revision: props.record.workflow_revision/)
  assert.match(source, /if \(form.processing \|\| !selected.value\) return/)
  assert.match(source, /props.can\[action\]/)
  assert.match(source, /if \(props.record.deleted_at\) return \[\]/)
  assert.match(source, /onNetworkError:/)
  assert.match(source, /onHttpException:/)
  assert.match(source, /aria-describedby="transition-errors"/)
  assert.match(read('Edit'), /NonConformityObservations v-if="nonConformity.status === 'closed'"/)
  assert.match(read('NonConformityObservations'), /useForm\(\{ comments:/)
  assert.doesNotMatch(read('NonConformityForm'), /value: 'closed', label:/)
})

test('form submits only editable action fields and explicitly represents an empty multipart list', () => {
  const source = read('NonConformityForm')
  const body = source.match(/function cloneInitialActions\(\) \{([\s\S]*?)\n\}/)[1]
  const clone = new Function('props', 'formatDateForInput', `return () => {${body}}`)({
    nonConformity: { actions: [
      { id: 1, correction: 'Keep', due_at: '2026-10-10', lab_id: 99, approved_at: 'forged' },
      { id: 2, correction: 'Archived', deleted_at: '2026-10-01' },
    ] },
  }, value => value || '')
  assert.deepEqual(clone(), [{ id: 1, correction: 'Keep', corrective_action: '', due_at: '2026-10-10' }])
  assert.match(source, /actions_present: true/)
  assert.match(source, /if \(form.processing\) return/)
})

test('archive controls use permission gates, retained confirmation and shared error handling', () => {
  for (const name of ['Index', 'Show']) {
    const source = read(name)
    assert.match(source, /useRecordArchive/)
    assert.match(source, /can.archive && !/)
    assert.match(source, /can.edit && !/)
    assert.match(source, /:keep-open-on-confirm="true"/)
    assert.match(source, /:disabled="archive.processing.value"/)
    assert.doesNotMatch(source, /router.delete\(/)
  }
  assert.match(read('Show'), /can.restore && nonConformity.deleted_at/)
  assert.match(read('Show'), /Arquivada · Histórico preservado/)
  assert.match(read('Index'), /archived: props.filters.archived \|\| undefined/)
})

test('evidence failures retain the form and selected files with explicit retry guidance', () => {
  const source = read('NonConformityForm')
  assert.match(source, /onHttpException: response =>/)
  assert.match(source, /response.status === 409/)
  assert.match(source, /onNetworkError:/)
  assert.match(source, /onCancel:/)
  assert.match(source, /form.setError\('request'/)
  assert.match(source, /<FileInput[^>]*:disabled="form.processing"/)
  const submission = source.slice(source.indexOf('function submit()'), source.indexOf('function focusFirstErrorSection'))
  assert.doesNotMatch(submission, /form.reset\(|selectedAttachmentFiles.value = \[\]/)
  assert.match(submission, /\.\.\.options/)
})

test('report exports use accepted filters including archive scope and do not navigate away on failure', async () => {
  const source = read('Index')
  const body = source.match(/function exportReport\(type\) \{([\s\S]*?)\n\}/)[1]
  const requests = []
  const filtering = { value: false }
  const report = new Function('props', 'filtering', 'downloads', 'route', 'URLSearchParams', `return type => {${body}}`)(
    { filters: { archived: 1, search: '100%_match', severity: 'high', start_date: '2026-10-01', end_date: null } },
    filtering, { download: url => requests.push(url) }, name => `/${name}`, URLSearchParams,
  )
  report('excel')
  const url = new URL(requests[0], 'https://example.test')
  assert.equal(url.searchParams.get('archived'), '1')
  assert.equal(url.searchParams.get('search'), '100%_match')
  assert.equal(url.searchParams.get('start_date'), '2026-10-01')
  assert.equal(url.searchParams.has('end_date'), false)
  filtering.value = true
  report('pdf')
  assert.equal(requests.length, 1)
  for (const name of ['Index', 'Show']) {
    assert.match(read(name), /useFileDownload/)
    assert.match(read(name), /role="status">A preparar exportação/)
    assert.match(read(name), /:disabled="downloads.processing.value/)
    assert.doesNotMatch(read(name), /window.location.assign/)
  }
})

test('filter errors persist and summary scope is explicit', () => {
  const source = read('Index')
  assert.match(source, /onError: errors =>/)
  assert.match(source, /onNetworkError:/)
  assert.match(source, /onBeforeUnmount\(\(\) => window.clearTimeout\(filterTimeout\)\)/)
  assert.match(source, /Indicadores e exportações:/)
  assert.match(source, /aria-controls="nc-filters" :aria-expanded="filtersExpanded"/)
  assert.match(source, /:aria-pressed="taskFilter === key"/)
  assert.match(source, /stats\?\.attention/)
  assert.match(source, /Datas de relato dos registos filtrados/)
  assert.doesNotMatch(source, /Registos e resoluções dos últimos meses/)
})

test('the journey names who signed each stage and points at the one still to be signed', () => {
  const format = value => `dia ${value}`
  const states = record => journeyOf({ reported_by: 'Marta', reported_at: 1, ...record }, false, format).map(step => step.state)

  assert.deepEqual(states({ status: 'opened' }), ['done', 'current', 'todo', 'todo', 'todo'])
  assert.deepEqual(states({ status: 'in_progress' }), ['done', 'current', 'todo', 'todo', 'todo'])
  assert.deepEqual(states({ status: 'resolved' }), ['done', 'done', 'done', 'current', 'todo'])
  assert.deepEqual(states({ status: 'resolved', verified_at: 3 }), ['done', 'done', 'done', 'done', 'current'])
  assert.deepEqual(states({ status: 'closed', verified_at: 3 }), ['done', 'done', 'done', 'done', 'done'])
  assert.equal(journeyOf({ status: 'opened' }, true, format).length, 4)

  const resolved = journeyOf({ status: 'resolved', resolved_at: 5, workflow_history: [{ action: 'resolve', actor_name: 'Antes' }, { action: 'resolve', actor_name: 'Edson' }] }, false, format)
  assert.deepEqual([resolved[2].title, resolved[2].note], ['Edson', 'dia 5'])
})

test('a dossier says what it still lacks before its resolution', () => {
  const lacking = record => readiness(record).filter(item => !item.done).map(item => item.key)

  assert.deepEqual(lacking({}), ['owner', 'cause', 'actions', 'prevention', 'evidence'])
  assert.deepEqual(lacking({ assigned_to: 'Marta', due_date: '2026-12-24', root_cause: ' ', actions: [{ deleted_at: '2026-12-01' }] }), ['cause', 'actions', 'prevention', 'evidence'])
  assert.deepEqual(lacking({ assigned_to_id: 1, due_date: '2026-12-24', root_cause: 'Sonda', actions: [{}], preventive_actions: 'Plano', media_attachments: [{}] }), [])
})

test('the five whys stay plain text that reports can print and the form can reopen', () => {
  const answers = ['A sonda falhou', ' Não foi calibrada ', '']
  const text = whysToText(answers)

  assert.equal(text, 'Porquê 1. A sonda falhou\nPorquê 2. Não foi calibrada')
  assert.deepEqual(textToWhys(text), ['A sonda falhou', 'Não foi calibrada'])
  assert.equal(textToWhys('Uma causa escrita à mão'), null)
  assert.equal(textToWhys(''), null)
})

test('the next intervention guides only the permitted user to the missing work', () => {
  const planned = { id: 8, stage: 'planned', can_implement: true }
  const failed = { id: 9, stage: 'ineffective' }
  const record = { status: 'in_progress', actions: [planned, failed] }
  const plan = { tracked: true, checks: [{ key: 'containment', done: false }] }
  assert.equal(nextIntervention(record, plan, true).item.id, 9)
  assert.equal(nextIntervention(record, plan, false).item.id, 8)
  assert.equal(nextIntervention({ ...record, actions: [] }, plan, true).work, 'investigate')
  assert.equal(nextIntervention({ ...record, actions: [failed] }, plan, false), null)
  assert.equal(nextIntervention({ ...record, status: 'resolved' }, plan, true), null)
  assert.equal(nextIntervention(record, { ...plan, ready: true }, true), null)
  assert.equal(nextIntervention(record, { ...plan, tracked: false }, true), null)
})

test('assessment requires explicit evidence for every action and preserves a negative result', () => {
  const pass = { outcome: 'effective', evidence: 'Conferido' }
  assert.equal(assessmentSummary([]).ready, false)
  assert.equal(assessmentSummary([pass, { outcome: '', evidence: 'Conferido' }]).ready, false)
  assert.equal(assessmentSummary([pass, { outcome: 'ineffective', evidence: ' ' }]).ready, false)
  assert.deepEqual(assessmentSummary([pass, { outcome: 'ineffective', evidence: 'Repetiu-se' }]), { failed: 1, ready: true, complete: 2 })
  assert.equal(assessmentSummary([pass, pass]).ready, true)
  assert.match(read('NonConformityLifecycle'), /form\.source_revision !==/)
  assert.match(read('NonConformityWork'), /crypto.randomUUID\(\)/)
  assert.match(read('NonConformityWork'), /v-if="!form.containment && chartResponse.length <= 10000"/)
  assert.match(read('NonConformityWork'), /@click="form.containment = chartResponse"/)
  assert.match(read('Show'), /qualitySource\?\.kind === 'control_point' \? qualitySource.snapshot\?\.response : null/)
  assert.match(read('NonConformityPanel'), /<DraftGuard/)
  assert.match(read('NonConformityForm'), /<DraftGuard :dirty="form.isDirty/)
  assert.match(read('NonConformityForm'), /actions: cloneInitialActions\(\)/)
})

test('triage carries forward the recorded deadline, including an overdue time, and only suggests a first deadline', () => {
  const today = '2026-12-21'
  assert.equal(triageDeadline({ due_date: '2026-11-05T13:40:00', severity: 'high' }, today), '2026-11-05T13:40')
  assert.equal(triageDeadline({ severity: 'high' }, today), '2026-12-28T18:00')
  assert.equal(triageDeadline({ severity: 'critical' }, today), '2026-12-23T18:00')
  assert.match(read('NonConformityTriage'), /data\.due_date === originalDeadline \? props\.record\.due_date/)
})

test('incomplete assessments retain their action identifiers as other actions are completed', () => {
  const checks = [
    { action_id: 17, outcome: '', evidence: 'Observação' },
    { action_id: 23, outcome: 'ineffective', evidence: 'Recorrência' },
    { action_id: 45, outcome: 'effective', evidence: ' ' },
  ]
  assert.deepEqual(remainingAssessments(checks).map(check => check.action_id), [17, 45])
  checks[0].outcome = 'effective'
  assert.equal(remainingAssessments(checks)[0].action_id, 45)
  assert.equal(assessmentSummary(checks).complete, 2)
  assert.match(read('NonConformityLifecycle'), /@click="focusNextAssessment"/)
  assert.match(read('NonConformityLifecycle'), /executionFiles\.get\(check\.action_id\)/)
})

test('opening another step removes the previous confirmation only for the current case', () => {
  toast.add({ dedupeKey: 'nc-step-7', type: 'success', message: 'Atribuída' })
  toast.add({ dedupeKey: 'nc-step-7', type: 'warning', message: 'Rever' })
  toast.add({ dedupeKey: 'nc-step-9', type: 'success', message: 'Outra' })
  toast.add({ dedupeKey: 'new-message', notificationSession: 'a', message: 'Notificação' })
  assert.equal(toast.items.length, 3)
  dismissStepMessage(7)
  assert.deepEqual(toast.items.map(item => item.dedupeKey), ['nc-step-9', 'new-message'])
  toast.clear()
})

test('a case opens from an occurrence, a repeat or a stock item, whose sources carry no kind', async () => {
  const parts = Object.fromEntries(['Create', 'NonConformityForm'].map(name => [name, parse(read(name)).descriptor]))
  const render = new Function('Vue', compileTemplate({ id: 'Create', source: parts.Create.template.content, compilerOptions: { mode: 'function' } }).code)(Vue)
  const existing = { number: 'NC-1', url: '/nc/1' }
  const shown = async source => {
    const app = Vue.createSSRApp({ setup: () => ({ prefill: { source: { ...source, existing } }, route: name => '/' + name, $page: { props: { errors: {} } } }), render })
    app.config.warnHandler = () => {}
    app.component('Link', { props: ['href'], render() { return Vue.h('a', { href: this.href }, this.$slots.default?.()) } })
    return renderToString(app)
  }
  assert.match(await shown({ label: 'Ocorrência 2026/001', url: '/occurrences/1' }), /Voltar à origem/)
  assert.match(await shown({ kind: 'supplier_order', label: 'Encomenda', url: '/orders/1' }), /Voltar ao fornecedor/)
  assert.doesNotMatch(parts.NonConformityForm.template.content, /source\.kind\.startsWith/)
})
