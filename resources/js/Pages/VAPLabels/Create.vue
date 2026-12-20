<template>
  <div class="pl-page space-y-6" data-template="form">
    <Head :title="form.name || pageTitle" />
    <PageHeader
      :trail="[{ title: 'Etiquetas', url: route('vap_labels.labels.index') }, { title: pageTitle }]"
      :title="form.name || pageTitle"
      :lede="pageDescription"
    >
      <template #actions>
        <Link :href="props.label ? route('vap_labels.labels.show', props.label.id) : route('vap_labels.labels.index')" class="ds-button ds-button-ghost">
          {{ $t('gestlab.general.labels.vap_labels.buttons.cancel') }}
        </Link>
        <button type="button" class="ds-button ds-button-primary" :disabled="form.processing" @click="submit">
          <CheckIcon class="h-4 w-4" aria-hidden="true" />
          {{ form.processing ? $t('gestlab.general.labels.vap_labels.buttons.processing') : submitLabel }}
        </button>
      </template>
    </PageHeader>

    <p v-if="form.hasErrors" role="alert" class="ds-alert ds-alert-danger">Reveja os campos assinalados. Nada foi guardado.</p>

    <div class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_24rem]">
      <div class="min-w-0 space-y-6">
        <!-- The label itself, first and widest. -->
        <section class="pl-panel min-w-0" aria-label="Etiqueta">
          <header class="pl-panel-head flex-wrap gap-3">
            <p class="pl-num text-xs text-[var(--pl-muted)]">{{ labelWidth }} × {{ labelHeight }} mm · {{ zoomCaption }}</p>
            <div class="pl-segmented" role="radiogroup" aria-label="Escala da etiqueta">
              <button v-for="option in zoomOptions" :key="option.value" type="button" role="radio" :aria-checked="zoom === option.value" @click="zoom = option.value">
                {{ option.label }}
              </button>
            </div>
          </header>

          <div ref="stage" class="label-stage min-h-88 p-4">
            <LabelPreview v-if="stageWidth" :label="form" :values="previewValues" :scale="stageScale" :title="form.name" empty-text="Escreva o conteúdo da etiqueta" movable @move="(field, position) => form[field] = position" @overflow="textOverflows = $event" />
          </div>

          <ul v-if="issues.length" class="divide-y divide-[var(--pl-line)] border-t border-[var(--pl-line)] text-sm" role="status" aria-label="Problemas na impressão">
            <li v-for="issue in issues" :key="issue" class="pl-label-issue">{{ issue }}</li>
          </ul>

          <footer class="flex flex-wrap items-center justify-between gap-3 border-t border-[var(--pl-line)] px-4 py-3 text-xs text-[var(--pl-muted)]">
            <p>
              <template v-if="props.sourcePreview">Com os dados de <strong class="text-[var(--pl-fg)]">{{ props.sourcePreview.code || props.sourcePreview.name }}</strong>.</template>
              <template v-else>Com valores de exemplo.</template>
              Arraste os códigos para os mudar de lugar; o texto ocupa o espaço que sobra.
            </p>
            <button v-if="hasMovedParts" type="button" class="ds-link" @click="resetPositions">Repor os lugares</button>
          </footer>
        </section>

        <section class="pl-panel" aria-labelledby="label-content">
          <header class="pl-panel-head"><h2 id="label-content">{{ $t('gestlab.general.labels.vap_labels.editor.content_title') }}</h2></header>
          <div class="grid gap-6 p-4 lg:grid-cols-2">
            <div class="space-y-3">
              <BaseTextarea
                v-model="form.content"
                :rows="5"
                :label="$t('gestlab.general.labels.vap_labels.content')"
                :placeholder="$t('gestlab.general.labels.vap_labels.content_placeholder')"
                :error="form.errors.content"
                required
              />
              <div class="flex flex-wrap gap-2" role="group" :aria-label="$t('gestlab.general.labels.vap_labels.template_variables')">
                <button v-for="placeholder in supportedPlaceholders" :key="placeholder" type="button" class="ds-chip" :title="`Inserir ${placeholder}`" @click="insertPlaceholder(placeholder)">
                  {{ placeholderNames[placeholder] ?? placeholder }}
                </button>
              </div>
            </div>
            <div class="space-y-3">
              <p class="ds-field-label">{{ $t('gestlab.general.labels.vap_labels.editor.source_title') }}</p>
              <div class="pl-segmented" role="radiogroup" :aria-label="$t('gestlab.general.labels.vap_labels.editor.source_title')">
                <button type="button" role="radio" :aria-checked="!form.source_type" @click="selectSourceType(null)">Nenhum</button>
                <button v-for="option in sourceTypeOptions" :key="option.value" type="button" role="radio" :aria-checked="form.source_type === option.value" @click="selectSourceType(option.value)">{{ option.label }}</button>
              </div>
              <BaseSelect
                v-if="availableSources.length"
                v-model="form.source_id"
                :label="$t('gestlab.general.labels.vap_labels.editor.source_record')"
                :error="form.errors.source_id"
                @update:model-value="loadSourcePreview"
              >
                <option :value="null">{{ $t('gestlab.general.labels.vap_labels.editor.select_source') }}</option>
                <option v-for="source in availableSources" :key="source.id" :value="source.id">{{ source.label }}</option>
              </BaseSelect>
              <p v-else-if="form.source_type" class="text-sm text-[var(--pl-muted)]">Sem registos deste tipo neste laboratório.</p>
              <p class="text-xs text-[var(--pl-muted)]">O registo preenche os marcadores. Ao imprimir, a mesma etiqueta pode ser preenchida com outros registos.</p>
            </div>
          </div>
        </section>

        <section v-if="templatesList.length" class="pl-panel" aria-labelledby="label-templates">
          <header class="pl-panel-head">
            <h2 id="label-templates">{{ $t('gestlab.general.labels.vap_labels.editor.template_title') }}</h2>
            <Link :href="route('vap_labels.label-templates.index')" class="ds-link text-sm">Gerir modelos</Link>
          </header>
          <ul class="label-templates">
            <li v-for="template in templatesList" :key="template.id">
              <button type="button" :aria-pressed="selectedTemplate?.id === template.id" :title="template.description" @click="applyTemplate(template)">
                <span class="label-stage h-28 p-3"><LabelPreview :label="{ content: '{name}', ...template.template_data }" :values="previewValues" :scale="templateScale(template)" /></span>
                <span class="block px-3 py-2 text-left text-sm font-semibold">{{ template.name }}</span>
              </button>
            </li>
          </ul>
        </section>
      </div>

      <!-- What the label is, and how it looks. -->
      <aside class="pl-panel divide-y divide-[var(--pl-line)] xl:self-start" aria-label="Propriedades da etiqueta">
        <section class="space-y-4 p-4">
          <h2 class="text-sm font-semibold">{{ $t('gestlab.general.labels.vap_labels.editor.identity_title') }}</h2>
          <BaseInput v-model="form.name" :label="$t('gestlab.general.labels.vap_labels.name')" :placeholder="$t('gestlab.general.labels.vap_labels.name_placeholder')" :error="form.errors.name" required />
          <BaseSelect v-model="form.type" :label="$t('gestlab.general.labels.vap_labels.type')" :error="form.errors.type" required>
            <option v-for="type in ['sample', 'equipment', 'material', 'custom']" :key="type" :value="type">{{ $t(`gestlab.general.labels.vap_labels.types.${type}`) }}</option>
          </BaseSelect>
          <BaseSelect v-model="form.department_id" :label="$t('gestlab.general.labels.vap_labels.department')" :hint="labsList[0]?.name" :error="form.errors.department_id">
            <option :value="null">Todos os departamentos</option>
            <option v-for="dept in departmentsList" :key="dept.id" :value="dept.id">{{ dept.name }}</option>
          </BaseSelect>
        </section>

        <section class="space-y-4 p-4">
          <h2 class="text-sm font-semibold">Tamanho</h2>
          <div class="flex flex-wrap gap-2" role="group" aria-label="Formatos comuns">
            <button v-for="size in commonSizes" :key="size.label" type="button" class="ds-chip" :aria-pressed="Number(form.width) === size.width && Number(form.height) === size.height" @click="setSize(size)">{{ size.label }}</button>
          </div>
          <div class="grid grid-cols-2 gap-3">
            <BaseInput v-model="form.width" type="number" step="0.1" min="1" max="1000" :label="`${$t('gestlab.general.labels.vap_labels.width')} (mm)`" :error="form.errors.width" required />
            <BaseInput v-model="form.height" type="number" step="0.1" min="1" max="1000" :label="`${$t('gestlab.general.labels.vap_labels.height')} (mm)`" :error="form.errors.height" required />
          </div>
        </section>

        <section class="space-y-3 p-4">
          <h2 class="text-sm font-semibold">{{ $t('gestlab.general.labels.vap_labels.editor.traceability_title') }}</h2>
          <div v-for="element in advancedElements" :key="element.key" class="border border-[var(--pl-line)]">
            <ToggleField :id="`label-${element.key}`" v-model="form[element.enabledField]" :label="element.label" :description="element.description" />
            <div v-if="form[element.enabledField]" class="grid grid-cols-2 gap-3 border-t border-[var(--pl-line)] p-3">
              <BaseInput v-model="form[element.contentField]" class="col-span-2" :label="element.contentLabel" :placeholder="element.placeholder" :error="form.errors[element.contentField]" />
              <BaseInput v-model="form[element.sizeField]" type="number" min="1" max="50" :label="`${element.sizeLabel} (mm)`" :error="form.errors[element.sizeField]" />
              <BaseInput v-if="element.secondarySizeField" v-model="form[element.secondarySizeField]" type="number" min="1" max="50" :label="`${element.secondarySizeLabel} (mm)`" :error="form.errors[element.secondarySizeField]" />
            </div>
          </div>
          <div class="border border-[var(--pl-line)]">
            <ToggleField
              id="label-logo"
              :model-value="form.logo_path !== null"
              :label="$t('gestlab.general.labels.vap_labels.editor.logo_title')"
              :description="$t('gestlab.general.labels.vap_labels.editor.logo_description')"
              @update:model-value="form.logo_path = $event ? '' : null"
            />
            <div v-if="form.logo_path !== null" class="grid grid-cols-[minmax(0,1fr)_6rem] gap-3 border-t border-[var(--pl-line)] p-3">
              <BaseInput v-model="form.logo_path" :label="$t('gestlab.general.labels.vap_labels.logo_file')" placeholder="/storage/media/logo.png" :error="form.errors.logo_path" />
              <BaseInput v-model="form.logo_size" type="number" min="1" max="50" :label="`${$t('gestlab.general.labels.vap_labels.logo_size')} (mm)`" :error="form.errors.logo_size" />
            </div>
          </div>
        </section>

        <section class="space-y-4 p-4">
          <h2 class="text-sm font-semibold">{{ $t('gestlab.general.labels.vap_labels.editor.appearance_title') }}</h2>
          <div>
            <label class="ds-field-label" for="label-font-size">{{ $t('gestlab.general.labels.vap_labels.font_size') }}: {{ form.font_size }} px</label>
            <RangeInput id="label-font-size" v-model="form.font_size" type="range" min="6" max="72" class="mt-3 w-full" />
          </div>
          <div>
            <p class="ds-field-label">{{ $t('gestlab.general.labels.vap_labels.text_alignment') }}</p>
            <div class="pl-segmented mt-2" role="radiogroup" :aria-label="$t('gestlab.general.labels.vap_labels.text_alignment')">
              <button v-for="align in alignmentOptions" :key="align.value" type="button" role="radio" :aria-checked="form.text_alignment === align.value" :aria-label="align.label" :title="align.label" @click="form.text_alignment = align.value">
                <component :is="align.icon" class="mx-auto size-4" aria-hidden="true" />
              </button>
            </div>
          </div>
          <div>
            <label class="ds-field-label" for="label-border-width">{{ $t('gestlab.general.labels.vap_labels.border_width') }}: {{ form.border_width }} px</label>
            <RangeInput id="label-border-width" v-model="form.border_width" type="range" min="0" max="10" class="mt-3 w-full" />
          </div>
          <div class="grid grid-cols-3 gap-3">
            <label v-for="colorControl in colorControls" :key="colorControl.field" class="grid content-end gap-2 text-xs text-[var(--pl-muted)]">
              {{ colorControl.label }}
              <ColorInput v-model="form[colorControl.field]" type="color" class="h-10 w-full cursor-pointer border border-[var(--pl-line-strong)] p-1" />
              <span v-if="form.errors[colorControl.field]" class="ds-field-error" role="alert">{{ form.errors[colorControl.field] }}</span>
            </label>
          </div>
        </section>
      </aside>
    </div>
  </div>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { Head, Link, router, useForm } from '@inertiajs/vue3'
import { trans } from 'laravel-vue-i18n'
import { TextAlignCenter, TextAlignEnd, TextAlignJustify, TextAlignStart, Check as CheckIcon } from '@lucide/vue'
import BaseInput from '@/Components/base/BaseInput.vue'
import BaseSelect from '@/Components/base/BaseSelect.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import ToggleField from '@/Components/base/ToggleField.vue'
import LabelPreview from '@/Components/labels/LabelPreview.vue'
import { labelExampleValues, labelIssues } from '@/Support/label-codes.mjs'
import PageHeader from '@/Components/plano/PageHeader.vue'

const props = defineProps({
  templates: { type: Array, default: () => [] },
  selectedTemplateId: { type: Number, default: null },
  labs: { type: Array, default: () => [] },
  departments: { type: Array, default: () => [] },
  defaultSettings: { type: Object, default: () => ({}) },
  label: { type: Object, default: null },
  sourcePreview: { type: Object, default: null },
  sourceOptions: { type: Object, default: () => ({}) },
  supportedPlaceholders: { type: Array, default: () => ['{name}', '{code}', '{lot}'] },
})

const selectedTemplate = ref(null)
const templatesList = computed(() => Array.isArray(props.templates) ? props.templates : [])
const labsList = computed(() => Array.isArray(props.labs) ? props.labs : [])
const departmentsList = computed(() => Array.isArray(props.departments) ? props.departments : [])

const pageTitle = computed(() => props.label
  ? trans('gestlab.general.labels.vap_labels.edit_title')
  : trans('gestlab.general.labels.vap_labels.create_title'))
const pageDescription = computed(() => props.label
  ? trans('gestlab.general.labels.vap_labels.edit_description')
  : trans('gestlab.general.labels.vap_labels.create_description'))
const submitLabel = computed(() => props.label
  ? trans('gestlab.general.labels.vap_labels.buttons.update_label')
  : trans('gestlab.general.labels.vap_labels.buttons.save_label'))

const sourceTypeOptions = computed(() => [
  { value: 'sample_entry', label: trans('gestlab.general.labels.vap_labels.editor.source_sample') },
  { value: 'equipment', label: trans('gestlab.general.labels.vap_labels.editor.source_equipment') },
  { value: 'reagent', label: trans('gestlab.general.labels.vap_labels.editor.source_reagent') },
])

const advancedElements = computed(() => [
  {
    key: 'qr',
    label: trans('gestlab.general.labels.vap_labels.qr_code'),
    description: trans('gestlab.general.labels.vap_labels.qr_code_description'),
    enabledField: 'has_qr_code',
    contentField: 'qr_code_content',
    sizeField: 'qr_code_size',
    contentLabel: trans('gestlab.general.labels.vap_labels.qr_content'),
    sizeLabel: trans('gestlab.general.labels.vap_labels.qr_code_size'),
    placeholder: '{code}',
  },
  {
    key: 'barcode',
    label: trans('gestlab.general.labels.vap_labels.barcode'),
    description: trans('gestlab.general.labels.vap_labels.barcode_description'),
    enabledField: 'has_barcode',
    contentField: 'barcode_content',
    sizeField: 'barcode_width',
    secondarySizeField: 'barcode_height',
    contentLabel: trans('gestlab.general.labels.vap_labels.barcode_content'),
    sizeLabel: trans('gestlab.general.labels.vap_labels.barcode_width'),
    secondarySizeLabel: trans('gestlab.general.labels.vap_labels.barcode_height'),
    placeholder: '{code}',
  },
])

const alignmentOptions = computed(() => [
  { value: 'left', icon: TextAlignStart, label: trans('gestlab.general.labels.vap_labels.align_left') },
  { value: 'center', icon: TextAlignCenter, label: trans('gestlab.general.labels.vap_labels.align_center') },
  { value: 'right', icon: TextAlignEnd, label: trans('gestlab.general.labels.vap_labels.align_right') },
  { value: 'justify', icon: TextAlignJustify, label: trans('gestlab.general.labels.vap_labels.align_justify') },
])

const colorControls = computed(() => [
  { field: 'background_color', label: trans('gestlab.general.labels.vap_labels.background_color') },
  { field: 'text_color', label: trans('gestlab.general.labels.vap_labels.text_color') },
  { field: 'border_color', label: trans('gestlab.general.labels.vap_labels.border_color') },
])

// Formats sold for laboratory label printers, width × height in mm.
const commonSizes = [
  { label: '25 × 13', width: 25, height: 13 },
  { label: '38 × 25', width: 38, height: 25 },
  { label: '50 × 25', width: 50, height: 25 },
  { label: '57 × 32', width: 57, height: 32 },
  { label: '70 × 37', width: 70, height: 37 },
  { label: '100 × 50', width: 100, height: 50 },
]

const form = useForm({
  name: props.label?.name || '',
  type: props.label?.type || 'custom',
  // A saved label holds its source's values; the editor works on the text as written.
  content: props.label?.template_data?.content_template || props.label?.content || '',
  width: props.label?.width || props.defaultSettings?.width || 50,
  height: props.label?.height || props.defaultSettings?.height || 25,
  background_color: props.label?.background_color || props.label?.template_data?.background_color || '#ffffff',
  text_color: props.label?.text_color || props.label?.template_data?.text_color || '#000000',
  font_size: props.label?.font_size || props.defaultSettings?.font_size || 12,
  border_width: props.label?.border_width ?? props.defaultSettings?.border_width ?? 1,
  border_color: props.label?.border_color || props.label?.template_data?.border_color || '#000000',
  text_alignment: props.label?.text_alignment || 'center',
  department_id: props.label?.department_id || null,
  logo_path: props.label?.logo_path ?? null,
  logo_size: props.label?.logo_size || null,
  has_qr_code: props.label?.has_qr_code || false,
  qr_code_content: props.label?.qr_code_content || null,
  qr_code_size: props.label?.qr_code_size || null,
  has_barcode: props.label?.has_barcode || false,
  barcode_content: props.label?.barcode_content || null,
  barcode_type: props.label?.barcode_type || 'CODE128',
  barcode_width: props.label?.barcode_width || null,
  barcode_height: props.label?.barcode_height || null,
  qr_code_position: props.label?.qr_code_position ?? null,
  barcode_position: props.label?.barcode_position ?? null,
  logo_position: props.label?.logo_position ?? null,
  is_active: props.label?.is_active ?? true,
  source_type: props.label?.template_data?.source_type || props.sourcePreview?.source_type || null,
  source_id: props.label?.template_data?.source_id || props.sourcePreview?.source_id || null,
  template_id: props.label?.template_data?.template_id || null,
})

// A code switched on without a size gets one that fits this label, and reads {code}.
watch(() => form.has_qr_code, (enabled) => {
  if (enabled && !form.qr_code_size) {
    form.qr_code_size = Math.max(6, Math.round(Math.min(labelHeight.value - 4, 14)))
  }
  if (enabled && !form.qr_code_content) {
    form.qr_code_content = '{code}'
  }
})
watch(() => form.has_barcode, (enabled) => {
  if (enabled && !form.barcode_width) {
    form.barcode_width = Math.max(10, Math.round(Math.min(labelWidth.value - 4, 40)))
    form.barcode_height = Math.max(4, Math.round(Math.min(labelHeight.value / 3, 10)))
  }
  if (enabled && !form.barcode_content) {
    form.barcode_content = '{code}'
  }
})

const labelWidth = computed(() => Number(form.width) || 50)
const labelHeight = computed(() => Number(form.height) || 25)

// Real size on a 96 dpi screen, fitted to the stage, or twice the real size.
const REAL_PX_PER_MM = 96 / 25.4
const zoom = ref('fit')
const zoomOptions = [
  { value: 'fit', label: 'Ajustar' },
  { value: 'real', label: 'Tamanho real' },
  { value: 'double', label: '2×' },
]
// "Ajustar" fits the label to the stage as it is laid out on this screen.
const stage = ref(null)
const stageWidth = ref(0)
let stageObserver = null
onMounted(() => {
  if (!stage.value) return
  stageWidth.value = stage.value.clientWidth - 32
  if (typeof ResizeObserver !== 'undefined') {
    stageObserver = new ResizeObserver(([entry]) => { stageWidth.value = entry.contentRect.width })
    stageObserver.observe(stage.value)
  }
})
onBeforeUnmount(() => stageObserver?.disconnect())
const stageScale = computed(() => ({
  real: REAL_PX_PER_MM,
  double: REAL_PX_PER_MM * 2,
}[zoom.value] ?? Math.max(1, Math.min(stageWidth.value / labelWidth.value, 320 / labelHeight.value, REAL_PX_PER_MM * 6))))
const zoomCaption = computed(() => !stageWidth.value ? 'A ajustar…' : `${Math.round((stageScale.value / REAL_PX_PER_MM) * 100)} % do tamanho real`)

// What fills the placeholders: the chosen record, or recognisable example values.
const previewValues = computed(() => ({
  ...labelExampleValues(),
  ...Object.fromEntries(Object.entries(props.sourcePreview || {}).filter(([, value]) => value !== null && value !== '')),
}))

// --- What would go wrong on paper -------------------------------------------
const textOverflows = ref(false)
const issues = computed(() => [
  ...(textOverflows.value ? ['O texto não cabe no espaço livre e será cortado. Reduza a letra ou aumente a etiqueta.'] : []),
  ...labelIssues(form, previewValues.value),
])
const positionFields = ['qr_code_position', 'barcode_position', 'logo_position']
const hasMovedParts = computed(() => positionFields.some((field) => form[field]))
const resetPositions = () => positionFields.forEach((field) => { form[field] = null })

const placeholderNames = {
  '{name}': 'Nome', '{code}': 'Código', '{type}': 'Tipo', '{customer}': 'Cliente', '{department}': 'Departamento', '{warehouse}': 'Armazém',
  '{lot}': 'Lote', '{serial_number}': 'N.º de série', '{expiry_date}': 'Validade', '{received_at}': 'Recepção', '{date}': 'Data de hoje',
  '{copy}': 'N.º da cópia', '{copies}': 'Total de cópias',
}
const templateScale = (template) => Math.min(170 / (Number(template.template_data?.width) || 50), 88 / (Number(template.template_data?.height) || 25), 4)

const availableSources = computed(() => {
  if (form.source_type === 'sample_entry' || form.source_type === 'sample') {
    return props.sourceOptions?.samples ?? []
  }

  if (form.source_type === 'equipment' || form.source_type === 'reagent') {
    return props.sourceOptions?.inventory ?? []
  }

  if (form.source_type === 'collection_product') {
    return props.sourceOptions?.collection_products ?? []
  }

  return []
})

const selectSourceType = (sourceType) => {
  form.source_type = sourceType
  form.source_id = null
}

// The server resolves the record; only the preview values are reloaded.
const loadSourcePreview = (sourceId) => {
  if (!sourceId || !form.source_type) {
    return
  }

  router.reload({
    data: { source_type: form.source_type, source_id: sourceId },
    only: ['sourcePreview'],
    preserveScroll: true,
    preserveState: true,
  })
}

const setSize = (size) => {
  form.width = size.width
  form.height = size.height
}

const insertPlaceholder = (placeholder) => {
  const content = String(form.content || '')
  form.content = content === '' || content.endsWith('\n') || content.endsWith(' ') ? `${content}${placeholder}` : `${content} ${placeholder}`
}

const applyTemplate = (template) => {
  selectedTemplate.value = template
  form.template_id = template.id

  if (template.template_data) {
    Object.keys(template.template_data).forEach((key) => {
      if (key in form) {
        form[key] = template.template_data[key]
      }
    })
  }
}

onMounted(() => {
  if (props.label || !props.selectedTemplateId) {
    return
  }

  const preselectedTemplate = templatesList.value.find((template) => template.id === props.selectedTemplateId)

  if (preselectedTemplate) {
    applyTemplate(preselectedTemplate)
  }
})

const submit = () => {
  if (props.label) {
    form.put(route('vap_labels.labels.update', props.label.id))
    return
  }

  form.post(route('vap_labels.labels.store'))
}
</script>
