<script setup>
import { computed, ref } from 'vue'
import { Head, Link, router } from '@inertiajs/vue3'
import { ArrowRight, ArrowUpRight, ListFilter, Plus, Search, TrendingUp } from '@lucide/vue'
import Layout from '@/Shared/Layouts/Layout.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import StateCells from '@/Components/plano/StateCells.vue'
import Pagination from '@/Components/pagination.vue'
import ImprovementForm from './partials/ImprovementForm.vue'
import { deltaLabel, improvementTone, sourceKey } from '@/Support/improvements.mjs'
import { formatDate } from '@/Utils/presentation.mjs'

defineOptions({ layout: Layout })

const props = defineProps({
  improvements: { type: Object, required: true }, results: { type: Object, required: true },
  counts: { type: Object, required: true }, filters: { type: [Array, Object], required: true },
  labId: { type: Number, required: true }, today: { type: String, required: true }, nextWeek: { type: String, required: true },
  sourceTypes: { type: [Array, Object], required: true }, source: { type: Object, default: null },
  priorities: { type: Object, required: true }, areas: { type: Object, required: true },
  related: { type: Array, default: () => [] }, attachable: { type: Array, default: () => [] },
  suggestions: { type: Array, default: () => [] }, canWork: Boolean, canManage: Boolean,
})
const queues = {
  all: 'Todas', open: 'Em aberto', mine: 'A meu cargo', proposed: 'Por avaliar', implementing: 'Em execução',
  verifying: 'Verificar eficácia', rework: 'Rever plano', blocked: 'Com impedimentos', late: 'Em atraso',
  effective: 'Eficácia confirmada', dismissed: 'Não prosseguidas',
}
const queue = computed(() => props.filters.queue || 'all')
const ideas = computed(() => queue.value === 'suggestions')
const hasActive = computed(() => props.related.some(row => row.open))
const canOpen = computed(() => props.canWork && !hasActive.value)
const creating = ref(!!props.source && canOpen.value)
const processing = ref(false)
const filtered = computed(() => !!(props.filters.origin || props.filters.area || props.filters.priority))
const more = ref(filtered.value)
const term = ref(props.filters.q || '')
const origin = ref(props.filters.origin || '')
const area = ref(props.filters.area || '')
const priority = ref(props.filters.priority || '')
const cells = computed(() => ['all', 'proposed', 'implementing', 'verifying', 'rework', 'late'].map(key => ({
  key, label: queues[key], value: props.counts[key], tone: key === 'late' ? 'bad' : undefined,
})))
const groups = computed(() => Object.entries(props.sourceTypes).map(([type, label]) => ({
  type, label, rows: props.suggestions.filter(row => row.type === type),
})).filter(group => group.rows.length && (!origin.value || origin.value === group.type)))
const available = computed(() => props.attachable.filter(item => !props.related.some(row => row.id === item.id)))
const rate = computed(() => props.results.checked ? Math.round(100 * props.results.effective / props.results.checked) : null)
function load(key = queue.value, reset = false) {
  const values = { queue: key === 'all' ? '' : key }
  if (!reset && key !== 'suggestions') Object.assign(values, { q: term.value.trim(), origin: origin.value, area: area.value, priority: priority.value })
  processing.value = true
  router.get(route('improvements.index'), Object.fromEntries(Object.entries(values).filter(([, value]) => value)), {
    preserveScroll: true, onFinish: () => { processing.value = false },
  })
}
function close(saved) {
  creating.value = false
  if (props.source && !saved) router.get(route('improvements.index'), {}, { replace: true })
}
function destination(row) {
  return route('improvements.index', { source_type: row.type, source_id: row.id, ...(row.period_start ? { period_start: row.period_start } : {}) })
}
</script>

<template>
  <div class="pl-page space-y-5" data-template="queue">
    <Head title="Melhoria contínua" />
    <PageHeader :trail="[{ title: 'Melhoria contínua', url: route('improvements.index') }, ...(source ? [{ title: source.reference }] : [])]"
      :title="source ? 'Melhorias associadas' : 'Melhoria contínua'"
      :lede="source ? 'Consulte o trabalho já iniciado a partir desta origem.' : 'Identifique oportunidades, distribua as acções e meça o que mudou.'">
      <template #actions>
        <Link v-if="source" :href="route('improvements.index')" class="ds-button ds-button-secondary">Ver registo</Link>
        <button v-if="canOpen" type="button" class="ds-button ds-button-primary" @click="creating = true"><Plus aria-hidden="true" />Propor melhoria</button>
      </template>
      <StateCells v-if="counts.all && !source && !ideas" :items="cells" :model-value="queue" label="Filtrar melhorias" @update:model-value="key => load(key)" />
    </PageHeader>

    <section v-if="source" class="pl-panel">
      <header class="pl-panel-head flex-wrap gap-2">
        <h2 class="pl-k">{{ sourceTypes[source.type] }} · {{ source.reference }}</h2>
        <Link :href="source.url" class="ds-link inline-flex items-center gap-1 text-sm">Ver origem <ArrowUpRight aria-hidden="true" class="size-4" /></Link>
      </header>
      <div class="grid gap-2 p-5 text-sm wrap-anywhere">
        <strong>{{ source.title }}</strong><p v-if="source.detail">{{ source.detail }}</p><p>{{ source.state }}</p>
        <p v-if="hasActive" class="mt-2">Já existe uma melhoria em curso. Continue o trabalho nesse registo.</p>
        <p v-else-if="!related.length">Ainda não há melhorias associadas a esta origem.</p>
      </div>
      <ul class="divide-y divide-[var(--pl-line)]">
        <li v-for="row in related" :key="row.id" class="flex flex-wrap items-center justify-between gap-3 p-5">
          <Link :href="row.url" class="ds-link wrap-anywhere">{{ row.reference }} · {{ row.title }}</Link>
          <StatusChip :tone="improvementTone(row)">{{ row.label }}</StatusChip>
        </li>
      </ul>
    </section>
    <template v-else>
      <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="pl-tabs flex-wrap" role="group" aria-label="Vistas de melhoria contínua">
          <button type="button" class="pl-tab" :aria-pressed="!ideas && queue !== 'mine'" @click="load('all', true)">Registo</button>
          <button type="button" class="pl-tab" :aria-pressed="queue === 'mine'" @click="load('mine', true)">A meu cargo · {{ counts.mine }}</button>
          <button v-if="Object.keys(sourceTypes).length" type="button" class="pl-tab" :aria-pressed="ideas" @click="load('suggestions', true)">Oportunidades</button>
        </div>
        <button v-if="rate !== null && !ideas" type="button" class="mc-rate" @click="load('effective', true)">
          <TrendingUp class="size-4" aria-hidden="true" /><strong class="pl-num">{{ rate }}%</strong>
          <span>{{ results.effective }} de {{ results.checked }} com eficácia confirmada</span><ArrowRight class="size-4" aria-hidden="true" />
        </button>
      </div>

      <template v-if="ideas">
        <div class="flex flex-wrap items-end justify-between gap-4">
          <div class="max-w-2xl">
            <h2 class="text-base font-semibold">Oportunidades por explorar</h2>
            <p class="mt-1 text-sm text-[var(--pl-muted)]">Até seis sugestões por origem, sem melhoria associada. Consulte a evidência antes de avançar. Pode procurar outros registos ao propor uma melhoria.</p>
          </div>
          <BaseSelect v-model="origin" label="Origem das sugestões">
            <option value="">Todas as origens</option>
            <option v-for="(label, key) in sourceTypes" :key="key" :value="key">{{ label }}</option>
          </BaseSelect>
        </div>
        <section v-for="group in groups" :key="group.type" class="pl-panel min-w-0">
          <header class="pl-panel-head flex-wrap gap-2">
            <h2 class="pl-k">{{ group.label }} · {{ group.rows.length }}</h2>
            <Link v-if="group.type === 'rating'" class="ds-link inline-flex items-center gap-1 text-sm" :href="route('ratings.index', { tab: 'trends' })">
              Ver tendências <ArrowUpRight aria-hidden="true" class="size-4" />
            </Link>
          </header>
          <ul class="divide-y divide-[var(--pl-line)]">
            <li v-for="row in group.rows" :key="sourceKey(row)" class="flex flex-wrap items-center gap-x-6 gap-y-3 px-5 py-4 text-sm">
              <div class="min-w-0 grow basis-72 wrap-anywhere">
                <Link :href="row.url" class="ds-link inline-flex items-center gap-1">{{ row.reference }} <ArrowUpRight class="size-4 shrink-0" aria-hidden="true" /></Link>
                <h3 class="mt-1 font-medium">{{ row.title }}</h3>
                <p v-if="row.detail" class="mt-1">{{ row.detail }}</p>
                <p class="mt-1 text-[var(--pl-muted)]">{{ row.state }}</p>
              </div>
              <Link v-if="canWork" :href="destination(row)" class="ds-button ds-button-secondary" :aria-label="'Propor melhoria a partir de ' + row.reference">Propor melhoria <ArrowRight aria-hidden="true" /></Link>
            </li>
          </ul>
        </section>
        <p v-if="!groups.length" class="ds-empty-state grid gap-2 p-6 text-sm">Sem sugestões por explorar para esta selecção. Pode registar uma observação da equipa.</p>
      </template>

      <template v-else-if="counts.all">
        <form role="search" class="grid min-w-0 gap-4" @submit.prevent="load()">
          <div class="flex min-w-0 flex-wrap items-end gap-2">
            <div class="min-w-0 grow basis-64">
              <BaseInput v-model="term" aria-label="Procurar melhorias" type="search" maxlength="150" placeholder="Referência, título, indicador ou responsável" />
            </div>
            <button type="submit" class="ds-button ds-button-secondary" :disabled="processing" aria-label="Procurar"><Search aria-hidden="true" /></button>
            <BaseSelect :model-value="queue" aria-label="Filtrar por estado" @update:model-value="key => load(key)">
              <option v-for="(label, key) in queues" :key="key" :value="key">{{ label }} · {{ counts[key] }}</option>
            </BaseSelect>
            <button type="button" class="ds-button ds-button-secondary" :aria-expanded="more" @click="more = !more"><ListFilter aria-hidden="true" />Filtros</button>
            <button v-if="filters.q || filtered || queue !== 'all'" class="ds-link p-2 text-sm" type="button" @click="load('all', true)">Limpar</button>
          </div>
          <div v-if="more" class="grid min-w-0 items-end gap-3 sm:grid-cols-2 lg:grid-cols-[1fr_1fr_1fr_auto]">
            <BaseSelect v-model="origin" label="Origem">
              <option value="">Todas as origens</option><option v-for="(label, key) in sourceTypes" :key="key" :value="key">{{ label }}</option>
            </BaseSelect>
            <BaseSelect v-model="area" label="Área">
              <option value="">Todas as áreas</option><option v-for="(label, key) in areas" :key="key" :value="key">{{ label }}</option>
            </BaseSelect>
            <BaseSelect v-model="priority" label="Prioridade">
              <option value="">Todas</option><option v-for="(label, key) in priorities" :key="key" :value="key">{{ label }}</option>
            </BaseSelect>
            <button type="submit" class="ds-button ds-button-secondary" :disabled="processing">Aplicar filtros</button>
          </div>
        </form>
        <section class="pl-panel min-w-0" aria-labelledby="mc-list">
          <header class="pl-panel-head flex-wrap gap-2">
            <h2 id="mc-list" class="pl-k">{{ queues[queue] }} · {{ improvements.total }}</h2>
            <span class="text-xs text-[var(--pl-muted)]">Atrasos e impedimentos primeiro</span>
          </header>
          <ul v-if="improvements.data.length" class="divide-y divide-[var(--pl-line)]">
            <li v-for="row in improvements.data" :key="row.id" class="mc-row">
              <div>
                <p class="pl-k">{{ row.reference }} · {{ areas[row.area] }}<span v-if="row.priority === 'high'"> · Prioridade alta</span></p>
                <Link :href="row.url" class="mc-title">{{ row.title }}</Link>
                <small>{{ [row.origin || 'Observação da equipa', row.origins.length > 1 ? '+' + (row.origins.length - 1) + (row.origins.length === 2 ? ' registo' : ' registos') : '', row.owner].filter(Boolean).join(' · ') }}</small>
              </div>
              <div>
                <template v-if="row.cycle">
                  <span class="text-sm">{{ row.done }}/{{ row.total }} {{ row.total === 1 ? 'acção' : 'acções' }} · Ciclo {{ row.cycle }}</span>
                  <progress :value="row.done" :max="row.total" :aria-label="'Execução de ' + row.reference" />
                  <small v-if="row.result != null">{{ deltaLabel(row) }} · {{ row.indicator }}</small>
                </template>
                <small v-else>{{ row.stage === 'proposed' ? 'Aguarda decisão' : 'Sem plano' }}</small>
              </div>
              <div class="mc-state">
                <StatusChip :tone="improvementTone(row)">{{ row.label }}</StatusChip>
                <small v-if="row.deadline" :class="{ 'mc-late': row.late }">{{ [row.late ? 'Em atraso' : 'Até', formatDate(row.deadline), row.assigned].filter(Boolean).join(' · ') }}</small>
                <small v-else-if="row.verified_at">Verificada a {{ formatDate(row.verified_at) }}</small>
                <small v-if="row.blocked" class="mc-late">{{ row.unavailable ? 'Rever equipa' : 'Rever origens' }}</small>
              </div>
            </li>
          </ul>
          <p v-else class="p-6 text-sm">Nenhuma melhoria corresponde aos filtros seleccionados.</p>
        </section>
        <Pagination v-if="improvements.last_page > 1" v-bind="improvements" />
        <p v-if="rate !== null" class="text-xs text-[var(--pl-muted)]">A taxa usa a última verificação de cada melhoria. As conclusões que aguardam nova confirmação ficam de fora.</p>
      </template>

      <div v-else class="pl-panel grid min-w-0 justify-items-start gap-3 p-6 sm:p-8">
        <h2 class="text-lg font-semibold">Ainda sem melhorias registadas</h2>
        <p class="max-w-xl text-sm text-[var(--pl-muted)]">Comece com uma observação da equipa ou escolha uma avaliação de cliente, uma constatação de auditoria ou uma meta por atingir.</p>
        <button v-if="Object.keys(sourceTypes).length" type="button" class="ds-button ds-button-secondary" @click="load('suggestions', true)">Explorar oportunidades <ArrowRight aria-hidden="true" /></button>
      </div>
    </template>

    <ImprovementForm v-if="creating" :lab-id="labId" :today="today" :next-week="nextWeek" :source="source" :source-types="sourceTypes"
      :attachable="available" :areas="areas" :priorities="priorities" @closed="close" />
  </div>
</template>

<style scoped>
.mc-rate { display: inline-flex; align-items: center; gap: .5rem; padding-block: .5rem; font-size: .8125rem; text-align: left; }
.mc-rate strong { font-size: 1.05rem; }
.mc-rate:hover span, .mc-title:hover { text-decoration: underline; text-underline-offset: .2em; }
.mc-row { display: grid; grid-template-columns: minmax(0, 2fr) minmax(0, 1fr) minmax(0, 1.1fr); align-items: center; gap: 1.25rem; padding: 1.1rem 1.25rem; }
.mc-row > div { min-width: 0; overflow-wrap: anywhere; display: grid; gap: .32rem; justify-items: start; }
.mc-row .mc-state { justify-items: end; text-align: right; }
.mc-row small { color: var(--pl-muted); font-size: .8rem; }
.mc-row .mc-late { color: var(--pl-bad); }
.mc-title { font-size: .96rem; font-weight: 600; }
.mc-row progress { width: min(9rem, 100%); height: .35rem; appearance: none; border: 0; background: var(--pl-line); }
.mc-row progress::-webkit-progress-bar { background: var(--pl-line); }
.mc-row progress::-webkit-progress-value { background: var(--pl-accent); }
.mc-row progress::-moz-progress-bar { background: var(--pl-accent); }
@media (max-width: 760px) {
  .mc-row { grid-template-columns: minmax(0, 1fr); gap: .75rem; }
  .mc-row .mc-state { justify-items: start; text-align: left; }
}
</style>
