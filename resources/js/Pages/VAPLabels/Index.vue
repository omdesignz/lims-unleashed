<template>
  <div class="pl-page space-y-6">
    <PageHeader title="Etiquetas" lede="Escolha as etiquetas, junte-as numa folha e imprima tudo de uma vez.">
      <template #actions>
        <Link :href="route('vap_labels.label-templates.index')" class="ds-button ds-button-secondary">
          <DocumentDuplicateIcon class="h-4 w-4" aria-hidden="true" />
          {{ $t('gestlab.general.labels.vap_labels.templates.title') }}
        </Link>
        <Link :href="route('vap_labels.labels.create')" class="ds-button ds-button-primary">
          <PlusIcon class="h-4 w-4" aria-hidden="true" />
          {{ $t('gestlab.general.labels.vap_labels.create_label') }}
        </Link>
      </template>
    </PageHeader>

    <div v-if="picking" class="pl-banner flex flex-wrap items-center justify-between gap-3" role="status">
      <p class="text-sm">Escolha a etiqueta para {{ counted(picking.pick.length, pickingNames[picking.records][0], pickingNames[picking.records][1]) }}. A seguir confirma as cópias e o papel.</p>
      <Link :href="route('vap_labels.labels.index')" class="ds-link">Cancelar</Link>
    </div>

    <section class="pl-panel">
      <StateCells v-model="filters.type" :items="typeOptions" label="Tipo de etiqueta" class="border-0 border-b" />
      <form class="pl-filter border-x-0 border-t-0" role="search" @submit.prevent="applyFilters.flush()">
        <label for="label-search" class="pl-filter-prompt"><MagnifyingGlassIcon aria-hidden="true" /><span class="sr-only">Pesquisar etiquetas</span></label>
        <BaseInput id="label-search" v-model="filters.search" type="search" data-bare class="pl-filter-input" placeholder="nome ou texto da etiqueta" />
        <BaseSelect v-model="filters.status" class="w-44" aria-label="Estado">
          <option v-for="option in statusOptions" :key="option.value" :value="option.value">{{ option.label }}</option>
        </BaseSelect>
      </form>

      <ul v-if="labelRows.length" class="grid sm:grid-cols-2 xl:grid-cols-3" :aria-label="resultSummary">
        <li v-for="label in labelRows" :key="label.id" class="relative flex flex-col border-b border-r border-[var(--pl-line)]" :class="{ 'label-chosen': isChosen(label) }">
          <label v-if="label.is_active && !picking" class="label-pick">
            <CheckboxInput type="checkbox" class="ds-checkbox" :model-value="isChosen(label)" :aria-label="`Escolher ${label.name}`" @update:model-value="toggleChoice(label)" />
          </label>
          <Link :href="openUrl(label)" class="label-stage h-44 p-4">
            <LabelPreview :label="label" :values="exampleValues" :scale="thumbnailScale(label)" :title="label.name" />
          </Link>
          <div class="flex flex-1 flex-col gap-3 border-t border-[var(--pl-line)] p-4">
            <div class="flex items-start justify-between gap-3">
              <div class="min-w-0">
                <Link :href="openUrl(label)" class="block truncate text-sm font-bold text-[var(--pl-fg)] hover:text-[var(--pl-accent-text)]">{{ label.name }}</Link>
                <p class="mt-1 text-xs text-[var(--pl-muted)]">
                  {{ $t(`gestlab.general.labels.vap_labels.types.${label.type}`) }} · {{ Number(label.width) }} × {{ Number(label.height) }} mm
                  <template v-if="label.has_qr_code"> · QR</template>
                  <template v-if="label.has_barcode"> · Código de barras</template>
                </p>
                <p class="mt-1 text-xs text-[var(--pl-muted)]">{{ printedLine(label) }}</p>
              </div>
              <StatusChip :tone="label.is_active ? 'ok' : 'neutral'">{{ label.is_active ? $t('gestlab.general.labels.vap_labels.active') : $t('gestlab.general.labels.vap_labels.inactive') }}</StatusChip>
            </div>
            <div class="mt-auto flex flex-wrap items-center gap-1">
              <Link v-if="label.is_active && picking" :href="openUrl(label)" class="ds-button ds-button-primary mr-auto">Usar esta etiqueta</Link>
              <button v-else-if="label.is_active" type="button" class="ds-button ds-button-secondary mr-auto" @click="openPrinting([label])"><PrinterIcon aria-hidden="true" /> Imprimir</button>
              <Link :href="route('vap_labels.labels.edit', label.id)" class="ds-table-action" :title="$t('gestlab.general.labels.vap_labels.buttons.edit')">
                <PencilIcon class="h-4 w-4" aria-hidden="true" /><span class="sr-only">{{ $t('gestlab.general.labels.vap_labels.buttons.edit') }}</span>
              </Link>
              <button type="button" class="ds-table-action" title="Duplicar" @click="duplicateLabel(label)">
                <CopyIcon class="h-4 w-4" aria-hidden="true" /><span class="sr-only">Duplicar</span>
              </button>
              <button type="button" class="ds-table-action" :title="label.is_active ? 'Desactivar' : 'Activar'" @click="toggleStatus(label)">
                <PowerIcon class="h-4 w-4" aria-hidden="true" /><span class="sr-only">{{ label.is_active ? 'Desactivar' : 'Activar' }}</span>
              </button>
              <button type="button" class="ds-table-action ds-table-action-danger" :title="$t('gestlab.general.labels.vap_labels.delete_label')" @click="confirmDelete(label)">
                <TrashIcon class="h-4 w-4" aria-hidden="true" /><span class="sr-only">{{ $t('gestlab.general.labels.vap_labels.delete_label') }}</span>
              </button>
            </div>
          </div>
        </li>
      </ul>

      <div v-else class="px-5 py-12 text-center">
        <p class="text-sm font-bold text-[var(--pl-fg)]">{{ hasActiveFilters ? 'Nenhuma etiqueta corresponde aos filtros.' : 'Ainda não há etiquetas.' }}</p>
        <p class="mx-auto mt-2 max-w-md text-sm text-[var(--pl-muted)]">
          {{ hasActiveFilters ? 'Altere a pesquisa ou os filtros.' : 'Comece por um modelo aprovado ou crie uma etiqueta à medida do seu rolo de impressão.' }}
        </p>
        <button v-if="hasActiveFilters" type="button" class="ds-button ds-button-secondary mt-4" @click="clearFilters">Limpar filtros</button>
      </div>

      <footer v-if="paginationLinks.length > 3" class="border-t border-[var(--pl-line)] px-4 py-3">
        <Pagination :links="paginationLinks" />
      </footer>
    </section>

    <div v-if="chosen.length && !printing" class="pl-selection" role="status">
      <span>{{ counted(chosen.length, 'etiqueta escolhida', 'etiquetas escolhidas') }}</span>
      <button type="button" @click="openPrinting(chosen)"><PrinterIcon class="size-4" aria-hidden="true" /> Juntar numa folha</button>
      <button type="button" @click="chosen = []">Limpar</button>
    </div>

    <SlideOver v-if="printing" title="Imprimir etiquetas" :description="`${counted(queue.length, 'modelo de etiqueta', 'etiquetas diferentes')}, na ordem da lista`" :disabled="processing" @closed="printing = false">
      <template #content>
        <div class="grid items-start gap-8 p-6 lg:grid-cols-2">
          <div class="space-y-5">
            <LabelSheetPreview :entries="entries" :settings="settings" @start="settings.start_at = $event" />
            <ul class="divide-y divide-[var(--pl-line)] border border-[var(--pl-line)]">
              <li v-for="item in queue" :key="item.label.id" class="flex min-h-14 items-center gap-3 px-3 text-sm">
                <span class="min-w-0 flex-1 break-words">{{ item.label.name }} <span class="pl-num text-xs text-[var(--pl-muted)]">{{ Number(item.label.width) }} × {{ Number(item.label.height) }}</span></span>
                <BaseInput v-model="item.copies" type="number" min="1" max="200" data-bare class="ds-field w-20" :aria-label="`Cópias de ${item.label.name}`" />
                <button v-if="queue.length > 1" type="button" class="ds-table-action" :aria-label="`Retirar ${item.label.name}`" @click="queue = queue.filter(other => other !== item)"><XIcon class="size-4" aria-hidden="true" /></button>
              </li>
            </ul>
          </div>
          <LabelPrintSettings v-model="settings" :errors="errors" />
        </div>
        <p v-if="printError" role="alert" class="ds-alert ds-alert-danger mx-6 mb-6">{{ printError }}</p>
      </template>
      <template #action_buttons>
        <button type="button" class="ds-button ds-button-primary" :disabled="processing || !entries.length" @click="send"><PrinterIcon aria-hidden="true" /> {{ processing ? 'A preparar…' : `Imprimir ${counted(entries.length, 'etiqueta')}` }}</button>
      </template>
    </SlideOver>

    <confirm-dialog
      v-if="showDeleteConfirmation"
      :title="$t('gestlab.general.labels.vap_labels.delete_label')"
      :description="$t('gestlab.general.labels.vap_labels.confirm_delete_label_irreversible')"
      :cancel="$t('gestlab.general.buttons.cancel')"
      :confirm="$t('gestlab.general.labels.vap_labels.buttons.delete_label')"
      variant="danger"
      @confirmed="deleteLabel"
      @canceled="resetDeleteConfirmation"
    />
  </div>
</template>

<script setup>
import { computed, ref, watch } from 'vue'
import { Link, router } from '@inertiajs/vue3'
import { trans } from 'laravel-vue-i18n'
import debounce from 'lodash-es/debounce.js'
import {
  Copy as CopyIcon,
  Files as DocumentDuplicateIcon,
  Search as MagnifyingGlassIcon,
  Pencil as PencilIcon,
  Plus as PlusIcon,
  Power as PowerIcon,
  Printer as PrinterIcon,
  Trash2 as TrashIcon,
  X as XIcon,
} from '@lucide/vue'
import BaseInput from '@/Components/base/BaseInput.vue'
import BaseSelect from '@/Components/base/BaseSelect.vue'
import ConfirmDialog from '@/Components/confirm-dialog.vue'
import LabelPrintSettings from '@/Components/LabelPrintSettings.vue'
import LabelPreview from '@/Components/labels/LabelPreview.vue'
import LabelSheetPreview from '@/Components/labels/LabelSheetPreview.vue'
import SlideOver from '@/Components/slide-over.vue'
import { useLabelPrinting } from '@/Composables/useLabelPrinting'
import { counted, timeFromNow } from '@/Utils/presentation.mjs'
import { labelExampleValues } from '@/Support/label-codes.mjs'
import Pagination from '@/Components/pagination.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import StateCells from '@/Components/plano/StateCells.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'

const props = defineProps({
  labels: { type: Object, default: () => ({}) },
  filters: { type: Object, default: () => ({}) },
  stats: { type: Object, default: () => ({}) },
  labs: { type: Array, default: () => [] },
  departments: { type: Array, default: () => [] },
  printSettings: { type: Object, default: () => ({}) },
  /** { records, pick }: records chosen on another page that still need a label. */
  picking: { type: Object, default: null },
})

const pickingNames = {
  sample_entry: ['amostra', 'amostras'],
  collection_product: ['produto colhido', 'produtos colhidos'],
  equipment: ['equipamento', 'equipamentos'],
  reagent: ['material', 'materiais'],
}
const pickingQuery = computed(() => props.picking ? { records: props.picking.records, pick: props.picking.pick.join(',') } : {})
const openUrl = (label) => route('vap_labels.labels.show', { label: label.id, ...pickingQuery.value })

const filters = ref({
  search: props.filters?.search ?? '',
  type: props.filters?.type ?? '',
  status: props.filters?.status ?? '',
})

const showDeleteConfirmation = ref(false)
const labelPendingDelete = ref(null)

const labelRows = computed(() => Array.isArray(props.labels?.data) ? props.labels.data : [])
const paginationLinks = computed(() => Array.isArray(props.labels?.links) ? props.labels.links : [])
const totalRecords = computed(() => Number(props.labels?.total ?? labelRows.value.length))
const hasActiveFilters = computed(() => Object.values(filters.value).some((value) => String(value ?? '').trim() !== ''))
const resultSummary = computed(() => trans('gestlab.general.labels.vap_labels.index.result_summary', { count: totalRecords.value }))

const typeCounts = computed(() => Object.fromEntries((props.stats?.by_type ?? []).map((row) => [row.type, Number(row.count)])))
const typeOptions = computed(() => [
  { key: '', label: 'Todas', value: Number(props.stats?.total ?? 0) },
  ...['sample', 'equipment', 'material', 'custom'].map((type) => ({
    key: type,
    label: trans(`gestlab.general.labels.vap_labels.types.${type}`),
    value: typeCounts.value[type] ?? 0,
  })),
])
const statusOptions = [
  { value: '', label: 'Activas e inactivas' },
  { value: 'active', label: 'Activas' },
  { value: 'inactive', label: 'Inactivas' },
]

// Each card shows the label itself, fitted to the card, with example values.
const exampleValues = labelExampleValues()

const thumbnailScale = (label) => Math.max(0.5, Math.min(240 / (Number(label.width) || 50), 130 / (Number(label.height) || 25), 4))

const printedLine = (label) => {
  const printed = label.template_data?.printing

  return printed ? `Impressa ${counted(printed.count, 'vez', 'vezes')}, a última ${timeFromNow(printed.last_at)}` : 'Nunca impressa'
}

// --- Printing: the chosen labels, whatever their sizes, share the same sheets. ---
const chosen = ref([])
const isChosen = (label) => chosen.value.some((item) => item.id === label.id)
const toggleChoice = (label) => {
  chosen.value = isChosen(label) ? chosen.value.filter((item) => item.id !== label.id) : [...chosen.value, label]
}
const printing = ref(false)
const queue = ref([])
const settings = ref({})
const { print, processing, errors } = useLabelPrinting()
const printError = computed(() => errors.value.request || errors.value.items || Object.entries(errors.value).find(([field]) => field.startsWith('items.'))?.[1])

const openPrinting = (labels) => {
  errors.value = {}
  queue.value = labels.map((label) => ({ label, copies: 1 }))
  // One label keeps the paper it was last printed on; a mix starts on a sheet.
  settings.value = { ...props.printSettings, ...(labels.length === 1 ? labels[0].template_data?.print_settings : {}), start_at: 1 }
  printing.value = true
}
const entries = computed(() => queue.value.flatMap(({ label, copies }) => Array.from(
  { length: Math.max(0, Math.min(200, Math.trunc(Number(copies)) || 0)) },
  (_, index) => ({ label, values: { ...exampleValues, copy: index + 1, copies } }),
)))
const send = async () => {
  if (await print(queue.value.map(({ label, copies }) => ({ label_id: label.id, copies })), settings.value)) {
    printing.value = false
    chosen.value = []
    router.reload({ only: ['labels'], preserveScroll: true })
  }
}

const confirmDelete = (label) => {
  labelPendingDelete.value = label
  showDeleteConfirmation.value = true
}

const resetDeleteConfirmation = () => {
  showDeleteConfirmation.value = false
  labelPendingDelete.value = null
}

const deleteLabel = () => {
  if (!labelPendingDelete.value?.id) {
    resetDeleteConfirmation()
    return
  }

  router.delete(route('vap_labels.labels.destroy', labelPendingDelete.value.id), {
    preserveScroll: true,
    onFinish: resetDeleteConfirmation,
  })
}

const duplicateLabel = (label) => {
  router.post(route('vap_labels.duplicate', label.id), {}, { preserveScroll: true })
}

const toggleStatus = (label) => {
  router.post(route('vap_labels.toggle-status', label.id), {}, { preserveScroll: true })
}

const applyFilters = debounce(() => {
  router.get(route('vap_labels.labels.index'), { ...filters.value, ...pickingQuery.value }, { preserveState: true, preserveScroll: true, replace: true })
}, 300)

const clearFilters = () => {
  filters.value = { search: '', type: '', status: '' }
}

watch(filters, applyFilters, { deep: true })
</script>
