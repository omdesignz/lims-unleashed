<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { Head, Link, router } from '@inertiajs/vue3'
import { Columns3, Plus, Rows3, Search, TrendingUp, X } from '@lucide/vue'
import Pagination from '@/Components/pagination.vue'
import LaneBoard from '@/Components/plano/LaneBoard.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import PlanoChart from '@/Components/plano/PlanoChart.vue'
import RecordTicket from '@/Components/plano/RecordTicket.vue'
import StateCells from '@/Components/plano/StateCells.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import { usePermission } from '@/Composables/usePermissions'
import Layout from '@/Shared/Layouts/Layout.vue'
import { complaintCategories, complaintSeverities, complaintStages } from '@/Support/complaints.mjs'
import { counted, formatDate, formatQuantity, timeFromNow } from '@/Utils/presentation.mjs'

defineOptions({ layout: Layout })

const props = defineProps({
  complaints: { type: Object, default: () => ({ data: [] }) },
  board: { type: Object, default: () => ({}) },
  filters: { type: Object, default: () => ({}) },
  queues: { type: Object, default: () => ({}) },
  stats: { type: Object, default: () => ({}) },
  performance: { type: Object, default: () => ({ months: [], customers: [] }) },
})

const { hasPermission } = usePermission()

// --- Views -------------------------------------------------------------------
const views = [
  { value: 'board', label: 'Quadro', icon: Columns3 },
  { value: 'register', label: 'Registo', icon: Rows3 },
  { value: 'performance', label: 'Indicadores', icon: TrendingUp },
]
const view = ref(props.filters.status || props.filters.customer_id || props.filters.start_date || props.filters.end_date || props.complaints.current_page > 1 ? 'register' : 'board')
const rows = computed(() => props.complaints.data ?? [])
const lanes = computed(() => Object.entries(complaintStages).map(([key, stage]) => ({
  key, label: stage.lane, note: stage.note, count: 0, records: [], tone: ['wait', 'ok'].includes(stage.tone) ? undefined : stage.tone, ...props.board[key],
})))

function openLane(lane) {
  status.value = lane.key
  view.value = 'register'
}

// --- Filters -----------------------------------------------------------------
const search = ref(props.filters.search ?? '')
const status = ref(props.filters.status ?? '')
const severity = ref(props.filters.severity ?? '')
const scope = ref(props.filters.scope ?? '')
const filterError = ref('')
const category = ref(props.filters.category ?? '')
const start = ref(props.filters.start_date ?? '')
const end = ref(props.filters.end_date ?? '')
const customerId = ref(props.filters.customer_id ?? '')
const selectedCustomer = computed(() => props.performance.customers.find(item => item.id === Number(customerId.value)))
const customerLabel = item => item.name + ' · ' + (item.code || '#' + item.id)
const filters = [search, status, severity, scope, category, start, end, customerId]
const hasFilters = computed(() => filters.some(filter => filter.value))

const cells = computed(() => [
  { key: '', label: 'Todas', value: props.stats.total },
  { key: 'mine', label: 'Minhas', value: props.stats.mine },
  ...(props.queues.unread || scope.value === 'unread' ? [{ key: 'unread', label: 'Por ler', value: props.queues.unread }] : []),
  { key: 'overdue', label: 'Em atraso', value: props.queues.overdue, tone: 'bad' },
  { key: 'review', label: 'Para revisão', value: props.queues.review },
  { key: 'follow_up', label: 'Seguimento', value: props.queues.follow_up },
  ...(props.queues.recheck || scope.value === 'recheck' ? [{ key: 'recheck', label: 'Rever encerramento', value: props.queues.recheck, tone: 'bad' }] : []),
])

const lede = computed(() => {
  if (!props.stats.total) return 'Registe aqui o que os clientes reclamam e acompanhe cada caso até à resposta.'
  if (!props.stats.open && !props.queues.follow_up && !props.queues.recheck) return 'Todas as reclamações estão encerradas.'
  if (props.queues.recheck) return 'O trabalho associado mudou em ' + counted(props.queues.recheck, 'reclamação encerrada', 'reclamações encerradas') + '. Reveja o encerramento.'
  const late = props.stats.unacknowledged ? ` ${counted(props.stats.unacknowledged, 'espera', 'esperam')} confirmação há mais de 2 dias.` : ''
  return `${counted(props.stats.open, 'reclamação por responder', 'reclamações por responder')}. ${props.queues.follow_up ? props.queues.follow_up + ' em seguimento.' : ''}${late}`
})

function applyFilters() {
  window.clearTimeout(timer)
  filterError.value = ''
  if (start.value && end.value && end.value < start.value) {
    filterError.value = 'O fim do período deve ser igual ou posterior à data inicial.'
    return
  }
  router.get(route('complaints.index'), {
    search: search.value || undefined,
    customer_id: customerId.value || undefined,
    status: status.value || undefined,
    severity: severity.value || undefined,
    scope: scope.value || undefined, category: category.value || undefined,
    start_date: start.value || undefined, end_date: end.value || undefined,
  }, {
    preserveState: true,
    preserveScroll: true,
    replace: true,
    onError: errors => { filterError.value = Object.values(errors).flat().join(' ') },
    onHttpException: () => { filterError.value = 'Não foi possível filtrar. Actualize a página e tente novamente.'; return false },
    onNetworkError: () => { filterError.value = 'Falha de ligação. Os filtros foram mantidos; tente novamente.'; return false },
  })
}

const clearFilters = () => filters.forEach(filter => { filter.value = '' })
const period = computed(() => props.performance.period)
function showGroup({ type = '', queue = '', customer = '' } = {}) {
  clearFilters()
  start.value = props.performance.start
  end.value = props.performance.end
  category.value = type
  scope.value = queue
  customerId.value = customer
  view.value = 'register'
}
function selectView(key) {
  view.value = key
  if (key === 'board') status.value = ''
}

let timer
watch(filters, () => {
  window.clearTimeout(timer)
  timer = window.setTimeout(applyFilters, 300)
})
onBeforeUnmount(() => window.clearTimeout(timer))

// --- Records -----------------------------------------------------------------
const waiting = record => record.deadline
  ? (record.overdue ? 'Em atraso · ' : 'Até ') + formatDate(record.deadline)
  : record.resolved_at
  ? `Respondida em ${counted(record.age_days, 'dia')}`
  : `Há ${counted(record.age_days, 'dia')}`
const answerDays = value => value == null ? '—' : `${formatQuantity(value)} ${Number(value) === 1 ? 'dia' : 'dias'}`
</script>

<template>
  <div class="pl-page space-y-6" data-template="queue">
    <Head title="Reclamações" />
    <PageHeader :crumbs="[{ title: 'Qualidade' }, { title: 'Reclamações' }]" title="Reclamações" :lede="lede">
      <template v-if="hasPermission('add_occurrences')" #actions>
        <Link :href="route('complaints.create')" class="ds-button ds-button-primary"><Plus aria-hidden="true" /> Registar reclamação</Link>
      </template>
    </PageHeader>

    <p v-if="filterError" role="alert" class="ds-alert ds-alert-danger">{{ filterError }}</p>

    <div v-if="view !== 'performance'">
      <StateCells v-model="scope" :items="cells" label="Filtrar por atenção" class="border-b-0" />
      <form class="pl-filter" role="search" @submit.prevent="applyFilters">
        <label for="complaint-search" class="pl-filter-prompt"><Search aria-hidden="true" /><span class="sr-only">Pesquisar reclamações</span></label>
        <BaseInput id="complaint-search" v-model="search" type="search" data-bare class="pl-filter-input" maxlength="200" placeholder="referência, assunto, cliente ou quem reclamou" />
        <BaseSelect v-model="scope" class="w-48" aria-label="Fila de trabalho">
          <option value="">Todas as filas</option>
          <option v-for="cell in cells.slice(1)" :key="cell.key" :value="cell.key">{{ cell.label }} · {{ cell.value }}</option>
          <option value="unassigned">Sem responsável · {{ stats.unassigned }}</option>
          <option value="unacknowledged">Por confirmar há +2 dias · {{ stats.unacknowledged }}</option>
          <option value="critical">Altas e críticas · {{ stats.critical }}</option>
          <option value="portal">Portal do cliente · {{ queues.portal }}</option>
          <option value="customer">Aguarda informação · {{ queues.customer }}</option>
          <option value="reopened">Reabertas em curso · {{ queues.reopened }}</option>
          <option value="ever_reopened">Com reabertura</option>
          <option value="accepted">Aceites no portal</option>
          <option value="missed">Respondidas fora do prazo</option>
          <option value="silent">Encerradas sem retorno</option>
        </BaseSelect>
        <BaseSelect v-model="category" class="w-44" aria-label="Tipo de reclamação">
          <option value="">Todos os tipos</option>
          <option v-for="(label, key) in complaintCategories" :key="key" :value="key">{{ label }}</option>
        </BaseSelect>
        <BaseSelect v-model="severity" class="w-40" aria-label="Severidade">
          <option value="">Severidade</option>
          <option v-for="(item, key) in complaintSeverities" :key="key" :value="key">{{ item.label }}</option>
        </BaseSelect>
        <button v-if="hasFilters" type="button" class="ds-chip" @click="clearFilters">Limpar filtros <X class="h-3.5 w-3.5" aria-hidden="true" /></button>
      </form>
    </div>

    <div v-if="view !== 'performance' && customerId" class="flex flex-wrap items-center gap-x-3 gap-y-1 text-sm">
      <span class="min-w-0 wrap-anywhere"><strong>Cliente</strong> · {{ selectedCustomer ? customerLabel(selectedCustomer) : '#' + customerId }}</span>
      <button class="ds-link inline-flex min-h-10 items-center gap-1" type="button" @click="customerId = ''">Retirar cliente <X class="size-3.5" aria-hidden="true" /></button>
    </div>
    <p v-if="view === 'board' && (start || end)" class="pl-muted flex flex-wrap items-center gap-2 text-sm">Recebidas de {{ start ? formatDate(start) : 'sempre' }} a {{ end ? formatDate(end) : 'hoje' }}
      <button class="ds-link" type="button" @click="start = ''; end = ''">Retirar período</button>
    </p>
    <div class="flex flex-wrap items-center justify-between gap-3">
      <div class="pl-tabs" role="group" aria-label="Vista">
        <button v-for="item in views" :key="item.value" type="button" class="pl-tab" :aria-pressed="view === item.value" @click="selectView(item.value)">
          <component :is="item.icon" class="hidden h-4 w-4 sm:inline" aria-hidden="true" /> {{ item.label }}
        </button>
      </div>
      <div v-if="view === 'register'" class="grid w-full min-w-0 grid-cols-1 items-end gap-3 sm:grid-cols-3 xl:w-[37rem]">
        <BaseInput v-model="start" type="date" label="Recebidas de" :max="end || undefined" />
        <BaseInput v-model="end" type="date" label="Até" :min="start || undefined" />
        <BaseSelect v-model="status" label="Estado">
          <option value="">Todos</option>
          <option v-for="(stage, key) in complaintStages" :key="key" :value="key">{{ stage.label }}</option>
        </BaseSelect>
      </div>
    </div>

    <LaneBoard v-if="view === 'board'" :lanes="lanes" label="Reclamações por etapa" empty="Sem reclamações nesta etapa." @more="openLane">
      <template #default="{ record }">
        <RecordTicket :href="route('complaints.show', record.id)" :reference="record.reference" :title="record.title" :tone="record.overdue || record.outdated ? 'bad' : undefined">
          <template #badge><StatusChip :tone="complaintSeverities[record.severity]?.tone">{{ complaintSeverities[record.severity]?.label }}</StatusChip></template>
          <p class="text-xs text-[var(--pl-muted)]">{{ record.from_portal ? 'Portal · ' : '' }}{{ record.customer || record.reported_by_name }}</p>
          <p class="text-xs font-medium" :class="record.outdated ? 'text-[var(--pl-bad)]' : 'pl-acc'">{{ record.stage }}<strong v-if="record.has_unread"> · Por ler</strong></p>
          <template #meta>
            <span>{{ (record.in_approval ? record.reviewer : record.owner) || 'Sem responsável' }}</span>
            <span :class="{ 'font-medium text-[var(--pl-bad)]': record.overdue }">{{ waiting(record) }}</span>
          </template>
        </RecordTicket>
      </template>
    </LaneBoard>

    <section v-else-if="view === 'register'" class="pl-panel" aria-label="Registo de reclamações">
      <DataTable v-if="rows.length">
        <thead>
          <tr>
            <th scope="col">Reclamação</th>
            <th scope="col">Cliente</th>
            <th scope="col">Severidade</th>
            <th scope="col">Estado</th>
            <th scope="col">Responsável</th>
            <th scope="col">Recebida</th>
            <th scope="col" class="text-right">Prazo ou resposta</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="record in rows" :key="record.id">
            <td class="max-w-md !whitespace-normal">
              <Link :href="route('complaints.show', record.id)" class="font-medium hover:text-[var(--pl-accent-text)]">{{ record.title }}</Link>
              <span class="pl-num block text-xs text-[var(--pl-muted)]">{{ record.reference }}<strong v-if="record.has_unread" class="pl-acc"> · Por ler</strong></span>
            </td>
            <td>{{ record.customer || record.reported_by_name }}</td>
            <td><StatusChip :tone="complaintSeverities[record.severity]?.tone">{{ complaintSeverities[record.severity]?.label }}</StatusChip></td>
            <td><StatusChip :tone="record.outdated ? 'bad' : complaintStages[record.status]?.tone">{{ record.stage }}</StatusChip></td>
            <td>{{ (record.in_approval ? record.reviewer : record.owner) || 'Sem responsável' }}</td>
            <td><time class="pl-num" :datetime="record.received_at" :title="timeFromNow(record.received_at)">{{ formatDate(record.received_at) }}</time></td>
            <td class="text-right" :class="{ 'font-medium text-[var(--pl-bad)]': record.overdue }">{{ waiting(record) }}</td>
          </tr>
        </tbody>
      </DataTable>
      <div v-else class="grid justify-items-start gap-3 p-6">
        <h2 class="font-semibold">{{ hasFilters ? 'Nada corresponde a estes filtros' : 'Ainda não há reclamações' }}</h2>
        <button v-if="hasFilters" type="button" class="ds-button ds-button-secondary" @click="clearFilters">Limpar filtros</button>
        <Link v-else-if="hasPermission('add_occurrences')" :href="route('complaints.create')" class="ds-button ds-button-primary">Registar a primeira</Link>
      </div>
      <Pagination v-if="complaints.total" v-bind="complaints" preserve-state />
    </section>

    <section v-else class="grid items-start gap-6 xl:grid-cols-3" aria-label="Como o laboratório responde">
      <div v-if="period" class="grid min-w-0 gap-4 xl:col-span-3">
        <p class="pl-muted text-sm">Reclamações recebidas de {{ formatDate(performance.start) }} a {{ formatDate(performance.end) }} · {{ counted(period.total, 'registo') }}</p>
        <div class="pl-cells" role="group" aria-label="Resultados das reclamações">
          <button type="button" class="pl-cell text-left" @click="showGroup({ queue: 'missed' })">
            <span class="pl-cell-label">Respostas fora do prazo</span>
            <strong class="pl-cell-value">{{ period.measured ? period.missed + ' de ' + period.measured : '—' }}</strong>
          </button>
          <button type="button" class="pl-cell text-left" @click="showGroup({ queue: 'silent' })">
            <span class="pl-cell-label">Encerradas sem retorno</span>
            <strong class="pl-cell-value">{{ period.silent }}</strong>
          </button>
          <button type="button" class="pl-cell text-left" @click="showGroup({ queue: 'accepted' })">
            <span class="pl-cell-label">Aceites no portal</span>
            <strong class="pl-cell-value">{{ period.accepted }}</strong>
          </button>
          <button type="button" class="pl-cell text-left" @click="showGroup({ queue: 'ever_reopened' })">
            <span class="pl-cell-label">Com reabertura</span>
            <strong class="pl-cell-value">{{ period.reopened }}</strong>
          </button>
        </div>
        <p class="pl-muted text-xs">O cálculo do prazo inclui apenas respostas com uma data acordada. As reaberturas contam uma vez por reclamação.</p>
      </div>
      <div class="grid min-w-0 gap-6 xl:col-span-2">
        <div class="pl-panel min-w-0">
          <div class="pl-panel-head"><h2 class="font-semibold">Recebidas e respondidas por mês</h2></div>
          <div class="p-4">
            <PlanoChart
              kind="column"
              label="Reclamações recebidas e respondidas por mês"
              :categories="performance.months.map(({ label }) => label)"
              :series="[
                { name: 'Recebidas', data: performance.months.map(({ received }) => received), tone: 'neutral' },
                { name: 'Respondidas', data: performance.months.map(({ answered }) => answered), tone: 'ok' },
              ]"
              :height="280"
              empty-text="Sem reclamações nos últimos seis meses."
            />
          </div>
        </div>
        <section v-if="period?.categories.length" class="pl-panel min-w-0">
          <header class="pl-panel-head"><h2 class="font-semibold">Tipos de reclamação no último ano</h2></header>
          <ul class="divide-y divide-[var(--pl-line)]">
            <li v-for="group in period.categories" :key="group.type">
              <button type="button" class="grid w-full grid-cols-[minmax(0,1fr)_auto] items-center gap-x-4 gap-y-2 px-4 py-3 text-left text-sm hover:bg-[var(--pl-layer)]" @click="showGroup({ type: group.type })">
                <span class="ds-link">{{ complaintCategories[group.type] }}</span>
                <span class="pl-num">{{ group.total }} <span v-if="group.open" class="pl-muted">· {{ group.open }} por responder</span></span>
                <span class="col-span-2 h-1 bg-[var(--pl-layer)]" aria-hidden="true"><span class="block h-full bg-[var(--pl-accent)]" :style="{ width: (100 * group.total / period.total) + '%' }" /></span>
              </button>
            </li>
          </ul>
        </section>
      </div>
      <div class="grid min-w-0 gap-6">
        <div class="pl-panel">
          <div class="pl-panel-head"><h2 class="font-semibold">Tempo médio, último ano</h2></div>
          <dl class="pl-facts">
            <div class="pl-fact"><dt>Até confirmar a recepção</dt><dd class="pl-num text-lg font-semibold">{{ answerDays(performance.acknowledge_days) }}</dd></div>
            <div class="pl-fact"><dt>Até responder</dt><dd class="pl-num text-lg font-semibold">{{ answerDays(performance.answer_days) }}</dd></div>
          </dl>
        </div>
        <div class="pl-panel">
          <div class="pl-panel-head"><h2 class="font-semibold">Reclamações por cliente</h2></div>
          <ul v-if="performance.customers.length">
            <li v-for="customer in performance.customers" :key="customer.id" class="flex items-baseline justify-between gap-4 border-b border-[var(--pl-line)] px-4 py-3 text-sm last:border-b-0">
              <button type="button" class="ds-link min-w-0 text-left wrap-anywhere" @click="showGroup({ customer: customer.id })">{{ customerLabel(customer) }}</button>
              <span class="shrink-0 text-[var(--pl-muted)]">{{ customer.count }}{{ customer.open ? `, ${customer.open} por responder` : '' }}</span>
            </li>
          </ul>
          <p v-else class="p-4 text-sm text-[var(--pl-muted)]">Nenhuma reclamação do último ano está ligada a um cliente.</p>
        </div>
      </div>
    </section>
  </div>
</template>
