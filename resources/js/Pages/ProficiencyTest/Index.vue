<script setup>
import { computed, ref, watch } from 'vue'
import { Head, Link, router, useForm } from '@inertiajs/vue3'
import { Archive, ArchiveRestore, ClipboardList, Columns3, Pencil, Plus, Rows3, Search, TrendingUp, X } from '@lucide/vue'
import ConfirmDialog from '@/Components/confirm-dialog.vue'
import Pagination from '@/Components/pagination.vue'
import LaneBoard from '@/Components/plano/LaneBoard.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import PlanoChart from '@/Components/plano/PlanoChart.vue'
import RecordTicket from '@/Components/plano/RecordTicket.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import { useConfirmation } from '@/Composables/useConfirmation'
import Layout from '@/Shared/Layouts/Layout.vue'
import { deadlineLabel, outcomesByYear, outcomeTones, planGaps, roundLabels, scoring, showScore, stageOrder, stages } from '@/Utils/proficiencyRound.mjs'
import { counted, formatDate } from '@/Utils/presentation.mjs'
import ParameterRecord from './partials/ParameterRecord.vue'
import ParticipationPlan from './partials/ParticipationPlan.vue'
import ProgrammeForm from './partials/ProgrammeForm.vue'

defineOptions({ layout: Layout })

const props = defineProps({
  record: { type: Object, required: true },
  board: { type: Object, default: () => ({}) },
  performance: { type: Array, default: () => [] },
  summary: { type: Object, required: true },
  plan: { type: Array, default: () => [] },
  planSuggestions: { type: Array, default: () => [] },
  team: { type: Array, default: () => [] },
  contextLabId: { type: Number, default: null },
  laboratory: { type: String, default: '' },
  editor: { type: Object, default: null },
  query: { type: [Object, Array], default: () => ({}) },
  statusOptions: { type: Array, default: () => [] },
  schemeOptions: { type: Array, default: () => [] },
  roleOptions: { type: Array, default: () => [] },
  charts: { type: Object, default: () => ({}) },
  permissions: { type: Object, default: () => ({}) },
})

const { decision, confirm } = useConfirmation()
const records = computed(() => props.record?.data ?? [])
const query = Array.isArray(props.query) ? {} : props.query

// --- Filters -----------------------------------------------------------------
const filters = useForm({ search: query.search || '', status: query.status || '', scheme_type: query.scheme_type || '', filter: query.filter || '' })
const archived = computed(() => filters.filter === 'trashed')
const hasFilters = computed(() => Boolean(filters.search || filters.status || filters.scheme_type || filters.filter))

watch(() => [filters.search, filters.status, filters.scheme_type, filters.filter], (_, __, onCleanup) => {
  const timer = window.setTimeout(() => router.get(route('proficiency_tests.index'), filters.data(), { preserveState: true, preserveScroll: true, replace: true }), 250)
  onCleanup(() => window.clearTimeout(timer))
})

function clearFilters() {
  Object.assign(filters, { search: '', status: '', scheme_type: '', filter: '' })
}

// --- Views -------------------------------------------------------------------
const views = [
  { value: 'plan', label: 'Plano', icon: ClipboardList },
  { value: 'board', label: 'Quadro', icon: Columns3 },
  { value: 'performance', label: 'Desempenho', icon: TrendingUp },
  { value: 'register', label: 'Registo', icon: Rows3 },
]
const view = ref(query.view === 'plan' ? 'plan' : filters.status || archived.value ? 'register' : 'board')
const lanes = computed(() => stageOrder.map(key => ({ key, label: stages[key].label, note: stages[key].note, count: 0, records: [], ...props.board[key] })))
const years = computed(() => outcomesByYear(props.performance))
const warned = computed(() => props.performance.filter(parameter => parameter.alert))
const gaps = computed(() => planGaps(props.plan))
const activePlan = computed(() => props.plan.filter(entry => entry.active))
const counts = computed(() => ({ plan: gaps.value.length, performance: warned.value.length }))

function openLane(lane) {
  filters.status = lane.key
  view.value = 'register'
}

function toggleArchived() {
  filters.filter = filters.filter === 'trashed' ? '' : 'trashed'
}

const next = computed(() => ['planned', 'in_progress'].flatMap(key => props.board[key]?.records ?? [])
  .filter(round => round.deadline_date).sort((a, b) => a.deadline_date.localeCompare(b.deadline_date))[0])
const lede = computed(() => {
  if (!props.record.meta.total && !hasFilters.value) return 'Registe cada ronda em que o laboratório participa ou que organiza. As pontuações e a evolução de cada parâmetro saem daqui.'
  const open = props.record.meta.total - props.summary.closed
  const attention = props.summary.attention ? `${counted(props.summary.attention, 'ronda pede', 'rondas pedem')} atenção.` : 'Nenhuma pede atenção.'
  const planned = gaps.value.length ? ` ${counted(gaps.value.length, 'parâmetro do plano por programar', 'parâmetros do plano por programar')}.` : ''
  const deadline = next.value ? ` Próximo prazo: ${next.value.round_reference}, ${formatDate(next.value.deadline_date)}.` : ''
  return `${counted(open, 'ronda aberta', 'rondas abertas')}. ${attention}${deadline}${planned}`
})

// --- Editing -----------------------------------------------------------------
const editing = ref(null)
const chosen = ref([])
if (props.editor) openEdit(props.editor)

function openEdit(item, lines = []) {
  editing.value = item
  chosen.value = lines
}

function closeEditor() {
  editing.value = null
  if (!props.editor) return
  router.replace({ url: route('proficiency_tests.index', query), props: current => ({ ...current, editor: null }), preserveScroll: true, preserveState: true })
}

async function destroy(item) {
  if (!await confirm({ title: 'Arquivar a ronda?', description: `${item.name} sai do quadro e das contas de desempenho. Pode ser reactivada.`, confirm: 'Arquivar', variant: 'warning' })) return
  router.post(item.links.delete_path, { recordIds: [item.id] }, { preserveScroll: true })
}

function restore(item) {
  router.post(item.links.restore_path, { recordIds: [item.id] }, { preserveScroll: true })
}
</script>

<template>
  <div class="pl-page space-y-6" data-template="queue">
    <Head title="Ensaios de proficiência" />
    <ConfirmDialog v-if="decision" v-bind="decision" />
    <PageHeader :trail="[{ title: 'Ensaios de proficiência' }]" title="Ensaios de proficiência" :lede="lede">
      <template v-if="permissions.add" #actions>
        <button type="button" class="ds-button ds-button-primary" @click="openEdit({})"><Plus aria-hidden="true" /> Nova ronda</button>
      </template>
    </PageHeader>

    <div class="flex flex-wrap items-center justify-between gap-3">
      <div class="pl-tabs" role="group" aria-label="Vista">
        <button v-for="item in views" :key="item.value" type="button" class="pl-tab" :aria-pressed="view === item.value" @click="view = item.value">
          <component :is="item.icon" class="h-4 w-4" aria-hidden="true" /> {{ item.label }}
          <span v-if="counts[item.value]" class="pl-num text-[var(--pl-bad)]">{{ counts[item.value] }}</span>
        </button>
      </div>
      <button v-if="view === 'register'" type="button" class="pl-tab" :aria-pressed="filters.filter === 'trashed'" @click="toggleArchived"><Archive class="h-4 w-4" aria-hidden="true" /> Arquivadas</button>
    </div>

    <form v-if="['board', 'register'].includes(view)" class="pl-filter border-b border-[var(--pl-line)]" role="search" @submit.prevent>
      <label for="round-search" class="pl-filter-prompt"><Search aria-hidden="true" /><span class="sr-only">Pesquisar rondas</span></label>
      <BaseInput id="round-search" v-model="filters.search" type="search" data-bare class="pl-filter-input" maxlength="255" placeholder="programa, provedor ou referência" />
      <BaseSelect v-model="filters.scheme_type" class="w-52" aria-label="Tipo de ensaio">
        <option value="">Todos os tipos</option>
        <option v-for="value in schemeOptions" :key="value" :value="value">{{ roundLabels[value] }}</option>
      </BaseSelect>
      <BaseSelect v-if="view === 'register'" v-model="filters.status" class="w-40" aria-label="Etapa">
        <option value="">Todas as etapas</option>
        <option v-for="value in statusOptions" :key="value" :value="value">{{ roundLabels[value] }}</option>
      </BaseSelect>
      <button v-if="hasFilters" type="button" class="ds-chip" @click="clearFilters">Limpar filtros <X class="h-3.5 w-3.5" aria-hidden="true" /></button>
    </form>

    <LaneBoard v-if="view === 'board'" :lanes="lanes" label="Rondas por etapa" empty="Sem rondas nesta etapa." @more="openLane">
      <template #default="{ record: round, lane }">
        <RecordTicket :href="route('proficiency_tests.show', round.id)" :reference="round.round_reference" :title="round.name" :tone="round.needs_action || (round.deadline_state === 'overdue' && ['planned', 'in_progress'].includes(lane.key)) ? 'bad' : undefined">
          <template #badge>
            <StatusChip v-if="round.outcome && round.outcome !== 'pending'" :tone="outcomeTones[round.outcome]">{{ roundLabels[round.outcome] }}</StatusChip>
            <StatusChip v-else-if="round.role === 'organizer'">Organizamos</StatusChip>
          </template>
          <p class="text-xs text-[var(--pl-muted)]">{{ round.provider_name }}</p>
          <p v-if="round.needs_action" class="text-xs font-medium text-[var(--pl-bad)]">{{ round.role === 'organizer' ? 'Falta escrever o que foi feito' : 'Seguimento por concluir' }}</p>
          <template #meta>
            <span>{{ round.role === 'organizer' ? counted(round.participant_count, 'participante', 'participantes') : counted(round.parameter_count, 'parâmetro', 'parâmetros') }}</span>
            <span v-if="round.worst_score !== null" class="pl-num" title="Pontuação mais afastada">{{ scoring[round.scoring_method]?.symbol }} {{ showScore(round.worst_score) }}</span>
            <span v-else :class="{ 'font-medium text-[var(--pl-bad)]': round.deadline_state === 'overdue' }">{{ round.deadline_state === 'on_track' ? formatDate(round.deadline_date) : deadlineLabel(round) }}</span>
          </template>
        </RecordTicket>
      </template>
    </LaneBoard>

    <ParticipationPlan v-else-if="view === 'plan'" :entries="plan" :suggestions="planSuggestions" :team="team" :context-lab-id="contextLabId"
      :can-plan="Boolean(permissions.plan)" :can-schedule="Boolean(permissions.add)" @schedule="openEdit({}, $event)" />

    <section v-else-if="view === 'performance'" class="grid gap-8" aria-label="Desempenho por parâmetro">
      <p v-if="!performance.length" class="ds-empty-state p-6 text-sm">A evolução aparece aqui depois da primeira ronda com resultados deste laboratório.</p>
      <template v-else>
        <ul class="pl-panel">
          <ParameterRecord v-for="parameter in performance" :key="parameter.name" :parameter="parameter" />
        </ul>
        <section class="pl-panel" aria-labelledby="years-title">
          <header class="pl-panel-head"><h2 id="years-title" class="pl-k">Resultados por ano</h2></header>
          <div class="p-5">
            <PlanoChart kind="column" label="Resultados por ano e avaliação" :categories="years.map(({ year }) => year)" :height="220"
              :series="[{ name: 'Satisfatório', tone: 'ok', data: years.map(year => year.satisfactory) }, { name: 'Questionável', tone: 'warn', data: years.map(year => year.questionable) }, { name: 'Insatisfatório', tone: 'bad', data: years.map(year => year.unsatisfactory) }]" />
          </div>
        </section>
      </template>
    </section>

    <section v-else class="pl-panel" aria-label="Registo de rondas">
      <DataTable v-if="records.length">
        <thead>
          <tr>
            <th scope="col">Ronda</th><th scope="col">Provedor</th><th scope="col">Etapa</th><th scope="col">Prazo</th><th scope="col">Resultado</th>
            <th scope="col"><span class="sr-only">Acções</span></th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="item in records" :key="item.id">
            <td class="max-w-md !whitespace-normal">
              <span v-if="item.deleted" class="font-medium">{{ item.name }}</span>
              <Link v-else :href="route('proficiency_tests.show', item.id)" class="font-medium hover:text-[var(--pl-accent-text)]">{{ item.name }}</Link>
              <span class="pl-num block text-xs text-[var(--pl-muted)]">{{ item.round_reference }}</span>
            </td>
            <td class="!whitespace-normal">{{ item.provider_name || '—' }}<span v-if="item.role === 'organizer'" class="block text-xs text-[var(--pl-muted)]">Organizada por nós</span></td>
            <td><StatusChip :tone="stages[item.status]?.tone">{{ roundLabels[item.status] }}</StatusChip></td>
            <td><time class="pl-num" :datetime="item.deadline_date">{{ formatDate(item.deadline_date) }}</time><span class="block text-xs" :class="item.deadline_state === 'overdue' ? 'font-medium text-[var(--pl-bad)]' : 'text-[var(--pl-muted)]'">{{ deadlineLabel(item) }}</span></td>
            <td><StatusChip :tone="outcomeTones[item.outcome]">{{ roundLabels[item.outcome] || roundLabels.pending }}</StatusChip></td>
            <td class="text-right">
              <div class="flex justify-end gap-1">
                <button v-if="permissions.edit && !item.deleted && item.status !== 'closed'" type="button" class="ds-icon-button" :aria-label="`Editar ${item.name}`" @click="openEdit(item)"><Pencil aria-hidden="true" /></button>
                <button v-if="permissions.delete && !item.deleted" type="button" class="ds-icon-button" :aria-label="`Arquivar ${item.name}`" @click="destroy(item)"><Archive aria-hidden="true" /></button>
                <button v-if="permissions.restore && item.deleted" type="button" class="ds-icon-button" :aria-label="`Reactivar ${item.name}`" @click="restore(item)"><ArchiveRestore aria-hidden="true" /></button>
              </div>
            </td>
          </tr>
        </tbody>
      </DataTable>
      <div v-else class="grid justify-items-start gap-3 p-6" role="status">
        <h2 class="font-semibold">{{ archived ? 'Sem rondas arquivadas' : hasFilters ? 'Nenhuma ronda corresponde a estes filtros' : 'Ainda não há rondas' }}</h2>
        <button v-if="hasFilters" type="button" class="ds-button ds-button-secondary" @click="clearFilters">Limpar filtros</button>
      </div>
      <Pagination v-if="record.meta.last_page > 1" v-bind="record.meta" preserve-state />
    </section>

    <ProgrammeForm v-if="editing" :round="editing.id ? editing : null" :plan="activePlan" :chosen="chosen" :team="team" :laboratory="laboratory" @close="closeEditor" />
  </div>
</template>
