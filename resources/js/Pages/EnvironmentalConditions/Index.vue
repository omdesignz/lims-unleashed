<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { Head, Link, router, useForm } from '@inertiajs/vue3'
import { Archive, ArrowRight, ClipboardList, Download, History, MapPinPlus, Pencil, Plus, Search, ThermometerSun, X } from '@lucide/vue'
import BaseInput from '@/Components/base/BaseInput.vue'
import BaseSelect from '@/Components/base/BaseSelect.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import Sparkline from '@/Components/plano/Sparkline.vue'
import StateCells from '@/Components/plano/StateCells.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import ConfirmDialog from '@/Components/confirm-dialog.vue'
import Pagination from '@/Components/pagination.vue'
import SlideOver from '@/Components/slide-over.vue'
import { useFileDownload } from '@/Composables/useFileDownload'
import { usePermission } from '@/Composables/usePermissions'
import Layout from '@/Shared/Layouts/Layout.vue'
import { band, canMeasureAt, channels, configured, currentSchedule, dueForRound, followUpStates, frequency, nextRoundPoint, outside, place, pointState, trendFor } from '@/Support/environment.mjs'
import { counted, formatDate, formatQuantity, laboratoryInstant, laboratoryTimeZone, timeFromNow } from '@/Utils/presentation.mjs'
import ReadingForm from './ReadingForm.vue'
import PlanForm from './PlanForm.vue'
import PointTrend from './PointTrend.vue'
import DeviationQueue from './DeviationQueue.vue'

defineOptions({ layout: Layout })
const props = defineProps({
  conditions: Object, filters: Object, stats: Object,
  areas: { type: Array, default: () => [] },
  plans: { type: Array, default: () => [] },
  team: { type: Array, default: () => [] },
  deviations: { type: Object, required: true },
  period: { type: Number, default: 30 },
  contextLabId: Number, canSign: Boolean,
})
const { hasPermission } = usePermission()
const downloads = useFileDownload()
const canAdd = computed(() => props.canSign && hasPermission('add_temperatures'))
const canEdit = computed(() => props.canSign && hasPermission("edit_temperatures"))
const canArchive = computed(() => props.canSign && hasPermission('delete_temperatures'))
const canManage = item => canEdit.value && (!item?.plan?.equipment_required || hasPermission('view_iequipments'))

const states = {
  critical: { label: 'Fora dos limites', tone: 'bad' },
  pending: { label: 'Sem avaliação completa', tone: 'neutral' },
  within_limits: { label: 'Dentro dos limites', tone: 'ok' },
}
const areaStates = {
  ...states,
  open: { label: 'Desvio em aberto', tone: 'bad' },
  first: { label: 'Primeira leitura', tone: 'wait' },
  late: { label: 'Leitura em falta', tone: 'wait' },
  paused: { label: 'Suspenso', tone: 'neutral' },
  unavailable: { label: 'Instrumento indisponível', tone: 'bad' },
  idle: { label: 'Sem seguimento', tone: 'neutral' },
}
const measurementFields = channels.map(field => ({ ...field, key: field.value }))
const limitFields = channels.flatMap(field => [
  { key: field.min, label: field.label + ' mínima', unit: field.unit },
  { key: field.max, label: field.label + ' máxima', unit: field.unit },
])
const numbers = [...measurementFields, ...limitFields]
const fieldNames = {
  area: 'Área', location: 'Localização', recorded_at: 'Data e hora', notes: 'Observações', status: 'Avaliação',
  ...Object.fromEntries(numbers.map(item => [item.key, item.label + ' (' + item.unit + ')'])),
}
const events = { archived: 'Leitura arquivada', created: 'Leitura registada', updated: 'Leitura corrigida' }
const stamp = new Intl.DateTimeFormat('pt-AO', { timeZone: laboratoryTimeZone, dateStyle: 'medium', timeStyle: 'medium' })
const day = new Intl.DateTimeFormat('pt-AO', { timeZone: laboratoryTimeZone, day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' })
function display(key, value) {
  if (value == null || value === '') return '—'
  if (key === 'status') return states[value]?.label ?? 'Por avaliar'
  if (key === 'recorded_at') return stamp.format(laboratoryInstant(value))
  return numbers.some(field => field.key === key) ? formatQuantity(value) : value
}

const search = ref(props.filters.search ?? '')
const status = computed(() => props.filters.status ?? '')
const from = ref(props.filters.from ?? '')
const to = ref(props.filters.to ?? '')
const board = ref(null)
const register = ref(null)
const detail = ref(null)
const filtered = computed(() => Boolean(props.filters.search || status.value || props.filters.from || props.filters.to || props.filters.area || props.filters.plan_id || props.filters.equipment_id || props.filters.reading))
const query = (changes = {}) => {
  const values = {
    ...props.filters, search: search.value.trim(), status: status.value, from: from.value, to: to.value,
    period: props.period === 30 ? '' : props.period, ...changes,
  }
  return Object.fromEntries(Object.entries(values).filter(([, value]) => value))
}
function visit(changes = {}, focus = null) {
  router.get(route('environmental-conditions.index'), query(changes), {
    preserveState: true, preserveScroll: true, replace: true,
    onSuccess: () => nextTick(() => (focus?.value ?? focus)?.scrollIntoView?.({ block: 'start' })),
  })
}
function clearFilters(changes = {}, focus = null) {
  search.value = from.value = to.value = ''
  visit({ search: '', status: '', from: '', to: '', area: '', plan_id: '', manual: '', reading: '', equipment_id: '', ...changes }, focus)
}
const exportReadings = () => downloads.download(route('environmental-conditions.export', query({ period: '' })))
const stateCells = computed(() => [
  { key: '', label: 'Leituras activas', value: props.stats.total },
  { key: 'unresolved', label: 'Desvios por tratar', value: props.deviations.total, tone: 'bad' },
  { key: 'pending', label: 'Por avaliar', value: props.stats.pending },
  { key: 'within_limits', label: states.within_limits.label, value: props.stats.within_limits },
])

const planning = ref(null)
const writing = ref(null)
const timeline = ref(null)
const archiving = ref(null)
const archive = useForm({ reason: '', revision: '', context_lab_id: props.contextLabId })
const group = ref('all')
const pointSearch = ref('')
const expanded = ref(false)
const clock = ref(new Date())
let minuteTimer
onMounted(() => {
  minuteTimer = setInterval(() => { clock.value = new Date() }, 30000)
  if (filtered.value) {
    requestAnimationFrame(() => (detail.value ?? register.value)?.scrollIntoView({ block: 'start' }))
  }
})
onBeforeUnmount(() => clearInterval(minuteTimer))
const schedule = computed(() => currentSchedule(props.plans, clock.value))

function monitor(item, plan = null) {
  const limits = plan?.limits ?? item?.limits ?? {}
  const visible = channels.filter(field => configured(limits, field) || item?.latest?.[field.value] != null)
  const primary = visible.find(field => outside({ ...item?.limits, ...item?.latest }, field)) ?? visible[0] ?? channels[0]
  const data = {
    readings: 0, excursions: 0, trend: [], ...item,
    area: plan?.area ?? item?.area, location: plan?.location ?? item?.location,
    id: plan ? 'plan-' + plan.id : 'area-' + item.area, plan, limits, latestLimits: item?.limits,
    state: pointState(plan, item), visible, primary,
  }
  return { ...data, spark: trendFor(data, primary) }
}
const points = computed(() => {
  const measured = new Map(props.areas.filter(item => item.plan_id).map(item => [item.plan_id, item]))
  return [
    ...schedule.value.map(plan => monitor(measured.get(plan.id), plan)),
    ...props.areas.filter(item => !item.plan_id).map(item => monitor(item)),
  ]
})
const selected = computed(() => points.value.find(item => props.filters.plan_id
  ? item.plan?.id === Number(props.filters.plan_id) : !item.plan && item.area === props.filters.area) ?? null)
const awaitingFirstReading = computed(() => Boolean(selected.value?.plan && !selected.value.latest && !status.value && !props.filters.search && !props.filters.from && !props.filters.to))
const due = computed(() => schedule.value.filter(item => item.due).length)
const active = computed(() => props.plans.filter(item => item.active).length)
const lede = computed(() => {
  if (!props.plans.length) return 'Defina os pontos e os limites a controlar. Pode também registar uma leitura pontual.'
  return [counted(active.value, 'ponto activo', 'pontos activos'), counted(props.stats.today, 'leitura') + ' hoje',
    due.value ? counted(due.value, 'leitura em falta', 'leituras em falta') : active.value ? 'Medições em dia' : 'Monitorização suspensa',
    ...(props.deviations.total ? [counted(props.deviations.total, 'desvio em aberto', 'desvios em aberto')] : [])].join(' · ')
})
const groups = computed(() => [
  { key: 'all', label: 'Todos' },
  { key: 'due', label: 'A medir · ' + due.value },
  ...(props.plans.some(plan => !plan.active) ? [{ key: 'paused', label: 'Suspensos' }] : []),
  ...(props.areas.some(area => !area.plan_id) ? [{ key: 'manual', label: 'Sem plano' }] : []),
])
const listed = computed(() => points.value.filter(item => {
  if (group.value === 'due' && !item.plan?.due) return false
  if (group.value === 'paused' && (!item.plan || item.plan.active)) return false
  if (group.value === 'manual' && item.plan) return false
  const term = pointSearch.value.trim().toLowerCase()
  return !term || [place(item), item.plan?.owner, item.plan?.equipment?.name, item.plan?.equipment?.code].join(' ').toLowerCase().includes(term)
}))
const roundSlots = computed(() => dueForRound(listed.value.map(item => item.plan)))
function nextReading(slots, position = 1) {
  const step = nextRoundPoint(slots, schedule.value)
  writing.value = step ? { point: step.point, round: { position, remaining: step.remaining } } : null
}
function afterReading(page) {
  const round = writing.value?.round
  saved()
  if (round && page.component === 'EnvironmentalConditions/Index' && page.props.contextLabId === props.contextLabId && canAdd.value) {
    nextReading(round.remaining, round.position + 1)
  }
}
const shown = computed(() => expanded.value ? listed.value : listed.value.slice(0, 6))
function select(item) {
  if (selected.value?.id === item.id) return clearFilters()
  clearFilters(item.plan ? { plan_id: item.plan.id } : { area: item.area, manual: 1 }, detail)
}
function configure(item = null, operation = 'configure') {
  planning.value = { plan: item?.plan ?? null, seed: item, operation }
}
function write(item = null, record = null) {
  const available = !item && !record ? props.plans.filter(canMeasureAt) : []
  const point = item?.plan ?? (available.length === 1 ? available[0] : null)
  writing.value = { record, point, seed: item }
}
function saved() {
  planning.value = writing.value = null
  search.value = from.value = to.value = ''
  group.value = 'all'
  pointSearch.value = ''
}
function askArchive(record) {
  archive.clearErrors()
  archive.reason = ''
  archive.revision = record.revision
  archive.context_lab_id = props.contextLabId
  archiving.value = record
}
function archiveReading() {
  archive.delete(route('environmental-conditions.destroy', archiving.value.id), {
    preserveScroll: true,
    onSuccess: () => {
      saved()
      archiving.value = null
    },
  })
}

watch(() => props.contextLabId, () => {
  archiving.value = timeline.value = null
  saved()
})
</script>

<template>
  <div class="pl-page space-y-6">
    <Head title="Condições ambientais" />
    <PageHeader title="Condições ambientais" :lede="lede">
      <template #actions>
        <button type="button" class="ds-button ds-button-ghost" :disabled="downloads.processing.value" @click="exportReadings">
          <Download aria-hidden="true" /> {{ downloads.processing.value ? 'A preparar…' : 'Exportar XLSX' }}
        </button>
        <button v-if="canEdit" type="button" class="ds-button ds-button-secondary" @click="configure()">
          <MapPinPlus aria-hidden="true" /> Novo ponto
        </button>
        <button v-if="canAdd" type="button" class="ds-button ds-button-primary" @click="write(canMeasureAt(selected?.plan) ? selected : null)">
          <Plus aria-hidden="true" /> {{ canMeasureAt(selected?.plan) ? 'Registar leitura' : 'Medir noutro ponto' }}
        </button>
      </template>
    </PageHeader>
    <p v-if="downloads.error.value" role="alert" class="ds-alert ds-alert-danger">{{ downloads.error.value }}</p>
    <DeviationQueue :work="deviations" @all="clearFilters({ status: 'unresolved' }, register)" />
    <section v-if="points.length" ref="board" aria-labelledby="areas-title" class="space-y-3">
      <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="flex flex-wrap items-center gap-3">
          <h2 id="areas-title" class="pl-d3">Pontos de monitorização</h2>
          <button v-if="canAdd && roundSlots.length > 1" type="button" class="ds-button ds-button-secondary" @click="nextReading(roundSlots)">
            <ClipboardList aria-hidden="true" /> Iniciar ronda · {{ roundSlots.length }}
          </button>
        </div>
        <div v-if="plans.length || points.length > 6" class="flex min-w-0 flex-wrap items-center gap-2">
          <div v-if="points.length > 6" class="min-w-0 grow sm:max-w-52">
            <BaseInput v-model="pointSearch" type="search" data-bare class="ds-field" placeholder="Procurar ponto" aria-label="Procurar ponto" />
          </div>
          <div v-if="plans.length" class="pl-segmented" role="group" aria-label="Filtrar pontos">
            <button v-for="tab in groups" :key="tab.key" type="button" :aria-pressed="group === tab.key" @click="group = tab.key; expanded = false">{{ tab.label }}</button>
          </div>
        </div>
      </div>
      <div v-if="shown.length" class="pl-monitors">
        <article v-for="item in shown" :key="item.id" class="grid min-w-0 grid-rows-[1fr_auto]">
          <button type="button" class="pl-monitor" :data-state="item.state" :aria-pressed="selected?.id === item.id"
            :aria-label="'Detalhes de ' + place(item)" @click="select(item)">
            <span class="pl-monitor-head flex-wrap">
              <span class="min-w-0 flex-1 basis-24 wrap-anywhere">
                <strong>{{ item.area }}</strong><small>{{ item.plan ? item.location || 'Toda a área' : 'Última leitura' + (item.location ? ' · ' + item.location : ' pontual') }}</small>
              </span>
              <StatusChip :tone="areaStates[item.state].tone">{{ areaStates[item.state].label }}</StatusChip>
            </span>
            <span v-if="item.latest" class="pl-monitor-values flex-wrap gap-y-2">
              <b v-for="field in item.visible.filter(field => item.latest[field.value] != null)" :key="field.key"
                :data-bad="outside({ ...item.latest, ...item.latestLimits }, field) || undefined" :title="field.label">
                {{ display(field.value, item.latest[field.value]) }}<small>{{ field.unit }}</small>
              </b>
            </span>
            <span v-else class="grid gap-1 text-sm">
              <span v-for="field in item.visible" :key="field.key">{{ field.label }} · {{ band(item.limits, field) }}</span>
            </span>
            <Sparkline v-if="item.spark.values.length > 1 && item.spark.consistent" :values="item.spark.values"
              :min="item.limits[item.primary.min]" :max="item.limits[item.primary.max]"
              :label="item.primary.label + ' em ' + place(item) + ', últimos ' + period + ' dias'" />
            <span v-else class="text-xs pl-muted">{{ item.plan ? 'A cada ' + frequency(item.plan.interval_minutes).label : 'Sem plano' }}<template v-if="item.latest && item.plan?.due_at"> · {{ timeFromNow(item.latest.recorded_at, clock) }}</template></span>
            <span class="pl-monitor-foot">
              <span v-if="item.plan" class="wrap-anywhere">{{ item.plan.owner || 'Sem responsável' }}</span>
              <span v-else>{{ counted(item.readings, 'leitura') }} em {{ period }} dias</span>
              <span v-if="item.plan?.due_at" :class="{ 'text-[var(--pl-warn)]': item.plan.due }" :title="formatDate(item.plan.due_at, true)">{{ item.plan.due ? 'Devida' : 'Próxima' }} {{ timeFromNow(item.plan.due_at, clock) }}</span>
              <span v-else-if="item.latest">{{ timeFromNow(item.latest.recorded_at, clock) }}</span>
            </span>
          </button>
          <div class="flex flex-wrap items-center justify-between gap-1 border-t border-[var(--pl-line)] px-3 py-1.5">
            <Link v-if="item.plan?.first_open" :href="route('environmental-conditions.deviations.show', item.plan.first_open)" class="ds-table-action">
              {{ counted(item.plan.open_count, 'desvio') }} <ArrowRight aria-hidden="true" />
            </Link>
            <button v-else type="button" class="ds-table-action" @click="select(item)">{{ selected?.id === item.id ? 'Fechar' : 'Ver detalhe' }}</button>
            <button v-if="canAdd && canMeasureAt(item.plan)" type="button"
              class="ds-table-action" :aria-label="'Medir em ' + place(item)" @click="write(item)"><Plus aria-hidden="true" /> Medir</button>
            <span v-else-if="canAdd && item.plan?.active && item.plan.equipment_required && !item.plan.equipment && !item.plan.unavailable" class="text-xs pl-muted">Requer acesso ao instrumento</span>
            <button v-else-if="canManage(item)" type="button" class="ds-table-action" @click="configure(item)">Rever plano</button>
          </div>
        </article>
      </div>
      <p v-else class="pl-panel p-5 text-sm pl-muted">Sem pontos para este filtro.</p>
      <button v-if="listed.length > 6" type="button" class="ds-button ds-button-ghost" @click="expanded = !expanded">
        {{ expanded ? 'Mostrar menos' : 'Ver todos os pontos (' + listed.length + ')' }}
      </button>
    </section>
    <section v-else-if="canEdit" class="pl-panel flex flex-wrap items-center justify-between gap-4 p-5">
      <div class="max-w-prose space-y-1">
        <h2 class="pl-d3">Defina o primeiro ponto</h2>
        <p class="pl-muted text-sm">Escolha a área, o responsável e os limites. O laboratório verá a próxima leitura a fazer e cada desvio por tratar.</p>
      </div>
      <button type="button" class="ds-button ds-button-secondary" @click="configure()">Criar plano</button>
    </section>
    <div v-if="selected" ref="detail">
      <PointTrend :key="selected.id" :item="selected" :period="period" :can-add="canAdd && canMeasureAt(selected.plan)" :can-manage="canManage(selected)"
        @plan="configure(selected, $event)" @measure="write(selected)" @close="clearFilters({}, board)" @period="visit({ period: $event })" />
    </div>
    <section ref="register" aria-labelledby="readings-title" class="space-y-3">
      <div class="flex flex-wrap items-center justify-between gap-2">
        <h2 id="readings-title" class="pl-d3 wrap-anywhere">{{ selected ? 'Leituras de ' + place(selected) : filters.equipment_id ? 'Leituras do equipamento' : 'Registo de leituras' }}</h2>
        <Link :href="route('temperatures.index')" class="ds-table-action">Catálogo de temperaturas <ArrowRight aria-hidden="true" /></Link>
      </div>
      <div>
        <StateCells v-if="!selected && !filters.equipment_id && !filters.reading" :items="stateCells" :model-value="status" label="Filtrar leituras activas" class="border-b-0" @update:model-value="visit({ status: $event })" />
        <form class="pl-filter" role="search" @submit.prevent="visit()">
          <label for="reading-search" class="pl-filter-prompt"><Search aria-hidden="true" /><span class="sr-only">Pesquisar leituras</span></label>
          <BaseInput id="reading-search" v-model="search" type="search" data-bare class="pl-filter-input" maxlength="255" placeholder="área, localização ou nota" />
          <BaseSelect :model-value="status || 'all'" aria-label="Estado das leituras" @update:model-value="visit({ status: $event === 'all' ? '' : $event })">
            <option value="all">Todos os estados</option>
            <option value="unresolved">Desvios por tratar</option>
            <option value="verified">Desvios verificados</option>
            <option value="critical">Fora dos limites</option>
            <option value="pending">Por avaliar</option>
            <option value="within_limits">Dentro dos limites</option>
            <option value="archived">Arquivadas</option>
          </BaseSelect>
          <fieldset class="pl-filter-dates reading-dates">
            <legend class="sr-only">Data da leitura</legend>
            <label for="reading-from">De</label><BaseInput id="reading-from" :model-value="from" type="date" class="ds-field" aria-label="Desde" :max="to || undefined" @update:model-value="from = $event; visit()" />
            <label for="reading-to">Até</label><BaseInput id="reading-to" :model-value="to" type="date" class="ds-field" aria-label="Até" :min="from || undefined" @update:model-value="to = $event; visit()" />
          </fieldset>
          <button type="submit" class="ds-button ds-button-ghost">Pesquisar</button>
          <button v-if="filtered" type="button" class="ds-chip" @click="clearFilters()">Limpar filtros <X class="h-3.5 w-3.5" aria-hidden="true" /></button>
        </form>
        <div class="pl-panel">
          <DataTable v-if="conditions.data.length">
            <thead>
              <tr>
                <th scope="col">Data e hora</th>
                <th scope="col">Área</th>
                <th scope="col" class="text-right">Temperatura</th>
                <th scope="col" class="text-right">Humidade</th>
                <th scope="col" class="text-right">Pressão</th>
                <th scope="col" class="text-right">CO₂</th>
                <th scope="col">Avaliação</th>
                <th scope="col"><span class="sr-only">Acções</span></th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="row in conditions.data" :key="row.id" :data-archived="row.deleted_at ? '' : undefined">
                <td class="pl-num whitespace-nowrap">{{ day.format(laboratoryInstant(row.recorded_at)) }}<span class="block text-xs text-[var(--pl-muted)]">{{ row.recorded_by ?? 'Sem nome' }}</span></td>
                <td>
                  <span class="font-medium">{{ row.area }}</span><span class="block text-xs pl-muted">{{ row.location || 'Sem localização' }}</span>
                  <span v-if="row.plan_version" class="block text-xs pl-muted">Plano v{{ row.plan_version }}</span>
                  <Link v-if="row.equipment_snapshot" class="ds-link text-xs" :href="route('vap-inventory.items.show', row.equipment_id)">{{ row.equipment_snapshot.code || row.equipment_snapshot.name }}</Link>
                </td>
                <td v-for="field in channels" :key="field.key" class="pl-num text-right">
                  <span class="font-medium" :class="{ 'text-[var(--pl-bad)]': outside(row, field) }">{{ display(field.value, row[field.value]) }}{{ row[field.value] == null ? '' : ' ' + field.unit }}</span>
                  <span v-if="row[field.value] != null" class="block text-xs pl-muted">{{ band(row, field) }}</span>
                </td>
                <td>
                  <StatusChip :tone="row.deleted_at ? 'neutral' : states[row.status]?.tone">{{ row.deleted_at ? 'Arquivada' : display('status', row.status) }}</StatusChip>
                  <Link v-if="row.follow_up && !row.deleted_at" class="ds-link mt-1 flex items-center gap-1 text-xs" :href="route('environmental-conditions.deviations.show', row.id)">
                    {{ followUpStates[row.follow_up].label }} <ArrowRight class="size-3" aria-hidden="true" />
                  </Link>
                  <Link v-if="row.follow_up_id" class="ds-link mt-1 block text-xs" :href="route('environmental-conditions.deviations.show', row.follow_up_id)">Origem · AMB-{{ row.follow_up_id }}</Link>
                  <span v-if="row.owner" class="block text-xs pl-muted">{{ row.owner }}</span>
                </td>
                <td class="text-right">
                  <div class="flex justify-end gap-1">
                    <button type="button" class="ds-table-action" :aria-label="`Ver o registo da leitura de ${row.area}`" title="Ver registo" @click="timeline = row"><History class="h-4 w-4" aria-hidden="true" /></button>
                    <button v-if="canEdit && !row.deleted_at && !row.protected" type="button" class="ds-table-action" :aria-label="`Corrigir a leitura de ${row.area}`" title="Corrigir" @click="write(null, row)"><Pencil class="h-4 w-4" aria-hidden="true" /></button>
                    <button v-if="canArchive && !row.deleted_at && !row.protected" type="button" class="ds-table-action ds-table-action-danger" :aria-label="`Arquivar a leitura de ${row.area}`" title="Arquivar" @click="askArchive(row)"><Archive class="h-4 w-4" aria-hidden="true" /></button>
                  </div>
                </td>
              </tr>
            </tbody>
          </DataTable>
          <div v-else class="grid justify-items-start gap-3 p-6">
            <ThermometerSun class="size-6 text-[var(--pl-muted)]" aria-hidden="true" />
            <template v-if="awaitingFirstReading">
              <h3 class="font-semibold">Este ponto ainda não tem leituras</h3>
              <button v-if="canAdd && canMeasureAt(selected.plan)" class="ds-button ds-button-primary" type="button" @click="write(selected)">Registar a primeira leitura</button>
            </template>
            <template v-else>
              <h3 class="font-semibold">{{ filtered ? 'Sem leituras para estes filtros' : 'Ainda não há leituras' }}</h3>
              <p class="max-w-prose text-sm text-[var(--pl-muted)]">{{ filtered ? 'Alargue as datas ou limpe os filtros para ver as restantes leituras.' : 'Escolha o ponto ao medir para aplicar os limites do plano em vigor.' }}</p>
              <button v-if="filtered" class="ds-button ds-button-secondary" type="button" @click="clearFilters()">Limpar filtros</button>
              <button v-else-if="canAdd" class="ds-button ds-button-primary" type="button" @click="write()">Registar a primeira leitura</button>
            </template>
          </div>
          <Pagination v-if="conditions.total" :current_page="conditions.current_page" :last_page="conditions.last_page"
            :from="conditions.from" :to="conditions.to" :total="conditions.total" preserve-state />
        </div>
      </div>
    </section>

    <ReadingForm v-if="writing" :key="writing.round?.position ?? 'single'" v-bind="writing" :context-lab-id="contextLabId" :plans="plans" :areas="areas"
      @closed="writing = null" @saved="afterReading" @skip="nextReading(writing.round.remaining, writing.round.position + 1)" />
    <PlanForm v-if="planning" v-bind="planning" :context-lab-id="contextLabId" :team="team" @closed="planning = null" @saved="saved" />

    <SlideOver v-if="timeline" :title="timeline.area" :description="display('recorded_at', timeline.recorded_at)" size="narrow" @closed="timeline = null">
      <template #content>
        <div class="space-y-6 break-words p-6">
          <StatusChip :tone="states[timeline.status]?.tone">{{ display('status', timeline.status) }}</StatusChip>
          <div class="grid gap-1 text-sm">
            <p>{{ timeline.recorded_by }} · {{ timeline.plan_version ? 'Plano v' + timeline.plan_version : 'Leitura pontual' }}</p>
            <Link v-if="timeline.follow_up_id" class="ds-link" :href="route('environmental-conditions.deviations.show', timeline.follow_up_id)">Desvio de origem AMB-{{ timeline.follow_up_id }}</Link>
            <p v-if="timeline.equipment_snapshot">{{ timeline.equipment_snapshot.name }} · {{ timeline.equipment_snapshot.code }}</p>
            <p v-if="timeline.equipment_snapshot?.control?.verified_on" class="pl-muted">Última verificação à data do registo · {{ formatDate(timeline.equipment_snapshot.control.verified_on) }}</p>
            <Link v-if="timeline.follow_up && !timeline.deleted_at" :href="route('environmental-conditions.deviations.show', timeline.id)" class="ds-link">Consultar desvio AMB-{{ timeline.id }}</Link>
          </div>
          <dl class="pl-facts border border-[var(--pl-line)]">
            <template v-for="(label, key) in fieldNames" :key="key">
              <div v-if="timeline[key] != null && !['area', 'status', 'recorded_at'].includes(key)" class="pl-fact">
                <dt>{{ label }}</dt>
                <dd class="whitespace-pre-line">{{ display(key, timeline[key]) }}</dd>
              </div>
            </template>
          </dl>
          <h3 class="pl-d3">Histórico de alterações</h3>
          <p v-if="!timeline.history.length" class="text-sm">Sem histórico disponível.</p>
          <ol class="space-y-5">
            <li v-for="change in timeline.history" :key="change.id" class="space-y-1 border-l-2 border-[var(--pl-accent)] pl-4 text-sm">
              <strong>{{ events[change.event] }}</strong>
              <p class="text-[var(--pl-muted)]">{{ display('recorded_at', change.at) }} · {{ change.by ?? 'Sem nome disponível' }}</p>
              <p v-if="change.reason" class="whitespace-pre-line">{{ change.reason }}</p>
              <p v-for="([before, after], key) in change.changes" :key="key">
                <span class="font-medium">{{ fieldNames[key] }}</span> · {{ display(key, before) }} → {{ display(key, after) }}
              </p>
            </li>
          </ol>
        </div>
      </template>
    </SlideOver>

    <ConfirmDialog v-if="archiving" title="Arquivar leitura?" confirm="Arquivar" variant="warning"
      :description="archiving.area + ' · ' + display('recorded_at', archiving.recorded_at)"
      keep-open-on-confirm :disabled="archive.processing" @confirmed="archiveReading" @canceled="archiving = null">
      <BaseTextarea v-model="archive.reason" label="Motivo do arquivo" hint="A leitura e o histórico continuarão disponíveis em Arquivadas."
        required maxlength="1000" :error="archive.errors.reason" />
      <p v-if="archive.hasErrors && !archive.errors.reason" role="alert" class="ds-field-error">{{ Object.values(archive.errors)[0] }}</p>
    </ConfirmDialog>
  </div>
</template>

<style scoped>
.pl-monitors {
  grid-template-columns: repeat(auto-fit, minmax(min(100%, max(264px, 30%)), 1fr));
  container-type: inline-size;
}
@container (min-width: 760px) {
  .pl-monitors > :only-child .pl-monitor {
    grid-template-columns: minmax(0, 1.55fr) minmax(0, 1.35fr) minmax(0, 1fr) minmax(0, 1fr);
    grid-template-rows: auto;
    align-items: center;
    gap: 24px;
  }
  .pl-monitors > :only-child :is(.pl-monitor-head, .pl-monitor-foot) {
    display: grid;
    justify-items: start;
    gap: 6px;
  }
}
@media (width < 490px) {
  .reading-dates {
    display: grid;
    grid-template-columns: auto minmax(0, 1fr);
  }
  .reading-dates > :not(label, legend) {
    width: 100%;
  }
}
</style>
