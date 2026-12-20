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
import { complaintSeverities, complaintStages } from '@/Support/complaints.mjs'
import { counted, formatDate, formatQuantity, timeFromNow } from '@/Utils/presentation.mjs'

defineOptions({ layout: Layout })

const props = defineProps({
  complaints: { type: Object, default: () => ({ data: [] }) },
  board: { type: Object, default: () => ({}) },
  filters: { type: Object, default: () => ({}) },
  stats: { type: Object, default: () => ({}) },
  performance: { type: Object, default: () => ({ months: [], customers: [] }) },
})

const { hasPermission } = usePermission()

// --- Views -------------------------------------------------------------------
const views = [
  { value: 'board', label: 'Quadro', icon: Columns3 },
  { value: 'register', label: 'Registo', icon: Rows3 },
  { value: 'performance', label: 'Resposta', icon: TrendingUp },
]
const view = ref(props.filters.status ? 'register' : 'board')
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
const filters = [search, status, severity, scope]
const hasFilters = computed(() => filters.some(filter => filter.value))

const cells = computed(() => [
  { key: '', label: 'Todas', value: props.stats.total },
  { key: 'mine', label: 'Minhas', value: props.stats.mine },
  { key: 'unassigned', label: 'Sem responsável', value: props.stats.unassigned },
  { key: 'unacknowledged', label: 'Sem confirmação', value: props.stats.unacknowledged, tone: props.stats.unacknowledged ? 'bad' : undefined },
  { key: 'critical', label: 'Altas e críticas', value: props.stats.critical },
])

const lede = computed(() => {
  if (!props.stats.total) return 'Registe aqui o que os clientes reclamam e acompanhe cada caso até à resposta.'
  if (!props.stats.open) return 'Todas as reclamações têm resposta.'
  const late = props.stats.unacknowledged ? ` ${counted(props.stats.unacknowledged, 'espera', 'esperam')} confirmação há mais de 2 dias.` : ''
  return `${counted(props.stats.open, 'reclamação por responder', 'reclamações por responder')}.${late}`
})

function applyFilters() {
  window.clearTimeout(timer)
  filterError.value = ''
  router.get(route('complaints.index'), {
    search: search.value || undefined,
    status: status.value || undefined,
    severity: severity.value || undefined,
    scope: scope.value || undefined,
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

let timer
watch(filters, () => {
  window.clearTimeout(timer)
  timer = window.setTimeout(applyFilters, 300)
})
onBeforeUnmount(() => window.clearTimeout(timer))

// --- Records -----------------------------------------------------------------
const waiting = record => record.resolved_at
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

    <div>
      <StateCells v-model="scope" :items="cells" label="Filtrar por atenção" class="border-b-0" />
      <form class="pl-filter" role="search" @submit.prevent="applyFilters">
        <label for="complaint-search" class="pl-filter-prompt"><Search aria-hidden="true" /><span class="sr-only">Pesquisar reclamações</span></label>
        <BaseInput id="complaint-search" v-model="search" type="search" data-bare class="pl-filter-input" maxlength="200" placeholder="referência, assunto, cliente ou quem reclamou" />
        <BaseSelect v-model="severity" class="w-40" aria-label="Severidade">
          <option value="">Severidade</option>
          <option v-for="(item, key) in complaintSeverities" :key="key" :value="key">{{ item.label }}</option>
        </BaseSelect>
        <button v-if="hasFilters" type="button" class="ds-chip" @click="clearFilters">Limpar filtros <X class="h-3.5 w-3.5" aria-hidden="true" /></button>
      </form>
    </div>

    <div class="flex flex-wrap items-center justify-between gap-3">
      <div class="pl-tabs" role="group" aria-label="Vista">
        <button v-for="item in views" :key="item.value" type="button" class="pl-tab" :aria-pressed="view === item.value" @click="view = item.value">
          <component :is="item.icon" class="h-4 w-4" aria-hidden="true" /> {{ item.label }}
        </button>
      </div>
      <label v-if="view === 'register'" class="flex items-center gap-2 text-sm text-[var(--pl-muted)]">
        Estado
        <BaseSelect v-model="status" class="w-40" aria-label="Estado">
          <option value="">Todos</option>
          <option v-for="(stage, key) in complaintStages" :key="key" :value="key">{{ stage.label }}</option>
        </BaseSelect>
      </label>
    </div>

    <LaneBoard v-if="view === 'board'" :lanes="lanes" label="Reclamações por etapa" empty="Sem reclamações nesta etapa." @more="openLane">
      <template #default="{ record }">
        <RecordTicket :href="route('complaints.show', record.id)" :reference="record.reference" :title="record.title" :tone="record.is_late ? 'bad' : undefined">
          <template #badge><StatusChip :tone="complaintSeverities[record.severity]?.tone">{{ complaintSeverities[record.severity]?.label }}</StatusChip></template>
          <p class="text-xs text-[var(--pl-muted)]">{{ record.customer || record.reported_by_name }}</p>
          <template #meta>
            <span>{{ record.owner || 'Sem responsável' }}</span>
            <span :class="{ 'font-medium text-[var(--pl-bad)]': record.is_late }">{{ waiting(record) }}</span>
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
            <th scope="col" class="text-right">Espera</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="record in rows" :key="record.id">
            <td class="max-w-md !whitespace-normal">
              <Link :href="route('complaints.show', record.id)" class="font-medium hover:text-[var(--pl-accent-text)]">{{ record.title }}</Link>
              <span class="pl-num block text-xs text-[var(--pl-muted)]">{{ record.reference }}</span>
            </td>
            <td>{{ record.customer || record.reported_by_name }}</td>
            <td><StatusChip :tone="complaintSeverities[record.severity]?.tone">{{ complaintSeverities[record.severity]?.label }}</StatusChip></td>
            <td><StatusChip :tone="complaintStages[record.status]?.tone">{{ complaintStages[record.status]?.label }}</StatusChip></td>
            <td>{{ record.owner || 'Sem responsável' }}</td>
            <td><time class="pl-num" :datetime="record.received_at" :title="timeFromNow(record.received_at)">{{ formatDate(record.received_at) }}</time></td>
            <td class="text-right" :class="{ 'font-medium text-[var(--pl-bad)]': record.is_late }">{{ waiting(record) }}</td>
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
      <div class="pl-panel xl:col-span-2">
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
      <div class="grid gap-6">
        <div class="pl-panel">
          <div class="pl-panel-head"><h2 class="font-semibold">Tempo médio, último ano</h2></div>
          <dl class="pl-facts">
            <div class="pl-fact"><dt>Até confirmar a recepção</dt><dd class="pl-num text-lg font-semibold">{{ answerDays(performance.acknowledge_days) }}</dd></div>
            <div class="pl-fact"><dt>Até responder</dt><dd class="pl-num text-lg font-semibold">{{ answerDays(performance.answer_days) }}</dd></div>
          </dl>
        </div>
        <div class="pl-panel">
          <div class="pl-panel-head"><h2 class="font-semibold">Clientes que mais reclamam</h2></div>
          <ul v-if="performance.customers.length">
            <li v-for="customer in performance.customers" :key="customer.id" class="flex items-baseline justify-between gap-4 border-b border-[var(--pl-line)] px-4 py-3 text-sm last:border-b-0">
              <button type="button" class="ds-link text-left" @click="search = customer.name; view = 'register'">{{ customer.name }}</button>
              <span class="shrink-0 text-[var(--pl-muted)]">{{ customer.count }}{{ customer.open ? `, ${customer.open} por responder` : '' }}</span>
            </li>
          </ul>
          <p v-else class="p-4 text-sm text-[var(--pl-muted)]">Nenhuma reclamação do último ano está ligada a um cliente.</p>
        </div>
      </div>
    </section>
  </div>
</template>
