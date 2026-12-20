<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { Head, Link, router } from '@inertiajs/vue3'
import { Archive, Columns3, Download, FileSpreadsheet, Plus, Rows3, Search, SquarePen, Trash2, TrendingUp, UserPlus, X } from '@lucide/vue'
import BaseInput from '@/Components/base/BaseInput.vue'
import BaseSelect from '@/Components/base/BaseSelect.vue'
import ConfirmDialog from '@/Components/confirm-dialog.vue'
import Pagination from '@/Components/pagination.vue'
import LaneBoard from '@/Components/plano/LaneBoard.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import PlanoChart from '@/Components/plano/PlanoChart.vue'
import RecordTicket from '@/Components/plano/RecordTicket.vue'
import StateCells from '@/Components/plano/StateCells.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import { useFileDownload } from '@/Composables/useFileDownload'
import { useRecordArchive } from '@/Composables/useRecordArchive'
import NonConformityTriage from '@/Pages/VAPNonConformities/NonConformityTriage.vue'
import { categories, isOpen, recurrenceLabels, severities, stageOf, stages } from '@/Support/nonConformity.mjs'
import { counted, formatDate, formatQuantity, timeFromNow } from '@/Utils/presentation.mjs'

const props = defineProps({
  can: { type: Object, default: () => ({}) },
  nonConformities: { type: Object, required: true },
  board: { type: Object, default: () => ({}) },
  closureSteps: { type: Number, default: 3 },
  filters: { type: Object, default: () => ({}) },
  stats: { type: Object, required: true },
  charts: { type: Object, default: () => ({}) },
  recurring: { type: Array, default: () => [] },
  team: { type: Array, default: () => [] },
})

const downloads = useFileDownload()
const filtering = ref(false)
const filterError = ref('')

// --- Views -------------------------------------------------------------------
const workspaceViews = [
  { value: 'board', label: 'Quadro', icon: Columns3 },
  { value: 'register', label: 'Registo', icon: Rows3 },
  { value: 'analytics', label: 'Tendências', icon: TrendingUp },
]
// The archive has no stages left to move through: it opens as a register.
const workspaceView = ref(props.filters.archived ? 'register' : 'board')

const rows = computed(() => props.nonConformities.data ?? [])
const lanes = computed(() => Object.entries(stages)
  // Where the verification closes the dossier, nothing waits to be closed.
  .filter(([key]) => key !== 'verified' || props.closureSteps !== 2 || props.board.verified?.count)
  .map(([key, stage]) => ({ key, label: stage.lane, note: stage.note, tone: stage.tone === 'wait' ? undefined : stage.tone, ...props.board[key] })))

function openLane(lane) {
  scope.value = lane.key === 'verified' ? 'awaiting' : ''
  statusFilter.value = lane.key === 'verified' ? '' : lane.key
  workspaceView.value = 'register'
}

// --- Filters -----------------------------------------------------------------
const search = ref(props.filters.search || '')
const scope = ref(props.filters.scope || '')
const statusFilter = ref(props.filters.status || '')
const severityFilter = ref(props.filters.severity || '')
const categoryFilter = ref(props.filters.category || '')
const startDate = ref(props.filters.start_date || '')
const endDate = ref(props.filters.end_date || '')
const hasFilters = computed(() => Boolean(search.value || scope.value || statusFilter.value || severityFilter.value || categoryFilter.value || startDate.value || endDate.value))

const scopeCells = computed(() => [
  { key: '', label: 'Todas', value: props.stats.total },
  { key: 'mine', label: 'Minhas', value: props.stats.mine },
  { key: 'unassigned', label: 'Sem responsável', value: props.stats.unassigned },
  { key: 'overdue', label: 'Vencidas', value: props.stats.overdue, tone: props.stats.overdue ? 'bad' : undefined },
  { key: 'awaiting', label: 'A verificar ou encerrar', value: props.stats.awaiting },
])

const lede = computed(() => {
  if (props.filters.archived) return 'Registos arquivados, com histórico e anexos preservados.'
  if (!props.stats?.attention) return props.stats.total ? 'Nenhuma não conformidade exige atenção.' : 'Registe aqui os desvios e acompanhe-os até à verificação da eficácia.'
  const parts = [`${counted(props.stats.attention, 'registo exige', 'registos exigem')} atenção`]
  if (props.stats.overdue) parts.push(`${counted(props.stats.overdue, 'passou', 'passaram')} do prazo`)
  if (props.stats.mean_days != null) parts.push(`o encerramento demora em média ${counted(props.stats.mean_days, 'dia')}`)
  return `${parts.join(', ')}.`
})

function currentFilters() {
  return {
    archived: props.filters.archived || undefined,
    search: search.value || undefined,
    scope: scope.value || undefined,
    status: statusFilter.value || undefined,
    severity: severityFilter.value || undefined,
    category: categoryFilter.value || undefined,
    start_date: startDate.value || undefined,
    end_date: endDate.value || undefined,
  }
}

function applyFilters() {
  window.clearTimeout(filterTimeout)
  filterError.value = ''
  router.get(route('vap_non_conformities.index'), currentFilters(), {
    preserveState: true,
    preserveScroll: true,
    replace: true,
    onStart: () => { filtering.value = true },
    onFinish: () => { filtering.value = false },
    onError: errors => { filterError.value = Object.values(errors).flat().join(' ') },
    onHttpException: () => { filterError.value = 'Não foi possível filtrar. Actualize a página e verifique a autorização.'; return false },
    onNetworkError: () => { filterError.value = 'Falha de ligação. Os filtros foram mantidos; tente novamente.'; return false },
  })
}

function clearFilters() {
  for (const filter of [search, scope, statusFilter, severityFilter, categoryFilter, startDate, endDate]) filter.value = ''
}

let filterTimeout
watch([search, scope, statusFilter, severityFilter, categoryFilter, startDate, endDate], () => {
  window.clearTimeout(filterTimeout)
  filterTimeout = window.setTimeout(applyFilters, 300)
})
onBeforeUnmount(() => window.clearTimeout(filterTimeout))

// --- Records -----------------------------------------------------------------
const triaging = ref(null)
const ncToDelete = ref(null)
const archive = useRecordArchive({
  destroyUrl: ids => route('vap_non_conformities.destroy', ids[0]),
  restoreUrl: ids => route('vap_non_conformities.restore', ids[0]),
  onSuccess: () => { ncToDelete.value = null },
})

function closeDeleteModal() {
  if (archive.processing.value) return
  ncToDelete.value = null
}

function deleteNc() {
  if (ncToDelete.value) archive.submit('delete', [ncToDelete.value.id])
}

function deadline(record) {
  if (record.status === 'closed') return `Encerrada ${timeFromNow(record.closed_at)}`
  if (!record.due_date) return 'Sem prazo'
  return record.is_overdue ? `Venceu ${timeFromNow(record.due_date)}` : `Prazo ${formatDate(record.due_date)}`
}

function exportReport(type) {
  if (filtering.value) return
  const params = new URLSearchParams()
  for (const [key, value] of Object.entries(props.filters)) {
    if (value !== null && value !== undefined && value !== '') params.set(key, String(value))
  }
  const baseRoute = type === 'excel'
    ? route('vap_non_conformities.export.excel')
    : route('vap_non_conformities.export.pdf')
  return downloads.download(params.toString() ? `${baseRoute}?${params.toString()}` : baseRoute)
}
</script>

<template>
  <div class="pl-page space-y-6">
    <Head title="Não conformidades" />
    <PageHeader title="Não conformidades" :lede="lede">
      <template #badges><StatusChip v-if="filters.archived">Arquivo</StatusChip></template>
      <template #actions>
        <Link :href="route('vap_non_conformities.index', { archived: filters.archived ? undefined : 1 })" class="ds-button ds-button-ghost"><Archive aria-hidden="true" /> {{ filters.archived ? 'Voltar aos activos' : 'Arquivo' }}</Link>
        <button type="button" class="ds-button ds-button-secondary" :disabled="downloads.processing.value || filtering" @click="exportReport('pdf')"><Download aria-hidden="true" /> PDF</button>
        <button type="button" class="ds-button ds-button-secondary" :disabled="downloads.processing.value || filtering" @click="exportReport('excel')"><FileSpreadsheet aria-hidden="true" /> Excel</button>
        <Link v-if="can.create && !filters.archived" :href="route('vap_non_conformities.create')" class="ds-button ds-button-primary"><Plus aria-hidden="true" /> Registar não conformidade</Link>
      </template>
    </PageHeader>

    <p v-if="downloads.error.value || filterError" role="alert" class="ds-alert ds-alert-danger">{{ downloads.error.value || filterError }}</p>
    <p v-if="downloads.processing.value" role="status">A preparar exportação…</p>
    <p v-if="archive.failed.value && !ncToDelete" role="alert" class="ds-alert ds-alert-danger">{{ archive.message.value }}</p>

    <div>
      <StateCells v-if="!filters.archived" v-model="scope" :items="scopeCells" label="Filtrar por atenção" class="border-b-0" />
      <form class="pl-filter" role="search" @submit.prevent="applyFilters">
        <label for="nc-search" class="pl-filter-prompt"><Search aria-hidden="true" /><span class="sr-only">Pesquisar não conformidades</span></label>
        <BaseInput id="nc-search" v-model="search" type="search" data-bare class="pl-filter-input" maxlength="200" placeholder="número, título, equipamento, lote, área ou responsável" />
        <BaseSelect v-model="severityFilter" class="w-40" aria-label="Severidade">
          <option value="">Severidade</option>
          <option v-for="(item, key) in severities" :key="key" :value="key">{{ item.label }}</option>
        </BaseSelect>
        <BaseSelect v-model="categoryFilter" class="w-40" aria-label="Categoria">
          <option value="">Categoria</option>
          <option v-for="(label, key) in categories" :key="key" :value="key">{{ label }}</option>
        </BaseSelect>
        <fieldset class="pl-filter-dates">
          <legend class="sr-only">Data do relato</legend>
          <label for="nc-from">De</label><BaseInput id="nc-from" v-model="startDate" type="date" class="ds-field" aria-label="Desde" :max="endDate || undefined" />
          <label for="nc-to">a</label><BaseInput id="nc-to" v-model="endDate" type="date" class="ds-field" aria-label="Até" :min="startDate || undefined" />
        </fieldset>
        <button v-if="hasFilters" type="button" class="ds-chip" @click="clearFilters">Limpar filtros <X class="h-3.5 w-3.5" aria-hidden="true" /></button>
      </form>
    </div>

    <div v-if="!filters.archived" class="flex flex-wrap items-center justify-between gap-3">
      <div class="pl-tabs" role="group" aria-label="Vista">
        <button v-for="view in workspaceViews" :key="view.value" type="button" class="pl-tab" :aria-pressed="workspaceView === view.value" @click="workspaceView = view.value">
          <component :is="view.icon" class="h-4 w-4" aria-hidden="true" /> {{ view.label }}
        </button>
      </div>
      <label v-if="workspaceView === 'register'" class="flex items-center gap-2 text-sm text-[var(--pl-muted)]">
        Estado
        <BaseSelect v-model="statusFilter" class="w-40" aria-label="Estado">
          <option value="">Todos</option>
          <option v-for="key in ['opened', 'in_progress', 'resolved', 'closed']" :key="key" :value="key">{{ stages[key].label }}</option>
        </BaseSelect>
      </label>
    </div>

    <LaneBoard v-if="workspaceView === 'board'" :lanes="lanes" label="Não conformidades por etapa" @more="openLane">
      <template #default="{ record }">
        <RecordTicket :href="route('vap_non_conformities.show', record.id)" :reference="record.nc_number" :title="record.title" :tone="record.is_overdue ? 'bad' : undefined">
          <template #badge><StatusChip :tone="severities[record.severity]?.tone">{{ severities[record.severity]?.label }}</StatusChip></template>
          <template #meta>
            <button v-if="can.edit && isOpen(record)" type="button" class="ds-link inline-flex min-h-8 items-center gap-1.5 text-left" :aria-label="`Atribuir ${record.nc_number}`" @click="triaging = record">
              <UserPlus v-if="!record.owner" class="h-3.5 w-3.5" aria-hidden="true" />{{ record.owner || 'Atribuir' }}
            </button>
            <span v-else>{{ record.owner || 'Sem responsável' }}</span>
            <span :class="{ 'font-medium text-[var(--pl-bad)]': record.is_overdue }">{{ deadline(record) }}</span>
          </template>
        </RecordTicket>
      </template>
    </LaneBoard>

    <section v-else-if="workspaceView === 'register'" class="pl-panel" aria-label="Registo de não conformidades">
      <DataTable v-if="rows.length">
        <thead>
          <tr>
            <th scope="col">Registo</th>
            <th scope="col">Severidade</th>
            <th scope="col">Estado</th>
            <th scope="col">Responsável</th>
            <th scope="col">Prazo</th>
            <th scope="col" class="text-right">Idade</th>
            <th scope="col"><span class="sr-only">Acções</span></th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="record in rows" :key="record.id" :data-archived="record.is_archived ? '' : undefined">
            <td class="max-w-md !whitespace-normal">
              <Link :href="route('vap_non_conformities.show', record.id)" class="font-medium hover:text-[var(--pl-accent-text)]">{{ record.title }}</Link>
              <span class="block text-xs text-[var(--pl-muted)]"><span class="pl-num">{{ record.nc_number }}</span> · {{ categories[record.category] }}{{ record.actions_count ? ` · ${counted(record.actions_count, 'acção', 'acções')}` : '' }}</span>
            </td>
            <td><StatusChip :tone="severities[record.severity]?.tone">{{ severities[record.severity]?.label }}</StatusChip></td>
            <td><StatusChip :tone="stages[stageOf(record)]?.tone">{{ stages[stageOf(record)]?.label }}</StatusChip></td>
            <td>{{ record.owner || 'Sem responsável' }}</td>
            <td :class="{ 'font-medium text-[var(--pl-bad)]': record.is_overdue }">{{ deadline(record) }}</td>
            <td class="pl-num text-right">{{ counted(record.age_days, 'dia') }}</td>
            <td class="text-right">
              <div class="flex justify-end gap-1">
                <button v-if="can.edit && isOpen(record) && !record.is_archived" type="button" class="ds-table-action" :aria-label="`Atribuir ${record.nc_number}`" title="Atribuir" @click="triaging = record"><UserPlus class="h-4 w-4" aria-hidden="true" /></button>
                <Link v-if="can.edit && !record.is_archived" :href="route('vap_non_conformities.edit', record.id)" class="ds-table-action" :aria-label="`Editar ${record.nc_number}`" title="Editar"><SquarePen class="h-4 w-4" aria-hidden="true" /></Link>
                <button v-if="can.archive && !record.is_archived" type="button" class="ds-table-action ds-table-action-danger" :aria-label="`Arquivar ${record.nc_number}`" title="Arquivar" @click="ncToDelete = record"><Trash2 class="h-4 w-4" aria-hidden="true" /></button>
              </div>
            </td>
          </tr>
        </tbody>
      </DataTable>
      <div v-else class="grid justify-items-start gap-3 p-6">
        <h2 class="font-semibold">{{ hasFilters ? 'Nada corresponde a estes filtros' : filters.archived ? 'O arquivo está vazio' : 'Ainda não há não conformidades' }}</h2>
        <button v-if="hasFilters" type="button" class="ds-button ds-button-secondary" @click="clearFilters">Limpar filtros</button>
        <Link v-else-if="can.create && !filters.archived" :href="route('vap_non_conformities.create')" class="ds-button ds-button-primary">Registar a primeira</Link>
      </div>
      <Pagination v-if="nonConformities.total" :current_page="nonConformities.current_page" :last_page="nonConformities.last_page" :from="nonConformities.from" :to="nonConformities.to" :total="nonConformities.total" preserve-state />
    </section>

    <section v-if="workspaceView === 'analytics'" class="space-y-6" aria-label="Análise das não conformidades">
      <p class="text-sm text-[var(--pl-muted)]">Indicadores e exportações: os mesmos filtros da lista. Datas de relato dos registos filtrados.</p>
      <div class="grid gap-6 xl:grid-cols-3">
        <div class="pl-panel xl:col-span-2">
          <div class="pl-panel-head"><h2 class="font-semibold">Relatadas por mês</h2></div>
          <div class="p-4"><PlanoChart kind="column" label="Não conformidades relatadas por mês" :categories="charts.trend?.categories" :series="charts.trend?.series" :height="260" /></div>
        </div>
        <div class="pl-panel">
          <div class="pl-panel-head"><h2 class="font-semibold">Severidade</h2></div>
          <div class="p-4"><PlanoChart kind="bar" label="Não conformidades por severidade" :categories="charts.severity?.labels" :series="[{ name: 'Registos', data: charts.severity?.series ?? [] }]" :height="260" /></div>
        </div>
        <div class="pl-panel">
          <div class="pl-panel-head"><h2 class="font-semibold">Categoria</h2></div>
          <div class="p-4"><PlanoChart kind="bar" label="Não conformidades por categoria" :categories="charts.category?.labels" :series="[{ name: 'Registos', data: charts.category?.series ?? [] }]" :height="260" /></div>
        </div>
        <div class="pl-panel xl:col-span-2">
          <div class="pl-panel-head"><h2 class="font-semibold">Onde se repetem</h2></div>
          <DataTable v-if="recurring.length">
            <thead><tr><th scope="col">Origem</th><th scope="col">Tipo</th><th scope="col" class="text-right">Registos</th><th scope="col" class="text-right">Em aberto</th></tr></thead>
            <tbody>
              <tr v-for="item in recurring" :key="`${item.field}-${item.value}`">
                <td><button type="button" class="ds-link text-left" @click="search = item.value; workspaceView = 'register'">{{ item.value }}</button></td>
                <td>{{ recurrenceLabels[item.field] }}</td>
                <td class="pl-num text-right">{{ formatQuantity(item.count) }}</td>
                <td class="pl-num text-right">{{ formatQuantity(item.open) }}</td>
              </tr>
            </tbody>
          </DataTable>
          <p v-else class="p-4 text-sm text-[var(--pl-muted)]">Nenhum equipamento, lote, método ou área aparece em mais do que um registo.</p>
        </div>
      </div>
    </section>

    <NonConformityTriage v-if="triaging" :record="triaging" :team="team" @closed="triaging = null" />
    <ConfirmDialog
      v-if="ncToDelete"
      title="Arquivar não conformidade?"
      :description="`${ncToDelete.nc_number} · ${ncToDelete.title}. O histórico e os anexos ficam preservados no arquivo.`"
      confirm="Arquivar"
      cancel="Cancelar"
      variant="warning"
      :keep-open-on-confirm="true"
      :disabled="archive.processing.value"
      @confirmed="deleteNc"
      @canceled="closeDeleteModal"
    >
      <p v-if="archive.failed.value" role="alert" class="ds-field-error">{{ archive.message.value }}</p>
    </ConfirmDialog>
  </div>
</template>
