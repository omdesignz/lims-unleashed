<script setup>
import UncertaintyBudgetLinks from '@/Components/UncertaintyBudgetLinks.vue'
import BudgetForm from '@/Pages/QMS/partials/BudgetForm.vue'
import ReviewDecisions from '@/Components/ReviewDecisions.vue'
import { computed, ref } from 'vue'
import { Head, Link, router, useForm } from '@inertiajs/vue3'
import { Calculator, FileDown, RefreshCw, SquarePen, TriangleAlert } from '@lucide/vue'
import ControlChartForm from '@/Components/control-charts/ControlChartForm.vue'
import ControlPlot from '@/Components/control-charts/ControlPlot.vue'
import LimitsDialog from '@/Components/control-charts/LimitsDialog.vue'
import PointReview from '@/Components/control-charts/PointReview.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import DraftGuard from '@/Components/DraftGuard.vue'
import ConfirmDialog from '@/Components/confirm-dialog.vue'
import SlideOver from '@/Components/slide-over.vue'
import DataTable from '@/Components/tables/DataTable.vue'
import { useConfirmation } from '@/Composables/useConfirmation'
import Layout from '@/Shared/Layouts/Layout.vue'
import { decimalsOf, distance, entryValue, figure, judgeReading, percent, states } from '@/Support/controlCharts.mjs'
import { alerts, showScore } from '@/Utils/proficiencyRound.mjs'
import ScoreTrend from '@/Pages/ProficiencyTest/partials/ScoreTrend.vue'
import { counted, daysUntil, formatDate, laboratoryDate } from '@/Utils/presentation.mjs'

/**
 * One control chart. A value is judged as it is typed, drawn on the chart before it is
 * recorded; what is out of control waits under it until somebody writes what was done.
 */
defineOptions({ layout: Layout })

const preparingBudget = ref(false)
const props = defineProps({
  budgetDraft: Object,
  uncertaintyBudgets: { type: Array, default: () => [] },
  proficiency: { type: Object, default: null },
  pointEquipment: { type: [Object, Array], default: () => ({}) },
  reviewDecisions: { type: Array, default: () => [] },
  chart: { type: Object, required: true },
  limits: { type: Object, default: null },
  points: { type: Array, default: () => [] },
  statistics: { type: Object, required: true },
  performance: { type: Object, required: true },
  selectedPoint: { type: Number, default: null },
  pointHistory: { type: [Object, Array], default: () => ({}) },
  limitHistory: { type: Array, default: () => [] },
  controlSamples: { type: Array, default: () => [] },
  rules: { type: Object, default: () => ({}) },
  minimumPointsForLimits: { type: Number, default: 10 },
  recommendedPointsForLimits: { type: Number, default: 20 },
  permissions: { type: Object, default: () => ({}) },
})

const { decision, confirm } = useConfirmation()
const isRange = computed(() => props.chart.is_range)
const canRecord = computed(() => props.permissions.edit && props.chart.status === 'active')
const canReport = computed(() => props.permissions.report)
const withUnit = value => (value === null || value === undefined ? '—' : `${figure(value)}${props.chart.unit ? ` ${props.chart.unit}` : ''}`)

const span = ref(30)
const spans = computed(() => [30, 60].filter(amount => amount < props.points.length))
const shown = computed(() => (span.value ? props.points.slice(-span.value) : props.points))
const conflicts = computed(() => props.points.filter(point => point.source_issue && !point.excluded))
const waiting = computed(() => props.points.filter(point => point.needs_action))
const late = computed(() => (props.chart.control_due_at && daysUntil(props.chart.control_due_at) < 0 ? -daysUntil(props.chart.control_due_at) : 0))

// The value being typed is judged and drawn before it is recorded.
const entry = useForm({ measured_at: laboratoryDate(new Date()), value: '', replicate_a: '', replicate_b: '', run_reference: '', notes: '' })
const typed = computed(() => entryValue(entry, isRange.value))
const verdict = computed(() => judgeReading(props.points, props.limits, typed.value, entry.measured_at))
const pending = computed(() => (verdict.value && !verdict.value.backdated && canRecord.value ? { value: typed.value, state: verdict.value.state } : null))
function record() {
  entry.transform(data => (isRange.value ? { ...data, value: undefined } : { ...data, replicate_a: undefined, replicate_b: undefined }))
    .post(route('control-charts.points.store', props.chart.id), { preserveScroll: true, onSuccess: () => entry.reset('value', 'replicate_a', 'replicate_b', 'notes') })
}

const reviewId = ref(props.selectedPoint)
const reviewing = computed({
  get: () => props.points.find(point => point.id === reviewId.value) || null,
  set: point => { reviewId.value = point?.id ?? null },
})
function closePoint() {
  reviewing.value = null
  const url = new URL(window.location.href)
  if (!url.searchParams.has('point')) return
  url.searchParams.delete('point')
  router.replace({ url: url.pathname + url.search + url.hash, preserveState: true, preserveScroll: true })
}
const computing = ref(false)
const editing = ref(false)
const listed = ref(12)
const decimals = computed(() => decimalsOf(props.points))
const exact = value => figure(value, false, decimals.value)
const rows = computed(() => [...props.points].reverse().slice(0, listed.value))

const text = value => (value === null || value === undefined ? '' : String(value).replace('.', ','))
const chartFields = () => ({
  revision: props.chart.limits_revision,
  name: props.chart.name, parameter_id: props.chart.parameter_id, control_product_id: props.chart.control_product_id,
  ...Object.fromEntries(['method', 'matrix', 'control_material', 'material_lot', 'unit', 'limits_basis', 'notes'].map(key => [key, props.chart[key] ?? ''])),
  ...Object.fromEntries(['centre_line', 'standard_deviation', 'reference_value', 'reference_uncertainty', 'control_interval_days'].map(key => [key, text(props.chart[key])])),
  chart_type: props.chart.chart_type,
})
const details = useForm(chartFields())
const editStale = computed(() => Boolean(details.errors.revision) || details.revision !== props.chart.limits_revision)
function editChart() {
  details.defaults(chartFields())
  details.reset()
  details.clearErrors()
  editing.value = true
}
function closeEditor() {
  if (details.processing) return false
  if (!details.isDirty) {
    editing.value = false
  } else {
    confirm({ title: 'Descartar alterações?', description: 'Os dados da carta ainda não foram guardados.', confirm: 'Descartar', cancel: 'Continuar a editar', variant: 'warning' })
      .then(leave => { if (leave) editing.value = false })
  }
  return false
}
function save(status = null) {
  if (details.processing || editStale.value) return
  details.transform(({ chart_type, ...data }) => {
    if (status) return { status, revision: data.revision }
    if (props.chart.has_result_points) {
      delete data.parameter_id
      delete data.control_product_id
    }
    return data
  }).put(route('control-charts.update', props.chart.id), { preserveScroll: true, onSuccess: () => { editing.value = false } })
}
async function setStatus(status) {
  if (details.processing || editStale.value || details.isDirty) return
  if (status === 'archived' && !await confirm({
    title: 'Arquivar esta carta?', description: 'Deixará de receber pontos e de aparecer nas cartas activas.' + (waiting.value.length ? ' Ainda há sinais por rever.' : ''),
    confirm: 'Arquivar carta', cancel: 'Voltar à carta', variant: 'warning',
  })) return
  save(status)
}
async function remove() {
  if (details.processing || details.isDirty || editStale.value) return
  const count = counted(props.points.length, 'ponto', 'pontos')
  if (await confirm({
    title: 'Eliminar carta de controlo?',
    description: props.chart.name + ' (' + count + ') deixará de aparecer nas listas.' + (waiting.value.length ? ' Ainda há sinais por rever.' : '') + ' Para manter a consulta, pode arquivar a carta.',
    confirm: 'Eliminar', cancel: 'Voltar à carta', variant: 'warning',
  })) details.transform(({ revision }) => ({ revision })).delete(route('control-charts.destroy', props.chart.id))
}
const feed = useForm({})

const limitRows = computed(() => (props.limits ? [
  ['Acção', isRange.value ? `até ${figure(props.limits.upper_action)}` : `${figure(props.limits.lower_action)} a ${figure(props.limits.upper_action)}`],
  ['Aviso', isRange.value ? `até ${figure(props.limits.upper_warning)}` : `${figure(props.limits.lower_warning)} a ${figure(props.limits.upper_warning)}`],
  [isRange.value ? 'Amplitude média' : 'Linha central', figure(props.limits.centre)],
  ...(isRange.value ? [] : [['Desvio-padrão', figure(props.chart.standard_deviation)]]),
] : []))

const review = computed(() => props.performance.review)
const reviewText = {
  wider: () => `${review.value.outside} dos últimos 60 pontos passaram os limites de aviso: os valores estão mais dispersos do que os limites supõem.`,
  narrower: () => `${review.value.outside === 1 ? 'Só 1' : 'Nenhum'} dos últimos 60 pontos passou os limites de aviso: os limites estão largos demais para este método.`,
  shifted: () => `A média dos últimos 60 pontos afastou-se ${figure(Math.abs(review.value.shift))} s da linha central.`,
}
</script>

<template>
  <div class="pl-page space-y-6" data-template="dossier">
    <Head :title="chart.name" />
    <PageHeader :trail="[{ title: 'Cartas de controlo', url: route('control-charts.index') }, { title: chart.name }]" :title="chart.name" :lede="[chart.type_label, chart.parameter, chart.method, chart.control_material].filter(Boolean).join(' · ')">
      <template #badges>
        <StatusChip v-if="chart.status === 'archived'" tone="done">Arquivada</StatusChip>
        <StatusChip v-else-if="chart.state && limits" :tone="states[chart.state].tone">Último ponto · {{ chart.state_label }}</StatusChip>
        <StatusChip v-if="waiting.length" tone="bad">{{ counted(waiting.length, 'acção pendente', 'acções pendentes') }}</StatusChip>
        <StatusChip v-if="late" tone="wait">Controlo em atraso há {{ counted(late, 'dia', 'dias') }}</StatusChip>
      </template>
      <template #actions>
        <a :href="route('control-charts.pdf', chart.id)" class="ds-button ds-button-secondary"><FileDown aria-hidden="true" /> PDF</a>
        <button v-if="permissions.edit" type="button" class="ds-button ds-button-secondary" @click="editChart"><SquarePen aria-hidden="true" /> Editar</button>
      </template>
    </PageHeader>

    <div v-if="!limits" class="pl-banner pl-banner-warn flex flex-wrap items-center justify-between gap-4 p-5">
      <p class="max-w-2xl"><strong class="block">Sem limites, os pontos ficam registados mas ninguém é avisado.</strong><span class="text-sm">Escreva-os em Editar, ou calcule-os a partir de {{ minimumPointsForLimits }} pontos ou mais. Esta carta tem {{ statistics.count }}.</span></p>
      <button v-if="permissions.edit" type="button" class="ds-button ds-button-primary" :disabled="statistics.count < minimumPointsForLimits" @click="computing = true"><Calculator aria-hidden="true" /> Calcular limites</button>
    </div>

    <section v-if="conflicts.length" class="pl-banner pl-banner-warn p-4 text-sm" aria-labelledby="cc-source-issues">
      <div class="grid min-w-0 gap-2">
        <h2 id="cc-source-issues" class="font-semibold">Origem por confirmar · {{ counted(conflicts.length, 'ponto', 'pontos') }}</h2>
        <p>Os valores originais mantêm-se na carta. Confira estes pontos antes de recalcular os limites.</p>
        <ul class="grid gap-1">
          <li v-for="point in conflicts" :key="point.id">
            <button type="button" class="ds-link py-1 text-left" @click="reviewing = point">Ponto {{ point.sequence }} · {{ point.measured_at }}</button> · {{ point.source_issue }}
          </li>
        </ul>
      </div>
    </section>

    <ReviewDecisions :decisions="reviewDecisions" />
    <section class="pl-panel" aria-labelledby="plot-title">
      <header class="pl-panel-head">
        <h2 id="plot-title" class="pl-k">Carta</h2>
        <div v-if="spans.length" class="pl-segmented" aria-label="Pontos à vista">
          <button v-for="amount in spans" :key="amount" type="button" :aria-pressed="span === amount" @click="span = amount">Últimos {{ amount }}</button>
          <button type="button" :aria-pressed="!span || span >= points.length" @click="span = 0">Todos</button>
        </div>
      </header>
      <div class="px-5 pt-5 pb-3">
        <ControlPlot :points="shown" :limits="limits" :is-range="isRange" :unit="chart.unit ?? ''" :decimals="decimals" :pending="pending" :label="`${chart.name}: ${counted(shown.length, 'ponto', 'pontos')}. Os valores estão na tabela mais abaixo.`" @choose="reviewing = $event" />
      </div>
      <form v-if="canRecord" class="cc-entry" aria-label="Registar valor de controlo" @submit.prevent="record">
        <BaseInput v-model="entry.measured_at" type="date" label="Data" :error="entry.errors.measured_at" required />
        <template v-if="isRange">
          <BaseInput v-model="entry.replicate_a" label="1.ª réplica" inputmode="decimal" autocomplete="off" :error="entry.errors.replicate_a" />
          <BaseInput v-model="entry.replicate_b" label="2.ª réplica" inputmode="decimal" autocomplete="off" :error="entry.errors.replicate_b" />
        </template>
        <BaseInput v-else v-model="entry.value" :label="chart.unit ? `Valor, ${chart.unit}` : 'Valor'" inputmode="decimal" autocomplete="off" :error="entry.errors.value" />
        <BaseInput v-model="entry.run_reference" label="Corrida ou lote" maxlength="120" :error="entry.errors.run_reference" />
        <button type="submit" class="ds-button ds-button-primary" :disabled="entry.processing || typed === null">Registar</button>
        <p class="cc-says" aria-live="polite" :data-tone="verdict ? states[verdict.state].tone : undefined">
          <template v-if="verdict"><span v-if="verdict.backdated">Medição anterior · previsão pela ordem de medição. </span><b>{{ states[verdict.state].label }}</b> {{ [isRange ? `amplitude ${figure(typed)}` : null, distance(typed, limits, isRange)].filter(Boolean).join(', ') }} {{ verdict.rules.map(rule => rules[rule]).join(' ') }}</template>
          <span v-else-if="entry.value || entry.replicate_a || entry.replicate_b">Confira a data e {{ isRange ? 'as duas réplicas.' : 'o valor.' }}</span>
          <span v-if="entry.errors['entries.0.chart_id']" role="alert" class="ds-field-error">{{ entry.errors['entries.0.chart_id'] }}</span>
        </p>
      </form>
    </section>

    <div class="pl-dossier-grid">
      <div class="grid content-start gap-8">
        <section v-if="waiting.length" class="pl-panel" aria-labelledby="waiting-title">
          <header class="pl-panel-head"><h2 id="waiting-title" class="pl-k">À espera de acção</h2><span class="pl-num text-sm text-[var(--pl-bad)]">{{ waiting.length }}</span></header>
          <ul>
            <li v-for="point in waiting" :key="point.id" class="cc-waiting">
              <div class="min-w-0">
                <strong>{{ withUnit(point.value) }}</strong>
                <span class="pl-num">{{ point.measured_at }}{{ point.run_reference ? ` · ${point.run_reference}` : '' }}</span>
                <p>{{ point.historical_signal ? 'Sinal anterior ainda em aberto. ' : '' }}{{ point.action_rule_labels.join(' ') }}</p>
              </div>
              <div class="flex flex-wrap gap-2">
                <Link v-if="point.deviations?.length" :href="point.deviations[0].url" class="ds-button ds-button-primary">{{ point.deviations[0].number }} · Acompanhar</Link>
                <Link v-else-if="canReport" :href="route('vap_non_conformities.create', { control_point: point.id })" class="ds-button ds-button-secondary"><TriangleAlert aria-hidden="true" /> Abrir não conformidade</Link>
                <button type="button" class="ds-button" :class="point.case_pending ? 'ds-button-secondary' : 'ds-button-primary'" @click="reviewing = point">{{ permissions.edit && !point.case_pending ? 'Registar acção' : 'Ver sinal' }}</button>
              </div>
            </li>
          </ul>
        </section>

        <section class="pl-panel" aria-labelledby="points-title">
          <header class="pl-panel-head"><h2 id="points-title" class="pl-k">Registo</h2><span class="text-sm text-[var(--pl-muted)]">{{ counted(points.length, 'valor', 'valores') }}{{ statistics.excluded ? `, ${counted(statistics.excluded, 'excluído', 'excluídos')}` : '' }}</span></header>
          <DataTable v-if="points.length">
            <thead><tr><th scope="col">N.º</th><th scope="col">Data</th><th scope="col">Corrida</th><th scope="col" class="text-right">{{ isRange ? 'Amplitude' : 'Valor' }}</th><th scope="col">Avaliação</th><th scope="col"><span class="sr-only">Abrir</span></th></tr></thead>
            <tbody>
              <tr v-for="point in rows" :key="point.id">
                <td class="pl-num">{{ point.sequence }}</td>
                <td class="pl-num">{{ point.measured_at }}</td>
                <td>
                  <Link v-if="point.sample_entry_url" :href="point.sample_entry_url" class="ds-link">{{ point.run_reference || point.sample_entry_code }}</Link><template v-else>{{ point.run_reference || '—' }}</template>
                  <span class="block text-xs text-[var(--pl-muted)]">{{ point.from_result ? 'Resultado aprovado' : point.recorded_by }}</span>
                </td>
                <td class="pl-num text-right"><b :class="{ 'line-through': point.excluded }">{{ exact(point.value) }}</b><span class="block text-xs text-[var(--pl-muted)]">{{ isRange ? `${exact(point.replicate_a)} e ${exact(point.replicate_b)}` : distance(point.value, limits, false) }}</span></td>
                <td>
                  <StatusChip :tone="states[point.state].tone">{{ point.state_label }}</StatusChip>
                  <button v-if="pointEquipment[point.id]?.blocked" type="button" class="ds-link mt-1 block text-xs" @click="reviewing = point">Equipamento por verificar</button>
                  <Link v-if="point.deviations?.length" :href="point.deviations[0].url" class="ds-link mt-1 block text-xs">{{ point.deviations[0].number }} · {{ point.case_verified ? 'Eficácia confirmada' : 'Em acompanhamento' }}</Link>
                  <span v-if="point.historical_signal && !point.deviations?.length" class="mt-1 block text-xs" :class="point.needs_action ? 'text-[var(--pl-bad)]' : 'text-[var(--pl-muted)]'">{{ point.needs_action ? 'Sinal anterior sem acção' : 'Com sinal anterior' }}</span>
                  <span v-if="point.excluded ? point.exclusion_reason : point.corrective_action || point.rule_labels.length" class="mt-1 block max-w-sm text-xs text-[var(--pl-muted)]">{{ point.excluded ? point.exclusion_reason : point.corrective_action ? `Acção: ${point.corrective_action}` : point.rule_labels.join(' ') }}</span>
                </td>
                <td class="text-right"><button type="button" class="ds-table-action" :aria-label="`Abrir ponto ${point.sequence}`" @click="reviewing = point">{{ permissions.edit ? 'Rever' : 'Ver' }}</button></td>
              </tr>
            </tbody>
          </DataTable>
          <p v-else class="p-5 text-sm text-[var(--pl-muted)]">O primeiro valor registado aparece aqui e na carta.</p>
          <div v-if="points.length > listed" class="border-t border-[var(--pl-line)] p-3 text-center"><button type="button" class="ds-table-action" @click="listed = points.length">Mostrar os {{ points.length }} valores</button></div>
        </section>
      </div>

      <aside class="grid content-start gap-8">
        <section v-if="limits" class="pl-panel" aria-labelledby="limits-title">
          <header class="pl-panel-head"><h2 id="limits-title" class="pl-k">Limites</h2><button v-if="permissions.edit" type="button" class="ds-table-action" :disabled="statistics.count < minimumPointsForLimits" @click="computing = true">Recalcular</button></header>
          <dl class="pl-facts"><div v-for="[name, value] in limitRows" :key="name" class="pl-fact"><dt>{{ name }}</dt><dd class="pl-num">{{ value }}</dd></div></dl>
          <p v-if="chart.limits_source === 'computed' && chart.limits_point_count < recommendedPointsForLimits" class="cc-note text-[var(--pl-warn)]">Limites provisórios · {{ counted(chart.limits_point_count, 'ponto incluído', 'pontos incluídos') }}. Reveja o cálculo com {{ recommendedPointsForLimits }} ou mais.</p>
          <p class="cc-note">{{ chart.limits_basis || chart.limits_source_label }}<span class="block text-[var(--pl-muted)]">{{ [chart.limits_set_at, chart.limits_set_by].filter(Boolean).join(' · ') }}</span></p>
        </section>

        <UncertaintyBudgetLinks :budgets="uncertaintyBudgets" />
        <section class="pl-panel" aria-labelledby="method-title">
          <header class="pl-panel-head"><h2 id="method-title" class="pl-k">O que a carta diz do método</h2></header>
          <p v-if="!performance.precision" class="cc-note">A precisão aparece com {{ performance.minimum }} pontos. Esta carta tem {{ performance.count }}.</p>
          <template v-else>
            <dl class="pl-facts">
              <div class="pl-fact"><dt>{{ isRange ? 'Repetibilidade (s)' : 'Precisão intermédia (s)' }}</dt><dd class="pl-num">{{ withUnit(performance.precision.standard_deviation) }}<span class="block text-[var(--pl-muted)]">{{ percent(performance.precision.relative) }}, {{ counted(performance.precision.count, 'ponto') }}</span></dd></div>
              <div v-if="!isRange" class="pl-fact"><dt>Média</dt><dd class="pl-num">{{ withUnit(performance.precision.mean) }}</dd></div>
              <div v-if="performance.bias" class="pl-fact"><dt>Viés</dt><dd class="pl-num" :class="{ 'text-[var(--pl-bad)]': performance.bias.significant }">{{ figure(performance.bias.difference, true) }} {{ chart.unit }}<span class="block">{{ percent(performance.bias.relative, true) }} do valor do material</span></dd></div>
              <div v-if="performance.uncertainty" class="pl-fact"><dt>Incerteza expandida</dt><dd class="pl-num">± {{ withUnit(performance.uncertainty.expanded) }}<span class="block text-[var(--pl-muted)]">{{ percent(performance.uncertainty.relative) }}, k = 2</span></dd></div>
            </dl>
            <p v-if="performance.bias?.significant" class="cc-note">O método lê sistematicamente {{ performance.bias.difference > 0 ? 'acima' : 'abaixo' }} do valor de referência.</p>
            <p v-if="performance.bias && !performance.bias.has_reference_uncertainty" class="cc-note">A incerteza não conta com a do valor de referência, que ainda não foi indicada.</p>
            <p v-else-if="!performance.bias && !isRange" class="cc-note">Indique em Editar o valor do material de controlo para ver o viés e a incerteza.</p>
          </template>
          <div v-if="budgetDraft && performance.precision" class="cc-note">
            <button type="button" class="ds-link" @click="preparingBudget = true">Preparar orçamento de incerteza</button>
            <BudgetForm v-if="preparingBudget" :budget="budgetDraft.scope" :lab-id="budgetDraft.lab_id" :parameters="[budgetDraft.parameter]" :expressions="budgetDraft.expressions" @closed="preparingBudget = false" />
          </div>
          <div v-if="limits" class="cc-review">
            <h3>Os limites ainda servem?</h3>
            <p v-if="review.count < review.needed">A revisão faz-se com {{ review.needed }} pontos. Faltam {{ review.needed - review.count }}.</p>
            <p v-else-if="!review.findings.length">Sim: {{ counted(review.outside, 'ponto', 'pontos') }} em 60 fora dos limites de aviso{{ isRange ? '' : ' e a média no lugar' }}.</p>
            <p v-for="finding in review.findings" v-else :key="finding" data-bad>{{ reviewText[finding]() }}</p>
          </div>
        </section>

        <section v-if="proficiency" class="pl-panel" aria-labelledby="rounds-title">
          <header class="pl-panel-head"><h2 id="rounds-title" class="pl-k">Ensaios de proficiência</h2></header>
          <div class="grid gap-2 p-5 text-sm">
            <ScoreTrend :rounds="proficiency.rounds" :name="proficiency.name" />
            <p><Link :href="route('proficiency_tests.show', proficiency.rounds.at(-1).id)" class="ds-link">{{ proficiency.rounds.at(-1).reference }}</Link> <span class="text-[var(--pl-muted)]">{{ [showScore(proficiency.rounds.at(-1).score), formatDate(proficiency.rounds.at(-1).date)].join(' · ') }}</span></p>
            <p v-if="proficiency.alert" class="font-medium" :class="alerts[proficiency.alert].tone === 'bad' ? 'text-[var(--pl-bad)]' : 'text-[var(--pl-warn)]'">{{ alerts[proficiency.alert].label }}</p>
          </div>
        </section>

        <section class="pl-panel" aria-labelledby="samples-title">
          <header class="pl-panel-head"><h2 id="samples-title" class="pl-k">Amostras de controlo</h2><button v-if="canRecord && chart.feeds_from_results" type="button" class="ds-icon-button" :disabled="feed.processing" aria-label="Trazer resultados aprovados" title="Trazer resultados aprovados" @click="feed.post(route('control-charts.feed', chart.id), { preserveScroll: true })"><RefreshCw aria-hidden="true" /></button></header>
          <p class="cc-note">{{ chart.feeds_from_results ? `Os resultados aprovados de ${chart.parameter} em amostras de ${chart.control_product} entram na carta sozinhos.` : 'Os valores são registados à mão. Para os receber dos resultados, escolha em Editar o parâmetro e um material marcado no catálogo como material de controlo interno.' }}</p>
          <ul v-if="controlSamples.length" class="border-t border-[var(--pl-line)]">
            <li v-for="sample in controlSamples" :key="sample.id" class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1 border-b border-[var(--pl-line)] px-5 py-3 text-sm last:border-b-0">
              <Link :href="sample.url" class="ds-link pl-num">{{ sample.code }}</Link><span class="text-[var(--pl-muted)]">{{ sample.points ? counted(sample.points, 'ponto', 'pontos') : 'Sem ponto' }}</span>
              <p v-for="issue in sample.issues" :key="issue" class="w-full text-[var(--pl-muted)]">{{ issue }}</p>
            </li>
          </ul>
        </section>

        <section v-if="limitHistory.length > 1" class="pl-panel" aria-labelledby="history-title">
          <header class="pl-panel-head"><h2 id="history-title" class="pl-k">Limites anteriores</h2></header>
          <ol class="pl-history">
            <li v-for="item in limitHistory" :key="item.id"><strong class="pl-num">{{ item.centre_line === null ? 'Limites retirados' : figure(item.centre_line) }}{{ item.centre_line === null || isRange || item.standard_deviation === null ? '' : ` ± ${figure(item.standard_deviation)}` }}</strong><span v-if="item.basis" class="block">{{ item.basis }}</span><small>{{ [item.source, item.count ? counted(item.count, 'ponto', 'pontos') : null, item.by, item.at].filter(Boolean).join(' · ') }}</small></li>
          </ol>
        </section>
        <section v-if="chart.notes" class="pl-panel"><header class="pl-panel-head"><h2 class="pl-k">Notas</h2></header><p class="cc-note whitespace-pre-line">{{ chart.notes }}</p></section>
      </aside>
    </div>

    <PointReview v-if="reviewing" :equipment="pointEquipment[reviewing.id]" :key="reviewing.id" :chart="chart" :point="reviewing" :points="points" :history="pointHistory[reviewing.id] || []"
      :decisions="reviewDecisions.filter(row => row.source_id === reviewing.id)"
      :rules="rules" :can-edit="permissions.edit" :can-report="canReport" @close="closePoint" />
    <LimitsDialog v-if="computing" :chart="chart" :points="points" :limits="limits" :minimum="minimumPointsForLimits" :recommended="recommendedPointsForLimits" @close="computing = false" />
    <SlideOver v-if="editing" title="Editar carta de controlo" :description="limitHistory.length ? 'Se mudar os limites, os anteriores ficam no histórico.' : ''" :disabled="details.processing" :before-close="closeEditor">
      <template #content>
        <ConfirmDialog v-if="decision" v-bind="decision" />
        <form id="control-chart-edit" class="grid gap-6 px-6 py-5" @submit.prevent="save()">
          <DraftGuard :dirty="details.isDirty && !details.processing" />
          <ControlChartForm :form="details" :source-locked="chart.has_result_points" :unit-locked="!!chart.unit && points.length > 0" />
          <p v-if="details.isDirty" class="text-sm text-[var(--pl-muted)]">Guarde ou descarte as alterações antes de mudar o estado da carta.</p>
          <div class="flex flex-wrap gap-2 border-t border-[var(--pl-line)] pt-5">
            <button type="button" class="ds-button ds-button-secondary" :disabled="details.processing || details.isDirty || editStale" @click="setStatus(chart.status === 'active' ? 'archived' : 'active')">{{ chart.status === 'active' ? 'Arquivar carta' : 'Reactivar carta' }}</button>
            <button v-if="permissions.delete && !points.some(point => point.case_pending || point.deviations?.some(item => item.status !== 'closed'))" type="button" class="ds-button ds-button-danger" :disabled="details.processing || details.isDirty || editStale" @click="remove">Eliminar</button>
          </div>
        </form>
      </template>
      <template #action_buttons>
        <div class="flex flex-wrap items-center justify-end gap-2">
          <p v-if="editStale" role="alert" class="ds-field-error w-full">{{ details.errors.revision || 'A carta mudou. Reveja os dados actuais.' }}</p>
          <button type="button" class="ds-button ds-button-secondary" :disabled="details.processing" @click="closeEditor">Cancelar</button>
          <button v-if="editStale" type="button" class="ds-button ds-button-secondary" @click="editChart">Descartar e actualizar</button>
          <button v-else type="submit" form="control-chart-edit" class="ds-button ds-button-primary" :disabled="details.processing || !details.isDirty">Guardar</button>
        </div>
      </template>
    </SlideOver>
  </div>
</template>

<style scoped>
.cc-entry { display: flex; flex-wrap: wrap; align-items: end; gap: 8px 16px; border-top: 1px solid var(--pl-line); background: var(--pl-layer); padding: 16px 20px; }
.cc-entry > :not(button, p) { flex: 1 1 150px; min-width: 0; }
.cc-says { flex: 1 0 100%; min-height: 1.5em; color: var(--pl-muted); font-size: var(--type-body); }
.cc-says[data-tone="bad"] { color: var(--pl-bad); }
.cc-says[data-tone="wait"] { color: var(--pl-warn); }
.cc-says[data-tone="ok"] b { color: var(--pl-ok); }
.cc-waiting { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 12px 24px; border-bottom: 1px solid var(--pl-line); box-shadow: inset 3px 0 var(--pl-bad); padding: 16px 20px; }
.cc-waiting:last-child { border-bottom: 0; }
.cc-waiting strong { margin-right: 12px; font-size: var(--type-lead); font-weight: 600; }
.cc-waiting .pl-num { color: var(--pl-muted); font-size: var(--type-caption); }
.cc-waiting p { margin-top: 4px; }
.cc-note { padding: 14px 20px; font-size: var(--type-body); }
.cc-note + .cc-note { padding-top: 0; }
.cc-review { border-top: 1px solid var(--pl-line); padding: 14px 20px; font-size: var(--type-body); }
.cc-review h3 { margin-bottom: 4px; font-weight: 600; }
.cc-review p { color: var(--pl-muted); }
.cc-review p[data-bad] { color: var(--pl-bad); }
@media (max-width: 640px) { .cc-entry > button { flex: 1 0 100%; } }
</style>
