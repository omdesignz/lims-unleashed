<script setup>
import ReviewDecisions from '@/Components/ReviewDecisions.vue'
import { computed, nextTick, onMounted, ref } from 'vue'
import { Head, Link, router, usePage } from '@inertiajs/vue3'
import { ArrowLeft, ArrowRight, ChartNoAxesCombined, ChevronLeft, ChevronRight, CopyPlus, Plus, Search, X } from '@lucide/vue'
import AwaitingLots from '@/Components/vap-inventory/AwaitingLots.vue'
import InternalQualityReview from '@/Components/InternalQualityReview.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import StateCells from '@/Components/plano/StateCells.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import Layout from '@/Shared/Layouts/Layout.vue'
import { disciplines, disposition, purposes, stageNames } from '@/Support/internalQualityControl.mjs'
import { lotStates, sampleState } from '@/Support/rawMaterialControl.mjs'
import { withUnit } from '@/Support/inventory.mjs'
import { sampleDate } from '@/Utils/samplePresentation'
import { counted } from '@/Utils/presentation.mjs'

defineOptions({ layout: Layout })
const props = defineProps({
  reviewDecisions: { type: Array, default: () => [] },
  samples: { type: Object, required: true },
  counts: { type: Object, required: true },
  filters: { type: Object, required: true },
  selected: { type: Object, default: null },
  awaitingLots: { type: Object, default: null },
  chartOverview: { type: Object, default: null },
  permissions: { type: Object, required: true },
  flash: { type: Object, default: () => ({}) },
})
const page = usePage()
const search = ref(props.filters.search || '')
const discipline = ref(props.filters.discipline || '')
const loading = ref(false)
const filtered = computed(() => Boolean(props.filters.search || props.filters.discipline))
const cells = computed(() => [
  { key: 'open', label: 'Em aberto', value: props.counts.open },
  { key: 'pending', label: 'Por decidir', value: props.counts.pending },
  { key: 'held', label: 'Em revisão', value: props.counts.held, tone: 'bad' },
  { key: 'deviations', label: 'Com desvios', value: props.counts.deviations, tone: props.counts.deviations ? 'bad' : undefined },
  { key: 'closed', label: 'Encerradas', value: props.counts.closed },
  { key: 'all', label: 'Todas', value: props.counts.total },
])
const availableDisciplines = [{ value: '', label: 'Todas as disciplinas' }, ...Object.entries(disciplines).map(([value, label]) => ({ value, label }))]
const activeIndex = computed(() => props.samples.data.findIndex(sample => sample.id === props.selected?.id))
const next = computed(() => props.samples.data[activeIndex.value + 1])
const description = computed(() => ({
  open: 'Primeiro as reavaliações e retenções, depois as entradas mais antigas.',
  held: 'Alterações após libertação, quarentenas e investigações em aberto.',
  pending: 'Amostras sem decisão, por ordem de recepção.',
  deviations: 'Lotes com desvios de CQ ou ambientais por verificar, incluindo os das cartas de controlo.',
  closed: 'Decisões finais, cancelamentos e descartes.',
  all: 'Todos os registos, dos mais recentes aos mais antigos.',
}[props.filters.stage]))
const listFilters = computed(() => ({ ...props.filters, page: props.samples.current_page }))

// Pin the first visible sample too. A decision can change which row comes first, or move it out of the filter.
onMounted(() => {
  if (!props.selected) return
  const url = new URL(window.location.href)
  if (url.searchParams.has('sample')) {
    if (window.innerWidth < 1024) focusOn('qc-detail')
    return
  }
  url.searchParams.set('sample', props.selected.id)
  router.replace({ url: url.pathname + url.search, preserveState: true, preserveScroll: true })
})

function focusOn(id) {
  nextTick(() => {
    const target = document.getElementById(id)
    target?.focus({ preventScroll: true })
    if (target && (target.getBoundingClientRect().top < 64 || window.innerWidth < 1024)) target.scrollIntoView({ block: 'start', behavior: 'instant' })
  })
}

function navigate(params, target = 'qc-list') {
  if (loading.value) return
  const query = Object.fromEntries(Object.entries(params).filter(([, value]) => value !== '' && value != null))
  router.get(route('vap_samples.internal_qc'), query, {
    preserveScroll: true, replace: true,
    onStart: () => { loading.value = true },
    onSuccess: () => focusOn(target),
    onFinish: () => { loading.value = false },
  })
}
function filter(stage = props.filters.stage) {
  navigate({ stage, search: search.value.trim(), discipline: discipline.value })
}
function openSample(id) {
  if (id === props.selected?.id) focusOn('qc-detail')
  else navigate({ ...listFilters.value, sample: id }, 'qc-detail')
}
</script>

<template>
  <div class="pl-page" data-template="queue">
    <Head title="Controlo interno de qualidade" />
    <PageHeader :crumbs="[{ title: 'Amostras', url: route('vap_samples.queue') }, { title: 'CQ interno' }]" title="Controlo interno de qualidade">
      <template #lede>{{ page.props.laboratory?.active_lab?.name || 'Laboratório' }} · Recepção, revisão e libertação de matéria-prima.</template>
      <template #actions>
        <Link :href="route('vap_samples.reports', { sample_scope: 'internal_qc' })" class="ds-button ds-button-quiet">Relatório</Link>
        <Link v-if="permissions.deviations" :href="route('vap_non_conformities.index', { scope: 'qc' })" class="ds-button ds-button-secondary">Desvios de CQ</Link>
        <Link v-if="permissions.charts" :href="route('control-charts.index')" class="ds-button ds-button-secondary"><ChartNoAxesCombined aria-hidden="true" />Cartas de controlo</Link>
        <Link v-if="permissions.add" :href="route('vap_samples.index', { intake: 'internal_qc' })" class="ds-button ds-button-primary"><Plus aria-hidden="true" />Nova entrada de CQ</Link>
      </template>
    </PageHeader>

    <StateCells class="mb-5" :items="cells" :model-value="filters.stage" label="Filtrar por estado do controlo" @update:model-value="filter" />

    <aside v-if="chartOverview?.active" aria-label="Controlo analítico" class="qc-signals">
      <Link :href="route('control-charts.index')" class="font-semibold">{{ chartOverview.active }} {{ chartOverview.active === 1 ? 'carta activa' : 'cartas activas' }}</Link>
      <Link :href="route('control-charts.index', { need: 'action' })" :class="{ 'text-[var(--pl-bad)]': chartOverview.open_actions }"><strong class="pl-num">{{ chartOverview.open_actions }}</strong> {{ chartOverview.open_actions === 1 ? 'sinal sem acção' : 'sinais sem acção' }}</Link>
      <Link v-if="chartOverview.source_issues" :href="route('control-charts.index', { need: 'source' })" class="text-[var(--pl-bad)]"><strong class="pl-num">{{ chartOverview.source_issues }}</strong> {{ chartOverview.source_issues === 1 ? 'origem por confirmar' : 'origens por confirmar' }}</Link>
      <Link :href="route('control-charts.index', { need: 'late' })"><strong class="pl-num">{{ chartOverview.overdue }}</strong> em atraso</Link>
      <Link :href="route('control-charts.index', { need: 'warning' })"><strong class="pl-num">{{ chartOverview.warnings }}</strong> em aviso</Link>
      <Link :href="route('control-charts.index', { need: 'unset' })"><strong class="pl-num">{{ chartOverview.unset }}</strong> sem limites</Link>
      <Link v-if="chartOverview.first" :href="route('control-charts.show', { chart: chartOverview.first.chart_id, point: chartOverview.first.point_id })" class="ml-auto flex items-center gap-1 font-medium">
        <span>Rever {{ chartOverview.first.name }} · {{ chartOverview.first.measured_at }}</span><ArrowRight class="size-4 shrink-0" aria-hidden="true" />
      </Link>
    </aside>

    <div v-if="flash.message" role="status" class="mb-4 border-l-2 border-[var(--pl-ok)] bg-[var(--pl-layer)] px-4 py-3 text-sm">{{ flash.message }}</div>

    <AwaitingLots v-if="awaitingLots?.total" :record="awaitingLots" :can-register="permissions.add" class="mb-5" />

    <form class="pl-filter qc-search" role="search" @submit.prevent="filter()">
      <label for="qc-search" class="pl-filter-prompt"><Search aria-hidden="true" /><span class="sr-only">Código, amostra, produto, lote ou fornecedor</span></label>
      <BaseInput id="qc-search" v-model="search" type="search" data-bare class="pl-filter-input" maxlength="120" placeholder="Código, produto, lote ou fornecedor" />
      <div class="qc-discipline">
        <BaseSelect id="qc-filter-discipline" v-model="discipline" aria-label="Disciplina" placeholder="Todas as disciplinas" :options="availableDisciplines" @update:model-value="value => { discipline = value; filter() }" />
      </div>
      <button class="ds-button ds-button-secondary" type="submit" :disabled="loading">{{ loading ? 'A procurar…' : 'Procurar' }}</button>
      <button v-if="filtered || search || discipline" type="button" class="ds-button ds-button-quiet" @click="navigate({ stage: filters.stage })"><X aria-hidden="true" />Limpar</button>
    </form>

    <div class="qc-grid" :aria-busy="loading">
      <section id="qc-list" class="pl-panel scroll-mt-1" tabindex="-1" aria-labelledby="qc-list-title">
        <div class="pl-panel-head flex-wrap">
          <h2 id="qc-list-title" class="pl-k">Fila de lotes</h2>
          <span class="pl-num text-sm">{{ samples.total ? samples.from + '–' + samples.to + ' de ' + samples.total : '0' }}</span>
        </div>
        <p v-if="samples.total" class="border-b border-[var(--pl-line)] px-4 py-3 text-sm text-[var(--pl-muted)]">{{ description }}</p>
        <ol v-if="samples.data.length" class="qc-lots divide-y divide-[var(--pl-line)]">
          <li v-for="sample in samples.data" :key="sample.id">
            <button type="button" class="qc-lot" :aria-current="selected?.id === sample.id ? 'true' : undefined"
              :aria-label="'Rever ' + (sample.code || sample.name) + (sample.lot ? ', lote ' + sample.lot : '')"
              aria-controls="qc-detail" @click="openSample(sample.id)">
              <span class="grid min-w-0 gap-1">
                <span class="flex flex-wrap items-center justify-between gap-1">
                  <span class="pl-num font-medium">{{ sample.code || 'Sem código' }}</span>
                  <StatusChip :tone="disposition(sample).tone">{{ disposition(sample).label }}</StatusChip>
                </span>
                <span class="font-semibold">{{ sample.name }}</span>
                <span class="text-[var(--pl-muted)]">{{ sample.lot ? 'Lote ' + sample.lot : sample.batch || 'Sem lote indicado' }} · {{ sample.supplier_name || sample.product_name || sampleDate(sample.received_at) }}</span>
                <span v-if="sample.pending_traceability" class="font-medium text-[var(--pl-bad)]">Rastreabilidade em avaliação · {{ sample.pending_traceability }}</span>
                <span v-if="sample.pending_reagents" class="font-medium text-[var(--pl-bad)]">Reagentes em avaliação · {{ sample.pending_reagents }}</span>
                <span v-if="sample.pending_environmental" class="font-medium text-[var(--pl-bad)]">{{ sample.pending_environmental }} {{ sample.pending_environmental === 1 ? 'desvio ambiental' : 'desvios ambientais' }}</span>
                <span v-if="sample.pending_proficiency" class="font-medium text-[var(--pl-bad)]">{{ sample.pending_proficiency }} {{ sample.pending_proficiency === 1 ? 'ensaio de proficiência' : 'ensaios de proficiência' }} em seguimento</span>
                <span v-if="sample.pending_deviations" class="font-medium text-[var(--pl-bad)]">{{ sample.pending_deviations }} {{ sample.pending_deviations === 1 ? 'desvio por verificar' : 'desvios por verificar' }}</span>
                <span v-if="sample.progress.total || sample.progress.stage === 'counter'" class="flex flex-wrap gap-x-1 font-medium">
                  <span v-if="sample.progress.stage !== 'approved'">{{ stageNames[sample.progress.stage] }}</span>
                  <span v-if="sample.progress.total" class="pl-num text-[var(--pl-muted)]">{{ sample.progress.stage === 'approved' ? '' : '· ' }}{{ sample.progress.approved }} / {{ counted(sample.progress.total, 'aprovado') }}</span>
                </span>
              </span>
              <ChevronRight class="size-4" aria-hidden="true" />
            </button>
          </li>
        </ol>
        <div v-else class="grid justify-items-start gap-3 p-5 text-sm">
          <h3 class="font-semibold">{{ filtered ? 'Nenhum lote encontrado' : filters.stage === 'open' ? 'Nenhum lote em aberto' : 'Sem lotes nesta vista' }}</h3>
          <p class="text-[var(--pl-muted)]">{{ filtered ? 'Experimente outro código, lote ou fornecedor.' : 'As entradas internas de matéria-prima ficam disponíveis aqui para acompanhamento.' }}</p>
          <button v-if="filtered || filters.stage !== 'all'" class="ds-button ds-button-secondary" type="button" @click="navigate({ stage: 'all' })">Ver todas as entradas</button>
        </div>
        <div v-if="samples.last_page > 1" class="flex items-center justify-between border-t border-[var(--pl-line)] p-2">
          <button class="ds-icon-button" type="button" aria-label="Página anterior" :disabled="loading || samples.current_page <= 1" @click="navigate({ ...listFilters, page: samples.current_page - 1 })"><ChevronLeft aria-hidden="true" /></button>
          <span class="pl-num text-sm">{{ samples.current_page }} / {{ samples.last_page }}</span>
          <button class="ds-icon-button" type="button" aria-label="Página seguinte" :disabled="loading || samples.current_page === samples.last_page" @click="navigate({ ...listFilters, page: samples.current_page + 1 })"><ChevronRight aria-hidden="true" /></button>
        </div>
      </section>

      <article v-if="selected" id="qc-detail" class="qc-detail scroll-mt-1" tabindex="-1" aria-labelledby="qc-entry-title">
        <div class="pl-panel">
          <div class="pl-panel-head flex-wrap qc-detail-head">
            <button type="button" class="ds-button ds-button-quiet lg:hidden!" @click="focusOn('qc-list')"><ArrowLeft aria-hidden="true" />Fila</button>
            <div class="grid min-w-0 gap-x-3 sm:flex sm:flex-wrap">
              <span class="pl-num text-sm font-medium">{{ selected.code || 'Sem código' }}</span>
              <span v-if="selected.lab_code && selected.lab_code !== selected.code" class="pl-num text-sm text-[var(--pl-muted)]">Ref. {{ selected.lab_code }}</span>
            </div>
            <span v-if="activeIndex < 0" class="text-sm text-[var(--pl-muted)]">Fora da lista actual</span>
            <button v-if="next" type="button" class="ds-button ds-button-quiet ml-auto" aria-label="Próximo lote" @click="openSample(next.id)">Próximo<span class="hidden sm:inline">lote</span><ArrowRight aria-hidden="true" /></button>
            <button v-else-if="samples.current_page < samples.last_page" type="button" class="ds-button ds-button-quiet ml-auto" @click="navigate({ ...listFilters, page: samples.current_page + 1 }, 'qc-detail')">Próximo lote<ArrowRight aria-hidden="true" /></button>
          </div>
          <div class="grid gap-3 p-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
              <h2 id="qc-entry-title" class="pl-d3">{{ selected.name }}</h2>
              <StatusChip :tone="disposition(selected).tone">{{ disposition(selected).label }}</StatusChip>
            </div>
            <dl class="qc-meta">
              <div><dt>Lote</dt><dd>{{ selected.lot || 'Não indicado' }}{{ selected.batch ? ' · ' + selected.batch : '' }}</dd></div>
              <div><dt>Fornecedor</dt><dd>{{ selected.supplier_name || 'Não indicado' }}</dd></div>
              <div><dt>Recepção</dt><dd>{{ sampleDate(selected.received_at, true) }}</dd></div>
              <div><dt>Produto</dt><dd>{{ selected.product_name || 'Não indicado' }}</dd></div>
              <div><dt>Disciplina</dt><dd>{{ disciplines[selected.analysis_discipline] || selected.department || 'Não indicada' }}</dd></div>
              <div><dt>Objectivo</dt><dd>{{ purposes[selected.quality_control_purpose] || 'Controlo interno' }}</dd></div>
            </dl>
            <div v-if="selected.stock" class="grid gap-2 border-t border-[var(--pl-line)] pt-3 text-sm">
              <p class="flex flex-wrap items-center gap-x-3 gap-y-1">
                <span class="text-[var(--pl-muted)]">No inventário</span>
                <Link v-if="selected.stock.url" class="ds-link font-medium" :href="selected.stock.url">Lote {{ selected.stock.number }}</Link>
                <span v-else class="font-medium">Lote {{ selected.stock.number }}</span>
                <span class="pl-num">{{ withUnit(selected.stock.quantity, selected.stock.unit) }}</span>
                <StatusChip :tone="lotStates[selected.stock.state].tone">{{ lotStates[selected.stock.state].label }}</StatusChip>
              </p>
              <p v-if="selected.stock.others.length" class="text-[var(--pl-muted)]">O lote só é libertado quando todos os departamentos o aprovarem.</p>
              <p v-for="other in selected.stock.others" :key="other.id" class="flex flex-wrap items-center gap-x-3 gap-y-1">
                <button type="button" class="ds-link pl-num" @click="openSample(other.id)">{{ other.code }}</button>
                <span class="text-[var(--pl-muted)]">{{ other.department }}</span>
                <StatusChip :tone="sampleState(other).tone">{{ sampleState(other).label }}</StatusChip>
              </p>
            </div>
            <div class="flex flex-wrap items-center gap-x-4 gap-y-1">
              <Link class="ds-button ds-button-secondary" :href="route('vap_samples.show', selected.id)">Ficha da amostra<ArrowRight aria-hidden="true" /></Link>
              <Link v-if="permissions.add" :href="route('vap_samples.index', { repeat_qc: selected.id })" class="ds-button ds-button-quiet"><CopyPlus aria-hidden="true" />Novo lote com este plano</Link>
            </div>
          </div>
        </div>
        <ReviewDecisions :decisions="reviewDecisions" source-type="qc_entry" :source-id="selected.id" />
        <InternalQualityReview :key="selected.id" :sample="selected" :release-gate="selected.gate" :analyses="selected.analyses"
          :can-edit="permissions.decide" :can-open-analysis="permissions.analysis" :can-open-counters="permissions.counter" />
      </article>
      <div v-else class="pl-panel flex min-h-56 flex-col items-start justify-center gap-3 bg-[var(--pl-layer)]! p-6">
        <h2 class="pl-d3">Controlo de matéria-prima</h2>
        <p class="max-w-prose text-sm text-[var(--pl-muted)]">Seleccione uma entrada para conferir o âmbito, acompanhar os resultados e consultar as decisões do laboratório.</p>
        <Link v-if="permissions.charts" :href="route('control-charts.index')" class="ds-button ds-button-secondary">Ver cartas de controlo<ArrowRight aria-hidden="true" /></Link>
      </div>
    </div>
  </div>
</template>

<style scoped>
.qc-signals { display: flex; flex-wrap: wrap; align-items: center; gap: .25rem 1.25rem; padding: .5rem 1rem; margin-bottom: 1.25rem; background: var(--pl-layer); border-left: 2px solid var(--pl-accent-text); font-size: var(--type-body); }
.qc-signals a { padding-block: .375rem; overflow-wrap: anywhere; }
.qc-signals a:hover { text-decoration: underline; text-underline-offset: .2em; }
.qc-search { margin-bottom: 1rem; border-bottom: 1px solid var(--pl-line); }
.qc-discipline { flex: 0 1 17rem; min-width: 0; }
.qc-grid { display: grid; align-items: start; gap: 1rem; grid-template-columns: minmax(0, 1fr) minmax(0, 1.65fr); }
.qc-detail { min-width: 0; overflow-wrap: anywhere; display: grid; gap: 1rem; }
.qc-lots { max-height: 51rem; overflow: auto; }
.qc-lot { display: grid; grid-template-columns: minmax(0, 1fr) auto; align-items: center; gap: .5rem; width: 100%; padding: 1rem; font-size: var(--type-body); text-align: left; overflow-wrap: anywhere; cursor: pointer; }
.qc-lot:hover { background: var(--pl-layer); }
.qc-lot[aria-current] { background: var(--pl-raised); box-shadow: inset 3px 0 var(--pl-accent-text); }
.qc-lot[aria-current] > svg { color: var(--pl-accent-text); }
.qc-lot:focus-visible { outline-offset: -3px; }
.qc-meta { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: .75rem; font-size: var(--type-body); }
.qc-meta dt { color: var(--pl-muted); }
.qc-meta dd { margin-top: .125rem; font-weight: 500; }
@media (max-width: 1023px) {
  .qc-grid { grid-template-columns: minmax(0, 1fr); }
  .qc-lots { max-height: min(45dvh, 26rem); }
}
@media (max-width: 680px) {
  .qc-search { display: grid; grid-template-columns: auto minmax(0, 1fr) auto; }
  .qc-discipline { grid-column: 1 / 3; }
  .qc-detail-head { column-gap: .35rem; padding-inline: .5rem; }
  .qc-detail-head .ds-button { padding-inline: .4rem; }
  .qc-detail-head > div { flex: 1 1 7rem; }
  .qc-detail-head > div .pl-num { overflow-wrap: anywhere; }
  .qc-search :deep(#qc-search) { grid-column: 2 / -1; width: 100%; min-width: 0; }
  .qc-meta { grid-template-columns: repeat(2, minmax(0, 1fr)); }
  .qc-signals { column-gap: 1rem; }
  .qc-signals a:last-child { margin-left: 0; }
  .qc-search > button:last-child:not(:only-of-type) { grid-column: 1 / -1; }
}
</style>
