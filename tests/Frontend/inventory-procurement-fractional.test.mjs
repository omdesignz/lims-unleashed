import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { compileScript, compileTemplate, parse } from '@vue/compiler-sfc';
import { runInNewContext } from 'node:vm';

const componentPaths = [
  '../../resources/js/Pages/VAPInventory/Needs/Create.vue',
  '../../resources/js/Pages/VAPInventory/Needs/Show.vue',
  '../../resources/js/Components/vap-inventory/InventoryOrderFormSurface.vue',
  '../../resources/js/Pages/VAPInventory/Orders/Show.vue',
  '../../resources/js/Pages/InventoryDeliveries/InventoryDeliveryForm.vue',
];

test('procurement forms compile and accept four-decimal quantities', () => {
  for (const componentPath of componentPaths) {
    const source = readFileSync(new URL(componentPath, import.meta.url), 'utf8');
    const { descriptor } = parse(source);
    const compiled = compileTemplate({ id: componentPath, source: descriptor.template.content, filename: componentPath });

    assert.deepEqual(compiled.errors, [], componentPath);
    assert.match(source, /step="0\.0001"/, componentPath);
    assert.doesNotMatch(source, /Number\.parseInt\(item\.(?:qty|received_qty)/, componentPath);
  }
});

test('procurement summaries count lines without adding unlike units', () => {
  const needCreate = readFileSync(new URL(componentPaths[0], import.meta.url), 'utf8');
  const needShow = readFileSync(new URL(componentPaths[1], import.meta.url), 'utf8');
  const orderForm = readFileSync(new URL(componentPaths[2], import.meta.url), 'utf8');
  const orderShow = readFileSync(new URL(componentPaths[3], import.meta.url), 'utf8');
  const deliveryForm = readFileSync(new URL(componentPaths[4], import.meta.url), 'utf8');

  assert.match(needCreate, /validQuantityCount/);
  assert.match(needShow, /approvedLineCount/);
  assert.match(orderForm, /Linhas com quantidade válida/);
  assert.match(orderShow, /Progressão média por linha/);
  assert.match(deliveryForm, /linhas válidas/);
  assert.doesNotMatch(needShow, /totalRequestedQuantity|totalApprovedQuantity/);
  assert.doesNotMatch(orderShow, /totalQuantity|receivedQuantity|pendingQuantity/);
});

function receiptHarness(price = 0) {
  const source = readFileSync(new URL(componentPaths[3], import.meta.url), 'utf8');
  const { descriptor } = parse(source);
  const script = compileScript(descriptor, { id: 'receipt-harness' });
  const declaration = script.scriptSetupAst.find(node => node.type === 'FunctionDeclaration' && node.id.name === 'submitReceipt');
  assert.ok(declaration, 'Receipt submission function exists');
  const body = descriptor.scriptSetup.content.slice(declaration.start, declaration.end);
  const ref = value => ({ value });
  const calls = [];
  const context = {
    inspections: ref({ 1: { batch_number: 'LOT-125', expiry_date: '2027-03-15', quarantine: true, inspection: 'Conferir documentação' } }),
    isSubmitting: ref(false), receiptError: ref(''), isReceivingSingleItem: ref(true),
    receiptRequestId: ref('6d4d704d-9d60-4d2e-b907-d11233f1b35d'),
    receivingItem: ref({ id: 1, unit_price: 20 }), receivingQuantity: ref('0.1250'),
    receivingUnitPrice: ref(price), pendingItems: ref([]), receivingQuantities: {},
    isValidReceiptQuantity: () => true, registerNonConformity: ref(false),
    nonConformityDescription: ref(''), nonConformityTitle: ref(''), nonConformitySeverity: ref('medium'),
    receiveDate: ref('2026-10-04'), receivingReason: ref('Receipt'), receivingNotes: ref('Keep draft'),
    props: { order: { id: 2 }, receivingAbilities: {receive: true, register_non_conformity: true} }, route: () => '/receive', closed: false,
    router: { post: (...args) => calls.push(args) },
  };
  context.closeReceivingModal = () => { if (!context.isSubmitting.value) context.closed = true; };
  runInNewContext(`${body}; this.submit = submitReceipt`, context);
  return { context, calls };
}

test('receipt stays pending until Inertia finishes and blocks overlapping submission', () => {
  const { context, calls } = receiptHarness();
  context.submit();
  assert.equal(context.isSubmitting.value, true);
  context.submit();
  assert.equal(calls.length, 1);
  assert.equal(calls[0][1].items[0].unit_price, 0);
  assert.equal(calls[0][1].items[0].batch_number, 'LOT-125');
  assert.equal(calls[0][1].items[0].expiry_date, '2027-03-15');
  assert.equal(calls[0][1].items[0].quarantine, true);
  calls[0][2].onFinish();
  assert.equal(context.isSubmitting.value, false);
});

test('receipt controls and direct submission respect separate receiving and dossier abilities', () => {
  const { context, calls } = receiptHarness();
  context.props.receivingAbilities.receive = false;
  context.submit();
  assert.equal(calls.length, 0);
  context.props.receivingAbilities.receive = true;
  context.props.receivingAbilities.register_non_conformity = false;
  context.registerNonConformity.value = true;
  context.submit();
  assert.equal(calls.length, 0);
  assert.match(context.receiptError.value, /Sem permissão/);
  context.registerNonConformity.value = false;
  context.submit();
  assert.equal(calls.length, 1);
  const show = readFileSync(new URL(componentPaths[3], import.meta.url), 'utf8');
  const index = readFileSync(new URL('../../resources/js/Pages/VAPInventory/Orders/Index.vue', import.meta.url), 'utf8');
  assert.match(show, /canReceiveOrder = computed\(\(\) => props\.receivingAbilities\.receive/);
  assert.match(show, /:disabled="!nonConformitiesAvailable \|\| !receivingAbilities\.register_non_conformity"/);
  assert.match(index, /return props\.receivingAbilities\.receive &&/);
});

test('receipt preserves zero price and falls back only for blank or absent input', () => {
  for (const [input, expected] of [[0, 0], ['0', '0'], ['', 20], [null, 20]]) {
    const { context, calls } = receiptHarness(input);
    context.submit();
    assert.equal(calls[0][1].items[0].unit_price, expected);
  }
});

test('receipt failure callbacks retain draft and expose actionable messages', () => {
  for (const failure of ['onError', 'onNetworkError', 'onHttpException', 'onCancel']) {
    const { context, calls } = receiptHarness();
    context.submit();
    calls[0][2][failure]({ 'items.0.received_qty': 'Too much' });
    calls[0][2].onFinish();
    assert.equal(context.closed, false);
    assert.equal(context.isSubmitting.value, false);
    assert.equal(context.receivingNotes.value, 'Keep draft');
    assert.ok(context.receiptError.value);
    if (failure === 'onError') assert.equal(context.receiptError.value, 'Too much');
    context.submit();
    assert.equal(calls[1][1].request_id, calls[0][1].request_id);
  }
});

test('receipt success releases the close guard without a redundant reload', () => {
  const { context, calls } = receiptHarness();
  context.submit();
  calls[0][2].onSuccess();
  calls[0][2].onFinish();
  assert.equal(context.closed, true);
  assert.equal(context.isSubmitting.value, false);
  assert.equal(calls.length, 1);
});

test('purchase queues keep currencies separate and order authoring preserves issued identifiers', () => {
  const register = readFileSync('resources/js/Pages/VAPInventory/Orders/Index.vue', 'utf8')
  const form = readFileSync('resources/js/Components/vap-inventory/InventoryOrderFormSurface.vue', 'utf8')
  assert.match(register, /formatCurrency\(order.total_amount \|\| 0, order.currency\)/)
  assert.match(register, /Object.entries\(props.stats.by_currency/)
  assert.match(register, /archiveForm.delete\(route\('vap-inventory.orders.destroy'/)
  assert.match(register, /archiveForm.patch\(route\('vap-inventory.orders.restore'/)
  assert.match(register, /<ConfirmDialog/)
  assert.match(form, /:model-value="order\?\.reference"\s+readonly/)
  assert.match(form, /:key="item.lineKey"/)
  assert.match(form, /onError\(errors\)/)
  assert.doesNotMatch(form, /total_price: lineTotal|new Date\(\).toISOString\(\)/)
})

test('multi-line receipts keep distinct inspections and exclude lines omitted from the delivery', () => {
  const { context, calls } = receiptHarness();
  context.isReceivingSingleItem.value = false;
  context.pendingItems.value = [{ id: 1, unit_price: 10 }, { id: 2, unit_price: 0 }, { id: 3, unit_price: 30 }];
  context.receivingQuantities = { 1: '0.6255', 2: '4.0000', 3: '0' };
  context.inspections.value[2] = { batch_number: 'LOT-126', expiry_date: null, quarantine: false, inspection: '' };
  context.submit();
  const items = JSON.parse(JSON.stringify(calls[0][1].items));
  assert.deepEqual(items, [
    { id: 1, received_qty: '0.6255', unit_price: 10, ...context.inspections.value[1] },
    { id: 2, received_qty: '4.0000', unit_price: 0, ...context.inspections.value[2] },
  ]);
});

test('the order offers a combined label sheet only for accessible lots within the printing limit', () => {
  const source = readFileSync(new URL(componentPaths[3], import.meta.url), 'utf8');
  const { descriptor } = parse(source);
  const script = compileScript(descriptor, { id: 'label-harness' });
  const declaration = script.scriptSetupAst.find(node => node.declarations?.[0]?.id.name === 'printableLotIds');
  const body = descriptor.scriptSetup.content.slice(declaration.start, declaration.end);
  const lots = [{ id: 5, can_open: true }, { id: 6, can_open: false }, { id: 7, can_open: true }];
  const ids = runInNewContext(`${body}; printableLotIds`, { props: { receivedLots: lots }, computed: derive => derive() });
  assert.equal(ids.join(','), '5,7');
  assert.match(source, /printableLotIds\.length > 1 && printableLotIds\.length <= 100/);
  assert.match(source, /Por receber <span class="pl-num">{{ pendingItems\.length }}/);
});
