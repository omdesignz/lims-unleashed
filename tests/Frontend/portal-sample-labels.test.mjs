import { readFileSync } from 'node:fs'
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { compileScript, compileTemplate, parse } from '@vue/compiler-sfc'
import { canPrintSampleLabels, deliveryLimit, deliveryProgress, normalizeSampleCode, printSelection, scanEntryIssue, scanIssue, scannedDelivery } from '../../resources/js/Support/sampleLabels.mjs'

const ticket = { id: 21, revision: 'approval-1' }
const code = 'L1-21-3-1234567890ABCDEF1234'
const sample = { index: 2, code }
const sheet = { edition: 'edition-1', rows: [1, 3, 5].map(position => ({ position })) }

test('customers may print only open, approved requests with outstanding samples', () => {
  const request = { intake: { approved_at: '2026-12-21', received: 0, total: 3 }, status: 'in_progress' }
  assert.equal(canPrintSampleLabels(request), true)
  assert.equal(canPrintSampleLabels({ ...request, status: 'pending', intake: { ...request.intake, received: 2 } }), true)
  for (const change of [
    { status: 'completed' }, { status: 'cancelled' }, { can_contact: false }, { intake: null },
    { intake: { ...request.intake, approved_at: null } }, { intake: { ...request.intake, received: 3 } },
  ]) assert.equal(canPrintSampleLabels({ ...request, ...change }), false)
})

test('the preview, QR print order and page count follow original positions after a partial delivery', () => {
  assert.deepEqual(printSelection(sheet, [5, 3], 'A4', '24', 24), {
    preview: { position: 3 }, pages: 2, query: { format: 'A4', start: 24, rows: '3,5', edition: sheet.edition },
  })
  for (const format of ['60x40', '50x30']) {
    assert.deepEqual(printSelection(sheet, [1, 3, 5], format, 24, 24), {
      preview: { position: 1 }, pages: 3, query: { format, edition: sheet.edition },
    })
  }
  const many = { ...sheet, rows: Array.from({ length: 53 }, (_, i) => ({ position: i + 1 })) }
  const positions = many.rows.map(row => row.position)
  assert.equal(printSelection(many, positions, 'A4', 1, 24).pages, 3)
  assert.equal(printSelection(many, positions, 'A4', 24, 24).pages, 4)
})

test('invalid paper offsets, stale positions and an empty selection leave printing unavailable', () => {
  for (const start of ['', null, 0, 'ABC', 25, -2, 1.5]) assert.equal(printSelection(sheet, [1], 'A4', start, 24), null)
  for (const rows of [[], [2], [1, 4], [3, 3]]) assert.equal(printSelection(sheet, rows, 'A4', 1, 24), null)
  assert.equal(printSelection(null, [1], 'A4', 1, 24), null)
})

test('line endings and lower case are normalised, invalid content and rapid duplicate scans stay local', () => {
  assert.equal(normalizeSampleCode('  ' + code.toLowerCase() + '\r\n'), code)
  assert.equal(normalizeSampleCode(null), '')
  assert.equal(scanEntryIssue(code, [], []), null)
  for (const invalid of ['https://example.test', 'L1-1-2-000', code + 'F', code.replace('-3-', '-0-'), code.replace('L1-', 'L1-0')]) {
    assert.match(scanEntryIssue(invalid, [], []), /Código inválido/)
  }
  assert.match(scanEntryIssue(code, [code], []), /já faz parte/)
  assert.match(scanEntryIssue(code, [], [sample]), /já faz parte/)
  assert.equal(deliveryLimit, 50)
  assert.match(scanEntryIssue(code, Array(48).fill('pending'), [{}, {}]), /50 amostras/)
})

test('the first scan honours an optional request and following scans must belong to that approval', () => {
  const result = { ticket, sample }
  assert.equal(scanIssue(null, [], result), null)
  assert.equal(scanIssue({ id: 21 }, [], result), null)
  assert.match(scanIssue({ id: 22 }, [], result), /pedido seleccionado/)
  assert.match(scanIssue({ ...ticket, id: 22 }, [], result), /outro pedido/)
  assert.match(scanIssue({ ...ticket, revision: 'changed' }, [], result), /aprovação/)
  assert.match(scanIssue(ticket, [sample], result), /amostra 3 já está/)
  assert.match(scanIssue(ticket, Array(deliveryLimit).fill({ index: 1 }), result), /50 amostras/)
})

test('overlapping receipts identify only the original positions and never double-count the delivery', () => {
  const update = { total: 5, received_indexes: [1, 2] }
  const pending = { index: 4 }
  assert.deepEqual(deliveryProgress(update, [pending, sample]), {
    received: 2, incoming: 1, remaining: 2, conflicts: [sample],
  })
  assert.deepEqual(deliveryProgress(update, [pending]), {
    received: 2, incoming: 1, remaining: 2, conflicts: [],
  })
  assert.deepEqual(deliveryProgress(null, []), { received: 0, incoming: 0, remaining: 0, conflicts: [] })
})

test('physical confirmation keeps each signature paired with its actual row even out of order', () => {
  const data = { conditioning_status: 'restricted', integrity_observations: 'Tampa', chain_of_custody_notes: 'Balcão' }
  const other = { index: 0, code: 'L1-21-1-1234567890ABCDEF1234' }
  assert.deepEqual(scannedDelivery(data, ticket, [sample, other]), {
    ...data, rows: [2, 0], codes: [code, other.code], received: true, revision: ticket.revision,
  })
})

test('the print page, queue, receipt controls and camera compile as Vue components', () => {
  for (const file of ['Pages/ClientPortal/Requests/Labels', 'Pages/VAPSamples/Scan', 'Components/customer-requests/ReceiptFields',
    'Components/customer-requests/SampleLabelCamera', 'Components/customer-requests/SampleList']) {
    const filename = file + '.vue'
    const { descriptor, errors } = parse(readFileSync(new URL('../../resources/js/' + filename, import.meta.url), 'utf8'), { filename })
    assert.deepEqual(errors, [])
    const { bindings } = compileScript(descriptor, { id: filename })
    assert.deepEqual(compileTemplate({ source: descriptor.template.content, filename, id: filename, compilerOptions: { bindingMetadata: bindings } }).errors, [])
  }
})

test('camera reads are opt-in, single-label and stopped when hidden, disabled or closed during permission', async () => {
  const { effectScope, nextTick, reactive, ref, watch } = await import('vue')
  const source = readFileSync(new URL('../../resources/js/Components/customer-requests/SampleLabelCamera.vue', import.meta.url), 'utf8')
  const { descriptor } = parse(source)
  const script = descriptor.scriptSetup.content
  const scope = effectScope()
  const props = reactive({ disabled: false })
  const document = Object.assign(new EventTarget(), { hidden: false })
  const reads = []
  let frame = [code], requests = 0, stops = 0, tick, dispose
  const track = Object.assign(new EventTarget(), { stop: () => { stops++ } })
  const stream = { getTracks: () => [track], getVideoTracks: () => [track] }
  const navigator = { mediaDevices: { getUserMedia: async () => { requests++; return stream } } }
  const window = {
    BarcodeDetector: class {
      static async getSupportedFormats() { return ['qr_code'] }
      async detect() { return frame.map(rawValue => ({ rawValue })) }
    },
    setTimeout(callback) { tick = callback; return 1 },
  }
  const setup = new Function('props', 'emit', 'window', 'navigator', 'document', 'ref', 'watch', 'nextTick', 'onMounted', 'onBeforeUnmount', 'defineExpose', 'clearTimeout',
    script.slice(script.indexOf('const controls')) + '\nreturn { start, stop, video, controls, status, guidance, error }')
  const reader = scope.run(() => setup(props, (event, text) => reads.push([event, text]), window, navigator, document, ref, watch,
    nextTick, fn => fn(), fn => { dispose = fn }, () => {}, () => { tick = null }))
  reader.controls.value = { scrollIntoView() {} }
  reader.video.value = { play: async () => {} }
  assert.equal(requests, 0)
  await reader.start()
  assert.equal(reader.status.value, 'active')
  await tick()
  assert.deepEqual(reads, [['scan', code]])
  frame = [code, 'other']
  await tick()
  assert.match(reader.guidance.value, /única etiqueta/)
  assert.equal(reads.length, 1)
  frame = ['next']
  await tick()
  assert.deepEqual(reads[1], ['scan', 'next'])
  document.hidden = true
  document.dispatchEvent(new Event('visibilitychange'))
  assert.equal(stops, 1)
  assert.equal(reader.video.value.srcObject, null)
  assert.equal(tick, null)

  document.hidden = false
  await reader.start()
  props.disabled = true
  await nextTick()
  assert.equal(stops, 2)
  await reader.start()
  assert.equal(requests, 2)
  props.disabled = false
  let allowCamera
  navigator.mediaDevices.getUserMedia = () => new Promise(resolve => { allowCamera = resolve })
  const opening = reader.start()
  await nextTick()
  dispose()
  allowCamera(stream)
  await opening
  assert.equal(stops, 3)
  assert.equal(reader.status.value, 'idle')
  assert.equal(tick, null)
  scope.stop()
})
