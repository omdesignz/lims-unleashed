<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { Head, Link, router } from '@inertiajs/vue3'
import { Archive, SlidersHorizontal, ChevronDown, ListChecks, ArrowUpRight, Columns3, Download, FileSpreadsheet, Plus, Rows3, Search, SquarePen, Trash2, TrendingUp, UserPlus, X } from '@lucide/vue'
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
  actionQueue: { type: Object, required: true },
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
  { value: 'tasks', label: 'Acções correctivas', icon: ListChecks },
  { value: 'register', label: 'Registo', icon: Rows3 },
  { value: 'analytics', label: 'Tendências', icon: TrendingUp },
]
// The archive has no stages left to move through: it opens as a register.
const workspaceView = ref(props.filters.archived ? 'register' : 'board')
if (!props.filters.archived && props.filters.tasks) workspaceView.value = 'tasks'
const taskFilter = ref(props.filters.tasks || 'all')
const taskOptions = { all: 'Pendentes', mine: 'A meu cargo', overdue: 'Em atraso', review: 'A verificar', rework: 'Ineficazes' }
const taskStages = {
  draft: { label: 'Completar plano', tone: 'wait' },
  implement: { label: 'Executar', tone: 'run' },
  resolve: { label: 'Aguarda resolução', tone: 'neutral' },
  review: { label: 'Verificar eficácia', tone: 'run' },
  rework: { label: 'Rever acção', tone: 'bad' },
}
function selectView(value) {
  const update = value === 'tasks' || workspaceView.value === 'tasks'
  workspaceView.value = value
  if (update) applyFilters()
}
function selectTasks(value) {
  taskFilter.value = value
  applyFilters()
}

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
const filtersExpanded = ref(false)
const dossierFilters = [search, scope, statusFilter, severityFilter, categoryFilter, startDate, endDate]
const filterCount = computed(() => dossierFilters.filter(filter => filter.value).length)
const hasFilters = computed(() => filterCount.value > 0)

const scopeCells = computed(() => [
  { key: '', label: 'Todas', value: props.stats.total },
  { key: 'mine', label: 'Minhas', value: props.stats.mine },
  { key: 'unassigned', label: 'Sem responsável', value: props.stats.unassigned },
  { key: 'overdue', label: 'Vencidas', value: props.stats.overdue, tone: props.stats.overdue ? 'bad' : undefined },
  { key: 'qc', label: 'CQ interno', value: props.stats.qc },
  { key: 'audit', label: 'Auditorias', value: props.stats.audit },
  { key: 'awaiting', label: 'A verificar ou encerrar', value: props.stats.awaiting },
])

const lede = computed(() => {
  if (props.filters.archived) return 'Registos arquivados, com histórico e anexos preservados.'
  const open = props.stats.open ?? props.stats?.attention
  if (!open && !props.stats.awaiting) return props.stats.total ? 'Todos os dossiers desta selecção estão encerrados.' : 'Registe aqui os desvios e acompanhe-os até à verificação da eficácia.'
  const parts = []
  if (open) parts.push(counted(open, 'dossier em aberto', 'dossiers em aberto'))
  if (props.stats.awaiting) parts.push(counted(props.stats.awaiting, 'a verificar ou encerrar', 'a verificar ou encerrar'))
  if (props.stats.overdue) parts.push(`${counted(props.stats.overdue, 'passou', 'passaram')} do prazo`)
  if (props.stats.mean_days != null) parts.push(`o encerramento demora em média ${counted(props.stats.mean_days, 'dia')}`)
  return `${parts.join(', ')}.`
})

function currentFilters() {
  return {
    archived: props.filters.archived || undefined,
    tasks: workspaceView.value === 'tasks' ? taskFilter.value : undefined,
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
  for (const filter of dossierFilters) filter.value = ''
}

function showAllTasks() {
  taskFilter.value = 'all'
  if (hasFilters.value) clearFilters()
  else applyFilters()
}

let filterTimeout
watch(dossierFilters, () => {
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
        <button v-if="workspaceView !== 'tasks'" type="button" class="ds-button ds-button-secondary" :disabled="downloads.processing.value || filtering" @click="exportReport('pdf')"><Download aria-hidden="true" /> PDF</button>
        <button v-if="workspaceView !== 'tasks'" type="button" class="ds-button ds-button-secondary" :disabled="downloads.processing.value || filtering" @click="exportReport('excel')"><FileSpreadsheet aria-hidden="true" /> Excel</button>
        <Link v-if="can.create && !filters.archived" :href="route('vap_non_conformities.create')" class="ds-button ds-button-primary"><Plus aria-hidden="true" /> Registar não conformidade</Link>
      </template>
    </PageHeader>

    <p v-if="downloads.error.value || filterError" role="alert" class="ds-alert ds-alert-danger">{{ downloads.error.value || filterError }}</p>
    <p v-if="downloads.processing.value" role="status">A preparar exportação…</p>
    <p v-if="archive.failed.value && !ncToDelete" role="alert" class="ds-alert ds-alert-danger">{{ archive.message.value }}</p>

    <button type="button" class="ds-button ds-button-secondary w-full md:hidden!" aria-controls="nc-filters" :aria-expanded="filtersExpanded" @click="filtersExpanded = !filtersExpanded">
      <SlidersHorizontal aria-hidden="true" /> Filtrar dossiers<span v-if="filterCount">({{ filterCount }})</span>
      <span v-if="scope" class="min-w-0 truncate">{{ scopeCells.find(item => item.key === scope)?.label }}</span>
      <ChevronDown class="ml-auto" :class="{ 'rotate-180': filtersExpanded }" aria-hidden="true" />
    </button>
    <div id="nc-filters" :class="{ 'max-md:hidden': !filtersExpanded }">
      <StateCells v-if="!filters.archived" v-model="scope" :items="scopeCells" label="Filtrar por atenção" class="border-b-0" />
      <form class="pl-filter" role="search" @submit.prevent="applyFilters">
        <label for="nc-search" class="pl-filter-prompt"><Search aria-hidden="true" /><span class="sr-only">Pesquisar não conformidades</span></label>
        <BaseInput id="nc-search" v-model="search" type="search" data-bare class="pl-filter-input" maxlength="200" placeholder="número, auditoria, título, equipamento, lote, área ou responsável" />
        <BaseSelect v-model="severityFilter" class="w-40" aria-label="Severidade">
          <option value="">Severidade</option>
          <option v-for="(item, key) in severities" :key="key" :value="key">{{ item.label }}</option>
        </BaseSelect>
        <BaseSelect v-model="categoryFilter" class="w-40" aria-label="Categoria">
          <option value="">Categoria</option>
          <option v-for="(label, key) in categories" :key="key" :value="key">{{ label }}</option>
        </BaseSelect>
        <fieldset class="pl-filter-dates max-sm:grid! max-sm:grid-cols-[auto_minmax(0,1fr)] max-sm:[&>*:not(label,legend)]:w-full!">
          <legend class="sr-only">Data do relato</legend>
          <label for="nc-from">De</label><BaseInput id="nc-from" v-model="startDate" type="date" class="ds-field" aria-label="Desde" :max="endDate || undefined" />
          <label for="nc-to">a</label><BaseInput id="nc-to" v-model="endDate" type="date" class="ds-field" aria-label="Até" :min="startDate || undefined" />
        </fieldset>
        <button v-if="hasFilters" type="button" class="ds-chip" @click="clearFilters">Limpar filtros <X class="h-3.5 w-3.5" aria-hidden="true" /></button>
      </form>
    </div>

    <div v-if="!filters.archived" class="flex flex-wrap items-center justify-between gap-3">
      <div class="pl-tabs flex-wrap" role="group" aria-label="Vista">
        <button v-for="view in workspaceViews" :key="view.value" type="button" class="pl-tab" :aria-pressed="workspaceView === view.value" @click="selectView(view.value)">
          <component :is="view.icon" class="h-4 w-4" aria-hidden="true" /> {{ view.label }}<span v-if="view.value === 'tasks' && actionQueue.counts.total" class="pl-num" :class="{ 'text-[var(--pl-bad)]': actionQueue.counts.overdue }">{{ actionQueue.counts.total }}</span>
        </button>
      </div>
      <label v-if="workspaceView === 'register' || statusFilter" class="flex items-center gap-2 text-sm text-[var(--pl-muted)]">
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
            <StatusChip v-if="record.linked_to_qc" tone="run">CQ</StatusChip>
            <StatusChip v-if="record.linked_to_audit" tone="run">Auditoria</StatusChip>
            <button v-if="can.edit && isOpen(record)" type="button" class="ds-link inline-flex min-h-8 items-center gap-1.5 text-left" :aria-label="`Atribuir ${record.nc_number}`" @click="triaging = record">
              <UserPlus v-if="!record.owner" class="h-3.5 w-3.5" aria-hidden="true" />{{ record.owner || 'Atribuir' }}
            </button>
            <span v-else>{{ record.owner || 'Sem responsável' }}</span>
            <span :class="{ 'font-medium text-[var(--pl-bad)]': record.is_overdue }">{{ deadline(record) }}</span>
          </template>
        </RecordTicket>
      </template>
    </LaneBoard>

    <section v-else-if="workspaceView === 'tasks'" class="pl-panel" aria-label="Acções correctivas pendentes" :aria-busy="filtering">
      <div class="space-y-3 border-b border-[var(--pl-line)] p-4">
        <p class="text-sm text-[var(--pl-muted)]">Após a execução, o prazo apresentado é o da verificação de eficácia.</p>
        <div class="flex flex-wrap gap-2" role="group" aria-label="Filtrar acções">
          <button v-for="(label, key) in taskOptions" :key="key" type="button" class="ds-button" :class="taskFilter === key ? 'ds-button-primary' : 'ds-button-secondary'" :aria-pressed="taskFilter === key" @click="selectTasks(key)">
            {{ label }} <span class="pl-num">{{ actionQueue.counts[key === 'all' ? 'total' : key] }}</span>
          </button>
        </div>
      </div>
      <p v-if="filtering || !actionQueue.items" class="p-5 text-sm" role="status">{{ filterError || 'A carregar acções…' }}</p>
      <template v-else-if="actionQueue.items.data.length">
        <ul class="divide-y divide-[var(--pl-line)]">
          <li v-for="task in actionQueue.items.data" :key="task.id">
            <Link :href="route('vap_non_conformities.show', { nonConformity: task.nc_id, action: task.id })" class="grid min-w-0 items-center gap-3 p-4 text-sm hover:bg-[var(--pl-layer)] md:grid-cols-[minmax(0,1fr)_12rem_11rem_auto]">
              <div class="min-w-0 space-y-1">
                <p class="text-xs text-[var(--pl-muted)]"><span class="pl-num">{{ task.nc_number }}</span>{{ task.linked_to_qc ? ' · CQ interno' : '' }}{{ task.linked_to_audit ? ' · Auditoria' : '' }} · {{ task.title }}</p>
                <p class="font-semibold wrap-anywhere">{{ task.action || 'Definir acção correctiva' }}</p>
              </div>
              <div class="space-y-1">
                <StatusChip :tone="taskStages[task.task]?.tone">{{ taskStages[task.task]?.label }}</StatusChip>
                <p class="wrap-anywhere">{{ task.owner || 'Por atribuir' }}</p>
              </div>
              <span :class="task.overdue ? 'font-medium text-[var(--pl-bad)]' : 'text-[var(--pl-muted)]'">
                {{ task.overdue ? 'Em atraso · ' : '' }}{{ task.deadline ? formatDate(task.deadline, ['implement','draft'].includes(task.task)) : 'Sem prazo' }}
              </span>
              <ArrowUpRight class="hidden size-4 md:block" aria-hidden="true" />
            </Link>
          </li>
        </ul>
        <Pagination :current_page="actionQueue.items.current_page" :last_page="actionQueue.items.last_page" :from="actionQueue.items.from" :to="actionQueue.items.to" :total="actionQueue.items.total" preserve-state />
      </template>
      <div v-else class="space-y-3 p-5 text-sm">
        <p>Nenhuma acção pendente nesta selecção.</p>
        <button v-if="hasFilters || taskFilter !== 'all'" type="button" class="ds-link" @click="showAllTasks">Ver todas as acções</button>
      </div>
    </section>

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
              <span class="block text-xs text-[var(--pl-muted)]"><span class="pl-num">{{ record.nc_number }}</span>{{ record.linked_to_qc ? ' · CQ interno' : '' }}{{ record.linked_to_audit ? ' · Auditoria' : '' }} · {{ categories[record.category] }}{{ record.actions_count ? ` · ${counted(record.actions_count, 'acção', 'acções')}` : '' }}</span>
            </td>
            <td><StatusChip :tone="severities[record.severity]?.tone">{{ severities[record.severity]?.label }}</StatusChip></td>
            <td><StatusChip :tone="stages[stageOf(record)]?.tone">{{ stages[stageOf(record)]?.label }}</StatusChip></td>
            <td>{{ record.owner || 'Sem responsável' }}</td>
            <td :class="{ 'font-medium text-[var(--pl-bad)]': record.is_overdue }">{{ deadline(record) }}</td>
            <td class="pl-num text-right">{{ counted(record.age_days, 'dia') }}</td>
            <td class="text-right">
              <div class="flex justify-end gap-1">
                <button v-if="can.edit && isOpen(record) && !record.is_archived" type="button" class="ds-table-action" :aria-label="`Atribuir ${record.nc_number}`" title="Atribuir" @click="triaging = record"><UserPlus class="h-4 w-4" aria-hidden="true" /></button>
                <Link v-if="can.edit && !record.is_archived && !(record.tracks_actions && record.status === 'resolved')" :href="route('vap_non_conformities.edit', record.id)" class="ds-table-action" :aria-label="`Editar ${record.nc_number}`" title="Editar"><SquarePen class="h-4 w-4" aria-hidden="true" /></Link>
                <button v-if="can.archive && !record.is_archived && ((!record.linked_to_qc && !record.linked_to_audit) || record.status === 'closed')" type="button" class="ds-table-action ds-table-action-danger" :aria-label="`Arquivar ${record.nc_number}`" title="Arquivar" @click="ncToDelete = record"><Trash2 class="h-4 w-4" aria-hidden="true" /></button>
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
