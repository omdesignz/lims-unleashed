<script setup>
import { computed, ref } from 'vue'
import { Head, Link, router } from '@inertiajs/vue3'
import { ArrowUpRight, ChevronDown, Plus, Search } from '@lucide/vue'
import Layout from '@/Shared/Layouts/Layout.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import StateCells from '@/Components/plano/StateCells.vue'
import Sparkline from '@/Components/plano/Sparkline.vue'
import ObjectiveForm from './partials/ObjectiveForm.vue'
import ObjectiveWorkForm from './partials/ObjectiveWorkForm.vue'
import PeriodStrip from './partials/PeriodStrip.vue'
import { aim, amount, frequencies, objectiveList, objectiveTone, periodName, readingQueue } from '@/Support/objectives.mjs'
import { counted, formatDate } from '@/Utils/presentation.mjs'

defineOptions({ layout: Layout })

const props = defineProps({
  startWith: { type: String, default: null },
  objectives: { type: Array, required: true }, indicators: { type: Array, required: true },
  people: { type: Array, default: () => [] }, labId: { type: Number, required: true },
  today: { type: String, required: true }, filters: { type: [Object, Array], required: true },
  counts: { type: Object, required: true }, summary: { type: Object, required: true }, canManage: Boolean,
})
const starter = props.indicators.find(item => props.canManage && item.key === props.startWith)
const creating = ref(starter ? { source: starter.key, title: starter.label, direction: starter.direction, unit: starter.unit } : null)
const term = ref(props.filters.q || '')
const working = ref(false)
const queue = computed(() => props.filters.queue || 'all')
const overview = computed(() => {
  if (!props.summary.measured) return 'Defina metas, registe resultados e acompanhe os desvios até confirmar a eficácia.'
  const { met, measured, pending, missing } = props.summary
  return [met + ' de ' + measured + ' na meta na última medição', pending ? counted(pending, 'desvio em aberto', 'desvios em aberto') : '',
    missing ? counted(missing, 'período por medir', 'períodos por medir') : ''].filter(Boolean).join(' · ')
})
const quick = ref(null)
const skipped = ref([])
const result = ref(null)
const available = computed(() => readingQueue(props.objectives))

function startReadings() {
  result.value = { saved: 0, missed: 0, follow: null }
  skipped.value = []
  showReading(available.value)
}
function showReading({ next, count, canSkip }) {
  quick.value = next ? {
    item: { ...next, definition: next.next_reading.definition, lab_id: props.labId },
    count, canSkip,
  } : null
}
function skipReading() {
  skipped.value.push(quick.value.item.id)
  showReading(readingQueue(props.objectives, skipped.value))
}
function recorded(page, value) {
  const { item } = quick.value
  result.value.saved++
  if (item.direction === 'at_least' ? value < item.target : value > item.target) {
    result.value.missed++
    result.value.follow = result.value.missed > 1 ? route('quality-objectives.index', { queue: 'shortfalls' })
      : route('quality-objectives.show', { objective: item.id, period: item.next_reading.start })
  }
  showReading(readingQueue(page.objectives, skipped.value))
}
const finding = computed(() => queue.value !== 'all' || !!props.filters.q)
const rows = computed(() => objectiveList(props.objectives))
const unused = computed(() => props.indicators.filter(item => !props.summary.in_use.includes(item.key)))
const cells = computed(() => [
  ['all', 'Registo'], ['mine', 'A meu cargo'], ['missing', 'Por medir'],
  ['shortfalls', 'Com desvios', 'bad'], ['verify', 'Por verificar'], ['late', 'Em atraso', 'bad'],
].map(([key, label, tone]) => ({ key, label, tone, value: props.counts[key] })))
function load(key = queue.value, q = term.value) {
  working.value = true
  router.get(route('quality-objectives.index'), { ...(key !== 'all' && { queue: key }), ...(q.trim() && { q: q.trim() }) }, {
    preserveScroll: true, onFinish: () => { working.value = false },
  })
}
</script>

<template>
  <div class="pl-page space-y-5 sm:space-y-6" data-template="queue">
    <Head title="Objectivos da qualidade" />
    <PageHeader title="Objectivos da qualidade" :trail="[{ title: 'Objectivos da qualidade' }]"
      :lede="overview">
      <template v-if="canManage || available.count" #actions>
        <button v-if="available.count" type="button" class="ds-button ds-button-secondary" @click="startReadings">
          {{ available.count === 1 ? 'Registar medição' : 'Registar medições · ' + available.count }}
        </button>
        <button v-if="canManage" type="button" class="ds-button ds-button-primary" @click="creating = {}"><Plus aria-hidden="true" /> Novo objectivo</button>
      </template>
      <StateCells v-if="counts.all" :items="cells" :model-value="queue" label="Filtrar objectivos" @update:model-value="key => load(key)" />
    </PageHeader>
    <div v-if="!quick && result?.saved" role="status" class="pl-banner flex flex-wrap items-center gap-x-4 gap-y-2 text-sm">
      <strong>{{ counted(result.saved, 'medição guardada', 'medições guardadas') }}</strong>
      <Link v-if="result.missed" :href="result.follow" class="ds-link">{{ counted(result.missed, 'desvio a analisar', 'desvios a analisar') }} <ArrowUpRight aria-hidden="true" class="inline size-3.5" /></Link>
      <button type="button" class="ds-link ml-auto" @click="result = null">Dispensar</button>
    </div>
    <div v-if="!counts.all" class="ds-empty-state grid justify-items-start gap-2 p-6">
      <p class="font-semibold">Ainda sem objectivos.</p>
      <p class="max-w-xl text-sm text-[var(--pl-muted)]">Comece com um indicador calculado pelo laboratório ou defina uma medição manual.</p>
    </div>
    <template v-else>
      <div class="flex flex-wrap items-center justify-between gap-3">
        <form class="flex w-full min-w-0 max-w-xl flex-wrap items-end gap-2" role="search" @submit.prevent="load()">
          <div class="min-w-0 flex-1"><BaseInput v-model="term" type="search" aria-label="Pesquisar objectivos" placeholder="Referência, título ou responsável" maxlength="150" /></div>
          <button type="submit" class="ds-button ds-button-secondary" :disabled="working" aria-label="Procurar"><Search aria-hidden="true" /><span class="hidden sm:inline">Procurar</span></button>
          <button v-if="finding" type="button" class="ds-link px-2 py-2 text-sm" @click="load('all', '')">Limpar</button>
        </form>
        <button v-if="counts.closed" type="button" class="ds-link py-1 text-sm" :aria-pressed="queue === 'closed'" @click="load(queue === 'closed' ? 'all' : 'closed')">
          {{ queue === 'closed' ? 'Ver todos' : 'Encerrados · ' + counts.closed }}
        </button>
      </div>
      <div v-if="rows.length" class="min-w-0">
        <div class="ob-grid ob-head pl-k" aria-hidden="true">
          <span>Objectivo e meta</span><span>Último resultado</span><span>Evolução</span><span class="text-right">Seguimento</span>
        </div>
        <ul class="divide-y divide-[var(--pl-line)] border-b border-[var(--pl-line)]">
          <li v-for="item in rows" :key="item.id">
            <Link :href="item.url" class="ob-grid ob-row group text-sm">
              <div class="min-w-0">
                <p class="pl-k">{{ item.reference }} · {{ frequencies[item.frequency].label }}</p>
                <h2 class="my-1 font-semibold wrap-anywhere group-hover:text-[var(--pl-accent-text)]">{{ item.title }} <ArrowUpRight aria-hidden="true" class="inline size-3.5 text-[var(--pl-muted)]" /></h2>
                <small>{{ aim(item) }} · {{ item.owner || 'Por atribuir' }}</small>
              </div>
              <div class="ob-last min-w-0">
                <strong class="pl-num block text-lg font-medium wrap-anywhere" :class="{ 'text-[var(--pl-bad)]': item.last?.met === false }">{{ item.last ? amount(item.last.value, item.unit) : '—' }}</strong>
                <small>{{ item.last ? periodName(item.last.start, item.frequency) + (item.last.met ? ' · Cumpre' : ' · Não cumpre') : item.stage === 'scheduled' ? 'Início em ' + formatDate(item.starts_on) : 'Sem resultado final' }}</small>
              </div>
              <div class="ob-trend grid min-w-0 gap-1.5">
                <Sparkline v-if="item.track.filter(period => period.value != null).length > 1" :values="item.track.map(period => period.value)"
                  :min="item.direction === 'at_least' ? item.target : null" :max="item.direction === 'at_most' ? item.target : null"
                  :label="item.title + ' · ' + item.track.length + ' períodos'" />
                <PeriodStrip v-if="item.track.length" :track="item.track" :objective="item" />
                <small v-if="item.measured">{{ item.met }} de {{ item.measured }} na meta</small>
              </div>
              <div class="ob-next min-w-0">
                <StatusChip :tone="objectiveTone(item.stage)">{{ item.label }}</StatusChip>
                <small v-if="item.pending || item.missing">
                  {{ [item.pending ? counted(item.pending, 'desvio', 'desvios') : '', item.missing ? item.missing + ' por medir' : ''].filter(Boolean).join(' · ') }}
                </small>
                <small v-if="item.deadline" :class="{ 'ob-late': item.late }">{{ [item.assigned !== item.owner ? item.assigned : '', (item.late ? 'Em atraso · ' : 'Até ') + formatDate(item.deadline)].filter(Boolean).join(' · ') }}</small>
              </div>
            </Link>
          </li>
        </ul>
        <p class="mt-3 text-xs text-[var(--pl-muted)]">Evolução nos últimos 12 períodos. O resultado em curso não conta para o cumprimento da meta.</p>
      </div>
      <div v-else class="ds-empty-state grid justify-items-start gap-3 p-6 text-sm">
        <p>Nenhum objectivo corresponde aos filtros.</p><button class="ds-link" type="button" @click="load('all', '')">Ver todos os objectivos</button>
      </div>
    </template>
    <details v-if="canManage && unused.length && !finding" class="group" :open="!counts.all">
      <summary class="flex cursor-pointer items-center justify-between gap-3 py-2 text-sm font-semibold">Indicadores com cálculo automático · {{ unused.length }}
        <ChevronDown aria-hidden="true" class="size-4 group-open:rotate-180" />
      </summary>
      <ul class="mt-2 grid gap-px border border-[var(--pl-line)] bg-[var(--pl-line)] sm:grid-cols-2 lg:grid-cols-3">
        <li v-for="item in unused" :key="item.key" class="bg-[var(--pl-bg)]">
          <button type="button" class="flex h-full w-full items-start gap-3 p-4 text-left text-sm hover:bg-[var(--pl-layer)]" @click="creating = { source: item.key, title: item.label, unit: item.unit, direction: item.direction }">
            <Plus aria-hidden="true" class="mt-0.5 size-4 shrink-0 text-[var(--pl-accent-text)]" /><span><strong>{{ item.label }}</strong><small class="mt-1">{{ item.detail }}</small></span>
          </button>
        </li>
      </ul>
    </details>
    <ObjectiveWorkForm v-if="quick" :key="quick.item.revision" operation="measure" :objective="quick.item" :today="today"
      :period="quick.item.next_reading" :quick-total="quick.count" :can-skip="quick.canSkip" :track="quick.item.track" :people="people"
      @closed="quick = null" @skip="skipReading" @saved="recorded" />
    <ObjectiveForm v-if="creating" :objective="creating" :today="today" :lab-id="labId" :indicators="indicators" :people="people" @closed="creating = null" />
  </div>
</template>

<style scoped>
.ob-grid { display: grid; grid-template-columns: minmax(0, 1.65fr) minmax(125px, .75fr) minmax(148px, .9fr) minmax(180px, 1fr); align-items: center; gap: 20px; }
.ob-head { border-bottom: 1px solid var(--pl-line-strong); padding-bottom: 10px; }
.ob-row { padding-block: 18px; }
.ob-row:hover { background: var(--pl-layer); }
small { display: block; font-size: var(--type-caption); color: var(--pl-muted); overflow-wrap: anywhere; }
.ob-next { display: grid; justify-items: end; gap: 4px; text-align: right; }
.ob-late { color: var(--pl-bad); }
@media (max-width: 1099px) {
  .ob-head { display: none; }
  .ob-row { grid-template-columns: minmax(0, 1fr) minmax(145px, .7fr); border-top: 1px solid var(--pl-line); gap: 12px; }
  .ob-last { grid-row: 2; grid-column: 2; text-align: right; }
  .ob-next { grid-row: 1; grid-column: 2; }
}
@media (max-width: 639px) {
  .ob-row { grid-template-columns: repeat(2, minmax(0, 1fr)); }
  .ob-row > :first-child, .ob-next { grid-column: 1 / -1; }
  .ob-last { grid-row: 2; grid-column: 1; text-align: left; }
  .ob-next { grid-row: 3; display: flex; flex-wrap: wrap; align-items: center; gap: 4px 10px; text-align: left; }
}
</style>
