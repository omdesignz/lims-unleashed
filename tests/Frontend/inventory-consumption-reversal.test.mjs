import { suggestedBatch } from '../../resources/js/Support/inventoryLots.mjs'
import { laboratoryDate } from '../../resources/js/Utils/presentation.mjs'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { test } from 'node:test'
import { computed, ref } from 'vue'
import { compileScript, compileTemplate, parse } from '@vue/compiler-sfc'

const read = path => readFileSync(new URL(`../../resources/js/${path}`, import.meta.url), 'utf8')
const source = read('Composables/useConsumptionReversal.js')

function state() {
  const calls = []
  let allowed = true
  const form = {
    processing: false,
    post: (url, options) => { calls.push({ url, options }) },
  }
  const body = source.replace(/^import .*\n/gm, '').replace('export function', 'function')
  const create = new Function('ref', 'computed', 'useForm', `${body}; return useConsumptionReversal`)(ref, computed, () => form)
  const reversal = create({ canReverse: () => allowed, reverseUrl: id => `/consumption/${id}/reverse` })
  return { reversal, calls, form, permission: value => { allowed = value } }
}

const record = () => ({ id: 7, reagent_name: 'Reagent A', quantity_used: '0.0001', warehouse: { name: 'Store A' } })

test('changing reagent resets dependent stock choices but preserves the entered technician', () => {
  const page = read('Pages/VAPInventory/Reagents/CreateConsumption.vue')
  const body = page.match(/function onReagentChange\(\) \{([\s\S]*?)\n\}/)[1]
  const warehouse = page.match(/function chooseWarehouse[\s\S]*?\n\}/)[0]
  const cleared = []
  const form = { reagent_id: 3, warehouse_id: 8, batch_id: 34, quantity_used: '1.25', used_by: 'Actual technician',
    clearErrors: (...keys) => cleared.push(...keys) }
  const warehouses = ref([])
  const position = computed(() => warehouses.value.find(row => row.id === form.warehouse_id)?.position)
  const change = new Function('form', 'availableWarehouses', 'position', 'suggestedBatch', warehouse + '\n' + body)
  change(form, warehouses, position, suggestedBatch)
  assert.equal(form.warehouse_id, '')
  assert.equal(form.batch_id, '')
  assert.equal(form.quantity_used, '')
  assert.ok(cleared.includes('batch_id'))
  assert.equal(form.used_by, 'Actual technician')
  warehouses.value = [{ id: 12, available_stock: '1.2500', position: { batches: [{ id: 14, qty_remaining: '1.2500' }] } }]
  form.used_by = ''
  change(form, warehouses, position, suggestedBatch)
  assert.equal(form.used_by, '')
  assert.equal(form.warehouse_id, 12)
  assert.equal(form.batch_id, 14)
  const { descriptor, errors } = parse(page)
  assert.deepEqual(errors, [])
  const script = compileScript(descriptor, { id: 'create-consumption' })
  const template = compileTemplate({ id: 'create-consumption', filename: 'CreateConsumption.vue', source: descriptor.template.content,
    compilerOptions: { bindingMetadata: script.bindings } })
  assert.deepEqual(template.errors, [])
})

test('intake defaults and resets to the signed-in operator without overriding the server redirect', () => {
  const page = read('Pages/VAPInventory/Reagents/CreateConsumption.vue')
  const initial = page.match(/const form = useForm\((\{[\s\S]*?\n\})\)/)[1]
  const props = { reagents: [], equipmentOptions: [], prefill: {}, users: [{ id: 23, name: 'Signed-in operator' }], backUrl: '/dashboard' }
  const source = page.match(/const materials = computed\(\(\) => (.+)\)/)[1]
  const createDefaults = new Function('props', 'laboratoryDate', `const materials = { value: ${source} }; return (${initial})`)
  const prefilled = { ...props, reagents: [{ id: 8, material: false }, { id: 11, material: true }] }
  assert.equal(createDefaults({ ...prefilled, prefill: { item_id: 8 } }, laboratoryDate).reagent_id, '')
  assert.equal(createDefaults({ ...prefilled, prefill: { item_id: 11 } }, laboratoryDate).reagent_id, 11)
  const defaults = createDefaults(props, laboratoryDate)
  assert.equal(defaults.date, laboratoryDate(new Date()))
  assert.equal(defaults.used_by, 'Signed-in operator')
  assert.equal(createDefaults({ ...props, users: [] }, laboratoryDate).used_by, '')

  const calls = []
  const visits = []
  const form = { ...defaults, used_by: 'Actual technician',
    post: (url, options) => calls.push({ url, options }),
    reset: () => Object.assign(form, defaults),
  }
  const confirmation = { value: true }
  const confirm = page.match(/function confirmSubmit\(\) \{([\s\S]*?)\n\}/)[1]
  const submit = new Function('form', 'showSubmitConfirmation', 'route', 'router', 'isFormValid', confirm)
  const router = { visit: url => visits.push(url) }
  submit(form, confirmation, name => name, router, { value: false })
  assert.equal(calls.length, 0)
  confirmation.value = true
  submit(form, confirmation, name => name, router, { value: true })
  assert.equal(confirmation.value, false)
  assert.equal(calls.length, 1)
  assert.equal(calls[0].url, 'vap-inventory.reagents.consumption.store')
  assert.equal(form.used_by, 'Actual technician')
  assert.equal(calls[0].options.preserveScroll, true)
  calls[0].options.onSuccess()
  assert.equal(form.used_by, 'Signed-in operator')
  assert.deepEqual(visits, [])

  const back = page.match(/function goBack\(\) \{([\s\S]*?)\n\}/)[1]
  const goBack = new Function('props', 'route', 'router', back)
  goBack(props, name => name, { visit: url => visits.push(url) })
  goBack({ backUrl: '' }, name => name, { visit: url => visits.push(url) })
  assert.deepEqual(visits, ['/dashboard', 'dashboard'])
})

test('confirmation freezes identity, amount and location and rejects replacement intent', () => {
  const { reversal } = state()
  const current = record()
  assert.equal(reversal.open(current), true)
  current.id = 9
  current.quantity_used = '99.0000'
  current.warehouse.name = 'Changed'
  assert.equal(reversal.pending.value.id, 7)
  assert.equal(reversal.pending.value.quantity_used, '0.0001')
  assert.equal(reversal.pending.value.warehouse.name, 'Store A')
  assert.equal(reversal.open(record()), false)
})

test('POST dispatches only frozen route identity; pending confirmation survives until success', () => {
  const { reversal, calls } = state()
  reversal.open(record())
  assert.equal(reversal.confirm(), true)
  assert.equal(calls[0].url, '/consumption/7/reverse')
  assert.equal(reversal.processing.value, true)
  assert.equal(reversal.confirm(), false)
  assert.equal(reversal.close(), false)
  assert.equal(reversal.pending.value.id, 7)
  calls[0].options.onSuccess()
  calls[0].options.onFinish()
  assert.equal(reversal.pending.value, null)
  assert.equal(reversal.processing.value, false)
})

test('revoked permissions and already-reversed records cannot open or submit confirmation', () => {
  const { reversal, calls, permission } = state()
  assert.equal(reversal.open({ ...record(), reversal: { id: 4 } }), false)
  permission(false)
  assert.equal(reversal.open(record()), false)
  permission(true)
  reversal.open(record())
  permission(false)
  assert.equal(reversal.confirm(), false)
  assert.equal(calls.length, 0)
})

for (const failure of ['validation', 'http', 'network', 'cancel']) {
  test(`${failure} failure keeps intent and exposes persistent feedback`, () => {
    const { reversal, calls } = state()
    reversal.open(record())
    reversal.confirm()
    const { options } = calls[0]
    if (failure === 'validation') options.onError({ consumption: 'Ledger mismatch' })
    if (failure === 'http') assert.equal(options.onHttpException({ status: 403 }), false)
    if (failure === 'network') assert.equal(options.onNetworkError(), false)
    if (failure === 'cancel') options.onCancel()
    options.onFinish()
    assert.equal(reversal.pending.value.id, 7)
    assert.ok(reversal.error.value)
    assert.equal(reversal.processing.value, false)
  })
}

test('synchronous submission failure resets pending protection without losing intent', () => {
  const { reversal, form } = state()
  form.post = () => { throw new Error('Cannot start') }
  reversal.open(record())
  assert.equal(reversal.confirm(), false)
  assert.equal(reversal.processing.value, false)
  assert.equal(reversal.pending.value.id, 7)
  assert.ok(reversal.error.value)
})

for (const name of ['Consumption', 'ShowConsumption']) {
  test(`${name} compiles and exposes retained state, guarded confirmation and four-decimal quantities`, () => {
    const page = read(`Pages/VAPInventory/Reagents/${name}.vue`)
    const { descriptor, errors } = parse(page)
    assert.deepEqual(errors, [])
    const script = compileScript(descriptor, { id: name })
    const template = compileTemplate({ id: name, source: descriptor.template.content, compilerOptions: { bindingMetadata: script.bindings } })
    assert.deepEqual(template.errors, [])
    assert.match(page, /keep-open-on-confirm/)
    assert.match(page, /:disabled="reversal.processing.value"/)
    assert.match(page, /role="alert"/)
    assert.match(page, /hasPermission\('delete_reagent_consumption'\) && !consumption.reversal/)
    assert.match(page, /Revertido/)
    assert.match(page, /maximumFractionDigits: 4/)
    if (name === 'ShowConsumption') {
      assert.match(page, /v-if="consumption.item && !consumption.item.is_archived"/)
      assert.match(page, /formatQuantity\(available\)/)
      assert.match(page, /formatQuantity\(physicalStock\(\)\)/)
      assert.match(page, /Item arquivado\. Identificação preservada neste registo\./)
    }
    assert.doesNotMatch(page, /router\.delete|consumption\.destroy|Eliminar registo/)
  })
}

test('item detail and intake preserve consumption permissions, reversal state and fractional quantities', () => {
  for (const path of ['Pages/VAPInventory/Items/Show.vue', 'Pages/VAPInventory/Reagents/CreateConsumption.vue']) {
    const page = read(path)
    const { descriptor, errors } = parse(page)
    assert.deepEqual(errors, [])
    const script = compileScript(descriptor, { id: path })
    const template = compileTemplate({ id: path, source: descriptor.template.content, compilerOptions: { bindingMetadata: script.bindings } })
    assert.deepEqual(template.errors, [])
  }
  const detail = read('Pages/VAPInventory/Items/Show.vue')
  assert.match(detail, /hasPermission\('add_reagent_consumption'\) && usableStock > 0 && \(item.is_reagent \|\| isReagent \|\| isConsumable\)/)
  assert.match(detail, /consumption.reversal \? `Consumo revertido:/)
  assert.match(detail, /type === 'consumption_reversal'/)
  assert.match(read('Pages/VAPInventory/Reagents/CreateConsumption.vue'), /maximumFractionDigits: 4/)
  assert.match(read('Pages/VAPInventory/Reagents/ShowConsumption.vue'), /ArrowUturnLeftIcon/)
})

test('generated named route exposes POST reversal and no destructive consumption route', () => {
  const ziggy = JSON.parse(read('ziggy.js').match(/^const Ziggy = (.*);$/m)[1])
  assert.equal(ziggy.routes['vap-inventory.reagents.consumption.reverse'].uri, 'vap-inventory/reagents/consumption/{consumption}/reverse')
  assert.deepEqual(ziggy.routes['vap-inventory.reagents.consumption.reverse'].methods, ['POST'])
  assert.equal(ziggy.routes['vap-inventory.reagents.consumption.destroy'], undefined)
})

test('consumption pages use the existing permission composable export', () => {
  assert.match(read('Composables/usePermissions.js'), /export function usePermission\(\)/)
  for (const path of ['Pages/VAPInventory/Items/Show.vue', 'Pages/VAPInventory/Reagents/Consumption.vue', 'Pages/VAPInventory/Reagents/ShowConsumption.vue']) {
    const page = read(path)
    assert.match(page, /import \{ usePermission \} from '@\/Composables\/usePermissions'/)
    assert.match(page, /const \{ hasPermission \} = usePermission\(\)/)
    assert.doesNotMatch(page, /\busePermissions\(/)
  }
})

test('stock movement presents server-classified receipts and reversals as inbound and consumption as outbound', () => {
  const page = read('Pages/VAPInventory/Reports/StockMovement.vue')
  assert.match(page, /<Head title="Movimento de existências"/)
  const { descriptor, errors } = parse(page)
  assert.deepEqual(errors, [])
  const script = compileScript(descriptor, { id: 'stock-movement' })
  assert.deepEqual(compileTemplate({ id: 'stock-movement', source: descriptor.template.content, compilerOptions: { bindingMetadata: script.bindings } }).errors, [])
  assert.doesNotMatch(page, /const (inbound|outbound)Codes/)
  const label = page.match(/function quantityLabel\(transaction\) \{[\s\S]*?\n\}/)[0]
  const format = page.match(/function formatQuantity\(value\) \{[\s\S]*?\n\}/)[0]
  const render = new Function(`${format}; ${label}; return quantityLabel`)()
  assert.equal(render({ is_addition: true, is_deduction: false, type: { code: 'consumption_reversal' }, qty: '0.0001' }), '+0,0001')
  assert.equal(render({ is_addition: true, is_deduction: false, type: { code: 'RECEIPT' }, qty: '1.2500' }), '+1,25')
  assert.equal(render({ is_addition: false, is_deduction: true, type: { code: 'consumption' }, qty: '-0.0001' }), '-0,0001')
  assert.equal(render({ is_addition: false, is_deduction: false, type: { code: 'transfer' }, qty: '1.2500' }), '1,25')
  assert.equal(render({ is_addition: false, is_deduction: false, type: null, qty: '1.2500' }), '1,25')
  for (const name of ['transactionTypeTone', 'quantityTone']) {
    const source = page.match(new RegExp(`function ${name}\\(transaction\\) \\{[\\s\\S]*?\\n\\}`))[0]
    const tone = new Function(`${source}; return ${name}`)()
    assert.equal(tone({ is_addition: true }), name === 'transactionTypeTone' ? 'ok' : 'text-[var(--pl-ok)]')
    assert.equal(tone({ is_deduction: true }), name === 'transactionTypeTone' ? 'bad' : 'text-[var(--pl-bad)]')
    assert.equal(tone({ type: null }), name === 'transactionTypeTone' ? 'neutral' : '')
  }
})

test('ledger page counts incoming and outgoing rows using the same server classification', () => {
  const page = read('Pages/InventoryTransactions/Index.vue')
  assert.match(page, /<Head title="Livro de movimentos"/)
  const { descriptor, errors } = parse(page)
  assert.deepEqual(errors, [])
  const script = compileScript(descriptor, { id: 'ledger-direction' })
  assert.deepEqual(compileTemplate({ id: 'ledger-direction', source: descriptor.template.content, compilerOptions: { bindingMetadata: script.bindings } }).errors, [])
  assert.doesNotMatch(page, /const (incoming|outgoing)Codes/)
  const incoming = page.match(/const incomingCount = computed\(\(\) => (.*)\);/)[1]
  const outgoing = page.match(/const outgoingCount = computed\(\(\) => (.*)\);/)[1]
  const counts = new Function('rows', `return [${incoming}, ${outgoing}]`)
  assert.deepEqual(counts({ value: [
    { type_code: 'RECEIPT', is_addition: true, is_deduction: false },
    { type_code: 'consumption_reversal', is_addition: true, is_deduction: false },
    { type_code: 'consumption', is_addition: false, is_deduction: true },
    { type_code: 'transfer', is_addition: false, is_deduction: false },
  ] }), [2, 1])
})

test('read-only tables never offer record creation through their empty state', () => {
  const table = read('Components/records-table.vue')
  const empty = read('Components/empty-state.vue')
  const expression = table.match(/const canCreate = computed\(\(\) => (.*)\);/)[1]
  const canCreate = new Function('props', 'hasPermission', `return ${expression}`)
  assert.equal(canCreate({ createAction: false, model: 'immutable_itransactions' }, () => true), false)
  assert.equal(canCreate({ createAction: true, model: 'iitems' }, () => false), false)
  assert.equal(canCreate({ createAction: true, model: 'iitems' }, (permission) => permission === 'add_iitems'), true)
  assert.match(table, /:show-create="canCreate"/)
  assert.match(table, /:description="canCreate \?/)
  assert.match(empty, /v-if="showCreate"/)
  assert.match(empty, /showCreate: \{ type: Boolean, default: true \}/)
  for (const [index, source] of [table, empty].entries()) {
    const { descriptor, errors } = parse(source)
    assert.deepEqual(errors, [])
    const id = `read-only-empty-${index}`
    const script = compileScript(descriptor, { id })
    assert.deepEqual(compileTemplate({ id, source: descriptor.template.content, compilerOptions: { bindingMetadata: script.bindings } }).errors, [])
  }
})
