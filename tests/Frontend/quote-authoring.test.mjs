import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { parse, compileScript, compileTemplate } from '@vue/compiler-sfc';

const creator = readFileSync(new URL('../../resources/js/Components/documents/CommercialDocumentForm.vue', import.meta.url), 'utf8');
const source = readFileSync(new URL('../../resources/js/Composables/useCommercialAuthoring.js', import.meta.url), 'utf8');
const { creditPreview, creditPayload, receiptPreview, receiptPayload, prepareProposalLine, proposalPreview, proposalPayload, prepareQuoteLine, selectQuoteCatalog, quotePayload, invoicePayload, quoteLinePreview, quoteTotals, saveCommercialForm, quoteSiteLabel, quoteBillingLabel } = await import(`data:text/javascript;base64,${Buffer.from(source).toString('base64')}`);
const optionsSource = readFileSync(new URL('../../resources/js/Composables/useCommercialDocumentOptions.js', import.meta.url), 'utf8');
const { optionRows, siteOption, createCustomerSiteLoader } = await import(`data:text/javascript;base64,${Buffer.from(optionsSource).toString('base64')}`);

test('quote detail uses retained site identity and actual billing links instead of a boolean status', () => {
    assert.equal(quoteSiteLabel({warehouse:' ',warehouse_id:{name:'Named site'}}), 'Named site');
    assert.equal(quoteSiteLabel({warehouse:'Address',warehouse_id:{name:'Site'}}), 'Address');
    assert.equal(quoteSiteLabel({warehouse_id:{code:'CODE'}}), 'CODE');
    assert.equal(quoteSiteLabel({}), 'Local não disponível');
    assert.equal(quoteBillingLabel({status:false}), 'Não facturada');
    assert.equal(quoteBillingLabel({status:true}), 'Não facturada');
    assert.equal(quoteBillingLabel({invoice_id:8,converted_to_invoice:false}), 'Facturada');
    assert.equal(quoteBillingLabel({converted_to_invoice:true}), 'Facturada');
    const component = readFileSync(new URL('../../resources/js/Pages/Quotes/Show.vue', import.meta.url), 'utf8');
    assert.equal((component.match(/quoteBillingLabel\(props.record.data \?\? \{\}\)/g) || []).length, 2);
    assert.match(component, /quoteSiteLabel\(props.record.data \?\? \{\}\)/);
    assert.match(component, /return hasPermission\('edit_quotes'\)/);
    assert.doesNotMatch(component, /\['pending', 'draft'\]\.includes/);
});

test('enhanced pickers associate a field label and disable the whole interaction', () => {
    const component = readFileSync(new URL('../../resources/js/Components/combobox.vue', import.meta.url), 'utf8');
    const { descriptor } = parse(component);
    const script = compileScript(descriptor, { id: 'quote-picker' });
    const template = compileTemplate({ source: descriptor.template.content, id: 'quote-picker', compilerOptions: { bindingMetadata: script.bindings } });
    assert.deepEqual(template.errors, []);
    assert.match(component, /<Combobox\s+by="value"\s+:disabled="props.disableInput"/);
    assert.match(component, /<Combobox\s[^>]*:key="\$attrs.id"/);
    assert.match(component, /<ComboboxOptions v-if="open"/);
    assert.match(component, /<ComboboxButton ref="disclosure"/);
    assert.match(component, /@click="!open && disclosure\?\.\$el\.click\(\)"/);
    assert.doesNotMatch(component, /TransitionRoot|@after-leave/);
    assert.match(component, /<ComboboxLabel v-else-if="props.inputLabel" class="sr-only">\{\{ props.inputLabel \}\}<\/ComboboxLabel>/);
    assert.match(component, /<ComboboxLabel v-if="props.titleLabel"/);
    assert.match(component, /class="ds-combobox-value pointer-events-none [^"]+wrap-anywhere[^"]+peer-focus:invisible"/);
    assert.match(component, /v-if="!props.multiple && props.modelValue\?\.label" aria-hidden="true"/);
    assert.match(component, /:display-value="option => props.multiple \? '' : option\?\.label \?\? ''"/);
});

test('a late lookup cannot replace newer results and clearing is a named keyboard action', async () => {
    const component = readFileSync(new URL('../../resources/js/Components/combobox.vue', import.meta.url), 'utf8');
    assert.match(component, /<button[\s\S]*?:aria-label="'Limpar '[\s\S]*?@click="clear"/);
    const code = component.slice(component.indexOf('watch([query, refresh]'), component.indexOf('const filteredOptions'));
    const options = {value: []}, busy = {value: false}, failed = {value: false};
    const completions = [];
    const props = { loadOptions: (_, done) => { completions.push(done); } };
    let run, cancel;
    new Function('props','options','isLoading','loadFailed','query','refresh','watch',code)(props, options, busy, failed, {}, {}, (_, callback) => { run = callback; });
    run([''], [], off => {cancel = off;});
    await new Promise(resolve => setImmediate(resolve));
    cancel();
    run([''], [], off => {cancel = off;});
    await new Promise(resolve => setImmediate(resolve));
    const rows = Object.freeze([{value:2,label:'Actual'}]);
    completions[1](rows);
    completions[0]([{value:1,label:'Anterior'}]);
    assert.deepEqual(options.value, rows);
    assert.equal(busy.value, false);
    run([''], [], off => {cancel = off;});
    await new Promise(resolve => setImmediate(resolve));
    cancel();
    completions[2]([]);
    assert.deepEqual(options.value, rows);
    props.loadOptions = async () => { throw new Error('offline'); };
    run([''], [], off => {cancel = off;});
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(failed.value, true);
    assert.equal(busy.value, false);
    assert.deepEqual(options.value, []);
    props.loadOptions = async () => [];
    run([''], [], off => {cancel = off;});
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(failed.value, false);
    assert.deepEqual(options.value, []);
    assert.match(component, /v-if="loadFailed".*role="alert"/);
});

test('shared directory lookup preserves filters and distinguishes no matches from an unavailable directory', async () => {
    const source = readFileSync('resources/js/Utils/selectOptions.js', 'utf8').replace(/^import .+\n/, '').replaceAll('export ', '');
    const requests = [];
    const values = [];
    const responses = [Response.json({data:[{id:0,name:'Armazém 1'}, {id:null,name:'Inactivo'}]}),
        Response.json([]), Response.json({}, {status:503}), new Response('<html>Iniciar sessão</html>')];
    const lookup = new Function('window','optionRows','fetch', source + '\nreturn loadSelectOptions')(
        {location:{origin:'https://example.test'}}, optionRows, async (url) => { requests.push(url); return responses.shift(); });
    const store = rows => values.push(rows);
    const records = await lookup('/locais?activos=1', 'A+B & C', store, undefined, {lab:7, unused:null});
    assert.deepEqual(records,[{value:0,label:'Armazém 1'}]);
    assert.deepEqual(Object.fromEntries(requests[0].searchParams), {activos:'1', q:'A+B & C', lab:'7'});
    await lookup('/locais','',store);
    await assert.rejects(lookup('/locais','',store));
    await assert.rejects(lookup('/locais','',store));
    assert.deepEqual(values,[records, []]);
});

test('site labels remain useful without an address and missing customers make no request', async () => {
    assert.deepEqual(siteOption({ id: 8, address: ' ', name: 'Named site' }), { value: 8, label: 'Named site' });
    assert.equal(siteOption({ id: 8, address: 'Address', name: 'Name' }).label, 'Address');
    assert.equal(siteOption({ id: 8, code: 'CODE' }).label, 'CODE');
    assert.equal(siteOption({ id: 8 }).label, 'Local 8');
    const rows = [];
    const loading = [];
    const loader = createCustomerSiteLoader(() => { throw new Error('No HTTP instance expected'); }, () => null, () => '/sites',
        () => {}, value => loading.push(value));
    assert.deepEqual(await loader.load('', options => rows.push(options)), []);
    assert.deepEqual(rows, [[]]);
    assert.deepEqual(loading, [false]);
});

test('site lookup retains a recoverable error through transport or validation failure and clears it on retry', async () => {
    const errors = [];
    const rows = [];
    const loading = [];
    const outcomes = [new Error('HTTP 503'), undefined, { data: [{ id: 4, name: 'Site' }] }];
    let disposed = 0;
    const loader = createCustomerSiteLoader(() => ({ http: { cancel() {}, async get(url) {
        assert.equal(url, '/sites');
        assert.equal(this.customer_id, 3);
        assert.equal(this.q, 'A&B');
        const outcome = outcomes.shift();
        if (outcome instanceof Error) throw outcome;
        return outcome;
    } }, dispose() { disposed++; } }), () => 3, () => '/sites', message => errors.push(message), value => loading.push(value));
    for (let attempt = 0; attempt < 3; attempt++) await loader.load('A&B', options => rows.push(options));
    assert.deepEqual(rows, [[], [], [{ value: 4, label: 'Site' }]]);
    assert.match(errors[0], /pesquisar novamente/);
    assert.match(errors[1], /pesquisar novamente/);
    assert.equal(errors[2], null);
    assert.equal(disposed, 3);
    assert.deepEqual(loading, [true, false, true, false, true, false]);
});

test('site requests cancel obsolete work and old completion cannot replace new customer options or loading state', async () => {
    let customer = 3;
    const pending = [];
    const rows = [];
    const loading = [];
    const loader = createCustomerSiteLoader(() => {
        const entry = { cancelled: 0, disposed: 0 };
        pending.push(entry);
        return { http: { cancel() { entry.cancelled++; }, get() { return new Promise(resolve => { entry.resolve = resolve; }); } },
            dispose() { entry.disposed++; } };
    }, () => customer, () => '/sites', () => {}, value => loading.push(value));
    const first = loader.load('old', options => rows.push(options));
    customer = 6;
    const second = loader.load('new', options => rows.push(options));
    assert.equal(pending[0].cancelled, 1);
    assert.equal(pending[0].disposed, 1);
    pending[0].resolve([{ id: 4, name: 'Obsolete' }]);
    await first;
    assert.deepEqual(rows, []);
    assert.deepEqual(loading, [true, true]);
    pending[1].resolve([{ id: 7, name: 'Current' }]);
    await second;
    assert.deepEqual(rows, [[{ value: 7, label: 'Current' }]]);
    assert.deepEqual(loading, [true, true, false]);
    const third = loader.load('closing', options => rows.push(options));
    loader.dispose();
    assert.equal(pending[2].cancelled, 1);
    pending[2].resolve([{ id: 9, name: 'After unmount' }]);
    await third;
    assert.equal(rows.length, 1);
});

test('both quote forms use guarded Inertia HTTP site options and canonical discount modes', () => {
    const composable = readFileSync(new URL('../../resources/js/Composables/useCustomerSiteOptions.js', import.meta.url), 'utf8');
    assert.match(composable, /useHttp\(\{ customer_id: null, q: '' \}\)/);
    assert.match(composable, /effectScope\(true\)/);
    assert.match(composable, /onScopeDispose\(loader.dispose\)/);
    assert.match(composable, /form\[site\] = null/);
    for (const name of ['Create', 'Edit']) {
        const wrapper = readFileSync(new URL(`../../resources/js/Pages/Quotes/${name}.vue`, import.meta.url), 'utf8');
        assert.match(wrapper, /<CommercialDocumentForm/);
        assert.doesNotMatch(wrapper, /useForm|fetch\(/);
        const component = creator;
        assert.match(component, /useCustomerSiteOptions\(form\)/);
        assert.doesNotMatch(component, /fetch\(['"]\/warehouses\/getWarehouse/);
        assert.match(component, /<option value="percentage">/);
        assert.match(component, /<option value="fixed">/);
        assert.doesNotMatch(component, /props.discount_categories/);
        assert.match(component, /<Head/);
    }
});

test('catalog-derived quote lines normalize array and resource responses before preparing agreed prices', async () => {
    const handler = creator.slice(creator.indexOf('async function importLines'), creator.indexOf('async function addLine'));
    const rows = [{ item_id: { value: 8, catalog_type: 'parameter', price: '12.50' }, qty: '2.00', agreed_unit_price: '0.00' }];
    for (const [kind, endpoint] of [['parameters', 'getCodeParameters'], ['product', 'getCodeProducts'], ['warehouse', 'getWarehouseUninvoicedProducts']]) {
        for (const payload of [rows, { data: rows }, { items: rows }, null, { data: null }, Array(101).fill(rows[0])]) {
            const form = { items: [], use_matrix_price: false, warehouse_id: {value: 3}, labcode_id: {value: 8} };
            const message = { value: '' };
            const importedSite = { value: null };
            const run = new Function('importedSite', 'form', 'importer', 'optionRows', 'newLine', 'canImport', 'importMessage', 'route', `${handler}; return importLines`)(
                importedSite, form, { get: async url => { assert.equal(url, 'labcodes.' + endpoint); return payload; } }, optionRows, prepareQuoteLine, {value: true}, message,
                (name, params) => { assert.equal(params[kind === 'warehouse' ? 'warehouse_id' : 'code_id'], kind === 'warehouse' ? 3 : 8); return name; },
            );
            await run(kind);
            assert.equal(form.items.length, optionRows(payload).length === 1 ? 1 : 0);
            assert.equal(importedSite.value, form.items.length ? 3 : null);
            if (form.items.length) {
                assert.equal(form.items[0].agreed_unit_price, '0.00');
                assert.equal(form.items[0].catalog_type, 'parameter');
            }
            if (optionRows(payload).length > 100) assert.match(message.value, /100/);
        }
    }
});

test('direct invoice submission shares integer totals and sends only the category and selected source identifiers', () => {
    const line = prepareQuoteLine({ item_id: { value: 20, catalog_type: 'paid_service', price: '25.00', charge_tax: true, tax_percentage: '14' }, qty: '1.50', discount_value: '10.00' });
    const data = { items: [line], type_id: 7, customer_id: {value: 1}, warehouse_id: {value: 2}, assign_lab_code: true, labcode_id: {value: 3}, amount_due: '1.00', invoice_id: 2 };
    assert.deepEqual(invoicePayload(data), { ...quotePayload(data), type_id: 7, assign_lab_code: true, labcode_id: 3 });
    assert.equal(invoicePayload({...data, assign_lab_code: false}).labcode_id, null);
    assert.deepEqual(quoteTotals([quoteLinePreview(line)]), {subtotal: 33.75, discount: 3.75, tax: 4.73, total: 38.48});
    assert.equal(quoteTotals([quoteLinePreview({...line, qty: 0})]), null);
    assert.equal(quoteTotals([quoteLinePreview({...line, item_id: null})]), null);
    const large = quoteLinePreview({...line, qty: '1', item_id: {value: 2}, agreed_unit_price: '99999999.99'});
    assert.equal(quoteTotals([large, large]), null);
});

test('agreed price previews mirror server cent rounding and quantity-weighted discounts', () => {
    const item = prepareQuoteLine({ item_id: { value: 2, catalog_type: 'product', price: '999.00', charge_tax: true, tax_percentage: '14.00' },
        agreed_unit_price: '10.00', qty: '2.50', discount_mode: 'percentage', discount_value: '10.00' });
    const line = quoteLinePreview(item);
    assert.equal(line.unit_price, 9);
    assert.equal(line.total, 22.5);
    assert.equal(line.discount_total, 2.5);
    assert.equal(line.tax_amount, 3.15);
    item.agreed_unit_price = '12.00';
    assert.equal(quoteLinePreview(item).total, 27);
    Object.assign(item, { agreed_unit_price: '0.05', qty: '1.50', discount_mode: 'fixed', discount_value: '0.02' });
    item.item_id.charge_tax = false;
    assert.equal(quoteLinePreview(item).total, 0.05);
    assert.equal(quoteLinePreview(item).discount_total, 0.03);
    assert.equal(quoteLinePreview(item).tax_amount, 0);
    item.qty = '1.001';
    assert.equal(quoteLinePreview(item).valid, false);
});

test('catalog selection establishes editable price and explicit catalog identity', () => {
    const line = prepareQuoteLine();
    line.item_id = { value: 8, catalog_type: 'paid_service', price: '14.50' };
    selectQuoteCatalog(line);
    assert.equal(line.catalog_type, 'paid_service');
    assert.equal(line.agreed_unit_price, '14.50');
    line.agreed_unit_price = '11.00';
    assert.equal(quotePayload({ items: [line] }).items[0].agreed_unit_price, '11.00');
});

test('payload excludes identity, actor, billing fields, catalog tax and calculated totals', () => {
    const data = { id: 1, user_id: 99, total: 999, status: true, converted_to_invoice: true, quote_no: 'FORGED',
        customer_id: { value: 3 }, warehouse_id: { value: 4 }, use_matrix_price: false, is_service: false,
        items: [prepareQuoteLine({ item_id: { value: 2, catalog_type: 'parameter', price: '10.00', tax_percentage: 999 },
            unit_id: { value: 5 }, itemable_id: { value: 20, lab_code_id: 200 }, itemable_type: 'collectionproduct',
            qty: '2.50', discount_mode: 'fixed', discount_value: '1.00', total: 999, lab_id: 8 })] };
    assert.deepEqual(quotePayload(data), {
        customer_id: 3, warehouse_id: 4, use_matrix_price: false, is_service: false,
        items: [{ catalog_type: 'parameter', item_id: 2, unit_id: 5, collection_product_id: 20, qty: '2.50', agreed_unit_price: '10.00',
            discount_mode: 'fixed', discount_value: '1.00', obs: null }],
    });
});

test('submission suppresses duplicates and retains draft through network, HTTP and dispatch errors', () => {
    const calls = [];
    const form = { processing: false, obs: 'Draft', items: [], errors: {}, clearErrors() {},
        transform(callback) { this.payload = callback(this); return this; },
        put(url, options) { this.processing = true; calls.push({ url, options }); },
        setError(key, value) { this.errors[key] = value; } };
    saveCommercialForm(form, '/quote', 'put');
    saveCommercialForm(form, '/quote', 'put');
    assert.equal(calls.length, 1);
    assert.equal(calls[0].options.preserveState, true);
    assert.equal(calls[0].options.onNetworkError(), false);
    assert.match(form.errors.request, /rascunho foi preservado/);
    assert.equal(calls[0].options.onHttpException(), false);
    assert.equal(form.obs, 'Draft');
    form.processing = false;
    form.put = () => { throw new Error('Dispatch'); };
    saveCommercialForm(form, '/quote', 'put');
    assert.match(form.errors.request, /iniciar/);
    assert.equal(form.obs, 'Draft');
});

test('create confirmation is released before dispatch so failed saves can be confirmed again', () => {
    const handler = creator.slice(creator.indexOf('function submit()'), creator.indexOf('watch(() => form.hasErrors'));
    for (const invoice of [false, true]) {
        const confirm = { value: true };
        const form = { items: [{catalog_type: 'paid_service'}], reset() {} };
        const section = invoice ? 'invoices' : 'quotes';
        const missing = {value: ''};
        let calls = 0;
        const submit = new Function('confirm', 'saveCommercialForm', 'form', 'route', 'section', 'props', 'invoicePayload', 'quotePayload', 'missing', 'busy', 'saved', `${handler}; return submit;`)(
            confirm, (submittedForm, url, method, success, serialize) => {
                assert.equal(confirm.value, false);
                assert.equal(submittedForm, form);
                assert.equal(url, section + '.store');
                assert.equal(method, 'post');
                assert.equal(serialize, invoice ? invoicePayload : quotePayload);
                calls++;
            }, form, name => name, section, {invoice}, invoicePayload, quotePayload, missing, { get value() { return form.processing } }, { value: null },
        );
        submit();
        confirm.value = true;
        submit();
        assert.equal(calls, 2);
        assert.equal(confirm.value, false);
        form.processing = true;
        submit();
        form.processing = false;
        missing.value = 'Cliente em falta';
        submit();
        assert.equal(calls, 2);
    }
});

for (const name of ['Create', 'Edit']) {
    test(`${name} quote component compiles with bound agreed prices, explicit discounts and visible errors`, () => {
        const wrapper = readFileSync(new URL(`../../resources/js/Pages/Quotes/${name}.vue`, import.meta.url), 'utf8');
        assert.match(wrapper, /<CommercialDocumentForm/);
        assert.doesNotMatch(wrapper, /useForm|fetch\(/);
        const component = creator;
        const { descriptor } = parse(component);
        const script = compileScript(descriptor, { id: `quote-${name}` });
        const template = compileTemplate({ source: descriptor.template.content, id: `quote-${name}`, compilerOptions: { bindingMetadata: script.bindings } });
        assert.deepEqual(template.errors, []);
        assert.match(component, /v-model="(?:item\.item|line)\.agreed_unit_price"/);
        const priceInput = component.match(/<BaseInput\s+v-model="(?:item\.item|line)\.agreed_unit_price"[\s\S]*?\/>/)[0];
        assert.doesNotMatch(priceInput, /\sdisabled(?:\s|\/)/);
        assert.match(component, /v-model="(?:item\.item|line)\.discount_mode"/);
        assert.match(component, /role="alert"/);
        assert.match(component, /Object.values\(form.errors\)|in form.errors/);
        assert.doesNotMatch(component, /formatted_items:/);
    });
}

test('quote detail shows agreed unit prices, gross subtotal, included discount and tax consistently', () => {
    const component = readFileSync(new URL('../../resources/js/Pages/Quotes/Show.vue', import.meta.url), 'utf8');
    const { descriptor } = parse(component);
    const script = compileScript(descriptor, { id: 'quote-show' });
    const template = compileTemplate({ source: descriptor.template.content, id: 'quote-show', compilerOptions: { bindingMetadata: script.bindings } });
    assert.deepEqual(template.errors, []);
    assert.match(component, /item.extra_data\?\.agreed_unit_price/);
    assert.match(component, /Number\(props.record.data\?\.sub_total \|\| 0\) \+ Number\(props.record.data\?\.discount \|\| 0\)/);
    assert.match(component, /formatCurrency\(props.record.data\?\.tax\)/);
});

test('invoices, receipts and credit notes share the cancellable site picker and retain invoice sites', () => {
    const settlement = readFileSync('resources/js/Components/documents/OpenInvoicePicker.vue', 'utf8');
    const pickerScript = parse(settlement);
    assert.deepEqual(pickerScript.errors, []);
    compileScript(pickerScript.descriptor, { id: 'OpenInvoicePicker' });
    for (const folder of ['Invoices', 'CreditNotes', 'Receipts']) {
        const page = readFileSync(new URL(`../../resources/js/Pages/${folder}/Create.vue`, import.meta.url), 'utf8');
        if (folder === 'Invoices') assert.match(page, /<CommercialDocumentForm invoice/);
        else assert.match(page, /<OpenInvoicePicker /);
        const form = folder === 'Invoices' ? creator : settlement;
        assert.match(form, /useCustomerSiteOptions\(form\)/);
        assert.doesNotMatch(form, /getWarehouse\?q=/);
        const { descriptor, errors } = parse(page);
        assert.deepEqual(errors, []);
        compileScript(descriptor, { id: folder });
    }
    const picker = readFileSync(new URL('../../resources/js/Composables/useCustomerSiteOptions.js', import.meta.url), 'utf8');
    assert.match(picker, /flush: 'sync'/);
    assert.match(picker, /party = 'customer_id', site = 'warehouse_id'/);
    const certificates = readFileSync('resources/js/Components/certificates/TradeCertificateForm.vue', 'utf8');
    for (const party of ['importer', 'exporter']) {
        assert.ok(certificates.includes(`useCustomerSiteOptions(form, "${party}_id", "${party}_warehouse_id")`));
    }
    for (const source of [creator, certificates, settlement]) {
        assert.doesNotMatch(source, /:disable-?input="[^"]*loading\w*Warehouses"/i);
        assert.match(source, /:key="form\.\w+_id\?\.value"/);
    }
    assert.match(picker, /form\[site\] \?\?= options\[0\]/);
});

test('proposals send original prices and apply each percentage or fixed reduction to the line once', () => {
    const base = { item_description: 'Linha', unit_id: 2, qty: 2, unit_price: 50, discount_percentage: 10, tax_percentage: 14, charge_tax: true };
    const items = [
        prepareProposalLine({ ...base, discount_amount: 80, tax_amount: 900 }),
        prepareProposalLine({ ...base, qty: '1.50', unit_price: 2, discount_percentage: 0, discount_amount: '0.25' }),
        prepareProposalLine({ ...base, qty: 1, unit_price: '2.01', discount_percentage: 50, charge_tax: false }),
    ];
    const preview = proposalPreview(items);
    assert.equal(preview.complete, 3);
    assert.deepEqual(preview.rows.map(row => row.total), [90, 2.75, 1]);
    assert.deepEqual(preview.rows.map(row => row.gross), [102.60, 3.14, 1]);
    assert.deepEqual(preview.totals, { subtotal: 93.75, tax: 12.99, discount: 11.26, total: 106.74 });
    const data = proposalPayload({ customer_id: {value: 21}, warehouse_id: {value: 8}, items });
    assert.equal(data.customer_id, 21);
    assert.equal(data.warehouse_id, 8);
    assert.deepEqual(data.items.map(line => line.discount_amount), [0, '0.25', 0]);
    assert.deepEqual(data.items.map(line => line.discount_percentage), [10, 0, 50]);
    assert.equal(data.items[0].unit_price, 50);
    assert.equal(data.items[0].discount_id, null);
    assert.equal('tax_amount' in data.items[0], false);
    assert.equal('total' in data.items[0], false);
    assert.equal('service' in data.items[0], false);
    const revision = proposalPayload({ items, revision: 'abc', customer_id: 1, template_id: 2, revision_reason: 'Rever o orçamento' });
    assert.equal('customer_id' in revision, false);
    assert.equal('template_id' in revision, false);
    assert.equal(revision.revision, 'abc');
});

test('blank, excessive and incomplete proposal rows never show a finished document', () => {
    const row = prepareProposalLine({item_description: 'Linha', unit_id: 3, qty: 1, unit_price: 12});
    for (const invalid of [prepareProposalLine(), {...row, qty: 0}, {...row, unit_id: null}, {...row, qty:'1.001'}, {...row, item_description:'  '},
        {...row, discount_value: 101}, {...row, discount_mode:'fixed', discount_value: '12.01'}, {...row, unit_price: 99999999, qty: 2}]) {
        assert.equal(proposalPreview([invalid]).complete, 0);
    }
    assert.equal(proposalPreview([row, prepareProposalLine()]).totals, null);
    assert.equal(proposalPreview([{...row, unit_price: 0}]).complete, 1);
});

test('remote code and address matches survive even when their display text differs from the query', () => {
    const component = readFileSync('resources/js/Components/combobox.vue', 'utf8');
    const expression = component.slice(component.indexOf('const filteredOptions ='), component.indexOf('function update('));
    const rows = [{ value: 123, label: 'Oficina' }, { value: 44, label: 'Armazém' }];
    const resolve = new Function('computed', 'props', 'options', 'selections', 'query', expression + '\nreturn filteredOptions');
    const results = (remote, selected, value) => resolve(callback => callback(), { loadOptions: remote, options: rows }, {value:rows}, {value:selected}, {value});
    assert.deepEqual(results(true, [], '123'), rows);
    assert.deepEqual(results(true, [rows[1]], 'Rua 5'), [rows[0]]);
    assert.deepEqual(results(false, [], 'armazem'), [rows[1]]);
});

test('editing only uses the last acknowledged revision and rebinds server-assigned line identities after saving', () => {
    const handler = creator.slice(creator.indexOf('function submit()'), creator.indexOf('watch(() => form.hasErrors'));
    const calls = [];
    const saved = { value: { id: 72, revision: 'old' } };
    const form = { items: [{id: 4, catalog_type: 'paid_service'}], defaults() { this.clean = true } };
    const busy = { value: false };
    const submit = new Function('confirm', 'saveCommercialForm', 'form', 'route', 'quotePayload', 'missing', 'busy', 'saved', 'newLine', 'correction', `${handler}; return submit;`)(
        {value:true}, (f,url,method,ok,serialize) => calls.push({url,method,ok,payload:serialize(f)}),
        form, (name, params) => name + params.quote, quotePayload, {value:''}, busy, saved, x=>x, { clearErrors(){} });
    submit();
    assert.equal(calls[0].method, 'put');
    assert.equal(calls[0].url, 'quotes.update72');
    assert.equal(calls[0].payload.revision, 'old');
    assert.equal(calls[0].payload.items[0].id, undefined);
    calls[0].ok({ props: { record: { id: 72, revision: 'new', items: [{ id: 18 }] } } });
    assert.equal(form.items[0].id, 18);
    assert.equal(form.clean, true);
    assert.equal(saved.value.revision, 'new');
    busy.value = true;
    submit();
    assert.equal(calls.length, 1);
    assert.match(creator, /:disabled="busy \|\| form.isDirty \|\| stale"/);
    assert.match(creator, /:disabled="!!missing \|\| busy \|\| \(saved && !form.isDirty\)"/);
    assert.match(creator, /saved.value\?\.revision !== props.record\?\.revision/);
});

test('receipt totals preserve cents, distinguish overpayments and reject duplicate or incomplete entries', () => {
    const entries = [
        { invoice: { id: 8, amount_due: '2.01' }, payment_id: 7, paid_amount: '0,10' },
        { invoice: { id: 1, amount_due: '4.00' }, payment_id: 3, paid_amount: '0.20', obs: 'Segundo' },
    ];
    assert.deepEqual(receiptPreview(entries), {
        valid: true, lines: [{ problem: '', remaining: 1.91 }, { problem: '', remaining: 3.8 }],
        total: 0.3, remaining: 5.71,
    });
    for (const paid_amount of ['', 0, '0,005', '-1', 'NaN', '2.02', '1e2', '2,0.1']) {
        const preview = receiptPreview([{ ...entries[0], paid_amount }]);
        assert.equal(preview.valid, false);
        assert.ok(preview.lines[0].problem);
        assert.equal(preview.remaining, null);
        assert.equal(preview.total, null);
    }
    assert.equal(receiptPreview([]).valid, false);
    assert.equal(receiptPreview([entries[0], entries[0]]).valid, false);
    assert.equal(receiptPreview([{ ...entries[0], paid_amount: '2,01' }]).remaining, 0);
    assert.deepEqual(receiptPayload({
        customer_id: { value: 82 }, warehouse_id: { value: 26 }, context_lab_id: 5, items: entries, user_id: 34, total: 99,
    }), {
        customer_id: 82, warehouse_id: 26, context_lab_id: 5, obs: null,
        formatted_items: [
            { invoice_id: 8, payment_id: 7, paid_amount: '0.10', obs: null },
            { invoice_id: 1, payment_id: 3, paid_amount: '0.20', obs: 'Segundo' },
        ],
    });
});

test('partial credit preview distributes VAT cumulatively and leaves no residual in the final credit', () => {
    const item = { id: 14, qty: '3.00', total: '10.02', tax_amount: '1.40', credited_total: '0.00', credited_tax: '0.00', remaining_qty: '3.00' };
    const invoice = { id: 2, amount_due: '11.42', can_cancel: true, items: [item] };
    const line = { invoice_item_id: 14, mode: 'quantity', value: '1,00', selected: true };
    const draft = { reason: 'R', items: [line] };
    const preview = creditPreview(invoice, draft);
    assert.equal(preview.problem, '');
    assert.equal(preview.total, 3.81);
    assert.equal(preview.tax, 0.47);
    assert.equal(preview.remaining, 7.61);
    assert.equal(creditPreview(invoice, { ...draft, reason: 'A' }).total, 11.42);
    invoice.can_cancel = false;
    assert.match(creditPreview(invoice, { ...draft, reason: 'A' }).problem, /pagamentos/);
    Object.assign(item, { remaining_qty: '2.00', credited_total: '3.34', credited_tax: '0.47' });
    invoice.amount_due = '7.61';
    assert.equal(creditPreview(invoice, draft).total, 3.80);
    Object.assign(item, { remaining_qty: '1.00', credited_total: '6.68', credited_tax: '0.93' });
    invoice.amount_due = '3.81';
    assert.equal(creditPreview(invoice, draft).remaining, 0);
    for (const value of ['', '0', '-1', '2.00', '0,001', '1e2', 'NaN']) {
        line.value = value;
        const invalid = creditPreview(invoice, draft);
        assert.ok(invalid.lines[0].problem);
        assert.equal(invalid.total, null);
    }
    line.value = '1.00';
    invoice.amount_due = '1.00';
    assert.match(creditPreview(invoice, draft).problem, /saldo/);
    line.selected = false;
    assert.ok(creditPreview(invoice, draft).problem);
});

test('net credits use amounts after a prior correction and send only the selected source, mode and typed value', () => {
    const item = { id: 15, qty: '3.00', total: '10.02', tax_amount: '1.40', credited_total: '1.12', credited_tax: '0.16', remaining_qty: null };
    const invoice = { id: 9, amount_due: '10.14', can_cancel: false, items: [{ id: 14 }, item] };
    const draft = { invoice_id: 9, revision: 'fresh', context_lab_id: 7, reason: 'R', total: '5.00',
        items: [{ selected: false }, { selected: true, invoice_item_id: 15, mode: 'amount', value: ' 8,90 ', tax_amount: 1 }] };
    const preview = creditPreview(invoice, draft);
    assert.equal(preview.total, 10.14);
    assert.equal(preview.remaining, 0);
    assert.equal(preview.lines[1].position, 0);
    assert.deepEqual(creditPayload(draft), {
        invoice_id: 9, revision: 'fresh', context_lab_id: 7, reason: 'R', internal_ref: null, obs: null,
        items: [{ invoice_item_id: 15, mode: 'amount', value: '8.90', obs: null }],
    });
    assert.equal('items' in creditPayload({ ...draft, reason: 'A' }), false);
    draft.items[1].mode = 'quantity';
    assert.ok(creditPreview(invoice, draft).problem);
});
