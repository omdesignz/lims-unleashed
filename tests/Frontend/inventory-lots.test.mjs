import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { test } from 'node:test'
import { consumptionCards, itemStock, itemStockBadge, openingStock, scannedLine, stockStatus, usableLots, warehouseFieldErrors } from '../../resources/js/Support/inventory.mjs'
import { lotStatus, receiptHold, suggestedMaterialUse, selectedSource, sourceLabel, sources, suggestedBatch } from '../../resources/js/Support/inventoryLots.mjs'

const today = '2026-12-22'
const lot = { id: 1, batch_number: 'L-2', received_date: '2026-12-21', expiry_date: '2026-12-28', qty_remaining: '2.0255', release_state: 'released' }
const position = {
  qty_available: '9.5270', usable_quantity: '5.4765', loose_quantity: '1.4255', min_stock_level: '6.0000',
  batches: [
    { ...lot, id: 3, release_state: 'held', expiry_date: today },
    { ...lot, id: 4, effective_expiry: '2026-12-20' },
    { ...lot, id: 2, expiry_date: today },
    { ...lot, id: 5, qty_remaining: '0.0000' },
    lot,
  ],
}

test('the lot recommendation uses the nearest eligible date, skipping held, expired and depleted balances', () => {
  assert.deepEqual(usableLots(position, today).map(row => row.id), [2, 1, 3, 4])
  assert.equal(suggestedBatch(position, today, null, today), 2)
  assert.equal(suggestedBatch(position, today, 1, today), 1)
  assert.equal(suggestedBatch(position, '2026-12-20', null, today), '')
  assert.match(sourceLabel(sources(position, today, today)[0], 'un'), /L-2 · #2 · 2,0255 un · até 22\/12\/2026/)
  assert.equal(selectedSource(position, '2', today, today).max, 2.0255)
  assert.equal(selectedSource(position, '', today, today).max, 1.4255)
  assert.equal(selectedSource({ qty_available: '6.1000' }, null, today, today).max, 6.1)
})

test('stale or restricted choices cannot silently spend stock from another source', () => {
  for (const id of [3, 4, 5, 6]) {
    const chosen = suggestedBatch(position, today, id, today)
    assert.equal(chosen, id)
    assert.equal(selectedSource(position, chosen, today, today).max, 0)
    assert.ok(selectedSource(position, chosen, today, today).blocked)
  }
  assert.equal(selectedSource(position, 2, '2026-12-20', today).max, 0)
  assert.equal(selectedSource(position, 2, today, '2026-12-23').max, 0)
  assert.equal(selectedSource({ ...position, loose_quantity: '0' }, '', today, today).max, 0)
  for (const id of [1, '']) {
    assert.equal(selectedSource({ ...position, issue_block: 'Pendente' }, id, today, today).max, 0)
  }
})

test('receipt inspection explains the earliest applicable date and non-date holds', () => {
  const reagent = { item: { is_reagent: true } }
  const dated = { expiry_date: today }
  assert.equal(receiptHold(reagent, {}, false, false, today), 'Falta confirmar a validade')
  assert.equal(receiptHold(reagent, dated, false, false, today), '')
  assert.equal(receiptHold({ item: { reagent_expiry_date: '2026-12-21' } }, dated, false, false, today), 'Validade ultrapassada')
  assert.equal(receiptHold(reagent, dated, true, false, today), 'Qualificação do fornecedor pendente')
  assert.equal(receiptHold(reagent, dated, false, true, today), 'Investigação de recepção')
  assert.equal(receiptHold({}, { quarantine: true }, false, false, today), 'Inspecção pendente')
  assert.equal(receiptHold({}, {}, false, false, today), '')
})

test('an unavailable balance is not labelled physically empty or confused with a local shortage', () => {
  const blocked = { ...position, usable_quantity: '0.0000' }
  assert.equal(itemStockBadge(itemStock([blocked])).label, 'Sem saldo disponível')
  assert.equal(itemStockBadge(itemStock([blocked, position])).label, 'Rutura parcial')
  assert.equal(itemStockBadge(itemStock([position])).label, 'Abaixo do mínimo')
})

test('consumption highlights rank frequent use and never present unlike units as a single quantity', () => {
  const stats = {
    total_uses: 3, total_consumption: 25.1375, avg_daily_consumption: 12.5688,
    most_frequent_item: { reagent_name: 'Item A', usage_count: 2 },
    busiest_day: { date: today, usage_count: 2 },
  }
  const mixed = consumptionCards(stats, 2, 2)
  assert.deepEqual(mixed.map(card => card.value).slice(0, 3), ['3', '2', 'Item A'])
  assert.equal(mixed[3].detail, '2 registos')
  assert.doesNotMatch(JSON.stringify(mixed), /25,1375|12,5688/)
  const singleUnit = consumptionCards({ ...stats, single_unit: 'un' }, 2, 2)
  assert.equal(singleUnit[1].value, '25,1375 un')
  assert.match(singleUnit[1].detail, /12,5688 un/)
  assert.equal(consumptionCards({}, 0, 0)[3].value, 'Sem dados')
})

test('the stock meter uses issuable balances and the register includes the whole printed expiry day', () => {
  assert.equal(stockStatus(position), 'critical_stock')
  assert.equal(itemStock([position]).available, 5.4765)
  assert.equal(stockStatus({ ...position, usable_quantity: '0.0000' }), 'out_of_stock')
  assert.equal(lotStatus(lot, '2026-12-27').label, 'Vence amanhã')
  assert.equal(lotStatus(lot, '2026-12-28').label, 'Vence hoje')
  assert.equal(lotStatus(lot, '2026-12-29').label, 'Vencido')
  assert.equal(lotStatus(position.batches[0], today).label, 'Quarentena')
  assert.equal(lotStatus(position.batches[1], today).label, 'Vencido')
  assert.equal(lotStatus({ ...lot, release_state: 'withdrawn', qty_remaining: 0 }, today).label, 'Retirado')
  assert.equal(lotStatus({ ...lot, expiry_date: null }, today).label, 'Disponível')
})

test('a count scan matches the exact local QR even when the printed lot and product codes repeat', () => {
  const lines = [100, 10].map(id => ({ batch_id: id, batch: 'L-1', item: { code: 'A114' } }))
  assert.equal(scannedLine(lines, ' batch:10 '), lines[1])
  assert.equal(scannedLine(lines, 'BATCH:1'), null)
  assert.equal(scannedLine(lines, 'L-1'), null)
  assert.equal(scannedLine(lines, 'A114'), null)
  assert.equal(scannedLine(lines.slice(0, 1), 'A114'), lines[0])
})

const readPage = page => readFileSync(new URL('../../resources/js/' + page + '.vue', import.meta.url), 'utf8')

test('a successful transfer decision closes its dialog before Inertia finishes processing and cannot submit twice', () => {
  for (const screen of ['Show', 'Index']) {
    const source = readPage('Pages/VAPInventory/Transfers/' + screen)
    for (const action of ['Receive', 'Cancel']) {
      const close = source.match(new RegExp('function close' + action + 'Modal[\\s\\S]*?\\n}'))[0]
      const submit = source.match(new RegExp('function submit' + action + '[\\s\\S]*?\\n}'))[0]
      const open = { value: true }
      const transfer = { id: 21 }
      const requests = []
      const form = {
        notes: 'Diferença verificada', reset() {}, clearErrors() {},
        transform(map) { assert.equal(map({ notes: '  diferença  ' }).notes, 'diferença'); return this },
        post(url, options) { requests.push({ url, options }); this.processing = true },
      }
      const controller = new Function(
        'is' + action + 'ModalOpen', 'receiveForm', 'cancelForm', 'props', 'selectedTransfer', 'route', 'isReceiveFormValid', 'canSubmitReceive',
        close + '\n' + submit + '\nreturn submit' + action,
      )(open, form, form, { transfer }, { value: transfer }, (route, id) => route + '/' + id, { value: true }, { value: true })
      controller()
      controller()
      assert.equal(requests.length, 1)
      assert.equal(requests[0].url, 'vap-inventory.transfers.' + action.toLowerCase() + '/21')
      assert.equal(open.value, true)
      requests[0].options.onSuccess()
      assert.equal(open.value, false)
    }
  }
})

test('analytics presets discard stale custom dates and keep the selected warehouse and category', () => {
  const page = readPage('Components/charts/inventory-analytics')
  const body = page.match(/function queryParameters\(\) \{([\s\S]*?)\n\}/)[1]
  const params = new Function('filters', body)
  const filters = { categoryId: 7, warehouseId: 8, dateRange: 'custom', startDate: '2026-04-04', endDate: '2026-04-06' }
  assert.equal(params(filters).get('endDate'), '2026-04-06')
  filters.dateRange = '7d'
  assert.deepEqual(Object.fromEntries(params(filters)), { categoryId: '7', warehouseId: '8', dateRange: '7d' })
})

test('item use is explicit at reception, including when a legacy category name would give the wrong answer', () => {
  const ordinary = { name: 'Materiais', inventory_type: 'material' }
  const reagent = { name: 'Reagentes e outros materiais', inventory_type: 'material' }
  const equipment = { name: 'Reagentes e acessórios', inventory_type: 'equipment' }
  assert.equal(suggestedMaterialUse(equipment), null)
  assert.equal(suggestedMaterialUse(reagent), 'reagent')
  assert.equal(suggestedMaterialUse(ordinary), 'stock')
  assert.equal(suggestedMaterialUse({ ...ordinary, name: 'Consumíveis de embalagem' }), 'consumable')
  assert.equal(suggestedMaterialUse({ ...ordinary, name: 'CONSUMIVEIS' }), 'consumable')
  const acceptance = (category, consumption_mode) => receiptHold({ item: { category, consumption_mode } }, {}, false, false, today)
  assert.equal(acceptance(ordinary, 'reagent'), 'Falta confirmar a validade')
  assert.equal(acceptance(reagent, 'consumable'), '')
  assert.equal(acceptance(reagent, 'stock'), '')
  assert.equal(acceptance(reagent, null), 'Falta confirmar a validade')
  assert.equal(acceptance(equipment, null), '')
})

test('opening inventory submits only stock fields and preserves exact quantities for each selected warehouse', () => {
  const opening = { row_key: 90, id_obj: { value: 7, label: 'Warehouse' }, id: '7', qty_available: '0.6255', min_stock_level: '2.0000', reorder_point: '3.5000' }
  const result = openingStock([opening, { ...opening, id: 8, qty_available: '0', min_stock_level: '', reorder_point: null }])
  assert.deepEqual(result.errors, {})
  assert.deepEqual(result.warehouses, [
    { id: 7, qty_available: '0.6255', min_stock_level: '2.0000', reorder_point: '3.5000' },
    { id: 8, qty_available: '0', min_stock_level: 0, reorder_point: 0 },
  ])
  assert.equal(opening.id_obj.label, 'Warehouse')
  assert.deepEqual(openingStock([{ id: '', qty_available: 0, min_stock_level: 0, reorder_point: 0 }]), { warehouses: [], errors: {} })
  assert.ok(openingStock([{ ...opening, id: '' }]).errors[0].id)
  const { errors } = openingStock([opening, { ...opening, id: 7, qty_available: '0.12555', min_stock_level: -1, reorder_point: 'NaN' }])
  assert.deepEqual(Object.keys(errors[1]).sort(), ['id', 'min_stock_level', 'qty_available', 'reorder_point'])
  assert.deepEqual(warehouseFieldErrors({ name: 'Invalid', 'warehouses.0': 'Line invalid', 'warehouses.2.min_stock_level': 'Out of range' }),
    { 0: { id: 'Line invalid' }, 2: { min_stock_level: 'Out of range' } })
})

test('unlabelled balances requiring an expiry can coexist with a dated released lot', () => {
  const guarded = { ...position, loose_issue_block: 'Validade pendente' }
  assert.equal(selectedSource(guarded, '', today, today).max, 0)
  assert.equal(selectedSource(guarded, '', today, today).blocked, 'Validade pendente')
  assert.equal(selectedSource(guarded, lot.id, today, today).max, 2.0255)
})
