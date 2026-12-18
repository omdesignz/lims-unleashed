import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { compileScript, compileStyle, compileTemplate, parse } from '@vue/compiler-sfc';
import * as Vue from 'vue';
import { renderToString } from 'vue/server-renderer';
import { sampleEntryPayload, sampleTimestampInput } from '../../resources/js/Utils/sampleEntryForm.js';

const source = readFileSync(new URL('../../resources/js/Pages/VAPSamples/Index.vue', import.meta.url), 'utf8');

function watcher(target) {
    const start = source.indexOf(`watch(() => ${target},`);
    const end = source.indexOf('\n})', start);
    assert.ok(start >= 0 && end > start);
    return source.slice(start, end + 3);
}

function runWatcher(target, issued, form, extra = {}) {
    const callback = new Function('watch', 'form', 'isIssuedIntake', 'products', 'availableProfiles', 'acceptedProposals', 'applyAcceptedProposalLineage', 'loadingEntry', watcher(target));
    callback((getter, handler) => handler(getter()), form, { value: issued }, extra.products || { value: [] },
        extra.availableProfiles || { value: [] }, extra.acceptedProposals || { value: [] }, extra.applyAcceptedProposalLineage || (() => {}), { value: false });
}

test('catalogue watchers never rewrite issued matrix or profile identifiers', () => {
    const form = { department_id: 4, client_submitted_info: { product_id: 3, matrix_id: 7, requested_profile_ids: [11] } };
    const before = JSON.parse(JSON.stringify(form));
    runWatcher('form.client_submitted_info?.product_id', true, form, { products: { value: [{ id: 3, matrix_id: 99, profile_ids: [15] }] } });
    runWatcher('form.department_id', true, form, { availableProfiles: { value: [{ id: 15 }] } });
    assert.deepEqual(form, before);
});

test('new intakes still adapt matrix and profile selections to the current catalogue', () => {
    const form = { department_id: 4, client_submitted_info: { product_id: 3, matrix_id: null, requested_profile_ids: [11, 15] } };
    runWatcher('form.client_submitted_info?.product_id', false, form, { products: { value: [{ id: 3, matrix_id: 99, profile_ids: [15] }] } });
    assert.equal(form.client_submitted_info.matrix_id, 99);
    assert.deepEqual(form.client_submitted_info.requested_profile_ids, [15]);
    runWatcher('form.department_id', false, form);
    assert.deepEqual(form.client_submitted_info.requested_profile_ids, []);
});

test('issued origin and proposal watchers preserve canonical source identity', () => {
    const form = { proposal_id: 8, portal_request_id: 9, customer_request_id: 9, client_submitted_info: { request_origin: 'internal' } };
    const before = JSON.parse(JSON.stringify(form));
    let applied = false;
    runWatcher('form.client_submitted_info?.request_origin', true, form);
    runWatcher('form.proposal_id', true, form, { acceptedProposals: { value: [{ id: 8 }] }, applyAcceptedProposalLineage: () => { applied = true; } });
    assert.deepEqual(form, before);
    assert.equal(applied, false);
});

test('edit drafts clone nested sample metadata instead of changing the displayed persisted record', () => {
    const match = source.match(/const editSample = \(sample\) => \{([\s\S]*?)\n\}\n/);
    assert.ok(match);
    const original = { id: 3, name: 'Sample', client_submitted_info: { requested_profile_ids: [11], lot: 'ORIGINAL' } };
    const form = { name: '', client_submitted_info: {}, reset() {}, clearErrors() {}, data: () => ({ name: '', client_submitted_info: {} }) };
    const editingSample = { value: null };
    new Function('sample', 'editingSample', 'form', 'sampleTimestampInput', 'defaultClientSubmittedInfo', 'newSample', match[1])(
        original, editingSample, form, sampleTimestampInput, (data = {}) => ({ ...data }), () => {},
    );
    form.client_submitted_info.lot = 'UNSAVED';
    form.client_submitted_info.requested_profile_ids.push(15);
    assert.deepEqual(original.client_submitted_info, { requested_profile_ids: [11], lot: 'ORIGINAL' });
});

test('unchanged timestamp inputs preserve the issued offset and seconds exactly', () => {
    const original = { received_at: '2026-09-28T12:30:37+01:00', collected_at: '2026-09-27T10:15:19.000000Z' };
    const data = { received_at: sampleTimestampInput(original.received_at), collected_at: sampleTimestampInput(original.collected_at), obs: 'Correction' };
    assert.deepEqual(sampleEntryPayload(data, original), { ...original, obs: 'Correction' });
    assert.deepEqual(data, { received_at: sampleTimestampInput(original.received_at), collected_at: sampleTimestampInput(original.collected_at), obs: 'Correction' });
});

test('edited datetime values send an explicit offset while empty and invalid inputs remain safely validatable', () => {
    const value = '2026-09-24T09:45';
    const payload = sampleEntryPayload({ collected_at: value, received_at: '', analysis_start_date: 'invalid', name: 'Sample' });
    assert.equal(payload.collected_at, new Date(`${value}+01:00`).toISOString());
    assert.equal(sampleTimestampInput(payload.collected_at), value);
    assert.equal(sampleTimestampInput('2027-01-01T23:45:08Z'), '2027-01-02T00:45');
    assert.equal(sampleEntryPayload({ collected_at: '2026-02-30T11:15' }).collected_at, '2026-02-30T11:15');
    assert.equal(payload.received_at, null);
    assert.equal(payload.analysis_start_date, 'invalid');
    assert.equal(payload.name, 'Sample');
    assert.equal(sampleTimestampInput(null), '');
    assert.equal(sampleTimestampInput('invalid'), 'invalid');
});

test('corrections omit the creation-only portal selector without discarding the issued source', () => {
    const data = { portal_request_id: '', customer_request_id: 9, obs: 'Correction' };
    assert.deepEqual(sampleEntryPayload(data, { id: 3, customer_request_id: 9 }), { customer_request_id: 9, obs: 'Correction' });
    assert.deepEqual(sampleEntryPayload({ portal_request_id: 9 }), { portal_request_id: 9 });
    assert.equal(data.portal_request_id, '');
});

test('numeric stored quantities serialize as text without changing the draft or issued scope', () => {
    const data = { client_submitted_info: { quantity: 1, collected_qty: 0, product_id: 3, lot: 'LOT' } };
    const payload = sampleEntryPayload(data);
    assert.deepEqual(payload.client_submitted_info, { quantity: '1', collected_qty: '0', product_id: 3, lot: 'LOT' });
    assert.equal(data.client_submitted_info.quantity, 1);
    assert.equal(data.client_submitted_info.collected_qty, 0);
    assert.equal(sampleEntryPayload({ client_submitted_info: { quantity: '2 kg' } }).client_submitted_info.quantity, '2 kg');
});

test('sample correction validation always has a visible error summary', () => {
    assert.match(source, /v-if="Object.keys\(form.errors\).length"[^>]*role="alert"/);
    assert.match(source, /v-for="\(message, field\) in form.errors"/);
    assert.match(source, /form.errors\[`client_submitted_info\.\$\{field.key\}`\]/);
    assert.match(source, /:error="form.errors\[`client_submitted_info\.\$\{field.key\}`\] \|\| ''"/);
    for (const field of ['name', 'code', 'sample_type', 'customer_id', 'lab_id', 'department_id', 'warehouse_id', 'received_at']) {
        assert.ok(source.includes(`:error="form.errors.${field} || ''"`), `${field} must use the shared control's actual error API.`);
    }
});

test('the actual shared input associates an invalid technical value with its visible error', async () => {
    const inputSource = readFileSync(new URL('../../resources/js/Components/base/BaseInput.vue', import.meta.url), 'utf8');
    const { descriptor } = parse(inputSource);
    const script = compileScript(descriptor, { id: 'sample-technical-input', inlineTemplate: true }).content
        .replace(/import \{([^}]+)\} from ['"]vue['"];?/g, (_, imports) => `const {${imports.replace(/\bas\b/g, ':')}} = Vue;`)
        .replace('export default', 'return');
    const component = new Function('Vue', script)(Vue);
    const app = Vue.createSSRApp(component, { id: 'technical-lot', modelValue: 'INVALID', error: 'Lote inválido' });
    app.component('DateTimePicker', { render: () => Vue.h('input', { type: 'date' }) });
    const html = await renderToString(app);
    assert.match(html, /aria-invalid="true"/);
    assert.match(html, /aria-describedby="technical-lot-error"/);
    assert.match(html, /id="technical-lot-error"[^>]*role="alert"/);
    assert.match(html, /Lote inválido/);
});

test('issued identity controls are locked, metadata remains editable, and submission is busy guarded', () => {
    for (const id of ['sample-type', 'request-origin', 'collection-type', 'sample-customer', 'sample-product', 'sample-department', 'sample-warehouse', 'sample-profiles']) {
        assert.match(source, new RegExp(`<BaseSelect id="${id}"[^>]*:disabled="isIssuedIntake"`));
    }
    assert.match(source, /id="sample-code"[^>]*:readonly="Boolean\(editingSample.id\)"/);
    assert.match(source, /id="requested-services"[^>]*:readonly="isIssuedIntake"/);
    assert.doesNotMatch(source, /id="sample-observations"[^>]*(disabled|readonly)/);
    assert.match(source, /Identidade e âmbito emitidos estão fixos/);
    assert.match(source, /const saving = computed\(\(\) => form.processing \|\| bulkForm.processing \|\| importForm.processing \|\| discardForm.processing\)/);
    assert.match(source, /if \(saving.value \|\| !editingSample.value \|\| !isFormValid.value\) return/);
    assert.match(source, /form\.transform\(\(data\) => sampleEntryPayload/);
});

test('locked scope preview uses stored profile and parameter snapshots', () => {
    assert.match(source, /if \(isIssuedIntake.value && form.client_submitted_info\?\.resolved_profiles\?\.length\) \{\s*return form.client_submitted_info.resolved_profiles/);
    assert.match(source, /if \(isIssuedIntake.value && Array.isArray\(form.client_submitted_info\?\.required_parameters\)\) \{\s*return form.client_submitted_info.required_parameters/);
});

test('sample intake script and template compile with the real Vue compiler', () => {
    const { descriptor, errors } = parse(source);
    assert.deepEqual(errors, []);
    assert.ok(compileScript(descriptor, { id: 'sample-intake-corrections' }).content);
    const template = compileTemplate({ id: 'sample-intake-corrections', source: descriptor.template.content });
    assert.deepEqual(template.errors, []);
});

test('sample submission selects exactly one route, keeps corrections separate and blocks duplicate or invalid writes', () => {
    const script = source.slice(source.indexOf('const submitSample ='), source.indexOf('const submitDiscard ='));
    const calls = [];
    const form = {
        post: (url, options) => calls.push(['post', url, options]),
        put: (url, options) => calls.push(['put', url, options]),
    };
    const saving = Vue.ref(false);
    const valid = Vue.ref(true);
    const editing = Vue.ref(null);
    const cancel = () => { editing.value = null; };
    const submit = new Function('writeFeedback', 'form', 'saving', 'editingSample', 'isFormValid', 'route', 'cancelEdit', script + '\nreturn submitSample')(
        () => ({ preserveScroll: 'errors' }), form, saving, editing, valid, (name, id) => id ? name + '/' + id : name, cancel,
    );
    submit();
    editing.value = { id: 33 };
    saving.value = true;
    submit();
    saving.value = false;
    valid.value = false;
    submit();
    assert.equal(calls.length, 0);
    valid.value = true;
    submit();
    assert.deepEqual(calls[0].slice(0, 2), ['put', 'vap_samples.samples.update/33']);
    assert.equal(editing.value.id, 33);
    calls[0][2].onSuccess();
    assert.equal(editing.value, null);
    editing.value = {};
    submit();
    assert.equal(calls.length, 2);
    assert.deepEqual(calls[1].slice(0, 2), ['post', 'vap_samples.samples.store']);
});

test('intake has no deep date resets or hidden pending portal rows and supports the server batch maximum', () => {
    assert.doesNotMatch(source, /watch\(\(\) => (?:discardForm|form),|portalAnalysisRequests\.slice/);
    assert.match(source, /form.received_at = sampleTimestampInput\(new Date\(\)\)/);
    assert.match(source, /discardForm.discarded_at = sampleTimestampInput\(new Date\(\)\)/);
    assert.match(source, /if \(saving.value \|\| !isFormValid.value \|\| \(queueEdit.value === null && manualSampleQueue.value.length >= 50\)\) return/);
    assert.match(source, /\.map\(\(\{ payload \}\) => sampleEntryPayload\(payload\)\)/);
    assert.match(source, /const payload = JSON.parse\(JSON.stringify\(item.payload\)\)/);
    assert.match(source, /<ConfirmDialog v-if="clearingQueue"/);
    assert.match(source, /:disabled="!discardableSamples.length \|\| saving"/);
    assert.match(source, /@confirmed="submitDiscard"/);
});

test('a full manual queue preserves typed codes, prevents duplicates and supports corrections without counting them twice', async () => {
    const script = source.slice(source.indexOf('const addCurrentSampleToManualQueue'), source.indexOf('const newInternalQcSample'));
    const manualSampleQueue = Vue.ref([]);
    const queueEdit = Vue.ref(null);
    const errors = {};
    let focus;
    const form = {
        data: () => ({ code: form.code, name: form.name, client_submitted_info: { lot: 'Batch 1', decision_rule_confirmed: true } }),
        setError: (field, message) => { errors[field] = message; },
    };
    const saving = Vue.ref(false);
    const valid = Vue.ref(true);
    const draft = Vue.ref(false);
    const state = {
        manualSampleQueue, queueEdit, form, saving, isFormValid: valid, intakeDraft: draft, copying: Vue.ref(false),
        goToStep: (...args) => { focus = args; }, customers: Vue.ref([]), selectedProduct: Vue.ref(null),
        newSample: () => { queueEdit.value = null; }, bulkForm: { clearErrors() {} }, ask: async () => false,
    };
    const [add, load] = new Function(...Object.keys(state), `let nextKey = 0;\n${script}\nreturn [addCurrentSampleToManualQueue, openQueuedSample];`)(...Object.values(state));
    saving.value = true;
    add();
    saving.value = false;
    valid.value = false;
    add();
    valid.value = true;
    assert.equal(manualSampleQueue.value.length, 0);
    form.code = '  AB-001 ';
    add();
    const first = manualSampleQueue.value[0];
    assert.equal(first.payload.code, 'AB-001');
    add();
    assert.equal(manualSampleQueue.value.length, 1);
    assert.match(errors.code, /fila/);
    assert.deepEqual(focus, [0, 'sample-code']);
    await load(first, true);
    assert.equal(form.code, '');
    assert.equal(form.client_submitted_info.decision_rule_confirmed, false);
    assert.equal(first.payload.client_submitted_info.decision_rule_confirmed, true);
    draft.value = true;
    await load(first);
    assert.equal(form.code, '');
    draft.value = false;
    for (let index = 0; index < 50; index++) add();
    assert.equal(manualSampleQueue.value.length, 50);
    await load(first);
    assert.equal(form.code, 'AB-001');
    form.name = 'Actualizada';
    add();
    assert.equal(manualSampleQueue.value.length, 50);
    assert.equal(manualSampleQueue.value[0].payload.name, 'Actualizada');
    assert.equal(manualSampleQueue.value[0].payload.code, 'AB-001');
    assert.equal(new Set(manualSampleQueue.value.map(entry => entry.key)).size, 50);
});

test('a proposal fills blank details and preserves the entered sample name and observations', () => {
    const body = source.slice(source.indexOf('const applyAcceptedProposalLineage'), source.indexOf('const prefillFromAcceptedProposal'));
    const form = { name: 'Amostra 02', obs: 'Recipiente com etiqueta' };
    const fill = new Function('form', 'isIssuedIntake', body + '\nreturn applyAcceptedProposalLineage')(form, { value: false });
    const proposal = { id: 7, proposal_no: 'P-04', customer_id: 3, warehouse_id: 4, department_id: 5 };
    fill(proposal);
    assert.deepEqual(form, { name: 'Amostra 02', obs: 'Recipiente com etiqueta', proposal_id: 7, customer_id: 3, warehouse_id: 4, department_id: 5 });
    form.name = form.obs = '';
    fill(proposal);
    assert.match(form.name, /P-04/);
    assert.match(form.obs, /comercial/);
});

test('access changes and unconfirmed intake writes preserve the draft and focus the message', () => {
    const body = source.slice(source.indexOf('const writeFeedback ='), source.indexOf('const submitManualBatch ='));
    let focused = '';
    const feedback = new Function('document', 'nextTick', body + '\nreturn writeFeedback')(
        { getElementById: id => ({ focus: () => { focused = id; } }) }, callback => callback(),
    );
    const form = { name: 'Ensaio', setError(key, value) { this[key] = value; } };
    const handlers = feedback(form, 'intake-errors');
    for (const [status, explanation] of [[403, /qualificação/], [419, /expirada/], [500, /antes de voltar a enviar/]]) {
        assert.equal(handlers.onHttpException({ status }), false);
        assert.match(form.request, explanation);
        assert.equal(focused, 'intake-errors');
        focused = '';
    }
    assert.equal(handlers.onNetworkError(), false);
    assert.match(form.request, /Sem confirmação/);
    assert.equal(form.name, 'Ensaio');
});

test('intake profiles respect both matrix and department without falling back to an unrelated catalogue', () => {
    const body = source.slice(source.indexOf('const availableProfiles ='), source.indexOf('const selectedProfileIds ='));
    const issued = Vue.ref(false);
    const form = Vue.reactive({ department_id: '7', client_submitted_info: { resolved_profiles: [{ id: 55 }] } });
    const selected = Vue.ref({ profile_ids: [11, 12] });
    const profiles = Vue.ref([{ id: 11, department_id: 7 }, { id: 12, department_id: 8 }, { id: 13, department_id: 7 }]);
    const list = new Function('computed', 'form', 'isIssuedIntake', 'selectedProduct', 'profiles', body + '\nreturn availableProfiles')(
        Vue.computed, form, issued, selected, profiles,
    );
    assert.deepEqual(list.value.map(row => row.id), [11]);
    selected.value = { profile_ids: [] };
    assert.deepEqual(list.value, []);
    selected.value = null;
    assert.deepEqual(list.value.map(row => row.id), [11, 13]);
    issued.value = true;
    assert.deepEqual(list.value, [{ id: 55 }]);
});

test('intake step names match the visible wording and focus keeps navigation below the toolbar', () => {
    const steps = source.split('class="intake-steps"')[1].split('</nav>')[0];
    assert.doesNotMatch(steps, /:aria-label=/);
    assert.match(source, /<div class="intake-navigation">[\s\S]*<nav class="intake-steps"[\s\S]*<\/nav>\s*<\/div>\s*<form/);
    assert.match(source, /@media \(min-width: 1024px\)[^{]*\{\s*\.intake-editor \{[^}]*grid-template-columns:[^}]*minmax\(0, 1fr\)/);
    assert.match(source, /\.intake-navigation \{ position: sticky; top: var\(--topbar-height\)/);
    assert.doesNotMatch(source, /\.intake-steps\s*\{[^}]*position:\s*(sticky|fixed)/);
    const style = parse(source).descriptor.styles.find(block => block.scoped);
    const compiled = compileStyle({ filename: 'Index.vue', source: style.content, id: 'data-v-intake', scoped: true });
    assert.deepEqual(compiled.errors, []);
    assert.match(compiled.code, /\.intake-content\[data-v-intake\] :is\(input, button, textarea, \[tabindex\]\) \{ scroll-margin-top: 64px/);
    assert.match(steps, /aria-current=.*'step'/);
    assert.match(steps, /{{ index \+ 1 }}[\s\S]*{{ label }}/);
    assert.match(source, /editor\.scrollIntoView\(\{ block: 'start'/);
    assert.match(source, /<h3 [^>]*>Parâmetros previstos<\/h3>/);
    const css = readFileSync(new URL('../../resources/css/app.css', import.meta.url), 'utf8');
    assert.match(css, /\.portal-overview aside \{ position: sticky; top: calc\(var\(--topbar-height\) \+ 16px\)/);
    assert.match(css, /--pl-faint: color-mix\(in srgb, var\(--pl-fg\) 68%/);
});

test('intake keeps the queue next to early validation errors and centres distant fields above the keyboard', async () => {
    const body = source.slice(source.indexOf('async function goToStep'), source.indexOf('function openError'));
    const step = Vue.ref(4);
    const actions = [];
    const editor = {
        getBoundingClientRect: () => ({ top: -250 }),
        scrollIntoView: options => actions.push(['editor', options]),
    };
    const details = { open: false };
    const field = {
        closest: selector => selector === 'details' ? details : editor,
        getBoundingClientRect: () => ({ bottom: 212 }),
        focus: options => actions.push(['field', options]),
        scrollIntoView: options => actions.push(['target', options]),
    };
    const viewport = { innerHeight: 844, visualViewport: { height: 844 } };
    const document = { documentElement: {}, getElementById: id => id === 'removed' ? null : field };
    const styles = () => ({ scrollPaddingTop: '80px', scrollPaddingBottom: '76px' });
    const goToStep = new Function('intakeStep', 'nextTick', 'document', 'window', 'getComputedStyle', body + '\nreturn goToStep')(
        step, Vue.nextTick, document, viewport, styles,
    );
    await goToStep(0, 'sample-code');
    assert.equal(step.value, 0);
    assert.equal(details.open, true);
    assert.deepEqual(actions.splice(0), [['field', { preventScroll: true }], ['editor', { block: 'start', behavior: 'instant' }]]);
    viewport.visualViewport.height = 520;
    await goToStep(0, 'sample-code');
    assert.deepEqual(actions.splice(0), [['field', { preventScroll: true }], ['target', { block: 'center', behavior: 'instant' }]]);
    await goToStep(1);
    assert.deepEqual(actions.splice(0), [['field', { preventScroll: true }], ['editor', { block: 'start', behavior: 'instant' }]]);
    await goToStep(1, 'removed');
    assert.deepEqual(actions, []);
});
