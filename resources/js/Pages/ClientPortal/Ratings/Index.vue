<script setup>
import { Head, Link } from '@inertiajs/vue3'
import { ArrowRight } from '@lucide/vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import PortalLayout from '@/Shared/Layouts/PortalLayout.vue'
import Pagination from '@/Components/pagination.vue'
import { customerStages, displayScore, portalSubjects as subjectLabel } from '@/Support/satisfaction.mjs'
import { formatDate } from '@/Utils/presentation.mjs'

defineOptions({ layout: PortalLayout })
defineProps({ invitations: { type: Object, required: true }, responses: { type: Object, required: true } })
</script>

<template>
  <div class="pl-page min-w-0 space-y-5 max-sm:px-0! max-sm:pt-0!">
    <Head title="Avaliações" />
    <PageHeader title="Avaliações" lede="Partilhe a sua experiência, consulte as respostas e acompanhe o que ficou por resolver." />
    <section class="pl-panel min-w-0" aria-labelledby="pending-surveys">
      <header class="pl-panel-head"><h2 id="pending-surveys" class="font-semibold">Por avaliar</h2><span class="pl-k">{{ invitations.total }}</span></header>
      <div v-if="invitations.data.length" class="divide-y divide-[var(--pl-line)]">
        <article v-for="invitation in invitations.data" :key="invitation.invitation" class="flex flex-col gap-3 p-5 sm:flex-row sm:items-center sm:justify-between">
          <div class="min-w-0 wrap-anywhere">
            <h3 class="font-semibold">{{ invitation.laboratory }}</h3>
            <p class="mt-1 text-sm">{{ invitation.subject || subjectLabel(invitation) }}</p>
            <p class="pl-muted mt-2 text-sm">{{ invitation.questions === 1 ? '1 critério' : invitation.questions + ' critérios' }} · Até {{ formatDate(invitation.expires_at, true) }}</p>
          </div>
          <Link :href="route('portal.rating.create', { invitation: invitation.invitation })" class="ds-button ds-button-primary">Responder <ArrowRight aria-hidden="true" /></Link>
        </article>
      </div>
      <p v-else class="pl-muted p-5 text-sm">Sem convites pendentes. Os novos convites do laboratório vão aparecer aqui.</p>
      <Pagination v-if="invitations.last_page > 1" v-bind="invitations" class="p-5" />
    </section>
    <section class="pl-panel min-w-0" aria-labelledby="past-surveys">
      <header class="pl-panel-head"><h2 id="past-surveys" class="font-semibold">Avaliações enviadas</h2><span class="pl-k">{{ responses.total }}</span></header>
      <div v-if="responses.data.length" class="divide-y divide-[var(--pl-line)]">
        <Link v-for="row in responses.data" :key="row.id" :href="row.url" class="flex flex-wrap items-center justify-between gap-x-6 gap-y-3 p-5 hover:bg-[var(--pl-layer)]">
          <div class="min-w-0 wrap-anywhere">
            <p class="pl-k pl-muted mb-1">{{ row.reference }} · {{ formatDate(row.created_at) }}</p>
            <h3 class="font-semibold">{{ row.laboratory }}</h3>
            <p class="mt-1 text-sm">{{ row.subject }} · {{ displayScore(row.average) }} / 5</p>
          </div>
          <div class="flex items-center gap-4">
            <StatusChip :tone="customerStages[row.status][1]">{{ customerStages[row.status][0] }}</StatusChip>
            <ArrowRight class="pl-acc size-4" aria-hidden="true" />
          </div>
        </Link>
      </div>
      <p v-else class="pl-muted p-5 text-sm">Ainda não enviou avaliações.</p>
      <nav v-if="responses.last_page > 1" class="flex flex-wrap justify-between gap-4 border-t border-[var(--pl-line)] p-4 text-sm" aria-label="Histórico de avaliações">
        <Link v-if="responses.prev_page_url" class="ds-link" :href="responses.prev_page_url">Anteriores</Link>
        <span>{{ responses.current_page }} / {{ responses.last_page }}</span>
        <Link v-if="responses.next_page_url" class="ds-link" :href="responses.next_page_url">Seguintes</Link>
      </nav>
    </section>
  </div>
</template>
