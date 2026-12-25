<script setup>
import { computed, ref } from 'vue'
import { Head, Link, router } from '@inertiajs/vue3'
import { ArrowDown, ArrowUp, FileDown, Grid2X2, ListFilter, Plus, Search } from '@lucide/vue'
import Layout from '@/Shared/Layouts/Layout.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import StateCells from '@/Components/plano/StateCells.vue'
import RiskForm from './partials/RiskForm.vue'
import RiskIntake from './partials/RiskIntake.vue'
import RiskMap from './partials/RiskMap.vue'
import { issueText, levelFor, riskGroups, riskList, riskTaskOwner } from '@/Support/risks.mjs'
import { counted, formatDate } from '@/Utils/presentation.mjs'

defineOptions({ layout: Layout })

const props = defineProps({
  risks: { type: Array, required: true }, areas: { type: Object, required: true },
  kinds: { type: Object, required: true }, treatments: { type: Object, required: true },
  people: { type: Array, default: () => [] }, draft: { type: Object, default: null },
  linked: { type: Array, default: () => [] }, labId: { type: Number, required: true },
  today: { type: String, required: true }, filters: { type: [Object, Array], required: true },
  counts: { type: Object, required: true }, groupCounts: { type: [Object, Array], required: true }, canManage: Boolean,
})
const creating = ref(null)
const aim = ref(false)
const cell = ref(null)
const area = ref(null)
const mapOpen = ref(false)
const moreFilters = ref(['high', 'blocked', 'unassigned'].includes(props.filters.queue))
const order = ref('priority')
const term = ref(props.filters.q || '')
const working = ref(false)
const queue = computed(() => props.filters.queue || 'all')
const views = computed(() => riskGroups(props.risks))
const view = ref(props.filters.kind || views.value.find(([, , items]) => items.length)?.[0] || 'risk')
const shown = computed(() => views.value.find(([key]) => key === view.value)[2])
const inArea = computed(() => shown.value.filter(row => !area.value || row.area === area.value))
const plotted = computed(() => inArea.value.filter(row => aim.value ? row.target : row.score))
const listed = computed(() => riskList(inArea.value, null, cell.value, aim.value, order.value))
const byArea = computed(() => Object.entries(props.areas).map(([key, label]) => ({ key, label, count: shown.value.filter(row => row.area === key).length }))
  .filter(row => row.count).sort((a, b) => b.count - a.count))
const cells = computed(() => [
  ['all', 'Registo'], ['mine', 'A meu cargo'], ['assess', 'Por avaliar'], ['late', 'Em atraso', 'bad'],
  ['verify', 'Por verificar'], ['rework', 'Sem eficácia', 'bad'],
].map(([key, label, tone]) => ({ key, label, tone, value: props.counts[key] })))
const secondary = [['high', 'Altos e críticos'], ['blocked', 'Aguardar origem'], ['unassigned', 'Reatribuir']]
const deadlines = { measure: 'Medida', verify: 'Verificar', review: 'Avaliar', implement: 'Executar' }
const filtered = computed(() => queue.value !== 'all' || !!props.filters.q)
function load(key = queue.value, q = term.value) {
  working.value = true
  router.get(route('risks.index'), { ...(key !== 'all' ? { queue: key } : {}), ...(q.trim() ? { q: q.trim() } : {}) },
    { preserveScroll: true, onFinish: () => { working.value = false } })
}
function show(key) {
  if (props.filters.kind) {
    router.get(route('risks.index'), { queue: queue.value, q: props.filters.q }, {
      preserveScroll: true, preserveState: true, onSuccess: () => selectGroup(key),
    })
  } else selectGroup(key)
}
function selectGroup(key) {
  view.value = key
  area.value = null
  cell.value = null
  aim.value = false
}
function resetMap() { area.value = null; cell.value = null }
function chooseArea(key) { area.value = area.value === key ? null : key; cell.value = null }
function chooseLayer(target) { aim.value = target; cell.value = null }
</script>

<template>
  <div class="pl-page space-y-4 sm:space-y-6" data-template="queue">
    <Head title="Riscos e oportunidades" />
    <PageHeader :trail="[{ title: 'Riscos e oportunidades', url: route('risks.index') }, ...(draft ? [{ title: draft.source.reference }] : [])]"
      :title="draft ? 'Associar risco ou oportunidade' : 'Riscos e oportunidades'"
      :lede="draft ? 'Consulte as ligações existentes antes de criar um novo registo.' : 'Avalie a exposição, acompanhe as medidas e confirme os resultados.'">
      <template v-if="!draft" #actions>
        <a v-if="counts.all" :href="route('risks.pdf')" class="ds-button ds-button-secondary"><FileDown aria-hidden="true" /> Registo PDF</a>
        <button v-if="canManage" type="button" class="ds-button ds-button-primary" @click="creating = { kind: view === 'opportunity' ? 'opportunity' : 'risk' }"><Plus aria-hidden="true" /> Novo registo</button>
      </template>
      <StateCells v-if="!draft && counts.all" :items="cells" :model-value="queue" label="Filtrar o registo" @update:model-value="key => load(key)" />
    </PageHeader>

    <RiskIntake v-if="draft" :draft="draft" :linked="linked" :risks="risks" :lab-id="labId" @create="creating = draft" />
    <div v-else-if="!counts.all" class="ds-empty-state grid justify-items-start gap-2 p-6">
      <p class="font-semibold">Ainda sem riscos nem oportunidades.</p>
      <p class="max-w-xl text-sm text-[var(--pl-muted)]">Registe uma situação, mesmo que a primeira avaliação fique para mais tarde. Pode também começar por uma constatação, não conformidade ou decisão da gestão.</p>
    </div>
    <template v-else>
      <div class="grid min-w-0 gap-3">
        <div class="flex min-w-0 flex-wrap items-center justify-between gap-3">
          <form class="rk-search flex min-w-0 flex-wrap items-end gap-2" role="search" @submit.prevent="load()">
            <div class="min-w-0 flex-1">
              <BaseInput v-model="term" type="search" aria-label="Pesquisar no registo" maxlength="150" placeholder="Referência, título ou responsável" />
            </div>
            <button type="submit" class="ds-button ds-button-secondary" :disabled="working" aria-label="Procurar"><Search aria-hidden="true" /><span class="hidden sm:inline">Procurar</span></button>
            <button type="button" class="rk-toggle ds-button ds-button-secondary" :aria-expanded="moreFilters" aria-label="Outros filtros" @click="moreFilters = !moreFilters"><ListFilter aria-hidden="true" /></button>
            <button v-if="filtered || area || cell" type="button" class="ds-link px-2 py-2 text-sm" @click="filtered ? load('all', '') : resetMap()">Limpar</button>
          </form>
          <div class="rk-other flex-wrap gap-2" :class="{ 'rk-visible': moreFilters }" role="group" aria-label="Outros filtros">
            <button v-for="[key, title] in secondary" :key="key" type="button" class="rk-filter" :aria-pressed="queue === key" @click="load(queue === key ? 'all' : key)">{{ title }} · {{ counts[key] }}</button>
          </div>
        </div>
        <div class="flex flex-wrap items-center justify-between gap-2">
          <div class="pl-tabs flex-wrap" role="group" aria-label="Tipo de registo">
            <button v-for="[key, label] in views" :key="key" type="button" class="pl-tab" :aria-pressed="view === key" @click="show(key)">{{ label }} · {{ groupCounts[key] || 0 }}</button>
          </div>
          <button v-if="shown.length && view !== 'closed'" type="button" class="ds-link rk-toggle items-center gap-1 py-1 text-sm" :aria-expanded="mapOpen" @click="mapOpen = !mapOpen"><Grid2X2 aria-hidden="true" class="size-4" /> {{ mapOpen ? 'Ocultar matriz' : 'Matriz e áreas' }}</button>
        </div>
      </div>
      <div v-if="shown.length" class="rk" :class="{ 'rk-closed': view === 'closed' }">
        <section v-if="view !== 'closed'" class="rk-map" aria-label="Matriz de avaliação">
          <div class="rk-matrix pl-panel" :class="{ 'rk-visible': mapOpen }">
            <header class="pl-panel-head flex-wrap gap-2"><h2 class="pl-k">{{ view === 'opportunity' ? 'Potencial' : 'Exposição' }}</h2>
              <div class="pl-segmented" role="group" aria-label="Avaliação mostrada">
                <button type="button" :aria-pressed="!aim" @click="chooseLayer(false)">Actual</button><button type="button" :aria-pressed="aim" @click="chooseLayer(true)">Meta</button>
              </div>
            </header>
            <div class="grid min-w-0 gap-4 p-4">
              <RiskMap v-model="cell" :kind="view" :records="plotted" :aim="aim" />
              <p class="text-xs text-[var(--pl-muted)]">{{ plotted.length }} de {{ inArea.length }} na matriz · {{ aim ? 'Apenas os registos com meta.' : 'Seleccione uma célula para filtrar.' }}</p>
              <ul class="rk-areas" aria-label="Por área"><li v-for="group in byArea" :key="group.key"><button type="button" :aria-pressed="area === group.key" @click="chooseArea(group.key)"><span>{{ group.label }}</span><span class="pl-num">{{ group.count }}</span></button></li></ul>
            </div>
          </div>
        </section>
        <section aria-labelledby="list-title" class="min-w-0">
          <header class="rk-head flex-wrap">
            <h2 id="list-title" role="status" class="text-sm"><strong>{{ counted(listed.length, 'registo', 'registos') }}</strong>
              <span v-if="area"> · {{ areas[area] }}</span><span v-if="cell"> · {{ aim ? 'Meta' : 'Actual' }} {{ cell.replace('-', ' × ') }}</span>
            </h2>
            <div class="pl-segmented" role="group" aria-label="Ordenar registos">
              <button v-for="[key, label] in [['priority','Prioridade'],['score','Pontuação'],['deadline','Prazo']]" :key="key" type="button" :aria-pressed="order === key" @click="order = key">{{ label }}</button>
            </div>
          </header>
          <ul v-if="listed.length" class="rk-list">
            <li v-for="item in listed" :key="item.id">
              <span class="rk-score" :data-kind="item.kind" :data-level="item.level">
                <strong class="pl-num">{{ item.score ?? '—' }}</strong>
                <small v-if="item.before != null && item.before !== item.score"><ArrowDown v-if="item.score < item.before" aria-hidden="true" class="size-3" /><ArrowUp v-else aria-hidden="true" class="size-3" /><span class="sr-only">era</span> {{ item.before }}</small>
              </span>
              <div class="min-w-0">
                <Link :href="item.url" class="rk-title">{{ item.title }}</Link>
                <small>{{ [item.reference, areas[item.area], item.owner || 'Por atribuir'].join(' · ') }}</small>
                <small v-if="item.measure_count || item.target">{{ [item.measure_count && (item.measure_count - item.pending_count) + '/' + item.measure_count + ' medidas', item.target && 'Meta ' + (item.kind === 'risk' ? '≤ ' : '≥ ') + item.target].filter(Boolean).join(' · ') }}</small>
                <p v-if="item.issues.length" class="rk-issue">{{ item.issues.map(issue => issueText[issue](item)).join(' · ') }}</p>
              </div>
              <div class="rk-side">
                <StatusChip :tone="item.late || item.outdated || item.stage === 'rework' ? 'bad' : item.stage === 'monitor' ? (item.verified_at ? 'ok' : 'done') : ['verify','disposition'].includes(item.stage) ? 'wait' : item.status === 'closed' ? 'done' : 'run'">{{ item.label }}</StatusChip>
                <small v-if="item.deadline">{{ deadlines[item.task] }} até {{ formatDate(item.deadline) }}</small>
                <small v-else-if="item.score">{{ levelFor(item).label }}</small>
                <small v-if="riskTaskOwner(item) && riskTaskOwner(item) !== item.owner">{{ riskTaskOwner(item) }}</small>
                <small v-if="item.blocked">{{ item.restricted ? 'Acesso necessário' : 'Aguarda origem' }}</small>
              </div>
            </li>
          </ul>
          <p v-else class="py-6 text-sm text-[var(--pl-muted)]">Nenhum registo com este filtro.</p>
        </section>
      </div>
      <div v-else class="pl-panel grid justify-items-start gap-3 p-6">
        <strong>{{ view === 'closed' ? 'Sem registos encerrados.' : 'Sem registos neste grupo.' }}</strong>
        <p v-if="filtered" class="text-sm">Altere o tipo de registo ou limpe os filtros activos.</p>
      </div>
    </template>
    <RiskForm v-if="creating" :risk="creating" :lab-id="labId" :areas="areas" :kinds="kinds" :treatments="treatments" :people="people" :today="today" @closed="creating = null" />
  </div>
</template>

<style scoped>
.rk { display: grid; grid-template-columns: minmax(335px, 4fr) minmax(0, 7fr); align-items: start; gap: 24px; }
.rk-map { min-width: 0; display: grid; gap: 20px; }
.rk-areas { display: grid; grid-template-columns: minmax(0, 1fr); column-gap: 24px; }
.rk-areas button { display: flex; width: 100%; min-height: 36px; align-items: center; justify-content: space-between; gap: 12px; border-bottom: 1px solid var(--pl-line); font-size: var(--type-body); text-align: left; }
.rk-areas button:hover { color: var(--pl-accent-text); }
.rk-areas button[aria-pressed='true'] { border-color: var(--pl-accent); color: var(--pl-accent-text); font-weight: 600; }
.rk-head { display: flex; min-height: 48px; align-items: center; justify-content: space-between; gap: 8px; padding-bottom: 10px; border-bottom: 1px solid var(--pl-line-strong); }
.rk-list > li { display: grid; grid-template-columns: 56px minmax(0, 1fr) auto; align-items: center; gap: 16px; border-bottom: 1px solid var(--pl-line); padding: 14px 0; font-size: var(--type-body); }
.rk-list small { display: block; color: var(--pl-muted); font-size: var(--type-caption); }
.rk-title { font-weight: 600; overflow-wrap: anywhere; }
.rk-title:hover { color: var(--pl-accent-text); }
.rk-issue { margin-top: 2px; color: var(--pl-bad); font-size: var(--type-caption); }
.rk-score { display: grid; justify-items: center; gap: 3px; border-left: 3px solid var(--pl-faint); padding-left: 8px; }
.rk-score > strong { font-size: var(--type-section); line-height: 1; }
.rk-score > small { display: inline-flex; align-items: center; gap: 2px; font-family: var(--pl-mono); }
.rk-score[data-level='medium'], .rk-score[data-kind='opportunity'] { border-color: var(--pl-accent); }
.rk-score[data-kind='risk']:is([data-level='high'], [data-level='critical']) { border-color: var(--pl-bad); }
.rk-side { display: grid; justify-items: end; gap: 4px; text-align: right; }
@media (max-width: 1099px) { .rk { grid-template-columns: minmax(0, 1fr); gap: 28px; } }
@media (max-width: 767px) { .rk-list > li { grid-template-columns: 48px minmax(0, 1fr); } .rk-side { grid-column: 2; display: flex; flex-wrap: wrap; align-items: center; justify-content: start; gap: 12px; } .rk-areas { grid-template-columns: minmax(0, 1fr); } .rk-areas button { min-height: 44px; } }
.rk.rk-closed { grid-template-columns: minmax(0, 1fr); }
.rk-filter { padding: 7px 10px; font-size: var(--type-caption); color: var(--pl-muted); border: 1px solid var(--pl-line); }
.rk-filter:is(:hover, [aria-pressed='true']) { color: var(--pl-accent-text); border-color: var(--pl-accent); }
.rk-search { width: min(100%, 530px); }
.rk-toggle { display: none; }
.rk-other { display: flex; }
@media (max-width: 460px) {
  .rk-search .ds-button { padding-inline: 10px; }
  .rk-search :deep(input) { text-overflow: ellipsis; }
}
.rk-list small { overflow-wrap: anywhere; }
.rk-list .rk-side { max-width: 165px; }
@media (max-width: 1099px) {
  .rk { gap: 16px; }
  .rk-toggle { display: inline-flex; justify-self: start; }
  .rk-map:has(.rk-matrix:not(.rk-visible)), .rk-other:not(.rk-visible) { display: none; }
  .rk-matrix { max-width: 520px; }
  .rk-list .rk-side { max-width: none; text-align: left; }
}
</style>
