<script setup>
import LinkedImprovements from '@/Components/LinkedImprovements.vue'
import { computed, ref } from 'vue'
import { Head, Link } from '@inertiajs/vue3'
import { ArrowUpRight, LockKeyhole, MessageSquareText, Plus } from '@lucide/vue'
import RatingAnswers from '@/Components/RatingAnswers.vue'
import ReviewDecisions from '@/Components/ReviewDecisions.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import NextStepBar from '@/Components/plano/NextStepBar.vue'
import Layout from '@/Shared/Layouts/Layout.vue'
import FollowUpForm from './FollowUpForm.vue'
import { formatDate } from '@/Utils/presentation.mjs'
import { aim } from '@/Support/objectives.mjs'
import { nextStep, operations, stages } from '@/Support/satisfaction.mjs'

defineOptions({ layout: Layout })
const props = defineProps({
  linkedImprovements: { type: Array, default: () => [] },
  rating: { type: Object, required: true }, team: { type: Array, required: true },
  operatorId: { type: Number, required: true }, today: { type: String, required: true }, nextWeek: { type: String, required: true },
  dependency: { type: Object, required: true }, complaint: { type: Object, default: null },
  reviewDecisions: { type: Array, required: true }, objectives: { type: Array, required: true },
  hasCandidates: Boolean, canWork: Boolean, canLink: Boolean,
})
const operation = ref(null)
const status = computed(() => props.rating.follow_up_status)
const stage = computed(() => stages[props.dependency.outdated ? 'recheck' : status.value])
const portal = computed(() => props.rating.channel === 'portal')
const owner = computed(() => props.operatorId === props.rating.owner_id)
const closed = computed(() => status.value === 'closed')
const overdue = computed(() => props.rating.due_on && props.rating.due_on < props.today)
const next = computed(() => nextStep(props.rating, props.dependency, props.operatorId, props.today))
const actions = computed(() => {
  if (!props.canWork) return []
  if (closed.value) return props.dependency.outdated ? [] : [['reopen', 'Reabrir seguimento']]
  return [
    ...(next.value.action !== 'assign' ? [['assign', 'Responsável e prazo']] : []),
    ...(!['open', 'logged'].includes(status.value) ? [['note', 'Nota interna']] : []),
    ...(owner.value && props.rating.can_reply && ['accepted', 'waiting'].includes(status.value) ? [['reply', 'Nova resposta']] : []),
  ]
})
</script>

<template>
  <div class="pl-page rating-detail space-y-5 wrap-anywhere" data-template="dossier">
    <Head :title="rating.reference" />
    <PageHeader :trail="[{ title: 'Satisfação dos clientes', url: route('ratings.index') }, { title: rating.reference }]"
      :title="rating.subject" :lede="[rating.reference, rating.recipient || (portal ? 'Portal do cliente' : 'Avaliação interna'), formatDate(rating.created_at, true)].join(' · ')">
      <template v-if="portal" #badges>
        <StatusChip :tone="stage[1]">{{ stage[0] }}</StatusChip>
        <StatusChip v-if="rating.low" tone="bad">Pontuação baixa</StatusChip>
        <StatusChip v-if="rating.reply_requested" tone="run">Pediu resposta</StatusChip>
      </template>
      <template #actions>
        <button v-for="[key, label] in actions" :key="key" type="button" class="ds-button ds-button-secondary" @click="operation = key">{{ label }}</button>
      </template>
    </PageHeader>
    <p v-if="overdue" class="pl-banner pl-banner-bad text-sm" role="status">Prazo de seguimento ultrapassado em {{ formatDate(rating.due_on) }}.</p>
    <div class="pl-dossier-grid grow items-start">
      <div class="grid min-w-0 content-start gap-5">
        <RatingAnswers :rating="rating" />
        <section v-if="portal" class="pl-panel min-w-0" aria-labelledby="history">
          <div class="pl-panel-head">
            <h2 id="history" class="font-semibold">Histórico do seguimento</h2>
            <span class="pl-k">{{ rating.events.length }}</span>
          </div>
          <ol v-if="rating.events.length" class="divide-y divide-[var(--pl-line)] px-4 sm:px-5">
            <li v-for="event in rating.events" :key="event.revision" class="grid gap-2 py-4 text-sm">
              <div class="flex flex-wrap items-baseline justify-between gap-2">
                <strong>{{ operations[event.operation] }}</strong><time class="pl-muted text-xs">{{ formatDate(event.at, true) }}</time>
              </div>
              <p class="pl-muted text-xs">{{ event.by }}{{ event.owner ? ' · Responsável ' + event.owner : '' }}{{ event.due_on ? ' · Até ' + formatDate(event.due_on) : '' }}</p>
              <div v-if="event.message" class="grid gap-1 border-l-2 border-[var(--pl-accent)] pl-3">
                <span class="pl-acc flex items-center gap-1 text-xs"><MessageSquareText aria-hidden="true" class="size-3.5" />{{ event.customer ? 'Cliente' : 'Publicado no portal' }}</span>
                <p class="whitespace-pre-wrap leading-6">{{ event.message }}</p>
              </div>
              <div v-if="event.note || event.contact_attempt" class="grid gap-1 bg-[var(--pl-layer)] p-3">
                <span class="pl-muted flex items-center gap-1 text-xs"><LockKeyhole class="size-3.5" aria-hidden="true" />Apenas para o laboratório</span>
                <p v-if="event.contact_attempt" class="whitespace-pre-wrap">Contacto sem resposta · {{ event.contact_attempt }}</p>
                <p class="whitespace-pre-wrap leading-6">{{ event.note }}</p>
              </div>
            </li>
          </ol>
          <p v-else class="pl-muted p-5 text-sm">Ainda não há intervenções registadas.</p>
        </section>
      </div>
      <aside v-if="portal" class="grid min-w-0 content-start gap-5">
        <section class="pl-panel min-w-0">
          <header class="pl-panel-head"><h2 class="font-semibold">Seguimento</h2></header>
          <dl class="grid gap-4 p-5 text-sm">
            <div><dt class="pl-k pl-muted">Responsável</dt><dd class="mt-1 font-semibold">{{ rating.owner || 'Por atribuir' }}</dd></div>
            <div v-if="rating.due_on || rating.closed_at"><dt class="pl-k pl-muted">{{ closed ? 'Encerrado em' : 'Prazo' }}</dt><dd class="mt-1" :class="{ 'text-[var(--pl-bad)]': overdue }">{{ formatDate(rating.closed_at || rating.due_on) }}</dd></div>
            <div v-if="rating.request_url"><dt class="pl-k pl-muted">Origem</dt><dd class="mt-1"><Link class="ds-link" :href="rating.request_url">Ver pedido avaliado <ArrowUpRight aria-hidden="true" class="inline size-4" /></Link></dd></div>
          </dl>
        </section>
        <section v-if="rating.linked || (canLink && !closed)" class="pl-panel min-w-0">
          <header class="pl-panel-head"><h2 class="font-semibold">Reclamação</h2></header>
          <div class="grid gap-3 p-5 text-sm">
            <template v-if="complaint">
              <Link class="ds-link" :href="complaint.url">{{ complaint.reference }} · {{ complaint.title }} <ArrowUpRight class="inline size-4" aria-hidden="true" /></Link>
              <p>{{ complaint.stage }}</p>
              <p v-if="!dependency.ready" class="pl-muted">Resolva a reclamação e confirme a eficácia das acções antes de encerrar este seguimento.</p>
            </template>
            <p v-else-if="rating.linked">Reclamação associada de acesso restrito.</p>
            <template v-else>
              <p class="pl-muted">O cliente pode apresentar uma reclamação nesta avaliação. Se já o fez por outro pedido, associe a reclamação existente.</p>
              <button v-if="hasCandidates" type="button" class="ds-link inline-flex items-center gap-1 justify-self-start" @click="operation = 'link'"><Plus class="size-4" aria-hidden="true" /> Associar reclamação</button>
              <span v-else class="text-xs">Sem reclamações disponíveis nesta conta.</span>
            </template>
          </div>
        </section>
        <section v-if="objectives.length" class="pl-panel min-w-0">
          <header class="pl-panel-head"><h2 class="font-semibold">Objectivos do período</h2></header>
          <Link v-for="item in objectives" :key="item.id" class="grid gap-2 border-t border-[var(--pl-line)] p-5 text-sm" :href="item.url">
            <span class="ds-link">{{ item.reference }} · {{ item.title }} <ArrowUpRight aria-hidden="true" class="inline size-4" /></span>
            <span>{{ aim(item) }}</span>
          </Link>
        </section>
        <LinkedImprovements :items="linkedImprovements" source-type="rating" :source-id="rating.id" />
        <ReviewDecisions :decisions="reviewDecisions" source-type="rating" :source-id="rating.id" />
      </aside>
    </div>
    <NextStepBar v-if="canWork" :label="closed && !dependency.outdated ? 'Concluído' : 'Próximo passo'">
      {{ next.hint }}
      <template #actions>
        <Link v-if="next.action === 'complaint' && complaint" :href="complaint.url" class="ds-button ds-button-primary">{{ next.label }}</Link>
        <button v-else-if="next.action && next.action !== 'complaint'" type="button" class="ds-button ds-button-primary" @click="operation = next.action">{{ next.label }}</button>
      </template>
    </NextStepBar>
    <FollowUpForm v-if="operation" :rating="rating" :operation="operation" :today="today" :next-week="nextWeek"
      :operator-id="operatorId" :team="team" :dependency="dependency" @closed="operation = null" />
  </div>
</template>

<style scoped>
@media (min-width: 1024px) {
  .rating-detail { display: flex; flex-direction: column; min-height: calc(100dvh - var(--topbar-height)); }
}
</style>
