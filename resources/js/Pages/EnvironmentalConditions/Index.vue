<script setup>
import { computed, nextTick, ref, watch } from 'vue'
import { Head, Link, router, useForm } from '@inertiajs/vue3'
import { Archive, ChevronDown, Download, History, Pencil, Plus, Search, ThermometerSun, TriangleAlert, X } from '@lucide/vue'
import BaseInput from '@/Components/base/BaseInput.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import PlanoChart from '@/Components/plano/PlanoChart.vue'
import Sparkline from '@/Components/plano/Sparkline.vue'
import StateCells from '@/Components/plano/StateCells.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import ConfirmDialog from '@/Components/confirm-dialog.vue'
import Pagination from '@/Components/pagination.vue'
import SlideOver from '@/Components/slide-over.vue'
import { useConfirmation } from '@/Composables/useConfirmation'
import { useFileDownload } from '@/Composables/useFileDownload'
import { usePermission } from '@/Composables/usePermissions'
import Layout from '@/Shared/Layouts/Layout.vue'
import { assessReading, position } from '@/Support/environment.mjs'
import { counted, formatQuantity, laboratoryDate, laboratoryInstant, laboratoryTimeZone, timeFromNow } from '@/Utils/presentation.mjs'

/**
 * Environmental monitoring. The page opens on the monitored areas, the ones that
 * need somebody first; choosing an area shows its trend against the limits and
 * narrows the register below to it.
 */
defineOptions({ layout: Layout })
const props = defineProps({
  conditions: Object,
  filters: Object,
  stats: Object,
  areas: { type: Array, default: () => [] },
  period: { type: Number, default: 30 },
  contextLabId: Number,
  canSign: Boolean,
})
const { hasPermission } = usePermission()
const { decision, confirm: ask } = useConfirmation()
const downloads = useFileDownload()
const canAdd = computed(() => props.canSign && hasPermission('add_temperatures'))
const canEdit = computed(() => props.canSign && hasPermission("edit_temperatures"))
const canArchive = computed(() => props.canSign && hasPermission('delete_temperatures'))
const canReport = computed(() => props.canSign && hasPermission('add_occurrences') && hasPermission('view_occurrences'))

const states = {
  critical: { label: 'Fora dos limites', tone: 'bad' },
  pending: { label: 'Sem avaliação completa', tone: 'neutral' },
  within_limits: { label: 'Dentro dos limites', tone: 'ok' },
}
const areaStates = {
  ...states,
  pending: { label: 'Sem limites', tone: 'neutral' },
  late: { label: 'Leitura em atraso', tone: 'wait' },
  idle: { label: 'Sem seguimento', tone: 'neutral' },
}
const measurementFields = [
  { key: 'temperature_c', label: 'Temperatura', unit: '°C' },
  { key: 'humidity_percent', label: 'Humidade', unit: '%' },
  { key: 'pressure_kpa', label: 'Pressão', unit: 'kPa' },
  { key: 'co2_ppm', label: 'CO₂', unit: 'ppm' },
]
const limitFields = [
  { key: 'temperature_min_c', label: 'Temp. mínima', unit: '°C' },
  { key: 'temperature_max_c', label: 'Temp. máxima', unit: '°C' },
  { key: 'humidity_min_percent', label: 'Hum. mínima', unit: '%' },
  { key: 'humidity_max_percent', label: 'Hum. máxima', unit: '%' },
]
const numbers = [...measurementFields, ...limitFields]
const fieldNames = {
  area: 'Área', location: 'Localização', recorded_at: 'Data e hora', notes: 'Observações', status: 'Avaliação',
  ...Object.fromEntries(numbers.map(item => [item.key, `${item.label} (${item.unit})`])),
}
const events = { archived: 'Leitura arquivada', created: 'Leitura registada', updated: 'Leitura corrigida' }
const stamp = new Intl.DateTimeFormat('pt-AO', { timeZone: laboratoryTimeZone, dateStyle: 'medium', timeStyle: 'medium' })
const day = new Intl.DateTimeFormat('pt-AO', { timeZone: laboratoryTimeZone, day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' })
const tick = new Intl.DateTimeFormat('pt-AO', { timeZone: laboratoryTimeZone, day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' })

function display(key, value) {
  if (value == null || value === '') return '—'
  if (key === 'status') return states[value]?.label ?? 'Por avaliar'
  if (key === 'recorded_at') return stamp.format(laboratoryInstant(value))
  return numbers.some(field => field.key === key) ? formatQuantity(value) : value
}

const band = (min, max, unit) => {
  if (min == null && max == null) return 'Sem limites'
  if (min == null) return `até ${formatQuantity(max)} ${unit}`
  if (max == null) return `desde ${formatQuantity(min)} ${unit}`
  return `${formatQuantity(min)} a ${formatQuantity(max)} ${unit}`
}

// --- Filters -----------------------------------------------------------------
const search = ref(props.filters.search ?? '')
const status = computed(() => props.filters.status ?? '')
const from = ref(props.filters.from ?? '')
const to = ref(props.filters.to ?? '')
const filtered = computed(() => Boolean(props.filters.search || props.filters.status || props.filters.from || props.filters.to || props.filters.area))

const query = (changes = {}) => {
  const values = {
    search: search.value.trim(), status: status.value, from: from.value, to: to.value,
    area: props.filters.area, period: props.period === 30 ? '' : props.period, ...changes,
  }
  return Object.fromEntries(Object.entries(values).filter(([, value]) => value))
}
function visit(changes = {}) {
  router.get(route('environmental-conditions.index'), query(changes), { preserveState: true, preserveScroll: true, replace: true })
}
function clearFilters() {
  search.value = from.value = to.value = ''
  visit({ search: '', status: '', from: '', to: '', area: '' })
}
const exportReadings = () => downloads.download(route('environmental-conditions.export', query({ period: '' })))

const stateCells = computed(() => [
  { key: '', label: 'Leituras activas', value: props.stats.total },
  { key: 'critical', label: states.critical.label, value: props.stats.critical, tone: props.stats.critical ? 'bad' : undefined },
  { key: 'pending', label: 'Por avaliar', value: props.stats.pending },
  { key: 'within_limits', label: states.within_limits.label, value: props.stats.within_limits },
])

// --- Areas -------------------------------------------------------------------
const selected = computed(() => props.areas.find(item => item.area === props.filters.area) ?? null)
const metric = ref('temperature')
const metrics = {
  temperature: { label: 'Temperatura', unit: '°C', min: 'temperature_min_c', max: 'temperature_max_c' },
  humidity: { label: 'Humidade', unit: '%', min: 'humidity_min_percent', max: 'humidity_max_percent' },
}
const followed = computed(() => props.areas.filter(item => item.state !== 'idle'))
const inState = state => followed.value.filter(item => item.state === state).map(item => item.area)

const lede = computed(() => {
  if (!props.areas.length) return 'Registe a primeira leitura para começar a seguir uma área.'
  const critical = inState('critical')
  const late = inState('late')
  const parts = []
  if (critical.length) parts.push(`${critical.slice(0, 2).join(' e ')}${critical.length > 2 ? ` e mais ${critical.length - 2}` : ''} fora dos limites`)
  if (late.length) parts.push(`${counted(late.length, 'área')} sem leitura há mais de 24 horas`)
  return parts.length ? `${parts.join('. ')}.` : `${counted(followed.value.length, 'área seguida', 'áreas seguidas')}, sem desvios na última leitura.`
})

const chart = computed(() => {
  const { label, unit, min, max } = metrics[metric.value]
  const trend = (selected.value?.trend ?? []).filter(point => point[metric.value] !== null)
  const limits = selected.value?.limits ?? {}
  return {
    label, unit,
    categories: trend.map(point => tick.format(laboratoryInstant(point.at))),
    series: [{ name: label, data: trend.map(point => point[metric.value]) }],
    reference: [
      limits[max] != null && { value: Number(limits[max]), label: `Máximo ${formatQuantity(limits[max])} ${unit}`, tone: 'bad' },
      limits[min] != null && { value: Number(limits[min]), label: `Mínimo ${formatQuantity(limits[min])} ${unit}`, tone: 'bad' },
    ].filter(Boolean),
    points: trend.map((point, index) => ({ index, tone: 'bad', out: ['above', 'below'].includes(position(point[metric.value], limits[min], limits[max])) })).filter(point => point.out),
  }
})

const areaFacts = computed(() => {
  const item = selected.value
  if (!item) return []
  const { unit, min, max } = metrics[metric.value]
  const [low, high] = item.range[metric.value]
  return [
    { label: 'Limites', value: band(item.limits[min], item.limits[max], unit) },
    { label: 'Mínimo e máximo', value: low == null ? '—' : `${formatQuantity(low)} a ${formatQuantity(high)} ${unit}` },
    { label: 'Conformidade', value: item.compliance == null ? 'Sem avaliação' : `${formatQuantity(item.compliance)} %` },
    { label: 'Desvios', value: formatQuantity(item.excursions) },
    { label: 'Leituras', value: formatQuantity(item.readings) },
    { label: 'Última leitura', value: timeFromNow(item.latest.recorded_at) },
  ]
})

const reportUrl = id => route('vap_non_conformities.create', { environmental_condition: id })

// --- Authoring ---------------------------------------------------------------
const editing = ref(null)
const writing = ref(false)
const timeline = ref(null)
const archiving = ref(null)
const limits = ref(null)
const editor = ref(null)
const archive = useForm({ reason: '', revision: '', context_lab_id: props.contextLabId })

function reading(record) {
  return {
    area: record?.area ?? '', location: record?.location ?? '', notes: record?.notes ?? '',
    recorded_at: laboratoryDate(record?.recorded_at ?? new Date(), true),
    ...Object.fromEntries(numbers.map(({ key }) => [key, record?.[key]?.replace('.', ',') ?? ''])),
    revision: record?.revision, reason: '', context_lab_id: props.contextLabId,
  }
}
const form = useForm(reading())
const verdict = computed(() => assessReading(form))
const measured = computed(() => measurementFields.some(({ key }) => String(form[key] ?? '').trim() !== ''))

// The last reading of an area carries its place and its limits into the next one.
function followArea(name = form.area) {
  if (editing.value) return
  const known = props.areas.find(item => item.area.toLowerCase() === name.trim().toLowerCase())
  if (!known) return
  form.area = known.area
  form.location = form.location || (known.location ?? '')
  limitFields.forEach(({ key }) => { form[key] = known.limits[key]?.replace('.', ',') ?? '' })
}

async function write(record = null, area = '') {
  editing.value = record
  form.defaults(reading(record))
  form.reset()
  form.clearErrors()
  if (area) followArea(area)
  form.defaults({ ...form.data() })
  writing.value = true
  await nextTick()
  editor.value?.querySelector(area ? '#temperature_c' : '#condition_area')?.focus()
}

async function stopWriting() {
  if (form.processing) return
  if (form.isDirty && !await ask({
    title: 'Descartar as alterações?', description: 'Os dados que ainda não guardou nesta leitura serão perdidos.',
    confirm: 'Descartar', cancel: 'Continuar a editar',
  })) return
  finishWriting()
}
function finishWriting() {
  writing.value = false
  editing.value = null
  form.reset()
  form.clearErrors()
}

function submit() {
  if (form.processing) return
  const options = {
    preserveScroll: true,
    onSuccess: () => {
      search.value = from.value = to.value = ''
      finishWriting()
    },
    onError: async errors => {
      if (limitFields.some(({ key }) => errors[key])) limits.value.open = true
      await nextTick()
      editor.value?.querySelector('[aria-invalid="true"], [role="alert"]')?.focus()
    },
  }
  if (editing.value) form.put(route('environmental-conditions.update', editing.value.id), options)
  else form.post(route('environmental-conditions.store'), options)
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
      search.value = from.value = to.value = ''
      archiving.value = null
    },
  })
}

watch(() => props.contextLabId, () => {
  archiving.value = timeline.value = null
  finishWriting()
})
</script>

<template>
  <div class="pl-page space-y-6">
    <Head title="Condições ambientais" />
    <PageHeader title="Condições ambientais" :lede="lede">
      <template #actions>
        <Link :href="route('temperatures.index')" class="ds-button ds-button-ghost">Catálogo de temperaturas</Link>
        <button type="button" class="ds-button ds-button-secondary" :disabled="downloads.processing.value" @click="exportReadings">
          <Download aria-hidden="true" /> {{ downloads.processing.value ? 'A preparar…' : 'Exportar XLSX' }}
        </button>
        <button v-if="canAdd" type="button" class="ds-button ds-button-primary" @click="write(null, selected?.area)">
          <Plus aria-hidden="true" /> Registar leitura
        </button>
      </template>
    </PageHeader>
    <p v-if="downloads.error.value" role="alert" class="ds-alert ds-alert-danger">{{ downloads.error.value }}</p>

    <section v-if="areas.length" aria-labelledby="areas-title" class="space-y-3">
      <div class="flex flex-wrap items-center justify-between gap-3">
        <h2 id="areas-title" class="pl-d3">Áreas seguidas</h2>
        <div class="pl-segmented" role="radiogroup" aria-label="Período da tendência">
          <button v-for="days in [7, 30, 90]" :key="days" type="button" role="radio" :aria-checked="period === days"
            @click="visit({ period: days === 30 ? '' : days })">{{ days }} dias</button>
        </div>
      </div>
      <div class="pl-monitors">
        <button v-for="item in areas" :key="item.area" type="button" class="pl-monitor" :data-state="item.state"
          :aria-pressed="filters.area === item.area" @click="visit({ area: filters.area === item.area ? '' : item.area })">
          <span class="pl-monitor-head">
            <span class="min-w-0"><strong>{{ item.area }}</strong><small>{{ item.location || 'Sem localização' }}</small></span>
            <StatusChip class="shrink-0" :tone="areaStates[item.state].tone">{{ areaStates[item.state].label }}</StatusChip>
          </span>
          <span class="pl-monitor-values">
            <b :data-bad="['above', 'below'].includes(position(item.latest.temperature_c, item.limits.temperature_min_c, item.limits.temperature_max_c)) || undefined">{{ display('temperature_c', item.latest.temperature_c) }}<small>°C</small></b>
            <b :data-bad="['above', 'below'].includes(position(item.latest.humidity_percent, item.limits.humidity_min_percent, item.limits.humidity_max_percent)) || undefined">{{ display('humidity_percent', item.latest.humidity_percent) }}<small>%</small></b>
          </span>
          <Sparkline :values="item.trend.map(point => point.temperature)" :min="item.limits.temperature_min_c" :max="item.limits.temperature_max_c"
            :label="`Temperatura em ${item.area}, últimos ${period} dias`" />
          <span class="pl-monitor-foot">
            <span>{{ timeFromNow(item.latest.recorded_at) }}</span>
            <span>{{ item.excursions ? `${counted(item.excursions, 'desvio')} em ${period} dias` : `Sem desvios em ${period} dias` }}</span>
          </span>
        </button>
      </div>
    </section>

    <section v-if="selected" class="pl-panel" aria-labelledby="area-title">
      <div class="pl-panel-head h-auto min-h-[64px] flex-wrap py-3">
        <h2 id="area-title" class="pl-d3 min-w-0 break-words">{{ selected.area }}</h2>
        <div class="flex flex-wrap items-center gap-2">
          <div class="pl-segmented" role="radiogroup" aria-label="Medição">
            <button v-for="(item, key) in metrics" :key="key" type="button" role="radio" :aria-checked="metric === key" @click="metric = key">{{ item.label }}</button>
          </div>
          <Link v-if="canReport && selected.latest.status === 'critical'" :href="reportUrl(selected.latest.id)" class="ds-button ds-button-secondary">
            <TriangleAlert aria-hidden="true" /> Abrir não conformidade
          </Link>
          <button type="button" class="ds-icon-button" :aria-label="`Deixar de ver ${selected.area}`" @click="visit({ area: '' })"><X aria-hidden="true" /></button>
        </div>
      </div>
      <div class="grid lg:grid-cols-[minmax(0,1fr)_18rem]">
        <div class="min-w-0 p-4">
          <PlanoChart kind="line" :label="`${chart.label} em ${selected.area}`" :categories="chart.categories" :series="chart.series"
            format="decimal" :unit="chart.unit" :reference="chart.reference" :points="chart.points" :height="260"
            empty-text="Sem medições neste período. Alargue o período ou registe uma leitura." />
        </div>
        <dl class="pl-facts content-start border-t border-[var(--pl-line)] lg:border-l lg:border-t-0">
          <div v-for="fact in areaFacts" :key="fact.label" class="pl-fact"><dt>{{ fact.label }}</dt><dd class="tabular-nums">{{ fact.value }}</dd></div>
        </dl>
      </div>
    </section>

    <section aria-labelledby="readings-title" class="space-y-3">
      <h2 id="readings-title" class="pl-d3">{{ selected ? `Leituras de ${selected.area}` : 'Registo de leituras' }}</h2>
      <div>
        <StateCells v-if="!selected" :items="stateCells" :model-value="status" label="Filtrar leituras activas" class="border-b-0" @update:model-value="visit({ status: $event })" />
        <form class="pl-filter" role="search" @submit.prevent="visit()">
          <label for="reading-search" class="pl-filter-prompt"><Search aria-hidden="true" /><span class="sr-only">Pesquisar leituras</span></label>
          <BaseInput id="reading-search" v-model="search" type="search" data-bare class="pl-filter-input" maxlength="255" placeholder="área, localização ou nota" />
          <fieldset class="pl-filter-dates">
            <legend class="sr-only">Data da leitura</legend>
            <label for="reading-from">De</label><BaseInput id="reading-from" :model-value="from" type="date" class="ds-field" aria-label="Desde" :max="to || undefined" @update:model-value="from = $event; visit()" />
            <label for="reading-to">a</label><BaseInput id="reading-to" :model-value="to" type="date" class="ds-field" aria-label="Até" :min="from || undefined" @update:model-value="to = $event; visit()" />
          </fieldset>
          <button type="button" class="ds-button" :class="status === 'archived' ? 'ds-button-primary' : 'ds-button-ghost'" :aria-pressed="status === 'archived'"
            @click="visit({ status: status === 'archived' ? '' : 'archived' })"><Archive aria-hidden="true" /> Arquivadas</button>
          <button v-if="filtered" type="button" class="ds-chip" @click="clearFilters">Limpar filtros <X class="h-3.5 w-3.5" aria-hidden="true" /></button>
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
                <td><span class="font-medium">{{ row.area }}</span><span class="block text-xs text-[var(--pl-muted)]">{{ row.location || 'Sem localização' }}</span></td>
                <td class="pl-num text-right">
                  <span class="font-medium" :class="{ 'text-[var(--pl-bad)]': ['above', 'below'].includes(position(row.temperature_c, row.temperature_min_c, row.temperature_max_c)) }">{{ display('temperature_c', row.temperature_c) }}{{ row.temperature_c == null ? '' : ' °C' }}</span>
                  <span v-if="row.temperature_c != null" class="block text-xs text-[var(--pl-muted)]">{{ band(row.temperature_min_c, row.temperature_max_c, '°C') }}</span>
                </td>
                <td class="pl-num text-right">
                  <span class="font-medium" :class="{ 'text-[var(--pl-bad)]': ['above', 'below'].includes(position(row.humidity_percent, row.humidity_min_percent, row.humidity_max_percent)) }">{{ display('humidity_percent', row.humidity_percent) }}{{ row.humidity_percent == null ? '' : ' %' }}</span>
                  <span v-if="row.humidity_percent != null" class="block text-xs text-[var(--pl-muted)]">{{ band(row.humidity_min_percent, row.humidity_max_percent, '%') }}</span>
                </td>
                <td class="pl-num text-right">{{ display('pressure_kpa', row.pressure_kpa) }}{{ row.pressure_kpa == null ? '' : ' kPa' }}</td>
                <td class="pl-num text-right">{{ display('co2_ppm', row.co2_ppm) }}{{ row.co2_ppm == null ? '' : ' ppm' }}</td>
                <td><StatusChip :tone="row.deleted_at ? 'neutral' : states[row.status]?.tone">{{ row.deleted_at ? 'Arquivada' : display('status', row.status) }}</StatusChip></td>
                <td class="text-right">
                  <div class="flex justify-end gap-1">
                    <Link v-if="canReport && row.status === 'critical' && !row.deleted_at" :href="reportUrl(row.id)" class="ds-table-action" :aria-label="`Abrir não conformidade da leitura de ${row.area}`" title="Abrir não conformidade"><TriangleAlert class="h-4 w-4" aria-hidden="true" /></Link>
                    <button type="button" class="ds-table-action" :aria-label="`Ver o registo da leitura de ${row.area}`" title="Ver registo" @click="timeline = row"><History class="h-4 w-4" aria-hidden="true" /></button>
                    <button v-if="canEdit && !row.deleted_at" type="button" class="ds-table-action" :disabled="form.processing" :aria-label="`Corrigir a leitura de ${row.area}`" title="Corrigir" @click="write(row)"><Pencil class="h-4 w-4" aria-hidden="true" /></button>
                    <button v-if="canArchive && !row.deleted_at" type="button" class="ds-table-action ds-table-action-danger" :aria-label="`Arquivar a leitura de ${row.area}`" title="Arquivar" @click="askArchive(row)"><Archive class="h-4 w-4" aria-hidden="true" /></button>
                  </div>
                </td>
              </tr>
            </tbody>
          </DataTable>
          <div v-else class="grid justify-items-start gap-3 p-6">
            <ThermometerSun class="size-6 text-[var(--pl-muted)]" aria-hidden="true" />
            <h3 class="font-semibold">{{ filtered ? 'Sem leituras para estes filtros' : 'Ainda não há leituras' }}</h3>
            <p class="max-w-prose text-sm text-[var(--pl-muted)]">{{ filtered ? 'Alargue as datas ou limpe os filtros para ver as restantes leituras.' : 'A primeira leitura de uma área guarda os limites de controlo, que passam a ser sugeridos nas leituras seguintes.' }}</p>
            <button v-if="filtered" class="ds-button ds-button-secondary" type="button" @click="clearFilters">Limpar filtros</button>
            <button v-else-if="canAdd" class="ds-button ds-button-primary" type="button" @click="write()">Registar a primeira leitura</button>
          </div>
          <Pagination v-if="conditions.total" :current_page="conditions.current_page" :last_page="conditions.last_page"
            :from="conditions.from" :to="conditions.to" :total="conditions.total" preserve-state />
        </div>
      </div>
    </section>

    <SlideOver v-if="writing" size="narrow" :title="editing ? 'Corrigir leitura' : 'Registar leitura'" :disabled="form.processing"
      :description="editing ? `${editing.area} · ${display('recorded_at', editing.recorded_at)}` : 'Escolha a área para reutilizar a localização e os limites da última leitura.'"
      :before-close="() => { if (!form.isDirty) return true; stopWriting(); return false }" @closed="finishWriting">
      <template #content>
        <form id="reading-form" ref="editor" class="space-y-6 p-6" @submit.prevent="submit">
          <fieldset class="min-w-0 space-y-4" :disabled="form.processing">
            <div class="grid gap-4 sm:grid-cols-2">
              <BaseInput id="condition_area" v-model="form.area" label="Área" list="known-areas" autocomplete="off" required maxlength="255" :error="form.errors.area" @change="followArea()" />
              <BaseInput v-model="form.location" label="Localização" maxlength="255" :error="form.errors.location" />
              <datalist id="known-areas"><option v-for="item in areas" :key="item.area" :value="item.area">{{ item.location }}</option></datalist>
            </div>
            <DateTimePicker id="recorded_at" v-model="form.recorded_at" type="datetime-local" label="Data e hora de Luanda" :error="form.errors.recorded_at" required />
            <fieldset class="min-w-0">
              <legend class="text-sm font-semibold">Medições</legend>
              <p class="mt-1 text-sm text-[var(--pl-muted)]">Preencha pelo menos uma, com até duas casas decimais.</p>
              <div class="mt-3 grid grid-cols-2 gap-4">
                <BaseInput v-for="field in measurementFields" :id="field.key" :key="field.key" v-model="form[field.key]"
                  inputmode="decimal" autocomplete="off" :label="fieldNames[field.key]" :error="form.errors[field.key]" />
              </div>
            </fieldset>
            <div v-if="measured" class="pl-banner items-start" :class="{ critical: 'pl-banner-bad', within_limits: 'pl-banner-ok' }[verdict.status]" role="status">
              <div class="space-y-1 text-sm">
                <p class="font-semibold">{{ states[verdict.status].label }}</p>
                <p v-for="breach in verdict.breaches" :key="breach.label">{{ breach.label }} {{ formatQuantity(breach.distance) }} {{ breach.unit }} {{ breach.where === 'above' ? 'acima do máximo' : 'abaixo do mínimo' }} ({{ formatQuantity(breach.limit) }} {{ breach.unit }}).</p>
                <p v-if="verdict.status === 'pending'">Indique os limites de controlo para avaliar a temperatura e a humidade.</p>
                <p v-else-if="verdict.status === 'critical' && canReport">Depois de guardar, pode abrir a não conformidade com estes dados.</p>
              </div>
            </div>
            <details ref="limits" class="group border-y border-[var(--pl-line)]" :open="limitFields.some(({ key }) => form[key]) || undefined">
              <summary class="flex min-h-12 cursor-pointer list-none items-center justify-between gap-2 text-sm font-medium">
                Limites de controlo <ChevronDown class="size-4 group-open:rotate-180" aria-hidden="true" />
              </summary>
              <p class="text-sm text-[var(--pl-muted)]">A avaliação compara a temperatura e a humidade com estes limites. A pressão e o CO₂ ficam apenas registados.</p>
              <div class="my-4 grid grid-cols-2 gap-4">
                <BaseInput v-for="field in limitFields" :key="field.key" v-model="form[field.key]" :label="fieldNames[field.key]"
                  inputmode="decimal" autocomplete="off" :error="form.errors[field.key]" />
              </div>
            </details>
            <BaseTextarea v-model="form.notes" label="Observações" maxlength="5000" :rows="2" :error="form.errors.notes" />
            <BaseTextarea v-if="editing" v-model="form.reason" label="Motivo da correcção" required maxlength="1000" :error="form.errors.reason" />
            <p v-if="form.errors.history || form.errors.revision || form.errors.context_lab_id" tabindex="-1" role="alert" class="ds-field-error">
              {{ form.errors.history || form.errors.revision || form.errors.context_lab_id }}
            </p>
          </fieldset>
        </form>
      </template>
      <template #action_buttons>
        <div class="flex flex-wrap justify-end gap-2">
          <button type="button" class="ds-button ds-button-ghost" :disabled="form.processing" @click="stopWriting">Cancelar</button>
          <button type="submit" form="reading-form" class="ds-button ds-button-primary" :disabled="form.processing">
            {{ form.processing ? 'A guardar…' : editing ? 'Guardar correcção' : 'Registar leitura' }}
          </button>
        </div>
      </template>
    </SlideOver>

    <SlideOver v-if="timeline" :title="timeline.area" :description="display('recorded_at', timeline.recorded_at)" size="narrow" @closed="timeline = null">
      <template #content>
        <div class="space-y-6 break-words p-6">
          <StatusChip :tone="states[timeline.status]?.tone">{{ display('status', timeline.status) }}</StatusChip>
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
    <ConfirmDialog v-if="decision" v-bind="decision" />
  </div>
</template>
