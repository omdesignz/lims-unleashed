<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { Head, Link, router, useForm } from '@inertiajs/vue3'
import { ArrowRight, ClipboardPen, Plus, Search, X } from '@lucide/vue'
import ControlChartForm from '@/Components/control-charts/ControlChartForm.vue'
import ControlPlot from '@/Components/control-charts/ControlPlot.vue'
import RunSheet from '@/Components/control-charts/RunSheet.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import StateCells from '@/Components/plano/StateCells.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import SlideOver from '@/Components/slide-over.vue'
import Layout from '@/Shared/Layouts/Layout.vue'
import { attention, awaitingActions, byUrgency, distance, figure, matchesNeed, states } from '@/Support/controlCharts.mjs'
import { counted, formatDate, laboratoryDate } from '@/Utils/presentation.mjs'

/**
 * The wall of control charts: every method's recent control at a glance, what needs
 * somebody first. The figures of a run are written for all its charts in one sheet.
 */
defineOptions({ layout: Layout })

const props = defineProps({
  charts: { type: Array, default: () => [] },
  filters: { type: Object, default: () => ({}) },
  types: { type: Array, default: () => [] },
  rules: { type: Object, default: () => ({}) },
  permissions: { type: Object, default: () => ({}) },
})

const today = laboratoryDate(new Date())
const search = ref(props.filters.search ?? '')
const status = ref(props.filters.status ?? 'active')
const need = ref(props.filters.need || '')
const displayCount = ref(5)
const creating = ref(false)
const recording = ref(false)

const count = key => props.charts.filter(chart => matchesNeed(chart, key, today)).length
const cells = computed(() => [
  { key: 'action', label: 'Cartas com acções em aberto', value: count('action'), tone: count('action') ? 'bad' : null },
  ...(count('source') || need.value === 'source' ? [{ key: 'source', label: 'Origem por confirmar', value: count('source'), tone: 'wait' }] : []),
  { key: 'late', label: 'Controlo em atraso', value: count('late'), tone: count('late') ? 'wait' : null },
  { key: 'warning', label: 'Último ponto em aviso', value: count('warning') },
  { key: 'unset', label: 'Sem limites', value: count('unset') },
  { key: 'steady', label: 'Sem pendências', value: count('steady') },
])
const wall = computed(() => props.charts.filter(chart => matchesNeed(chart, need.value, today)).sort(byUrgency(today)))
const waiting = computed(() => awaitingActions(wall.value))
const asks = {
  action: chart => counted(chart.open_actions, 'ponto sem acção registada', 'pontos sem acção registada'),
  late: chart => `Controlo esperado até ${formatDate(chart.control_due_at)}`,
  unset: chart => `Limites por definir, ${chart.point_count ? counted(chart.point_count, 'ponto', 'pontos') : 'sem pontos'}`,
}

let timer = null
watch(search, () => {
  clearTimeout(timer)
  timer = setTimeout(reload, 300)
})
onBeforeUnmount(() => clearTimeout(timer))
function setNeed(key) {
  need.value = need.value === key ? '' : key
  reload()
}
function setStatus(value) {
  status.value = value
  need.value = ''
  reload()
}
function reload() {
  clearTimeout(timer)
  displayCount.value = 5
  router.get(route('control-charts.index'), { need: need.value || undefined, search: search.value || undefined, status: status.value === 'active' ? undefined : status.value }, { preserveState: true, preserveScroll: true, replace: true })
}

const form = useForm({
  name: '', chart_type: 'mean', parameter_id: null, control_product_id: null, method: '', matrix: '', control_material: '', material_lot: '', unit: '',
  centre_line: '', standard_deviation: '', limits_basis: '', reference_value: '', reference_uncertainty: '', control_interval_days: '', notes: '',
})
const submit = () => form.post(route('control-charts.store'), { onSuccess: () => { creating.value = false; form.reset() } })
</script>

<template>
  <div class="pl-page space-y-6">
    <Head title="Cartas de controlo" />
    <PageHeader :trail="[{ title: 'Cartas de controlo' }]" title="Cartas de controlo" lede="Acompanhe as corridas, os prazos e os sinais que ainda exigem intervenção.">
      <template #actions>
        <Link v-if="permissions.samples" :href="route('vap_samples.internal_qc')" class="ds-button ds-button-quiet">CQ interno</Link>
        <button v-if="permissions.add" type="button" class="ds-button ds-button-secondary" @click="creating = true"><Plus aria-hidden="true" /> Nova carta</button>
        <button v-if="permissions.edit && status === 'active' && charts.length" type="button" class="ds-button ds-button-primary" @click="recording = true"><ClipboardPen aria-hidden="true" /> Registar corrida</button>
      </template>
    </PageHeader>

    <StateCells v-if="status === 'active'" :model-value="need" :items="cells" label="Filtrar cartas pelo que precisam" @update:model-value="setNeed" />

    <form class="pl-filter" role="search" @submit.prevent="reload">
      <label for="chart-search" class="pl-filter-prompt"><Search aria-hidden="true" /><span class="sr-only">Pesquisar por carta, método, parâmetro, material, lote ou corrida</span></label>
      <BaseInput id="chart-search" v-model="search" type="search" data-bare class="pl-filter-input" maxlength="120" placeholder="Carta, método, lote ou corrida" />
      <div class="pl-segmented" aria-label="Estado das cartas">
        <button type="button" :aria-pressed="status === 'active'" @click="setStatus('active')">Activas</button>
        <button type="button" :aria-pressed="status === 'archived'" @click="setStatus('archived')">Arquivadas</button>
      </div>
      <button v-if="need" type="button" class="ds-chip" @click="setNeed('')">{{ cells.find(cell => cell.key === need)?.label }} <X class="h-3.5 w-3.5" aria-hidden="true" /></button>
    </form>

    <p v-if="need === 'source' && wall.length" class="text-sm text-[var(--pl-muted)]">Abra uma carta para verificar o primeiro ponto afectado.</p>
    <section v-else-if="waiting.length" class="pl-panel" aria-labelledby="cc-actions-title">
      <header class="pl-panel-head flex-wrap">
        <h2 id="cc-actions-title" class="pl-k">Acções pendentes · {{ waiting.length }}</h2>
        <span class="text-sm text-[var(--pl-muted)]">Medições mais antigas primeiro</span>
      </header>
      <ol class="divide-y divide-[var(--pl-line)]">
        <li v-for="{ chart, point } in waiting.slice(0, displayCount)" :key="point.id" class="cc-action">
          <div class="grid min-w-0 gap-1">
            <strong>{{ chart.name }}</strong>
            <span class="text-[var(--pl-muted)]">{{ point.measured_at }} · Ponto {{ point.sequence }}{{ point.run_reference ? ' · ' + point.run_reference : '' }}</span>
          </div>
          <div class="grid min-w-0 gap-1">
            <span class="pl-num font-medium text-[var(--pl-bad)]">{{ figure(point.value) }} {{ chart.unit }}</span>
            <span>{{ point.historical_signal ? 'Sinal anterior · ' : '' }}{{ point.action_rule_labels.join(' ') }}</span>
          </div>
          <Link class="ds-button ds-button-secondary" :href="route('control-charts.show', { chart: chart.id, point: point.id })" :aria-label="'Rever ' + chart.name + ', ponto ' + point.sequence">{{ permissions.edit ? 'Rever ponto' : 'Ver ponto' }}<ArrowRight aria-hidden="true" /></Link>
        </li>
      </ol>
      <button v-if="waiting.length > displayCount" type="button" class="ds-button ds-button-quiet m-2" @click="displayCount += 10">Mostrar mais acções ({{ waiting.length - displayCount }})</button>
    </section>

    <ul v-if="wall.length" class="cc-wall">
      <li v-for="chart in wall" :key="chart.id" :data-need="status === 'active' ? attention(chart, today) : undefined">
        <Link :href="need === 'source' ? route('control-charts.show', { chart: chart.id, point: chart.first_source_issue }) : route('control-charts.show', chart.id)">
          <span class="head">
            <span class="min-w-0">
              <strong>{{ chart.name }}</strong>
              <small>{{ [chart.parameter, chart.method, chart.control_material].filter(Boolean).join(' · ') || chart.type_label }}</small>
            </span>
            <StatusChip v-if="chart.state && chart.has_limits" :tone="states[chart.state].tone">Último · {{ chart.state_label }}</StatusChip>
          </span>
          <ControlPlot compact :points="chart.points" :limits="chart.limits" :is-range="chart.is_range" :label="`${chart.name}: ${chart.state_label ?? 'sem pontos'}, ${counted(chart.point_count, 'ponto', 'pontos')}`" />
          <span class="last">
            <b>{{ chart.latest_value === null ? '—' : figure(chart.latest_value) }}<small v-if="chart.unit && chart.latest_value !== null">{{ chart.unit }}</small></b>
            <span class="pl-num">{{ distance(chart.latest_value, chart.limits, chart.is_range) }}</span>
            <span class="when">{{ chart.last_measured_at ?? 'Sem pontos' }}</span>
          </span>
          <span v-if="status === 'active' && asks[attention(chart, today)]" class="ask">{{ asks[attention(chart, today)](chart) }}</span>
          <span v-if="chart.source_issues" class="ask text-[var(--pl-bad)]">{{ counted(chart.source_issues, 'ponto com origem por confirmar', 'pontos com origem por confirmar') }}</span>
        </Link>
      </li>
    </ul>

    <div v-else class="ds-empty-state grid justify-items-start gap-2 p-6">
      <strong>{{ need || search ? 'Nenhuma carta neste filtro' : status === 'archived' ? 'Sem cartas arquivadas' : 'Ainda não há cartas de controlo' }}</strong>
      <p v-if="!need && !search && status === 'active'" class="max-w-xl text-sm text-[var(--pl-muted)]">Crie uma carta por ensaio e material de controlo. O cálculo usa pelo menos 10 pontos incluídos. A aplicação assinala os limites calculados com menos de 20 pontos como provisórios.</p>
      <button v-if="!need && !search && status === 'active' && permissions.add" type="button" class="ds-button ds-button-primary mt-2" @click="creating = true">Criar a primeira carta</button>
    </div>

    <RunSheet v-if="recording" :charts="charts" :rules="rules" @close="recording = false" />

    <SlideOver v-if="creating" title="Nova carta de controlo" description="O tipo de carta não muda depois de criada." :disabled="form.processing" @closed="creating = false">
      <template #content>
        <form id="control-chart-create" class="px-6 py-5" @submit.prevent="submit"><ControlChartForm :form="form" :types="types" creating /></form>
      </template>
      <template #action_buttons>
        <div class="flex justify-end gap-2">
          <button type="button" class="ds-button ds-button-secondary" :disabled="form.processing" @click="creating = false">Cancelar</button>
          <button type="submit" form="control-chart-create" class="ds-button ds-button-primary" :disabled="form.processing">Criar carta</button>
        </div>
      </template>
    </SlideOver>
  </div>
</template>

<style scoped>
.pl-filter { border-bottom: 1px solid var(--pl-line); }
.cc-action { display: grid; grid-template-columns: 1fr 1.4fr auto; align-items: center; gap: 1rem; padding: 1rem; font-size: var(--type-body); overflow-wrap: anywhere; }
@media (max-width: 720px) { .cc-action { grid-template-columns: minmax(0, 1fr); gap: .75rem; justify-items: start; } }
.cc-wall { display: grid; grid-template-columns: repeat(auto-fill, minmax(min(100%, 320px), 1fr)); gap: 1px; padding: 1px; }
.cc-wall > li { min-width: 0; outline: 1px solid var(--pl-line); }
.cc-wall a { display: grid; grid-template-rows: auto auto auto 1fr; gap: 14px; height: 100%; padding: 16px; transition: background-color 120ms var(--pl-ease); }
.cc-wall a:hover { background: var(--pl-layer); }
.cc-wall a:focus-visible { outline-offset: -3px; }
[data-need="action"], [data-need="source"] { box-shadow: inset 0 3px var(--pl-bad); }
[data-need="late"] { box-shadow: inset 0 3px var(--pl-warn); }
.head { display: flex; align-items: flex-start; justify-content: space-between; gap: 12px; min-height: 42px; }
.head strong { display: block; font-size: var(--type-lead); font-weight: 600; letter-spacing: -0.01em; line-height: 1.3; overflow-wrap: anywhere; }
.head small { display: block; color: var(--pl-muted); font-size: var(--type-caption); overflow-wrap: anywhere; }
.last { display: flex; align-items: baseline; gap: 12px; color: var(--pl-muted); font-size: var(--type-caption); }
.last b { color: var(--pl-fg); font: 700 var(--type-section)/1 var(--pl-sans); letter-spacing: -0.03em; font-variant-numeric: tabular-nums; }
.last b small { margin-left: 4px; font: 500 var(--type-caption)/1 var(--pl-sans); letter-spacing: 0; color: var(--pl-muted); }
.when { margin-left: auto; font-family: var(--pl-mono); }
.ask { align-self: end; border-top: 1px solid var(--pl-line); padding-top: 10px; font-size: var(--type-caption); font-weight: 600; }
[data-need="action"] .ask { color: var(--pl-bad); }
[data-need="late"] .ask { color: var(--pl-warn); }
</style>
