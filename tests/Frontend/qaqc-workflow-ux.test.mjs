import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import { compileScript, compileTemplate, parse } from '@vue/compiler-sfc'
import { sampleTimestampInput } from '../../resources/js/Utils/sampleEntryForm.js'
import * as Vue from 'vue'
import * as HeadlessUI from '@headlessui/vue'
import * as Icons from '@lucide/vue'
import { renderToString } from 'vue/server-renderer'
import * as fieldOptions from '../../resources/js/Support/fieldOptions.js'

const read = path => readFileSync(`resources/js/Pages/${path}.vue`, 'utf8')

test('long laboratory selections retain the full accessible label and submitted identity', async () => {
  const source = readFileSync('resources/js/Components/base/BaseSelect.vue', 'utf8')
  assert.doesNotMatch(source, /leave-active-class/, 'A closed menu must stop accepting pointer and keyboard input immediately')
  const { descriptor } = parse(source)
  const compiled = compileScript(descriptor, { id: 'long-laboratory-selection', inlineTemplate: true }).content
    .replace(/import \{([^}]+)\} from ['"]([^'"]+)['"];?/g, (_, imports, module) => `const {${imports.replace(/\bas\b/g, ':')}} = dependencies[${JSON.stringify(module)}];`)
    .replace('export default', 'return')
  const component = new Function('dependencies', compiled)({ vue: Vue, '@headlessui/vue': HeadlessUI, '@lucide/vue': Icons, '@/Support/fieldOptions': fieldOptions })
  const label = 'Laboratório Central de Ensaios de Qualidade e Investigação de Materiais de Construção'
  const html = await renderToString(Vue.createSSRApp(component, { id: 'qa-lab', name: 'destination_lab_id', 'aria-labelledby': 'lab-title',
    modelValue: 17, options: [{ value: 17, label }], error: 'Confirme o laboratório destinatário.' }))
  assert.ok(html.includes(label))
  assert.match(html, /aria-labelledby="lab-title qa-lab"/)
  assert.match(html, /name="destination_lab_id" value="17"/)
  assert.match(html, /aria-describedby="qa-lab-error"/)
  assert.match(html, /id="qa-lab-error"[^>]*role="alert"/)
  assert.doesNotMatch(html, /truncate|whitespace-nowrap/)
  const withSlots = await renderToString(Vue.createSSRApp({
    render: () => Vue.h(component, { modelValue: null, 'aria-invalid': true, 'aria-describedby': 'lab-help', 'aria-label': 'Avaliação' }, {
      default: () => [Vue.h('option', { value: null }, 'Não avaliado'), Vue.h('option', { value: 17 }, label)],
    }),
  }))
  assert.match(withSlots, /Não avaliado/)
  assert.match(withSlots, /aria-label="Avaliação · Não avaliado"/)
  assert.match(withSlots, /aria-invalid="true"/)
  assert.match(withSlots, /aria-describedby="lab-help"/)
})

test('the laboratory workflow puts each filter beside the list it narrows', () => {
  const source = read('LaboratoryWorkflow/Index')
  const search = source.indexOf('id="workflow-search"')
  const queue = source.indexOf('id="direct-work-heading"')
  const sampleFilters = source.indexOf('aria-label="Filtrar a fila de amostras"')
  const dossierFilters = source.indexOf('aria-label="Filtrar os dossiers"')

  // One search for both lists, after the workload summary and before the lists.
  assert.ok(source.indexOf('id="workload-heading"') < search && search < queue)
  // Assignment and overdue narrow the sample queue, inside its panel.
  assert.ok(queue < sampleFilters && sampleFilters < source.indexOf('v-if="workSamples.data.length"'))
  assert.match(source, /<BaseSelect v-model="assignment" label="Responsável" @update:model-value="applyFilters">/)
  assert.match(source, /<CheckboxInput v-model="overdue" @update:model-value="applyFilters" \/>/)
  // The stage narrows the dossiers, inside their panel.
  assert.ok(source.indexOf('Dossiers de propostas aceites</h2>') < dossierFilters && dossierFilters < source.indexOf('v-if="dossiers.length"'))
  assert.match(source, /<BaseSelect id="workflow-stage" v-model="stage" label="Etapa da proposta" @update:model-value="applyFilters">/)
  // Shared status chips and KPI cells, no page-local palette.
  assert.match(source, /<StatusChip :tone="stageChipTone\(dossier\.stage\.tone\)">/)
  assert.doesNotMatch(source, /bg-amber-50|bg-sky-50|bg-violet-50|stageClass\(/)
  assert.equal((source.match(/<dl class="pl-cells">/g) || []).length, 2)
  assert.equal((source.match(/<dt class="pl-k pl-muted">/g) || []).length, 2)
})

for (const page of ['LaboratoryWorkflow/Index', 'QMS/Index', 'VAPSamples/Index', 'Analysis/Index', 'QualityCertificates/Show']) {
  test(`${page} compiles after QA workflow changes`, () => {
    const { descriptor, errors } = parse(read(page), { filename: page })
    assert.deepEqual(errors, [])
    const script = compileScript(descriptor, { id: page })
    assert.deepEqual(compileTemplate({ source: descriptor.template.content, filename: page, id: page,
      compilerOptions: { bindingMetadata: script.bindings } }).errors, [])
  })
}

test('new intake site choices follow the client and preserve issued sample identity', () => {
  const source = read('VAPSamples/Index')
  const selection = source.slice(source.indexOf('const availableWarehouses ='), source.indexOf('form.transform('))
  assert.ok(selection.length > 100)
  const warehouses = { value: [{ id: 1, customer_id: 7 }, { id: 2, customer_id: 8 }] }
  const form = { customer_id: 7, warehouse_id: 2 }
  const proposals = { value: [{ id: 10, customer_id: 7, warehouse_id: 1 }] }
  const loading = { value: false }
  let handler
  const binding = new Function('computed', 'watch', 'warehouses', 'form', 'loadingEntry', 'isIssuedIntake', 'acceptedProposals',
    `${selection}; return availableWarehouses;`)(
    callback => ({ get value() { return callback() } }), (_getter, callback) => { handler = callback },
    warehouses, form, loading, { value: false }, proposals,
  )
  assert.deepEqual(binding.value.map(site => site.id), [1])
  handler()
  assert.equal(form.warehouse_id, '')
  form.warehouse_id = 1
  form.proposal_id = 10
  handler()
  assert.equal(form.proposal_id, 10)
  assert.equal(form.warehouse_id, 1)
  form.customer_id = '8'
  loading.value = true
  handler()
  assert.equal(form.warehouse_id, 1)
  loading.value = false
  handler()
  assert.equal(form.proposal_id, '')
  assert.equal(form.warehouse_id, '')
  assert.deepEqual(binding.value.map(site => site.id), [2])
  const issued = { customer_id: 7, warehouse_id: 2 }
  new Function('computed', 'watch', 'warehouses', 'form', 'loadingEntry', 'isIssuedIntake', 'acceptedProposals', selection)(
    callback => ({ get value() { return callback() } }), (_getter, callback) => callback(), warehouses, issued, loading, { value: true }, proposals,
  )
  assert.equal(issued.warehouse_id, 2)
})

test('nonconformity timestamp inputs stay on Luanda time across device daylight-saving changes', () => {
  const before = process.env.TZ
  try {
    process.env.TZ = 'Africa/Luanda'
    assert.equal(sampleTimestampInput('2026-11-01T13:09:00Z'), '2026-11-01T14:09')
    process.env.TZ = 'Europe/Lisbon'
    assert.equal(sampleTimestampInput('2026-07-01T13:09:00Z'), '2026-07-01T14:09')
    assert.equal(sampleTimestampInput('2026-11-01T13:09:00Z'), '2026-11-01T14:09')
    process.env.TZ = 'America/Sao_Paulo'
    assert.equal(sampleTimestampInput('2026-11-01T23:05:00Z'), '2026-11-02T00:05')
    assert.equal(sampleTimestampInput('2026-11-02T00:05:00+01:00'), '2026-11-02T00:05')
  } finally {
    if (before === undefined) delete process.env.TZ
    else process.env.TZ = before
  }
  assert.match(read('VAPNonConformities/Create'), /reported_at: sampleTimestampInput\(new Date\(\)\)/)
  assert.match(read('VAPNonConformities/NonConformityForm'), /return sampleTimestampInput\(value\)/)
})

test('both picker variants anchor the open list to the active field and retain edge fallback', () => {
  const css = readFileSync('resources/css/app.css', 'utf8')
  const directive = readFileSync('resources/js/Support/fieldOptions.js', 'utf8')
  assert.match(css, /\.ds-field-options\[popover\]:popover-open \{[^}]*flip-block;[^}]*width: anchor-size\(width\)/)
  assert.match(directive, /list\.showPopover\(\)/)
  assert.match(directive, /removeEventListener\('scroll', position, true\)/)
  for (const control of ['base/BaseSelect', 'combobox']) {
    const source = readFileSync('resources/js/Components/' + control + '.vue', 'utf8')
    assert.match(source, /ref="control"/)
    assert.match(source, /v-field-options="control"/)
    assert.match(source, /class="ds-floating-panel ds-field-options"/)
  }
})
