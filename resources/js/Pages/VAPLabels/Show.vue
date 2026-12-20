<script setup>
import LabelPrintSettings from '@/Components/LabelPrintSettings.vue'
import BaseInput from '@/Components/base/BaseInput.vue'
import BaseSelect from '@/Components/base/BaseSelect.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import ConfirmDialog from '@/Components/confirm-dialog.vue'
import LabelPreview from '@/Components/labels/LabelPreview.vue'
import LabelSheetPreview from '@/Components/labels/LabelSheetPreview.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import { useElementWidth } from '@/Composables/useElementWidth'
import { useLabelPrinting } from '@/Composables/useLabelPrinting'
import { labelExampleValues, labelIssues } from '@/Support/label-codes.mjs'
import { counted, formatDate, timeFromNow } from '@/Utils/presentation.mjs'
import { Head, Link, router } from '@inertiajs/vue3'
import { Copy, Pencil, Power, Printer, Search, Trash2 } from '@lucide/vue'
import { trans } from 'laravel-vue-i18n'
import { computed, onBeforeUnmount, ref, watch } from 'vue'

const props = defineProps({
  label: { type: Object, required: true },
  previewData: { type: Object, default: () => ({}) },
  sourcePreview: { type: Object, default: null },
  templates: { type: Array, default: () => [] },
  printSettings: { type: Object, default: () => ({}) },
  printing: { type: Object, default: null },
  records: { type: Object, default: () => ({ kind: 'sample_entry', find: '', data: [] }) },
  /** Records chosen on another page, ready to print on this label. */
  picked: { type: Object, default: () => ({ kind: null, data: [] }) },
})

// --- The label as it prints -------------------------------------------------
const ownValues = computed(() => ({
  ...(props.sourcePreview ? {} : labelExampleValues()),
  ...Object.fromEntries(Object.entries(props.sourcePreview ?? {}).filter(([, value]) => value !== null && value !== '')),
  qr_content: props.previewData.sample_qr,
  barcode_content: props.previewData.sample_barcode,
}))
const stage = ref(null)
const stageWidth = useElementWidth(stage)
const scale = computed(() => Math.max(1, Math.min(Math.min(460, stageWidth.value) / (Number(props.label.width) || 50), 260 / (Number(props.label.height) || 25), 12)))
const textOverflows = ref(false)
const issues = computed(() => [
  ...(textOverflows.value ? ['O texto não cabe no espaço livre e será cortado. Reduza a letra ou aumente a etiqueta.'] : []),
  ...labelIssues(props.label, ownValues.value),
])
const codes = computed(() => [props.label.has_qr_code && 'QR', props.label.has_barcode && 'Código de barras', props.label.logo_path && 'Logótipo'].filter(Boolean).join(', ') || 'Só texto')
const lede = computed(() => {
  const kind = `${trans(`gestlab.general.labels.vap_labels.types.${props.label.type}`)}, ${Number(props.label.width)} × ${Number(props.label.height)} mm`
  return props.printing
    ? `${kind}. Impressa ${counted(props.printing.count, 'vez', 'vezes')}, a última ${timeFromNow(props.printing.last_at)} por ${props.printing.last_by}.`
    : `${kind}. Ainda não foi impressa.`
})

// --- What to print ----------------------------------------------------------
const modes = [{ value: 'own', label: 'Esta etiqueta' }, { value: 'records', label: 'Vários registos' }]
const mode = ref(props.picked.data.length ? 'records' : 'own')
const content = ref(props.previewData.sample_text || props.label.content)
const copies = ref(1)
const settings = ref({ ...props.printSettings, start_at: 1 })
const { print, processing, errors } = useLabelPrinting()

const kinds = [{ value: 'sample_entry', label: 'Amostras' }, { value: 'equipment', label: 'Equipamentos' }, { value: 'reagent', label: 'Reagentes' }]
const find = ref(props.records.find)
const chosen = ref(props.picked.data.map(record => ({ ...record, kind: props.picked.kind, copies: 1 })))
const isChosen = record => chosen.value.some(item => item.kind === props.records.kind && item.id === record.id)
const receivedToday = computed(() => props.records.data.filter(record => record.received_today && !isChosen(record)))

const toggle = record => {
  chosen.value = isChosen(record)
    ? chosen.value.filter(item => item.kind !== props.records.kind || item.id !== record.id)
    : [...chosen.value, { ...record, kind: props.records.kind, copies: 1 }]
}
const loadRecords = (kind = props.records.kind) => router.reload({ data: { records: kind, find: find.value || undefined }, only: ['records'], preserveUrl: true })
let findTimeout = null
watch(find, () => {
  window.clearTimeout(findTimeout)
  findTimeout = window.setTimeout(() => loadRecords(), 300)
})
onBeforeUnmount(() => window.clearTimeout(findTimeout))

// A label filled from its own record goes back to the text as written for the others.
const unfilled = computed(() => ({
  ...props.label,
  content: props.label.template_data?.content_template || props.label.content,
  qr_code_content: props.label.qr_code_content === props.sourcePreview?.qr_content ? null : props.label.qr_code_content,
  barcode_content: props.label.barcode_content === props.sourcePreview?.barcode_content ? null : props.label.barcode_content,
}))
const times = (count, make) => Array.from({ length: Math.max(0, Math.min(200, Math.trunc(Number(count)) || 0)) }, (_, index) => make({ copy: index + 1, copies: count }))
const entries = computed(() => mode.value === 'own'
  ? times(copies.value, copy => ({ label: { ...props.label, content: content.value }, values: { ...ownValues.value, ...copy } }))
  : chosen.value.flatMap(record => times(record.copies, copy => ({ label: unfilled.value, values: { ...record.values, ...copy } }))))

const send = () => print(mode.value === 'own'
  ? [{ label_id: props.label.id, copies: copies.value, content: content.value }]
  : chosen.value.map(record => ({ label_id: props.label.id, copies: record.copies, source_type: record.kind, source_id: record.id })),
settings.value).then(printed => printed && router.reload({ only: ['printing'], preserveUrl: true }))
const printError = computed(() => errors.value.request || errors.value.items || Object.entries(errors.value).find(([field]) => field.startsWith('items.'))?.[1])

// --- Changing the label -----------------------------------------------------
const templateId = ref('')
const asking = ref(null)
const questions = {
  template: { title: 'apply_template', description: 'confirm_apply_template', variant: 'question' },
  delete: { title: 'delete_label', description: 'confirm_delete_label_irreversible', variant: 'danger' },
}
const closeQuestion = () => { asking.value = null }
const confirmQuestion = () => asking.value === 'delete'
  ? router.delete(route('vap_labels.labels.destroy', props.label.id), { onFinish: closeQuestion })
  : router.post(route('vap_labels.apply-template', props.label.id), { template_id: templateId.value }, { onFinish: closeQuestion })
</script>

<template>
  <div class="pl-page space-y-6" data-template="dossier">
    <Head :title="label.name" />
    <PageHeader :trail="[{ title: 'Etiquetas', url: route('vap_labels.labels.index') }, { title: label.name }]" :title="label.name" :lede="lede">
      <template #badges>
        <StatusChip :tone="label.is_active ? 'ok' : 'neutral'">{{ label.is_active ? 'Activa' : 'Inactiva' }}</StatusChip>
      </template>
      <template #actions>
        <button type="button" class="ds-button ds-button-ghost" @click="asking = 'delete'"><Trash2 aria-hidden="true" /> Eliminar</button>
        <button type="button" class="ds-button ds-button-ghost" @click="router.post(route('vap_labels.toggle-status', label.id), {}, { preserveScroll: true })"><Power aria-hidden="true" /> {{ label.is_active ? 'Desactivar' : 'Activar' }}</button>
        <button type="button" class="ds-button ds-button-ghost" @click="router.post(route('vap_labels.duplicate', label.id))"><Copy aria-hidden="true" /> Duplicar</button>
        <Link :href="route('vap_labels.labels.edit', label.id)" class="ds-button ds-button-secondary"><Pencil aria-hidden="true" /> Editar</Link>
      </template>
    </PageHeader>

    <div class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_24rem]">
      <div class="min-w-0 space-y-6">
        <section class="pl-panel" aria-label="Etiqueta">
          <div ref="stage" class="label-stage min-h-72 p-4 sm:p-8">
            <LabelPreview v-if="stageWidth" :label="label" :values="ownValues" :scale="scale" :title="label.name" @overflow="textOverflows = $event" />
          </div>
          <ul v-if="issues.length" class="divide-y divide-[var(--pl-line)] border-t border-[var(--pl-line)] text-sm" aria-label="Problemas na impressão">
            <li v-for="issue in issues" :key="issue" class="pl-label-issue">{{ issue }}</li>
          </ul>
          <dl class="pl-facts-2 border-t border-[var(--pl-line)]">
            <div class="pl-fact"><dt>Tamanho</dt><dd class="pl-num">{{ Number(label.width) }} × {{ Number(label.height) }} mm</dd></div>
            <div class="pl-fact"><dt>Códigos</dt><dd>{{ codes }}</dd></div>
            <div class="pl-fact"><dt>Departamento</dt><dd>{{ label.department?.name ?? 'Todos' }}</dd></div>
            <div class="pl-fact"><dt>Criada por</dt><dd>{{ [label.user?.name, formatDate(label.created_at)].filter(Boolean).join(', ') }}</dd></div>
          </dl>
        </section>

        <section class="pl-panel" aria-labelledby="print-what">
          <header class="pl-panel-head flex-wrap gap-3">
            <h2 id="print-what">O que imprimir</h2>
            <div class="pl-segmented" role="radiogroup" aria-label="O que imprimir">
              <button v-for="option in modes" :key="option.value" type="button" role="radio" :aria-checked="mode === option.value" @click="mode = option.value">{{ option.label }}</button>
            </div>
          </header>

          <div v-if="mode === 'own'" class="grid gap-4 p-4 sm:grid-cols-[minmax(0,1fr)_8rem]">
            <BaseTextarea v-model="content" :label="$t('gestlab.general.labels.vap_labels.content')" :rows="4" hint="Muda só esta impressão. Use {copy} e {copies} para numerar: Frasco 1 de 3." />
            <BaseInput v-model="copies" type="number" min="1" max="200" label="Cópias" />
          </div>

          <template v-else>
            <div class="flex flex-wrap items-center gap-3 border-b border-[var(--pl-line)] p-4">
              <div class="pl-segmented" role="radiogroup" aria-label="Tipo de registo">
                <button v-for="kind in kinds" :key="kind.value" type="button" role="radio" :aria-checked="records.kind === kind.value" @click="loadRecords(kind.value)">{{ kind.label }}</button>
              </div>
              <label class="relative min-w-48 flex-1">
                <Search class="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-[var(--pl-muted)]" aria-hidden="true" />
                <BaseInput v-model="find" type="search" class="ds-field pl-10" placeholder="Código ou nome" aria-label="Pesquisar registos" />
              </label>
              <button v-if="receivedToday.length" type="button" class="ds-button ds-button-secondary" @click="receivedToday.forEach(toggle)">Juntar {{ counted(receivedToday.length, 'recebida', 'recebidas') }} hoje</button>
            </div>
            <ul v-if="records.data.length" class="max-h-96 divide-y divide-[var(--pl-line)] overflow-y-auto">
              <li v-for="record in records.data" :key="record.id">
                <label class="flex min-h-12 cursor-pointer items-center gap-3 px-4 py-2 text-sm hover:bg-[var(--pl-layer)]">
                  <CheckboxInput type="checkbox" class="ds-checkbox" :model-value="isChosen(record)" @update:model-value="toggle(record)" />
                  <span class="min-w-0 flex-1 break-words">{{ record.label }}</span>
                  <span v-if="record.received_today" class="text-xs text-[var(--pl-muted)]">Hoje</span>
                </label>
              </li>
            </ul>
            <p v-else class="p-4 text-sm text-[var(--pl-muted)]">{{ records.find ? 'Nenhum registo corresponde à pesquisa.' : 'Ainda não há registos deste tipo.' }}</p>
            <div v-if="chosen.length" class="border-t border-[var(--pl-line-strong)]">
              <div class="flex items-center justify-between gap-3 bg-[var(--pl-layer)] px-4 py-2 text-sm">
                <strong>{{ counted(chosen.length, 'registo escolhido', 'registos escolhidos') }}</strong>
                <button type="button" class="ds-button ds-button-ghost" @click="chosen = []">Limpar</button>
              </div>
              <ul class="divide-y divide-[var(--pl-line)]">
                <li v-for="record in chosen" :key="`${record.kind}-${record.id}`" class="flex min-h-14 items-center gap-3 px-4 text-sm">
                  <span class="min-w-0 flex-1 break-words">{{ record.label }}</span>
                  <BaseInput v-model="record.copies" type="number" min="1" max="200" data-bare class="ds-field w-20" :aria-label="`Cópias de ${record.label}`" />
                  <button type="button" class="ds-table-action ds-table-action-danger" :aria-label="`Retirar ${record.label}`" @click="chosen = chosen.filter(item => item !== record)"><Trash2 class="size-4" aria-hidden="true" /></button>
                </li>
              </ul>
            </div>
          </template>
        </section>
      </div>

      <aside class="space-y-6 xl:sticky xl:top-6 xl:self-start">
        <section class="pl-panel" aria-labelledby="print-sheet">
          <header class="pl-panel-head"><h2 id="print-sheet">Folha</h2></header>
          <div class="space-y-5 p-4">
            <LabelSheetPreview :entries="entries" :settings="settings" @start="settings.start_at = $event" />
            <LabelPrintSettings v-model="settings" :errors="errors" />
            <p v-if="printError" role="alert" class="ds-alert ds-alert-danger">{{ printError }}</p>
            <button type="button" class="ds-button ds-button-primary w-full" :disabled="processing || !entries.length" @click="send">
              <Printer aria-hidden="true" /> {{ processing ? 'A preparar…' : entries.length ? `Imprimir ${counted(entries.length, 'etiqueta')}` : 'Escolha o que imprimir' }}
            </button>
          </div>
        </section>

        <section v-if="templates.length" class="pl-panel p-4">
          <div class="flex items-end gap-2">
            <BaseSelect v-model="templateId" class="min-w-0 flex-1" label="Mudar para outro modelo">
              <option value="">Escolher modelo</option>
              <option v-for="template in templates" :key="template.id" :value="template.id">{{ template.name }}</option>
            </BaseSelect>
            <button type="button" class="ds-button ds-button-secondary" :disabled="!templateId" @click="asking = 'template'">Aplicar</button>
          </div>
        </section>
      </aside>
    </div>

    <confirm-dialog
      v-if="asking"
      :title="$t(`gestlab.general.labels.vap_labels.${questions[asking].title}`)"
      :description="$t(`gestlab.general.labels.vap_labels.${questions[asking].description}`)"
      :cancel="$t('gestlab.general.buttons.cancel')"
      :confirm="asking === 'delete' ? $t('gestlab.general.labels.vap_labels.buttons.delete_label') : $t('gestlab.general.buttons.confirm')"
      :variant="questions[asking].variant"
      @confirmed="confirmQuestion"
      @canceled="closeQuestion"
    />
  </div>
</template>
