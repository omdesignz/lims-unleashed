<template>
  <div class="pl-page" data-template="queue">
    <PageHeader
      :crumbs="[{ title: 'Comercial' }, { title: 'Propostas' }]"
      :title="selectedTemplate ? `Propostas · ${selectedTemplate.name}` : 'Propostas'"
      :lede="lede"
    >
      <template #actions>
        <Link v-if="selectedTemplate" :href="route('vap-proposals.index')" class="ds-button ds-button-secondary">Todas as propostas</Link>
        <Link v-if="hasPermission('view_proposal_templates')" :href="route('vap-proposals.templates.index')" class="ds-button ds-button-quiet">Modelos</Link>
        <Link v-if="hasPermission('add_proposals')" :href="route('vap-proposals.create', { template_id: selectedTemplate?.id })" class="ds-button ds-button-primary">{{ $t('gestlab.general.labels.vap_proposals.create_new') }}</Link>
      </template>
    </PageHeader>

    <div class="mb-6">
      <StateCells :items="cells" :model-value="statusFilter" label="Filtrar estado das propostas" class="border-b-0" @update:model-value="chooseState" />
      <form class="pl-filter" role="search" @submit.prevent="applyFilters">
        <label for="proposal-search" class="pl-filter-prompt"><Search aria-hidden="true" /><span class="sr-only">Pesquisar</span></label>
        <BaseInput id="proposal-search" v-model="search" type="search" data-bare class="pl-filter-input" maxlength="100" placeholder="número, cliente ou código do cliente" @input="debouncedApplyFilters" />
        <button v-if="search || statusFilter !== 'all'" class="ds-chip" type="button" @click="resetFilters">Limpar filtros <XMarkIcon class="h-3.5 w-3.5" aria-hidden="true" /></button>
      </form>
    </div>

    <div class="mb-6 flex flex-wrap items-center justify-between gap-3">
      <div class="pl-tabs" role="group" aria-label="Vista">
        <button v-for="item in views" :key="item.value" type="button" class="pl-tab" :aria-pressed="view === item.value" @click="chooseView(item.value)">
          <component :is="item.icon" class="h-4 w-4" aria-hidden="true" /> {{ item.label }}
        </button>
      </div>
      <p v-if="laneFilter" class="text-sm text-[var(--pl-muted)]">A mostrar: <span class="font-medium text-[var(--pl-fg)]">{{ laneFilter }}</span></p>
    </div>

    <LaneBoard v-if="view === 'board'" :lanes="lanes" label="Propostas por etapa" empty="Sem propostas nesta etapa." @more="openLane">
      <template #default="{ record }">
        <RecordTicket :href="route('vap-proposals.show', record.id)" :reference="record.proposal_number" :title="record.customer?.name || 'Sem cliente'" :tone="record.signal ? 'bad' : undefined">
          <p class="pl-num text-base font-semibold">{{ formatCurrency(record.total) }}</p>
          <p v-if="record.signal" class="text-xs font-medium text-[var(--pl-bad)]">{{ followUpNote(record) }}</p>
          <p v-else-if="record.rejection_reason" class="line-clamp-2 text-xs text-[var(--pl-muted)]">{{ record.rejection_reason }}</p>
          <template #meta><span>{{ record.user?.name }}</span><span>{{ proposalDeadline(record) }}</span></template>
        </RecordTicket>
      </template>
    </LaneBoard>

    <section v-else-if="view === 'performance'" class="grid items-start gap-6 xl:grid-cols-3" aria-label="Desempenho comercial">
      <div class="pl-panel xl:col-span-2">
        <div class="pl-panel-head"><h2 class="font-semibold">Proposto e aceite por mês</h2></div>
        <div class="p-4"><PlanoChart kind="column" label="Valor proposto e aceite por mês" :categories="performanceChart.categories" :series="performanceChart.series" format="currency" :height="300" empty-text="Sem propostas nos últimos seis meses." /></div>
      </div>
      <div class="grid gap-6">
        <div class="pl-panel">
          <div class="pl-panel-head"><h2 class="font-semibold">Últimos seis meses</h2></div>
          <dl class="pl-facts">
            <div class="pl-fact"><dt>Taxa de aceitação</dt><dd class="pl-num text-lg font-semibold">{{ performance.rate == null ? '—' : `${formatQuantity(performance.rate)}%` }}</dd></div>
            <div class="pl-fact"><dt>Decisões</dt><dd>{{ performance.decided ? `${counted(performance.accepted, 'aceite')} em ${counted(performance.decided, 'decisão', 'decisões')}` : 'Nenhuma' }}</dd></div>
            <div class="pl-fact"><dt>Valor aceite</dt><dd class="pl-num">{{ formatCurrency(performance.accepted_value) }}</dd></div>
            <div class="pl-fact"><dt>Até à decisão</dt><dd>{{ performance.decision_days == null ? '—' : `${counted(performance.decision_days, 'dia')} em média` }}</dd></div>
          </dl>
        </div>
      </div>
      <div class="pl-panel xl:col-span-3">
        <div class="pl-panel-head"><h2 class="font-semibold">Porque perdemos</h2></div>
        <ul v-if="performance.reasons.length">
          <li v-for="lost in performance.reasons" :key="lost.id" class="grid gap-1 border-b border-[var(--pl-line)] p-4 last:border-b-0 sm:grid-cols-[minmax(0,16rem)_minmax(0,1fr)_auto] sm:gap-6">
            <span><Link :href="route('vap-proposals.show', lost.id)" class="pl-num font-medium hover:text-[var(--pl-accent-text)]">{{ lost.number }}</Link><span class="block text-xs text-[var(--pl-muted)]">{{ lost.customer }}</span></span>
            <span class="text-sm">{{ lost.reason }}</span>
            <span class="pl-num text-sm">{{ formatCurrency(lost.total) }}</span>
          </li>
        </ul>
        <p v-else class="p-4 text-sm text-[var(--pl-muted)]">Nenhum cliente deixou um motivo de rejeição neste período.</p>
      </div>
    </section>

    <section v-else class="pl-panel" aria-label="Propostas">
      <DataTable v-if="proposals.data.length">
        <thead>
          <tr>
            <th scope="col">{{ $t('gestlab.general.labels.vap_proposals.table.proposal_no') }}</th>
            <th scope="col">{{ $t('gestlab.general.labels.vap_proposals.table.customer') }}</th>
            <th scope="col">{{ $t('gestlab.general.labels.vap_proposals.table.department') }}</th>
            <th scope="col">{{ $t('gestlab.general.labels.vap_proposals.table.status') }}</th>
            <th scope="col">{{ $t('gestlab.general.labels.vap_proposals.table.expiry') }}</th>
            <th scope="col" class="text-right">{{ $t('gestlab.general.labels.vap_proposals.table.total') }}</th>
            <th scope="col"><span class="sr-only">{{ $t('gestlab.general.labels.vap_proposals.table.actions') }}</span></th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="proposal in proposals.data" :key="proposal.id">
            <td>
              <Link :href="route('vap-proposals.show', proposal.id)" class="pl-num font-medium hover:text-[var(--pl-accent-text)]">{{ proposal.proposal_number }}</Link>
              <span class="pl-num block text-xs text-[var(--pl-muted)]">{{ formatDate(proposal.created_at) }}</span>
            </td>
            <td>
              {{ proposal.customer?.name || '—' }}
              <span v-if="proposal.customer?.code" class="block text-xs text-[var(--pl-muted)]">{{ proposal.customer.code }}</span>
            </td>
            <td>
              {{ proposal.department?.name || '—' }}
              <span v-if="proposal.template" class="block max-w-48 break-words text-xs text-[var(--pl-muted)]" :title="proposal.template.name">{{ proposal.template.name }}</span>
            </td>
            <td>
              <StatusChip :tone="proposalState(proposal).tone">{{ proposalState(proposal).label }}</StatusChip>
              <span v-if="proposal.signal && proposal.signal !== 'expiring'" class="mt-1 block text-xs text-[var(--pl-bad)]">{{ followUpNote(proposal) }}</span>
            </td>
            <td>
              <span class="pl-num">{{ proposal.expiry_date ? formatDate(proposal.expiry_date) : '—' }}</span>
              <span v-if="!['ACCEPTED', 'REJECTED'].includes(proposal.status)" :class="['block text-xs', proposal.days_until_expiry !== null && proposal.days_until_expiry <= 5 ? 'text-[var(--pl-bad)]' : 'text-[var(--pl-muted)]']">{{ expiryLabel(proposal.days_until_expiry) }}</span>
            </td>
            <td class="pl-num text-right">
              {{ formatCurrency(proposal.total) }}
              <span class="block text-xs text-[var(--pl-muted)]">{{ proposal.items_count }} {{ proposal.items_count === 1 ? $t('gestlab.general.labels.vap_proposals.row.single_item') : $t('gestlab.general.labels.vap_proposals.row.multiple_items') }}</span>
            </td>
            <td class="text-right">
              <div class="flex justify-end gap-1">
                <Link v-if="hasPermission('add_proposals')" :href="route('vap-proposals.create', { from: proposal.id })" class="ds-table-action" title="Duplicar" :aria-label="`Duplicar ${proposal.proposal_number}`"><Copy class="h-4 w-4" aria-hidden="true" /></Link>
                <Link v-if="canRevise(proposal)" :href="route('vap-proposals.edit', proposal.id)" class="ds-table-action" :aria-label="`${$t('gestlab.general.labels.vap_proposals.row.revise')} ${proposal.proposal_number}`"><PencilSquareIcon class="h-4 w-4" aria-hidden="true" /></Link>
                <a v-if="proposal.has_document" :href="route('vap-proposals.download.pdf', proposal.id)" class="ds-table-action" :aria-label="`${$t('gestlab.general.labels.vap_proposals.row.download_pdf')} ${proposal.proposal_number}`"><ArrowDownTrayIcon class="h-4 w-4" aria-hidden="true" /></a>
                <button v-if="canDelete(proposal)" type="button" title="Arquivar" class="ds-table-action ds-table-action-danger" :disabled="archive.processing.value" :aria-label="`${$t('gestlab.general.labels.vap_proposals.row.delete')} ${proposal.proposal_number}`" @click="confirmDelete(proposal)"><TrashIcon class="h-4 w-4" aria-hidden="true" /></button>
              </div>
            </td>
          </tr>
        </tbody>
      </DataTable>
      <div v-else class="ds-empty-state m-4 grid justify-items-start gap-2 p-6">
        <span class="pl-k">{{ search || statusFilter !== 'all' ? 'Nenhuma proposta neste filtro' : $t('gestlab.general.labels.vap_proposals.empty_state.title') }}</span>
        <p class="text-sm text-[var(--pl-muted)]">{{ search || statusFilter !== 'all' ? 'Experimente outro termo ou estado.' : $t('gestlab.general.labels.vap_proposals.empty_state.description') }}</p>
        <Link v-if="hasPermission('add_proposals') && !search && statusFilter === 'all'" :href="route('vap-proposals.create', { template_id: selectedTemplate?.id })" class="ds-button ds-button-primary mt-2">{{ $t('gestlab.general.labels.vap_proposals.create_first') }}</Link>
      </div>
      <Pagination
        v-if="proposals.data.length"
        :links="proposals.links"
        :from="proposals.from"
        :to="proposals.to"
        :total="proposals.total"
        :current_page="proposals.current_page"
        :last_page="proposals.last_page"
      />
    </section>

    <ArchiveMutationFeedback :processing="archive.processing.value" :message="archive.message.value" :failed="archive.failed.value" @refresh="router.reload()" />
    <ConfirmationModal :show="showDeleteModal" :closeable="!archive.processing.value" @close="showDeleteModal = false">
      <template #title>{{ $t('gestlab.general.labels.vap_proposals.delete.title') }}</template>
      <template #content>
        <div class="grid gap-3 text-sm">
          <p>{{ $t('gestlab.general.labels.vap_proposals.delete.message', { number: selectedProposal?.proposal_number }) }}</p>
          <p class="font-medium text-[var(--pl-bad)]">{{ $t('gestlab.general.labels.vap_proposals.delete.warning') }}</p>
        </div>
      </template>
      <template #footer>
        <button type="button" class="ds-button ds-button-secondary" :disabled="archive.processing.value" @click="showDeleteModal = false">Cancelar</button>
        <button type="button" class="ds-button ds-button-danger" :disabled="archive.processing.value || !selectedProposal" @click="deleteProposal">
          {{ archive.processing.value ? 'A arquivar…' : 'Arquivar proposta' }}
        </button>
      </template>
    </ConfirmationModal>
  </div>
</template>

<script setup>
import { computed, ref, onScopeDispose } from 'vue'
import { usePermission } from '@/Composables/usePermissions'
import { counted, formatCurrency, formatDate, formatQuantity } from '@/Utils/presentation.mjs'
import { Link, router } from '@inertiajs/vue3'
import { Columns3, Copy, Rows3, Search, TrendingUp, Download as ArrowDownTrayIcon, SquarePen as PencilSquareIcon, Trash2 as TrashIcon, X as XMarkIcon } from '@lucide/vue'
import debounce from 'lodash-es/debounce.js'
import { trans } from 'laravel-vue-i18n'
import Pagination from '@/Components/pagination.vue'
import ConfirmationModal from '@/Components/dialog-modal.vue'
import ArchiveMutationFeedback from '@/Components/archive-mutation-feedback.vue'
import LaneBoard from '@/Components/plano/LaneBoard.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import PlanoChart from '@/Components/plano/PlanoChart.vue'
import RecordTicket from '@/Components/plano/RecordTicket.vue'
import StateCells from '@/Components/plano/StateCells.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import { useRecordArchive } from '@/Composables/useRecordArchive'
import { followUpNote, proposalDeadline, proposalState, stages } from '@/Support/proposals.mjs'

/**
 * The commercial pipeline of the active laboratory: what waits to be sent, what waits on
 * the customer and needs a word, and what was won or lost.
 */
const props = defineProps({
  proposals: { type: Object, required: true },
  filters: { type: Object, default: () => ({}) },
  stats: { type: Object, required: true },
  board: { type: Object, required: true },
  performance: { type: Object, required: true },
  selectedTemplate: { type: Object, default: null },
})

const { hasPermission } = usePermission()
const search = ref(props.filters.search || '')
const statusFilter = ref(props.filters.status || 'all')
const showDeleteModal = ref(false)
const selectedProposal = ref(null)
const archive = useRecordArchive({
  destroyUrl: ids => route('vap-proposals.destroy', ids[0]),
  onSuccess: () => {
    showDeleteModal.value = false
    selectedProposal.value = null
  },
})

const cells = computed(() => [
  { key: 'all', label: 'Todas', value: props.stats.total },
  { key: 'READY', label: 'Por enviar', value: props.stats.ready },
  { key: 'WAITING', label: 'Em decisão', value: props.stats.waiting },
  { key: 'FOLLOW_UP', label: 'A acompanhar', value: props.stats.follow_up, tone: props.stats.follow_up ? 'bad' : undefined },
  { key: 'ACCEPTED', label: 'Aceites', value: props.stats.accepted },
  { key: 'REJECTED', label: 'Rejeitadas', value: props.stats.rejected },
  { key: 'EXPIRED', label: 'Expiradas', value: props.stats.expired },
])

const lede = computed(() => {
  const open = props.stats.ready + props.stats.waiting
  if (!open) return props.stats.total ? 'Nenhuma proposta em aberto.' : 'Prepare aqui as propostas e acompanhe-as até à decisão do cliente.'
  const attention = props.stats.follow_up ? ` ${counted(props.stats.follow_up, 'precisa', 'precisam')} de seguimento.` : ''
  return `${counted(open, 'proposta em aberto', 'propostas em aberto')}, no valor de ${formatCurrency(props.stats.open_value)}.${attention}`
})

// --- Views: the board shows every stage, so choosing a state opens the list -------
const views = [
  { value: 'board', label: 'Quadro', icon: Columns3 },
  { value: 'list', label: 'Lista', icon: Rows3 },
  { value: 'performance', label: 'Desempenho', icon: TrendingUp },
]
const view = ref(statusFilter.value === 'all' ? 'board' : 'list')
const lanes = computed(() => Object.entries(stages).map(([key, stage]) => ({
  key, ...stage, ...props.board[key], note: formatCurrency(props.board[key]?.value ?? 0),
})))
const monthName = new Intl.DateTimeFormat('pt', { month: 'short', timeZone: 'UTC' })
const performanceChart = computed(() => ({
  categories: props.performance.months.map(({ month }) => monthName.format(new Date(`${month}-15T12:00:00Z`)).replace('.', '')),
  series: [
    { name: 'Proposto', data: props.performance.months.map(({ offered }) => offered), tone: 'neutral' },
    { name: 'Aceite', data: props.performance.months.map(({ accepted }) => accepted), tone: 'ok' },
  ],
}))

const chooseState = (state) => {
  statusFilter.value = state
  view.value = 'list'
  applyFilters()
}

const chooseView = (value) => {
  view.value = value
  if (value === 'board' && statusFilter.value !== 'all') {
    statusFilter.value = 'all'
    applyFilters()
  }
}

// Lanes without a cell of their own say their name beside the view switch.
const laneFilter = computed(() => view.value === 'list' ? Object.values(stages).find(({ filter }) => filter === statusFilter.value && !cells.value.some(({ key }) => key === filter))?.label : '')

const openLane = lane => chooseState(lane.filter)

const applyFilters = () => {
  debouncedApplyFilters.cancel()
  router.get(route('vap-proposals.index'), {
    search: search.value || undefined,
    status: statusFilter.value,
    template_id: props.selectedTemplate?.id || undefined,
    period: props.filters.period || undefined,
  }, {
    preserveState: true,
    preserveScroll: true,
    replace: true,
  })
}

const debouncedApplyFilters = debounce(applyFilters, 400)

onScopeDispose(() => debouncedApplyFilters.cancel())

const resetFilters = () => {
  search.value = ''
  statusFilter.value = 'all'
  applyFilters()
}

const expiryLabel = (days) => {
  if (days === null || days === undefined) {
    return trans('gestlab.general.labels.vap_proposals.expiry.undefined')
  }

  if (days < 0) {
    const overdueDays = Math.abs(days)
    return trans('gestlab.general.labels.vap_proposals.expiry.overdue', {
      days: overdueDays,
      unit: overdueDays === 1
        ? trans('gestlab.general.labels.vap_proposals.expiry.one_day')
        : trans('gestlab.general.labels.vap_proposals.expiry.days'),
    })
  }

  return `${days} ${days === 1 ? trans('gestlab.general.labels.vap_proposals.expiry.one_day_left') : trans('gestlab.general.labels.vap_proposals.expiry.days_left')}`
}

const canRevise = (proposal) => proposal.can_revise === true

const canDelete = (proposal) => proposal.can_archive === true

const confirmDelete = (proposal) => {
  if (archive.processing.value) return
  selectedProposal.value = proposal
  showDeleteModal.value = true
}

const deleteProposal = () => {
  if (!selectedProposal.value || archive.processing.value) return
  showDeleteModal.value = false
  archive.submit('delete', [selectedProposal.value.id])
}
</script>
