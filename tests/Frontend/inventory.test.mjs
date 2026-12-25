import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { test } from 'node:test'
import {
  addMonths, adjustmentReasons, countDifference, deadline, itemStatus, itemStock, movementReason,
  orderStatus, runsOutOn, scannedLine, stockLasts, stockMeter, usableLots, withUnit,
} from '../../resources/js/Support/inventory.mjs'

const read = path => readFileSync(new URL(`../../resources/js/${path}`, import.meta.url), 'utf8')

test('the neediest warehouse sets the status of an item and quantities add up', () => {
  const stock = itemStock([
    { qty_available: '10.5', min_stock_level: '1', reorder_point: '2' },
    { qty_available: '0', min_stock_level: '1', reorder_point: '2' },
  ])
  assert.deepEqual(stock, { available: 10.5, minimum: 2, reorder: 4, status: 'out_of_stock' })
  assert.equal(itemStock([]).status, 'out_of_stock')
})

test('a stock meter fills at twice the reorder point and is absent without one', () => {
  assert.deepEqual(stockMeter({ available: 50, reorder: 100 }), { fill: 25, mark: 50 })
  assert.deepEqual(stockMeter({ available: 900, reorder: 100 }), { fill: 100, mark: 50 })
  assert.equal(stockMeter({ available: 50, reorder: 0 }), null)
})

test('how long stock lasts reads as a sentence and is never invented', () => {
  assert.equal(stockLasts(null), null)
  assert.equal(stockLasts(0), 'acaba hoje')
  assert.equal(stockLasts(1), 'dura cerca de 1 dia')
  assert.equal(stockLasts(23), 'dura cerca de 23 dias')
  assert.equal(stockLasts(400), 'dura mais de um ano')
  assert.equal(runsOutOn(5, '2026-12-29'), '2027-01-03')
  assert.equal(runsOutOn(null), null)
  assert.equal(runsOutOn(5000), null)
  assert.equal(withUnit('1250.0000', 'mL').replace(/\s/gu, ' '), '1 250 mL')
})

test('deadlines say how late or how soon, with the tone of their urgency', () => {
  assert.deepEqual(deadline(-12, { late: 'Venceu' }), { tone: 'bad', text: 'Venceu há 12 dias' })
  assert.equal(deadline(0, { late: 'Venceu', today: 'Vence hoje' }).text, 'Vence hoje')
  assert.deepEqual([deadline(10, {}).tone, deadline(45, {}).tone, deadline(200, {}).tone], ['wait', 'run', 'ok'])
  assert.equal(deadline(null, {}), null)
})

test('a count compares exact decimals and treats an empty line as not counted', () => {
  assert.equal(countDifference({ counted: '', expected: '3' }), null)
  assert.equal(countDifference({ counted: '0,3', expected: '0.1' }), 0.2)
  assert.equal(countDifference({ counted: 0, expected: '2.5000' }), -2.5)
  assert.ok(Number.isNaN(countDifference({ counted: 'abc', expected: '1' })))
  assert.ok(Number.isNaN(countDifference({ counted: '-1', expected: '1' })))
})

test('a scan finds the lot first, then the item, and never matches part of a code', () => {
  const lines = [
    { batch: 'L-1', item: { barcode: '560', code: 'RG-1', internal_code: 'ITEM-1' } },
    { batch: 'L-12', item: { barcode: '560', code: 'RG-1', internal_code: 'ITEM-1' } },
  ]
  assert.equal(scannedLine(lines, ' l-12 '), lines[1])
  assert.equal(scannedLine(lines, '560'), lines[0])
  assert.equal(scannedLine(lines, 'L-'), null)
  assert.equal(scannedLine(lines, ''), null)
})

test('the first lot to expire is offered first and an expired one never is', () => {
  const lots = usableLots({ batches: [
    { id: 1, qty_remaining: '5', expiry_date: '2026-01-01' },
    { id: 2, qty_remaining: '5', expiry_date: '2027-06-01' },
    { id: 3, qty_remaining: '5', expiry_date: '2027-02-01' },
    { id: 4, qty_remaining: '0', expiry_date: '2026-12-31' },
    { id: 5, qty_remaining: '5', expiry_date: null },
  ] }, '2026-12-19')
  assert.deepEqual(lots.map(lot => lot.id), [3, 2, 5, 1])
  assert.equal(lots.at(-1).expired, true)
  assert.deepEqual(usableLots(undefined), [])
})

test('calibration validity keeps the day, or the last one of a shorter month', () => {
  assert.equal(addMonths('2026-12-19', 12), '2027-12-19')
  assert.equal(addMonths('2026-08-31', 6), '2027-02-28')
  assert.equal(addMonths('', 6), '')
})

test('statuses and reasons read in Portuguese and unknown ones stay readable', () => {
  assert.deepEqual(itemStatus({ name: 'Calibration Due' }), { label: 'Calibração em falta', tone: 'wait' })
  assert.deepEqual(itemStatus({ name: 'Em quarentena' }), { label: 'Em quarentena', tone: 'neutral' })
  assert.deepEqual(orderStatus('partially_received'), { label: 'Recebido em parte', tone: 'wait', open: true })
  assert.equal(orderStatus('CANCELLED').open, false)
  assert.equal(movementReason('physical_count'), 'Contagem física')
  assert.equal(movementReason(null), 'Sem motivo registado')
  assert.equal(movementReason('Transfer to Anexo'), 'Transferência para Anexo')
  assert.equal(movementReason('Transfer from Entrada'), 'Transferência de Entrada')
  assert.equal(movementReason('Transfer quantity difference'), 'Diferença devolvida à origem')
  assert.equal(movementReason('Verificação interna'), 'Verificação interna')
  assert.ok(adjustmentReasons.every(reason => reason.value && reason.label))
})

test('the count can be done without seeing the recorded quantity and survives a reload', () => {
  const count = read('Pages/VAPInventory/Count.vue')
  assert.match(count, /localStorage/)
  assert.match(count, /scannedLine\(/)
  assert.match(count, /route\('vap-inventory\.count\.store'/)
  const catalogue = read('Pages/VAPInventory/Items/Index.vue')
  assert.match(catalogue, /v-if="equipmentList" :href="route\('vap-inventory\.items\.calibration\.schedule'\)"/)
  assert.match(catalogue, /v-else-if="canAdjust" :href="route\('vap-inventory\.count\.create'\)"/)
})

test('low stock hands the missing items and quantities to the order form', () => {
  assert.match(read('Pages/VAPInventory/Reports/LowStock.vue'), /items: recommendedOrders\.value\.map\(\(item\) => \(\{ item_id: item\.id, warehouse_id: item\.warehouse_id, qty: item\.recommended_qty \}\)\)/)
  assert.match(read('Pages/VAPInventory/Orders/Create.vue'), /prefill/)
  assert.match(read('Pages/VAPInventory/Needs/Create.vue'), /prefill/)
})
