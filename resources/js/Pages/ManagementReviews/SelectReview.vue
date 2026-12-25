<script setup>
import { ref } from 'vue'
import { Head, Link } from '@inertiajs/vue3'
import { ArrowRight, CalendarPlus } from '@lucide/vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import Pagination from '@/Components/pagination.vue'
import Layout from '@/Shared/Layouts/Layout.vue'
import { reviewStages } from '@/Support/managementReviews.mjs'
import { formatDate } from '@/Utils/presentation.mjs'
import ScheduleReview from './ScheduleReview.vue'

defineOptions({ layout: Layout })

const props = defineProps({
  labId: { type: Number, required: true }, source: { type: Object, required: true },
  reviews: { type: Object, required: true }, linked: { type: Array, required: true },
  team: { type: Array, default: () => [] }, canSchedule: Boolean,
})
const scheduling = ref(false)
const proposal = id => route('management-reviews.show', { managementReview: id, source_type: props.source.type, source_id: props.source.id })
</script>

<template>
  <div class="pl-page space-y-6" data-template="queue">
    <Head title="Levar à revisão pela gestão" />
    <PageHeader :trail="[{ title: 'Revisões pela gestão', url: route('management-reviews.index') }, { title: source.reference }]"
      title="Levar à revisão pela gestão" lede="Escolha a reunião para preparar uma proposta. A execução começa após a aprovação da acta.">
      <template v-if="canSchedule" #actions>
        <button type="button" class="ds-button ds-button-secondary" @click="scheduling = true"><CalendarPlus aria-hidden="true" /> Agendar revisão</button>
      </template>
    </PageHeader>

    <div class="pl-dossier-grid">
      <section class="pl-panel min-w-0 self-start" aria-labelledby="open-meetings">
        <header class="pl-panel-head">
          <h2 id="open-meetings" class="font-semibold">Reuniões que aceitam propostas</h2>
          <span class="pl-num text-sm">{{ reviews.total }}</span>
        </header>
        <ul v-if="reviews.data.length" class="divide-y divide-[var(--pl-line)]">
          <li v-for="meeting in reviews.data" :key="meeting.id">
            <Link :href="proposal(meeting.id)" class="flex items-center justify-between gap-4 p-4 text-sm hover:bg-[var(--pl-layer)]">
              <div class="grid min-w-0 gap-2 wrap-anywhere">
                <div class="flex flex-wrap items-center gap-2">
                  <time class="pl-num" :datetime="meeting.review_date">{{ formatDate(meeting.review_date) }}</time>
                  <StatusChip :tone="reviewStages[meeting.status].tone">{{ reviewStages[meeting.status].label }}</StatusChip>
                </div>
                <strong>{{ meeting.scope || 'Revisão pela gestão' }}</strong>
                <p class="text-xs text-[var(--pl-muted)]">{{ meeting.reference }} · {{ meeting.leader || 'Sem responsável' }}</p>
              </div>
              <ArrowRight class="size-5 shrink-0 text-[var(--pl-accent-text)]" aria-hidden="true" />
            </Link>
          </li>
        </ul>
        <p v-else class="p-5 text-sm">Ainda não há reuniões disponíveis. {{ canSchedule ? 'Agende uma revisão para apresentar esta proposta.' : 'Peça à equipa da qualidade que agende a próxima revisão.' }}</p>
        <Pagination v-if="reviews.total" v-bind="reviews" />
      </section>

      <aside class="grid min-w-0 content-start gap-5 max-lg:order-first">
        <section class="pl-panel grid min-w-0 gap-2 p-4 text-sm wrap-anywhere" aria-labelledby="review-source">
          <h2 id="review-source" class="pl-k">Registo de origem</h2>
          <Link class="ds-link justify-self-start" :href="source.url">{{ source.reference }} · {{ source.state }}</Link>
          <p>{{ source.title }}</p>
        </section>
        <section v-if="linked.length" class="pl-panel min-w-0" aria-labelledby="existing-proposals">
          <header class="pl-panel-head"><h2 id="existing-proposals" class="font-semibold">Já em revisão · {{ linked.length }}</h2></header>
          <ul class="divide-y divide-[var(--pl-line)] text-sm">
            <li v-for="item in linked" :key="item.id" class="grid gap-1 p-4">
              <Link :href="item.url" class="ds-link text-xs">{{ item.review }} · {{ item.reference }}</Link>
              <p class="line-clamp-3 wrap-anywhere">{{ item.decision }}</p>
              <p class="text-xs text-[var(--pl-muted)]">{{ item.label }}</p>
            </li>
          </ul>
        </section>
      </aside>
    </div>
    <ScheduleReview v-if="scheduling" :lab-id="labId" :team="team" :source="source" @closed="scheduling = false" />
  </div>
</template>
