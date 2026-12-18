<script setup>
import { computed, onScopeDispose, reactive, ref } from 'vue'
import { Head, Link, router, useHttp, usePage } from '@inertiajs/vue3'
import { DialogTitle } from '@headlessui/vue'
import { ArrowUpFromLine, ChartColumn, Download, Files, List, Plus, Search, SquarePen, Trash2 } from '@lucide/vue'
import debounce from 'lodash-es/debounce.js'
import { trans } from 'laravel-vue-i18n'
import { usePermission } from '@/Composables/usePermissions'
import { useRecordArchive } from '@/Composables/useRecordArchive'
import { useFileDownload } from '@/Composables/useFileDownload'
import { acceptanceRate, categories, getCategoryLabel } from '@/Components/proposal-template/catalogue'
import { formatDate } from '@/Utils/presentation.mjs'
import BaseInput from '@/Components/base/BaseInput.vue'
import BaseSelect from '@/Components/base/BaseSelect.vue'
import ConfirmDialog from '@/Components/confirm-dialog.vue'
import DataTable from '@/Components/tables/DataTable.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import Modal from '@/Components/modal.vue'
import ModuleHero from '@/Components/base/ModuleHero.vue'
import Pagination from '@/Components/pagination.vue'
import toast from '@/Stores/toast'

const props = defineProps({
  templates: { type: Object, required: true },
  totals: { type: Object, required: true },
  filters: { type: Object, required: true },
  categories: { type: Array, required: true },
  presets: { type: Array, required: true },
})

const text = (key, params) => trans('gestlab.general.labels.vap_proposal_templates.' + key, params)
const page = usePage()
const { hasPermission } = usePermission()
const lab = computed(() => page.props.laboratory?.active_lab)
const report = computed(() => !!Number(props.filters.report))
const defaults = { search: '', status: 'all', category: 'all', sort: 'created_at' }
const filters = reactive({ ...defaults, ...props.filters })
const filtered = computed(() => filters.search || filters.status !== 'all' || filters.category !== 'all' || filters.sort !== 'created_at')
const showFilters = ref(filters.status !== 'all' || filters.category !== 'all' || filters.sort !== 'created_at')
const categoryOptions = computed(() => [
  { value: 'all', label: text('filters.all_categories') },
  ...Array.from(new Set([...categories, ...props.categories])).map(value => ({ value, label: getCategoryLabel(value) })),
])
const results = computed(() => trans('gestlab.general.labels.vap_proposal_templates.list.summary', {
  from: props.templates.from || 0, to: props.templates.to || 0, total: props.templates.total,
}))
const search = debounce(() => applyFilters(), 250)
function applyFilters(showReport = report.value) {
  search.cancel()
  const query = Object.fromEntries(Object.entries(filters).filter(([key, value]) => key in defaults && value && value !== defaults[key]))
  if (showReport) query.report = 1
  router.get(route('vap-proposals.templates.index'), query, {
    preserveState: true, preserveScroll: true, replace: showReport === report.value,
  })
}

const selected = ref(null)
const archive = useRecordArchive({
  destroyUrl: ([id]) => route('vap-proposals.templates.destroy', id),
  onSuccess: () => { selected.value = null },
})
const showImport = ref(false)
const importer = useHttp({ template_file: null })
const importError = ref('')
const exporter = useFileDownload()
const exportFormat = ref('xlsx')
onScopeDispose(() => {
  search.cancel()
  importer.cancel()
})

function selectFile(files) {
  if (importer.processing || !files?.length) return
  importer.clearErrors()
  importError.value = files.length > 1 ? text('import.single_file') : ''
  importer.template_file = files.length === 1 ? files[0] : null
}

async function processImport() {
  if (!importer.template_file || importer.processing) return
  importError.value = ''
  const result = await importer.post(route('vap-proposals.templates.import')).catch(() => null)
  if (!result?.success) {
    importError.value = Object.values(importer.errors).flat().join(' ') || text('notifications.import_error')
    return
  }
  showImport.value = false
  toast.success(text('import.result', result.counts))
  router.reload()
}
</script>

<template>
  <div class="pl-page" data-template="queue">
    <Head :title="text('title')" />
    <ModuleHero :eyebrow="text('surface.library')" :title="text('title')">
      <template #actions>
        <button v-if="lab" type="button" class="ds-button ds-button-secondary" @click="applyFilters(!report)">
          <component :is="report ? List : ChartColumn" class="size-4" aria-hidden="true" />
          {{ report ? text('list.title') : text('quick_actions.report') }}
        </button>
        <Link v-if="hasPermission('add_proposal_templates')" :href="route('vap-proposals.templates.create')" class="ds-button ds-button-primary">
          <Plus class="size-4" aria-hidden="true" />{{ text('create_new') }}
        </Link>
      </template>
    </ModuleHero>

    <section class="ds-command-surface mb-4 grid gap-3 p-4" :aria-label="text('surface.search')">
      <form class="grid items-end gap-3 md:grid-cols-2 xl:grid-cols-5" role="search" @submit.prevent="applyFilters()">
        <div class="min-w-0 md:col-span-2">
          <BaseInput v-model="filters.search" type="search" maxlength="255" :label="text('surface.search')"
            :placeholder="text('search_placeholder')" @update:model-value="search()">
            <template #leading><Search class="size-4" aria-hidden="true" /></template>
          </BaseInput>
        </div>
        <div id="template-filters" class="gap-3 md:contents" :class="showFilters ? 'grid' : 'hidden'">
          <BaseSelect v-model="filters.status" :label="text('show.status')"
            :options="['all', 'active', 'inactive'].map(value => ({ value, label: text('filters.' + value) }))" @change="applyFilters()" />
          <BaseSelect v-model="filters.category" :label="text('show.category')" :options="categoryOptions" @change="applyFilters()" />
          <BaseSelect v-model="filters.sort" :label="text('sort_by')" @change="applyFilters()">
            <option value="created_at">{{ text('sort.newest') }}</option>
            <option value="name">{{ text('sort.name') }}</option>
            <option value="proposals_count">{{ text('sort.most_used') }}</option>
          </BaseSelect>
        </div>
      </form>
      <div class="flex flex-wrap items-center justify-between gap-2 text-sm">
        <span role="status">
          {{ totals.total === 1 ? text('list.single') : results }}
          <span v-if="!report && totals.total > 1" class="text-[var(--pl-muted)]"> · {{ text('stats.active') }} {{ totals.active }} · {{ text('stats.inactive') }} {{ totals.total - totals.active }}</span>
        </span>
        <button type="button" class="ds-button ds-button-secondary md:hidden" aria-controls="template-filters"
          :aria-expanded="showFilters" @click="showFilters = !showFilters">{{ text('filters.toggle') }}</button>
        <button v-if="filtered" class="ds-button ds-button-ghost" type="button" @click="Object.assign(filters, defaults); applyFilters()">{{ text('reset_filters') }}</button>
      </div>
    </section>

    <section v-if="report && lab" class="mb-4" aria-live="polite">
      <h2 class="pl-d3">{{ text('quick_actions.report') }} · {{ lab.name }}</h2>
      <p class="ds-copy mb-3">{{ text('report.scope') }}</p>
      <dl class="pl-cells">
        <div v-for="(value, key) in { active: totals.active, inactive: totals.total - totals.active, used: totals.proposals, accepted: totals.accepted }"
          :key="key" class="pl-cell">
          <dt class="pl-k pl-muted">{{ text('stats.' + key) }}</dt>
          <dd class="pl-cell-value">{{ value }}</dd>
        </div>
        <div class="pl-cell">
          <dt class="pl-k pl-muted">{{ text('acceptance_rate') }}</dt>
          <dd class="pl-cell-value">{{ acceptanceRate(totals.accepted, totals.proposals) }}</dd>
        </div>
      </dl>
    </section>

    <div class="ds-table-shell">
      <DataTable v-if="templates.data.length" :key="report" :aria-label="text(report ? 'quick_actions.report' : 'list.title')">
        <thead>
          <tr>
            <th scope="col">{{ text('sort.name') }}</th>
            <th scope="col">{{ text('show.status') }}</th>
            <th v-if="lab" scope="col">{{ text('used') }}</th>
            <th v-if="report && lab" scope="col">{{ text('stats.accepted') }}</th>
            <th v-if="lab" scope="col">{{ text('acceptance_rate') }}</th>
            <th v-if="!report" scope="col">{{ text('last_updated') }}</th>
            <th scope="col"><span class="sr-only">{{ text('quick_actions.title') }}</span></th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="template in templates.data" :key="template.id">
            <td>
              <Link :href="route('vap-proposals.templates.show', template.id)" class="wrap-anywhere font-semibold text-[var(--pl-accent-text)] hover:underline">{{ template.name }}</Link>
              <p class="ds-copy wrap-anywhere">{{ getCategoryLabel(template.category) }}</p>
              <p v-if="!report && template.description" class="mt-1 max-w-sm wrap-anywhere text-sm">{{ template.description }}</p>
            </td>
            <td><StatusChip :tone="template.is_active ? 'ok' : 'neutral'">{{ text(template.is_active ? 'active' : 'inactive') }}</StatusChip></td>
            <td v-if="lab" class="pl-num">
              <Link v-if="template.proposals_count && hasPermission('view_proposals')" :href="route('vap-proposals.index', { template_id: template.id })"
                :aria-label="`${template.proposals_count} ${text('show.proposals_using')} · ${template.name}`" class="inline-flex min-h-10 min-w-10 items-center underline">{{ template.proposals_count }}</Link>
              <span v-else>{{ template.proposals_count }}</span>
            </td>
            <td v-if="report && lab" class="pl-num">{{ template.accepted_proposals_count }}</td>
            <td v-if="lab" class="pl-num">{{ acceptanceRate(template.accepted_proposals_count, template.proposals_count) }}</td>
            <td v-if="!report" class="tabular-nums">{{ formatDate(template.updated_at) }}</td>
            <td>
              <div class="flex flex-wrap items-center justify-end gap-1">
                <Link v-if="lab && template.is_active && hasPermission('add_proposals')" :href="route('vap-proposals.create', { template_id: template.id })" class="ds-button ds-button-ghost">
                  {{ text('use_template') }}<span class="sr-only"> · {{ template.name }}</span>
                </Link>
                <Link v-if="hasPermission('edit_proposal_templates')" :href="route('vap-proposals.templates.edit', template.id)"
                  class="ds-table-action" :aria-label="text('edit_label') + ' ' + template.name"><SquarePen class="size-4" aria-hidden="true" /></Link>
                <button v-if="!template.proposals_count && hasPermission('delete_proposal_templates')" type="button" :aria-label="text('delete') + ' ' + template.name"
                  class="ds-table-action ds-table-action-danger" @click="archive.failed.value = false; selected = template"><Trash2 class="size-4" aria-hidden="true" /></button>
              </div>
            </td>
          </tr>
        </tbody>
      </DataTable>
      <p v-else class="ds-empty-state m-4 p-6">{{ text('empty_state.title') }}</p>
      <Pagination v-if="templates.total" :links="templates.links" :from="templates.from" :to="templates.to" :total="templates.total"
        :current_page="templates.current_page" :last_page="templates.last_page" />
    </div>

    <section v-if="hasPermission('add_proposal_templates') && presets.length && !report" class="mt-8">
      <h2 class="pl-d3">{{ text('surface.presets') }}</h2>
      <div class="mt-3 grid gap-3 lg:grid-cols-3">
        <Link v-for="preset in presets" :key="preset.slug" :href="route('vap-proposals.templates.create', { preset: preset.slug })"
          class="ds-panel group grid content-start gap-2 p-4">
          <Files class="size-5 text-[var(--pl-accent-text)]" aria-hidden="true" />
          <strong class="group-hover:underline">{{ preset.name }}</strong>
          <p class="ds-copy">{{ preset.description }}</p>
        </Link>
      </div>
    </section>

    <div v-if="hasPermission('import_proposal_templates') || hasPermission('export_proposal_templates')" class="mt-6 flex flex-wrap items-end gap-3">
      <button v-if="hasPermission('import_proposal_templates')" type="button" class="ds-button ds-button-secondary"
        @click="importer.defaults({ template_file: null }).reset(); importError = ''; showImport = true">
        <ArrowUpFromLine class="size-4" aria-hidden="true" />{{ text('quick_actions.import') }}
      </button>
      <template v-if="hasPermission('export_proposal_templates')">
        <BaseSelect v-model="exportFormat" :label="text('surface.export_format')" :disabled="exporter.processing.value">
          <option value="xlsx">Excel (.xlsx)</option><option value="csv">CSV</option><option value="json">JSON</option>
        </BaseSelect>
        <button type="button" class="ds-button ds-button-secondary" :disabled="exporter.processing.value"
          @click="exporter.download(route('vap-proposals.templates.export', { format: exportFormat }))">
          <Download class="size-4" aria-hidden="true" />{{ text('quick_actions.export') }}
        </button>
        <p v-if="exporter.error.value" role="alert" class="ds-field-error">{{ exporter.error.value }}</p>
      </template>
    </div>

    <confirm-dialog v-if="selected" :title="text('delete_modal.title')" :description="text('delete_modal.message', { name: selected.name })"
      :confirm="text('delete')" :disabled="archive.processing.value" keep-open-on-confirm variant="warning"
      @confirmed="archive.submit('delete', [selected.id])" @canceled="selected = null">
      <p v-if="archive.processing.value" role="status">{{ text('deleting') }}</p>
      <p v-else-if="archive.failed.value" role="alert" class="ds-field-error">{{ archive.message.value }}</p>
    </confirm-dialog>

    <Modal :show="showImport" :closeable="!importer.processing" max-width="lg" @close="showImport = false">
      <form class="grid gap-4 p-6" @submit.prevent="processImport">
        <DialogTitle class="pl-d3">{{ text('import.title') }}</DialogTitle>
        <p class="ds-copy">{{ text('import.instructions') }}</p>
        <label class="flex cursor-pointer flex-col items-center gap-2 border border-dashed border-[var(--pl-line)] p-6 text-center focus-within:outline-2"
          @dragover.prevent @drop.prevent="selectFile($event.dataTransfer.files)">
          <FileInput accept=".json,.txt,.xlsx,.csv" :disabled="importer.processing" class="sr-only" :aria-label="text('import.select_file')"
            @change="selectFile($event.target.files); $event.target.value = ''" />
          <ArrowUpFromLine class="size-6" aria-hidden="true" />
          <span class="text-sm font-semibold underline">{{ text('import.browse_files') }}</span>
          <span class="wrap-anywhere text-sm" role="status">{{ importer.template_file?.name || 'JSON · XLSX · CSV · TXT' }}</span>
        </label>
        <p v-if="importError" role="alert" class="ds-field-error">{{ importError }}</p>
        <div class="flex flex-wrap justify-end gap-2">
          <button type="button" :disabled="importer.processing" class="ds-button ds-button-ghost" @click="showImport = false">{{ $t('gestlab.general.buttons.cancel') }}</button>
          <button type="submit" class="ds-button ds-button-primary" :disabled="!importer.template_file || importer.processing">
            {{ text(importer.processing ? 'import.busy' : 'import.process') }}
          </button>
        </div>
      </form>
    </Modal>
  </div>
</template>
