<script setup>
import { computed, ref } from 'vue'
import { Head, Link, router } from '@inertiajs/vue3'
import { CalendarPlus } from '@lucide/vue'
import Pagination from '@/Components/pagination.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import StateCells from '@/Components/plano/StateCells.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import { usePermission } from '@/Composables/usePermissions'
import ScheduleReview from '@/Pages/ManagementReviews/ScheduleReview.vue'
import Layout from '@/Shared/Layouts/Layout.vue'
import { byYear, reviewDistance, reviewGap, reviewStages } from '@/Support/managementReviews.mjs'
import { formatDate } from '@/Utils/presentation.mjs'

defineOptions({ layout: Layout })

const props = defineProps({
  reviews: { type: Object, default: () => ({ data: [] }) },
  filters: { type: Object, default: () => ({}) },
  stats: { type: Object, default: () => ({}) },
  next: { type: Object, default: null },
  lastReviewDate: { type: String, default: null },
  team: { type: Array, default: () => [] },
})

const { hasPermission } = usePermission()
const scheduling = ref(false)
const years = computed(() => byYear(props.reviews.data ?? []))
const gap = computed(() => reviewGap(props.lastReviewDate))
const cells = computed(() => [
  { key: '', label: 'Todas', value: props.stats.total },
  { key: 'planned', label: 'Agendadas', value: props.stats.planned },
  { key: 'in_progress', label: 'Em curso', value: props.stats.in_progress },
  { key: 'completed', label: 'Concluídas', value: props.stats.completed },
])
const lede = computed(() => props.lastReviewDate
  ? `A última revisão concluída foi a ${formatDate(props.lastReviewDate)}.`
  : 'A direcção analisa aqui os resultados do laboratório e decide o que muda.')

const filterByStatus = status => router.get(route('management-reviews.index'), { status: status || undefined }, { preserveState: true, preserveScroll: true, replace: true })
</script>

<template>
  <div class="pl-page space-y-6" data-template="queue">
    <Head title="Revisões pela gestão" />
    <PageHeader :crumbs="[{ title: 'Qualidade' }, { title: 'Revisões pela gestão' }]" title="Revisões pela gestão" :lede="lede">
      <template v-if="hasPermission('add_occurrences')" #actions>
        <button type="button" class="ds-button ds-button-primary" @click="scheduling = true"><CalendarPlus aria-hidden="true" /> Agendar revisão</button>
      </template>
    </PageHeader>

    <p v-if="gap" role="status" class="pl-banner pl-banner-warn text-sm"><span>Passaram {{ gap }} dias desde a última revisão concluída. O habitual é pelo menos uma por ano.</span></p>

    <section v-if="next" class="pl-panel grid md:grid-cols-[minmax(14rem,20rem)_minmax(0,1fr)]" aria-labelledby="next-review">
      <div class="grid content-center gap-1 border-b border-[var(--pl-line)] p-6 md:border-b-0 md:border-r" :class="{ 'text-[var(--pl-bad)]': next.is_late }">
        <p class="pl-k">{{ next.is_late ? 'Por realizar' : 'Próxima' }}</p>
        <p class="pl-d1">{{ reviewDistance(next.review_date) }}</p>
        <time class="pl-num text-sm" :datetime="next.review_date">{{ formatDate(next.review_date) }}</time>
      </div>
      <div class="flex flex-wrap items-center justify-between gap-6 p-6">
        <div class="min-w-0 space-y-2">
          <div class="flex flex-wrap items-center gap-3">
            <h2 id="next-review" class="pl-d3">{{ next.scope || 'Revisão pela gestão' }}</h2>
            <StatusChip :tone="reviewStages[next.status]?.tone">{{ reviewStages[next.status]?.label }}</StatusChip>
          </div>
          <p class="text-sm text-[var(--pl-muted)]">{{ next.conducted_by ? `Conduzida por ${next.conducted_by}` : 'Falta indicar quem conduz' }}</p>
        </div>
        <Link :href="route('management-reviews.show', next.id)" class="ds-button ds-button-secondary">{{ next.status === 'planned' ? 'Preparar' : 'Continuar' }}</Link>
      </div>
    </section>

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
            <td class="pl-num text-right">{{ review.decisions_count || '—' }}</td>
            <td><StatusChip :tone="reviewStages[review.status]?.tone">{{ reviewStages[review.status]?.label }}</StatusChip></td>
          </tr>
        </tbody>
      </DataTable>
      <Pagination v-bind="reviews" />
    </section>

    <div v-else class="pl-panel grid justify-items-start gap-3 p-6">
      <h2 class="font-semibold">{{ filters.status ? 'Nenhuma revisão neste estado' : 'Ainda não há revisões' }}</h2>
      <p v-if="!filters.status" class="max-w-prose text-sm text-[var(--pl-muted)]">Ao abrir uma revisão, o sistema reúne os números do período: amostras, reclamações, não conformidades, fornecedores e competências.</p>
      <button v-if="filters.status" type="button" class="ds-button ds-button-secondary" @click="filterByStatus('')">Ver todas</button>
      <button v-else-if="hasPermission('add_occurrences')" type="button" class="ds-button ds-button-primary" @click="scheduling = true">Agendar a primeira</button>
    </div>

    <ScheduleReview v-if="scheduling" :team="team" @closed="scheduling = false" />
  </div>
</template>
