<script setup>
import { computed, ref } from 'vue'
import { Head, Link, router } from '@inertiajs/vue3'
import { CalendarPlus, Search } from '@lucide/vue'
import Pagination from '@/Components/pagination.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import StateCells from '@/Components/plano/StateCells.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import DecisionQueue from './DecisionQueue.vue'
import ScheduleReview from '@/Pages/ManagementReviews/ScheduleReview.vue'
import Layout from '@/Shared/Layouts/Layout.vue'
import { byYear, reviewDistance, reviewGap, reviewStages } from '@/Support/managementReviews.mjs'
import { counted, formatDate } from '@/Utils/presentation.mjs'

defineOptions({ layout: Layout })

const props = defineProps({
  labId: { type: Number, required: true },
  followUp: { type: Object, required: true },
  canSchedule: Boolean,
  reviews: { type: Object, default: () => ({ data: [] }) },
  filters: { type: Object, default: () => ({}) },
  stats: { type: Object, default: () => ({}) },
  next: { type: Object, default: null },
  lastReviewDate: { type: String, default: null },
  team: { type: Array, default: () => [] },
})

const scheduling = ref(false)
const years = computed(() => byYear(props.reviews.data ?? []))
const gap = computed(() => reviewGap(props.lastReviewDate))
const cells = computed(() => [
  { key: '', label: 'Todas', value: props.stats.total },
  { key: 'planned', label: 'Agendadas', value: props.stats.planned },
  { key: 'in_progress', label: 'Em curso', value: props.stats.in_progress },
  { key: 'approval', label: 'Para aprovação', value: props.stats.approval },
  { key: 'completed', label: 'Concluídas', value: props.stats.completed },
])
const lede = computed(() => props.followUp.queue ? 'Decisões de todas as revisões, ordenadas pelo próximo prazo.' : props.lastReviewDate
  ? `A última revisão concluída foi a ${formatDate(props.lastReviewDate)}.`
  : 'A direcção analisa aqui os resultados do laboratório e decide o que muda.')

const search = ref(props.filters.q || '')
const searching = ref(false)
function filterByStatus(status) {
  searching.value = true
  router.get(route('management-reviews.index'), { status: status || undefined, q: search.value.trim() || undefined }, {
    preserveState: true, preserveScroll: true, replace: true,
    only: ['reviews', 'filters', 'stats'], onFinish: () => { searching.value = false },
  })
}
function clearFilters() {
  search.value = ''
  filterByStatus('')
}
</script>

<template>
  <div class="pl-page space-y-6" data-template="queue">
    <Head title="Revisões pela gestão" />
    <PageHeader :crumbs="[{ title: 'Qualidade' }, { title: 'Revisões pela gestão' }]" title="Revisões pela gestão" :lede="lede">
      <template v-if="canSchedule" #actions>
        <button type="button" class="ds-button ds-button-primary" @click="scheduling = true"><CalendarPlus aria-hidden="true" /> Agendar revisão</button>
      </template>
    </PageHeader>

    <div class="pl-tabs flex-wrap" role="group" aria-label="Revisões e seguimento">
      <Link :href="route('management-reviews.index')" class="pl-tab" :aria-pressed="!followUp.queue">Revisões · {{ stats.total }}</Link>
      <Link :href="route('management-reviews.index', { queue: 'all' })" class="pl-tab" :aria-pressed="!!followUp.queue">Decisões · {{ followUp.counts.all }}
        <StatusChip v-if="followUp.counts.late" tone="bad" class="ml-1">{{ followUp.counts.late }} em atraso</StatusChip>
      </Link>
    </div>

    <DecisionQueue v-if="followUp.queue" :state="followUp" />
    <template v-else>
    <p v-if="gap" role="status" class="pl-banner pl-banner-warn text-sm"><span>Passaram {{ counted(gap, 'dia') }} desde a última revisão concluída. Consulte o calendário da direcção.</span></p>

    <section v-if="next && !filters.q" class="pl-panel grid md:grid-cols-[minmax(14rem,20rem)_minmax(0,1fr)]" aria-labelledby="next-review">
      <div class="grid content-center gap-1 border-b border-[var(--pl-line)] p-6 md:border-b-0 md:border-r" :class="{ 'text-[var(--pl-bad)]': next.is_late }">
        <p class="pl-k">{{ next.stage === 'approval' ? 'Aguarda aprovação' : next.is_late ? 'Por realizar' : 'Próxima' }}</p>
        <p class="pl-d1">{{ reviewDistance(next.review_date) }}</p>
        <time class="pl-num text-sm" :datetime="next.review_date">{{ formatDate(next.review_date) }}</time>
      </div>
      <div class="flex flex-wrap items-center justify-between gap-6 p-6">
        <div class="min-w-0 space-y-2">
          <div class="flex flex-wrap items-center gap-3">
            <h2 id="next-review" class="pl-d3">{{ next.scope || 'Revisão pela gestão' }}</h2>
            <StatusChip :tone="reviewStages[next.stage]?.tone">{{ reviewStages[next.stage]?.label }}</StatusChip>
          </div>
          <p class="text-sm text-[var(--pl-muted)]">{{ next.conducted_by ? `Conduzida por ${next.conducted_by}` : 'Falta indicar quem conduz' }}</p>
        </div>
        <Link :href="route('management-reviews.show', next.id)" class="ds-button ds-button-secondary">{{ next.mine ? 'Rever acta' : next.stage === 'approval' ? 'Consultar' : next.status === 'planned' ? 'Preparar' : 'Continuar' }}</Link>
      </div>
    </section>

    <form v-if="stats.total || filters.q" class="flex w-full max-w-2xl flex-wrap items-center gap-2" role="search" @submit.prevent="filterByStatus(filters.status)">
      <BaseInput v-model="search" type="search" class="min-w-0 flex-1 basis-48" aria-label="Pesquisar revisões" placeholder="Referência, ano, assunto ou pessoa" maxlength="150" />
      <button type="submit" class="ds-button ds-button-secondary" :disabled="searching"><Search aria-hidden="true" /> Procurar</button>
      <button v-if="filters.q" type="button" class="ds-link text-sm" @click="clearFilters">Limpar pesquisa</button>
    </form>

    <StateCells :items="cells" :model-value="filters.status ?? ''" label="Filtrar por estado" @update:model-value="filterByStatus" />

    <section v-if="years.length" class="pl-panel" aria-label="Registo de revisões">
      <DataTable>
        <thead>
          <tr><th scope="col">Revisão</th><th scope="col">Data</th><th scope="col">Condução</th><th scope="col">Aprovação</th><th scope="col" class="text-right">Decisões</th><th scope="col">Estado</th></tr>
        </thead>
        <tbody v-for="group in years" :key="group.year">
          <tr class="bg-[var(--pl-layer)]"><th scope="rowgroup" colspan="6" class="pl-num px-3 py-2 text-left font-semibold">{{ group.year }}</th></tr>
          <tr v-for="review in group.records" :key="review.id">
            <td class="max-w-md !whitespace-normal">
              <Link :href="route('management-reviews.show', review.id)" class="font-medium hover:text-[var(--pl-accent-text)]">{{ review.scope || 'Revisão pela gestão' }}</Link>
              <span class="pl-num block text-xs text-[var(--pl-muted)]">{{ review.reference }}</span>
            </td>
            <td :class="{ 'font-medium text-[var(--pl-bad)]': review.is_late }"><time class="pl-num" :datetime="review.review_date">{{ formatDate(review.review_date) }}</time></td>
            <td>{{ review.conducted_by || 'Por indicar' }}</td>
            <td>{{ review.approved_by || 'Pendente' }}</td>
            <td class="pl-num text-right"><Link v-if="review.pending" class="ds-link" :href="route('management-reviews.show', { managementReview: review.id, tab: 'decisions' })">{{ review.pending }} em aberto</Link><template v-else>{{ review.decisions_count || '—' }}</template></td>
            <td><StatusChip :tone="reviewStages[review.stage]?.tone">{{ reviewStages[review.stage]?.label }}</StatusChip></td>
          </tr>
        </tbody>
      </DataTable>
      <Pagination v-bind="reviews" />
    </section>

    <div v-else class="pl-panel grid justify-items-start gap-3 p-6">
      <h2 class="font-semibold">{{ filters.q ? 'Nenhuma revisão para esta pesquisa' : filters.status ? 'Nenhuma revisão neste estado' : 'Ainda não há revisões' }}</h2>
      <p v-if="!filters.status && !filters.q" class="max-w-prose text-sm text-[var(--pl-muted)]">Ao abrir uma revisão, o sistema reúne as entradas do período e identifica as pendências dos ciclos anteriores.</p>
      <button v-if="filters.status || filters.q" type="button" class="ds-button ds-button-secondary" @click="clearFilters">Ver todas</button>
      <button v-else-if="canSchedule" type="button" class="ds-button ds-button-primary" @click="scheduling = true">Agendar a primeira</button>
    </div>

    </template>
    <ScheduleReview v-if="scheduling" :lab-id="labId" :team="team" @closed="scheduling = false" />
  </div>
</template>
