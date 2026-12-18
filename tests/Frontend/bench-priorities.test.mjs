import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import { effectScope, ref, nextTick } from 'vue'
import { compileScript, compileTemplate, parse } from '@vue/compiler-sfc'
import { applyEquipmentToAll, equipmentOfResult, equipmentOption, equipmentState } from '../../resources/js/Support/resultEquipment.js'
import { isOutsideReference } from '../../resources/js/Support/resultLimits.js'
import { useRecordSearch } from '../../resources/js/Composables/useRecordSearch.js'

const read = (path) => readFileSync(new URL(`../../resources/js/${path}`, import.meta.url), 'utf8')

test('the screens touched by the bench priorities compile', () => {
  for (const path of [
    'Pages/VAPSamples/Queue.vue', 'Pages/LaboratoryWorkbench.vue', 'Shared/Layouts/Layout.vue',
    'Components/results/ResultEquipmentField.vue', 'Components/results/ResultItem.vue',
    'Components/results/IndividualResultEntry.vue', 'Components/results/InsertResultComponent.vue',
    'Components/results/ResultReviewSurface.vue',
  ]) {
    const { descriptor, errors } = parse(read(path), { filename: path })
    assert.deepEqual(errors, [], path)
    const script = compileScript(descriptor, { id: path })
    assert.deepEqual(compileTemplate({ source: descriptor.template.content, filename: path, id: path, compilerOptions: { bindingMetadata: script.bindings } }).errors, [], path)
  }
})

test('the queue and Today show the agreed delivery date and mark late and urgent work', () => {
  const queue = read('Pages/VAPSamples/Queue.vue')
  assert.match(queue, /\{ key: 'overdue', label: 'Atrasadas', value: props\.overdue/)
  assert.match(queue, /<th scope="col" class="text-right">Entrega acordada<\/th>/)
  assert.match(queue, /<StatusChip v-if="sample\.overdue" tone="bad"/)
  assert.match(queue, /<StatusChip v-else-if="sample\.urgent" tone="wait"/)
  assert.match(read('Pages/LaboratoryWorkbench.vue'), /route\('vap_samples\.queue', \{ due: 'overdue' \}\)/)
  assert.match(read('Pages/VAPSamples/Index.vue'), /v-model="form\.client_submitted_info\.priority"/)
})

test('numeric results outside their reference interval are flagged; text and open limits are not', () => {
  assert.equal(isOutsideReference('7.9', '6.5', '7.5'), true)
  assert.equal(isOutsideReference('6,4', '6.5', null), true)
  assert.equal(isOutsideReference('7.0', '6.5', '7.5'), false)
  assert.equal(isOutsideReference('7.5', '6.5', '7.5'), false)
  assert.equal(isOutsideReference('12', null, ''), false)
  assert.equal(isOutsideReference('', '1', '2'), false)
  assert.equal(isOutsideReference('Ausência', '1', '2'), false)
  assert.equal(isOutsideReference('< 1', '1', '2'), false)
  assert.match(read('Components/results/IndividualResultEntry.vue'), /v-if="outsideReference" class="pl-banner pl-banner-bad/)
})

test('the equipment of a result comes from the choice or from its recorded evidence', () => {
  const chosen = { value: 7, label: 'BAL-01 Balança' }
  assert.equal(equipmentOfResult({ equipment_id: chosen }), chosen)
  assert.deepEqual(equipmentOfResult({ extra_data: { equipment: { equipment_id: 7, code: 'BAL-01', name: 'Balança', metrology_status: 'validated', next_calibration_date: '2027-03-12' } } }),
    { value: 7, label: 'BAL-01 Balança', metrology_status: 'validated', next_calibration_date: '2027-03-12' })
  assert.equal(equipmentOfResult({ extra_data: { equipment: { equipment_id: null } } }), null)
  assert.equal(equipmentOfResult({}), null)
  assert.deepEqual(equipmentOption({ value: 3, label: 'pH-2 Medidor', name: 'Medidor', metrology_status: 'hold', ready: false }),
    { value: 3, label: 'pH-2 Medidor', metrology_status: 'hold', next_calibration_date: null })
})

test('the metrological state says whether the equipment is released for testing', () => {
  assert.deepEqual(equipmentState({ metrology_status: 'validated', next_calibration_date: '2027-03-12' }),
    { tone: 'ok', label: 'Calibração válida', detail: 'Próxima calibração: 12/03/2027', released: true })
  assert.equal(equipmentState({ metrology_status: 'review_due' }).tone, 'wait')
  const held = equipmentState({ metrology_status: 'hold' })
  assert.equal(held.tone, 'bad')
  assert.equal(held.released, false)
  assert.match(held.detail, /Não está liberado para ensaio/)
  assert.equal(equipmentState({ metrology_status: 'incomplete' }).released, false)
  assert.equal(equipmentState(null), null)
})

test('one equipment can be cited on every result that has none', () => {
  const kept = { value: 1, label: 'Outro' }
  const results = [{}, { equipment_id: kept }, { requires_calculation: true }, { extra_data: { equipment: { equipment_id: 9 } } }]
  const shared = { value: 5, label: 'BAL-01' }

  assert.equal(applyEquipmentToAll(results, shared), 1)
  assert.equal(results[0].equipment_id, shared)
  assert.equal(results[1].equipment_id, kept)
  assert.equal(results[2].equipment_id, undefined)
  assert.equal(results[3].equipment_id, undefined)
  assert.equal(applyEquipmentToAll(results, shared), 0)
})

test('record search debounces, drops stale answers and settles before Enter opens a record', async () => {
  const query = ref('')
  const calls = []
  const fetcher = (url, { signal }) => new Promise((resolve, reject) => {
    calls.push(url)
    const term = decodeURIComponent(url.split('q=')[1])
    const timer = setTimeout(() => resolve({ ok: true, json: async () => ({ groups: [{ label: 'Amostras', items: [{ label: term, href: `/s/${term}` }] }] }) }), term === 'SMP-1' ? 30 : 5)
    signal.addEventListener('abort', () => { clearTimeout(timer); reject(Object.assign(new Error('aborted'), { name: 'AbortError' })) })
  })
  const search = useRecordSearch(query, { endpoint: () => '/search/records', delay: 5, fetcher })

  query.value = 'S'
  await nextTick()
  assert.equal(search.searching.value, false, 'one character does not search')

  query.value = 'SMP-1'
  await nextTick()
  assert.equal(search.searching.value, true)
  await new Promise((resolve) => setTimeout(resolve, 15))
  query.value = 'SMP-12'
  await nextTick()
  await search.settle()

  assert.deepEqual(calls, ['/search/records?q=SMP-1', '/search/records?q=SMP-12'])
  assert.equal(search.groups.value[0].items[0].label, 'SMP-12')
  assert.equal(search.searching.value, false)

  query.value = ''
  await nextTick()
  assert.deepEqual(search.groups.value, [])

  const failing = useRecordSearch(query, { endpoint: () => '/x', delay: 1, fetcher: async () => ({ ok: false }) })
  query.value = 'abc'
  await nextTick()
  await failing.settle()
  assert.equal(failing.failed.value, true)
})

test('the palette lists records before modules and waits for them on Enter', () => {
  const layout = read('Shared/Layouts/Layout.vue')
  assert.match(layout, /return \[\.\.\.recordGroups\.value, \.\.\.commandGroups\.value/)
  assert.match(layout, /const activateCommandPaletteResult = async \(\) => \{\n  if \(await recordSearch\.settle\(\) && commandPaletteOpen\.value && activeCommand\.value\)/)
  assert.match(layout, /useRecordSearch\(\(\) => commandPaletteOpen\.value \? commandPaletteQuery\.value : ''/)
  assert.match(layout, /aria-label="Fechar procura"/)
  assert.match(layout, /route\('search\.records'\)/)
})

test('registers initialise filters and sort once, without visiting again on mount', () => {
  const table = read('Components/vap-table/table.vue')
  assert.doesNotMatch(table, /props\.query|onMounted\(/)
  assert.match(table, /onBeforeUnmount\(\(\) => updateQuery.cancel\(\)\)/)
  for (const name of ['Samples', 'Analysis', 'DirectCollections', 'Proposals', 'ProposalTemplates', 'ProposalComplianceAgreements']) {
    const page = read(`Pages/${name}/Index.vue`)
    assert.match(page, /:initial-?filters=/i)
    assert.match(page, /:initial-?sort-?field=/i)
    assert.match(page, /:initial-?sort-?direction=/i)
  }
})

test('closing or replacing a search cancels scanner navigation even during JSON decoding', async () => {
  const query = ref('')
  const scope = effectScope()
  let resolveBody, startBody
  const decoding = new Promise(resolve => { startBody = resolve })
  const fetcher = async () => ({ ok: true, json: () => new Promise(resolve => {
    resolveBody = resolve
    startBody()
  }) })
  const search = scope.run(() => useRecordSearch(query, { endpoint: () => '/records', delay: 0, fetcher }))
  query.value = 'AM-0001'
  const first = search.settle()
  await decoding
  query.value = 'AM-0002'
  assert.equal(await first, false)
  resolveBody({ groups: [{ label: 'antigo', items: [] }] })
  const second = search.settle()
  query.value = ''
  assert.equal(await second, false)
  await nextTick()
  assert.deepEqual(search.groups.value, [])
  assert.equal(search.searching.value, false)
  query.value = 'AM-0003'
  const last = search.settle()
  scope.stop()
  assert.equal(await last, false)
})
