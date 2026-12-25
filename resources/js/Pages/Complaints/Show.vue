<script setup>
import LinkedImprovements from '@/Components/LinkedImprovements.vue'
import { computed, ref } from 'vue'
import { Head, Link, useForm } from '@inertiajs/vue3'
import { ArrowUpRight, CheckCheck, Download, LockKeyhole, Mail, MessageSquareText, Plus } from '@lucide/vue'
import ComplaintFiles from '@/Components/customer-requests/ComplaintFiles.vue'
import Journey from '@/Components/plano/Journey.vue'
import NextStepBar from '@/Components/plano/NextStepBar.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import ReviewDecisions from '@/Components/ReviewDecisions.vue'
import { usePermission } from '@/Composables/usePermissions'
import Layout from '@/Shared/Layouts/Layout.vue'
import { complaintCategories, complaintEvents, complaintJourney, complaintNext, complaintOutcomes, complaintSeverities, confidentiality } from '@/Support/complaints.mjs'
import { counted, formatDate } from '@/Utils/presentation.mjs'
import ComplaintHistory from './ComplaintHistory.vue'
import ComplaintLinks from './ComplaintLinks.vue'
import ComplaintTreatment from './ComplaintTreatment.vue'

defineOptions({ layout: Layout })

const props = defineProps({
  linkedImprovements: { type: Array, default: () => [] },
  feedback: { type: Object, default: null },
  complaint: { type: Object, required: true }, agent: { type: String, default: null },
  history: { type: Array, required: true }, events: { type: Array, required: true }, today: { type: String, required: true },
  revision: { type: String, required: true }, operatorId: { type: Number, required: true },
  canWork: Boolean, canOpenCase: Boolean, canInvestigate: Boolean, canReview: Boolean,
  team: { type: Array, default: () => [] }, thread: { type: Object, default: null },
  links: { type: Array, required: true }, dependencies: { type: Object, required: true },
  nonConformities: { type: Array, default: () => [] }, reviewDecisions: { type: Array, default: () => [] },
})
const { hasPermission } = usePermission()
const panel = ref(null)
const source = ref(null)
const expanded = ref(false)
const item = computed(() => props.complaint)
const disconnected = computed(() => item.value.from_portal && !props.thread)
const next = computed(() => complaintNext(item.value, props.dependencies, disconnected.value))
const returned = computed(() => {
  const last = props.events.find(row => ['return', 'propose', 'approve', 'reopen', 'dispute'].includes(row.operation))
  return last?.operation === 'return' ? last : null
})
const closed = computed(() => item.value.status === 'closed')
const resolved = computed(() => item.value.status === 'resolved')
const active = computed(() => item.value.status === 'in_review' && !item.value.in_approval)
const editable = computed(() => props.canWork && !closed.value && !item.value.in_approval)
const canClose = computed(() => props.canWork && resolved.value && !disconnected.value && props.dependencies.ready &&
  (!item.value.from_portal || item.value.feedback === 'accepted' || item.value.last_follow_up_at))
const primary = computed(() => {
  if (!props.canWork || !next.value.action) return null
  if (next.value.action === 'approve' && !props.canReview) return null
  if (next.value.action === 'draft' && !props.canInvestigate) return { action: 'assign', label: 'Reatribuir investigação' }
  return {
    action: next.value.action,
    label: ({ draft: item.value.investigation ? 'Continuar investigação' : 'Investigar', approve: 'Rever resposta', follow_up: 'Registar seguimento',
      reopen: 'Reabrir reclamação', links: 'Ver trabalho associado', resume: 'Retomar investigação' })[next.value.action] || next.value.title,
  }
})
const timeline = computed(() => complaintJourney(item.value, props.history, value => formatDate(value, true)))
const request = computed(() => props.events.find(row => row.operation === 'received'))
const service = computed(() => props.thread?.subject || (request.value?.origin_reference && { reference: request.value.origin_reference }))
const messages = computed(() => props.thread?.messages || [])
const visible = computed(() => expanded.value ? messages.value : messages.value.slice(-4))
const unread = computed(() => visible.value.filter(row => row.unread).map(row => row.id))
const receipt = useForm({})
const facts = computed(() => [
  ['Cliente', item.value.customer], ['Local', item.value.warehouse], ['Quem reclamou', item.value.reported_by_name],
  ['E-mail de contacto', item.value.reported_by_email], ['Telefone', props.thread?.contact],
  ['Recebida', formatDate(item.value.received_at, true)],
  ['Registada por', props.agent && 'Agente ' + props.agent],
  ['Acesso', confidentiality[item.value.confidentiality_level]], ['Tipo', complaintCategories[item.value.category]],
  ['Tipo indicado pelo cliente', item.value.from_portal && request.value?.submitted_category !== item.value.category && complaintCategories[request.value?.submitted_category]],
  ['Responsável', item.value.owner || 'Por atribuir'], ['Revisão', item.value.reviewer],
  ['Responder até', item.value.response_due_on && formatDate(item.value.response_due_on)],
  ['Seguimento', item.value.follow_up_on && formatDate(item.value.follow_up_on)],
].filter(([, value]) => value))
const email = computed(() => item.value.reported_by_email
  ? 'mailto:' + encodeURIComponent(item.value.reported_by_email) + '?subject=' + encodeURIComponent(item.value.reference + ' · ' + item.value.title) : null)
function work(key, record = null) {
  if (key === 'links') return document.getElementById('complaint-links')?.scrollIntoView({ block: 'center' })
  source.value = record
  panel.value = key
}
function read() {
  receipt.transform(() => ({ operation: 'read', revision: props.revision, seen: unread.value.slice(-100) }))
    .post(route('complaints.work', item.value.id), { preserveScroll: true })
}
</script>

<template>
  <div class="pl-page space-y-5 wrap-anywhere" data-template="dossier">
    <Head :title="complaint.reference" />
    <PageHeader :trail="[{ title: 'Reclamações', url: route('complaints.index') }, { title: complaint.reference }]" :title="complaint.title">
      <template #badges>
        <StatusChip :tone="dependencies.outdated || complaint.overdue ? 'bad' : closed ? 'done' : resolved ? 'ok' : 'run'">{{ dependencies.outdated ? 'Rever encerramento' : complaint.stage }}</StatusChip>
        <StatusChip :tone="complaintSeverities[complaint.severity]?.tone">{{ complaintSeverities[complaint.severity]?.label }}</StatusChip>
      </template>
      <template #lede>
        {{ complaint.reference }} · {{ complaint.from_portal ? 'Portal do cliente' : 'Registo interno' }} · {{ complaint.customer || complaint.reported_by_name }}
        <template v-if="complaint.reopen_count"> · {{ counted(complaint.reopen_count, 'reabertura') }}</template>
      </template>
      <template #actions>
        <a v-if="email && !complaint.from_portal" :href="email" class="ds-button ds-button-secondary"><Mail aria-hidden="true" /> Escrever ao cliente</a>
        <a :href="route('complaints.pdf', complaint.id)" class="ds-button ds-button-secondary"><Download aria-hidden="true" />Dossier PDF</a>
      </template>
    </PageHeader>

    <Journey :steps="timeline" label="Percurso da reclamação" />
    <p v-if="disconnected" class="pl-banner pl-banner-bad text-sm" role="status">
      O portal de origem está indisponível. Confirme se o local ainda pertence ao cliente e se a conta está verificada. As notas e evidências internas mantêm-se acessíveis.
    </p>
    <p v-if="complaint.overdue" class="pl-banner pl-banner-bad text-sm" role="status">
      {{ complaint.is_late ? 'Recepção por confirmar há mais de dois dias.' : (resolved ? 'Seguimento em atraso desde ' : 'Prazo de resposta ultrapassado em ') + formatDate(complaint.deadline) + '.' }}
    </p>
    <div class="pl-dossier-grid">
      <div class="min-w-0 space-y-5">
        <section class="pl-panel min-w-0" aria-labelledby="complaint-text">
          <div class="pl-panel-head">
            <h2 id="complaint-text" class="font-semibold">O que o cliente comunicou</h2>
            <Link v-if="thread?.url" :href="thread.url" class="ds-link text-xs">{{ thread.reference }} <ArrowUpRight class="inline size-3.5" aria-hidden="true" /></Link>
            <span v-else-if="request?.ticket_reference" class="pl-muted text-xs">{{ request.ticket_reference }}</span>
          </div>
          <div class="grid min-w-0 gap-4 p-4 text-sm sm:p-5">
            <Link v-if="feedback" :href="feedback.url" class="ds-link inline-flex items-center gap-2">Avaliação de origem · {{ feedback.reference }} <ArrowUpRight class="size-4" aria-hidden="true" /></Link>
            <p v-if="(complaint.subject_reference && complaint.subject_reference !== feedback?.reference) || service" class="pl-acc flex flex-wrap items-center gap-2 font-semibold">
              <Link v-if="service?.id && hasPermission('view_customer_requests')" :href="route('customerrequests.conversation', service.id)" class="ds-link">{{ service.reference }}</Link>
              <span v-else-if="service">{{ service.reference }}</span>
              {{ complaint.subject_reference !== feedback?.reference ? complaint.subject_reference : '' }}
            </p>
            <p class="max-w-prose whitespace-pre-wrap text-base leading-7">{{ complaint.description }}</p>
            <p v-if="complaint.expected_outcome" class="whitespace-pre-line leading-6"><strong>Solução pretendida</strong> · {{ complaint.expected_outcome }}</p>
            <ComplaintFiles :files="request?.files" />
          </div>
        </section>

        <section v-if="thread || (!complaint.from_portal && active && canWork)" class="pl-panel min-w-0" aria-labelledby="complaint-thread">
          <header class="pl-panel-head">
            <h2 id="complaint-thread" class="inline-flex items-center gap-2 font-semibold"><MessageSquareText class="size-4" aria-hidden="true" />{{ thread ? 'Conversa no portal' : 'Contacto com o cliente' }}</h2>
            <button v-if="canWork && unread.length" type="button" class="ds-link inline-flex items-center gap-1 text-xs" :disabled="receipt.processing" @click="read"><CheckCheck aria-hidden="true" class="size-4" />Marcar como lidas ({{ unread.length }})</button>
          </header>
          <div class="grid min-w-0 gap-4 p-4 text-sm sm:p-5">
            <p v-if="receipt.hasErrors" role="alert" class="ds-field-error">{{ Object.values(receipt.errors)[0] }}</p>
            <button v-if="messages.length > 4" type="button" class="ds-link justify-self-start text-xs" :aria-expanded="expanded" @click="expanded = !expanded">{{ expanded ? 'Só as últimas quatro mensagens' : 'Ver todas as mensagens (' + messages.length + ')' }}</button>
            <ol v-if="messages.length" class="grid min-w-0 gap-4">
              <li v-for="row in visible" :key="row.id" class="min-w-0 border-l-2 pl-4" :class="row.from_lab ? 'border-[var(--pl-line)]' : 'border-[var(--pl-accent)]'">
                <div class="flex flex-wrap items-baseline gap-2">
                  <strong>{{ complaintEvents[row.kind] || (row.from_lab ? 'Laboratório' : 'Cliente') }}</strong>
                  <span class="pl-muted text-xs">{{ formatDate(row.created_at, true) }}</span>
                  <span v-if="row.unread" class="pl-acc text-xs font-semibold">Por ler</span>
                </div>
                <p class="mt-1 whitespace-pre-line leading-6">{{ row.body }}</p>
                <ComplaintFiles :files="row.files" />
              </li>
            </ol>
            <p v-else class="pl-muted">{{ thread ? 'A confirmação da recepção aparece aqui e na conta do cliente.' : 'Registe aqui as comunicações feitas por telefone, e-mail ou presencialmente.' }}</p>
            <div v-if="canWork && active" class="flex flex-wrap gap-2">
              <button type="button" class="ds-button ds-button-secondary" @click="work('message')">{{ thread ? 'Enviar mensagem' : 'Registar contacto' }}</button>
              <button v-if="!complaint.awaiting_customer" type="button" class="ds-button ds-button-ghost" @click="work('ask')">Pedir informação</button>
            </div>
          </div>
        </section>

        <section v-if="complaint.status !== 'open' || complaint.root_cause" class="pl-panel min-w-0" aria-labelledby="complaint-investigation">
          <div class="pl-panel-head">
            <h2 id="complaint-investigation" class="inline-flex items-center gap-2 font-semibold"><LockKeyhole class="size-4" aria-hidden="true" /> Investigação interna</h2>
            <button v-if="canWork && active && canInvestigate && complaint.response_due_on && !complaint.awaiting_customer" type="button" class="ds-link text-sm" @click="work('draft')">{{ complaint.investigation ? 'Editar rascunho' : 'Registar investigação' }}</button>
          </div>
          <div class="grid min-w-0 gap-4 p-4 text-sm sm:p-5">
            <div v-if="returned" class="border-l-2 border-[var(--pl-accent)] pl-4">
              <h3 class="font-semibold">Resposta devolvida por {{ returned.by }} · {{ formatDate(returned.at, true) }}</h3>
              <p class="mt-1 whitespace-pre-line leading-6">{{ returned.reason }}</p>
              <ComplaintFiles :files="returned.files" />
            </div>
            <p v-if="!complaint.investigation && !complaint.root_cause" class="pl-muted">Documente as verificações, a causa e o que foi feito. Os registos internos ficam disponíveis apenas para a equipa.</p>
            <div v-if="complaint.investigation"><h3 class="pl-k">Factos e verificações</h3><p class="mt-1 whitespace-pre-line leading-6">{{ complaint.investigation }}</p></div>
            <p v-if="complaint.outcome" class="font-semibold">{{ complaintOutcomes[complaint.outcome] }}</p>
            <div v-if="complaint.root_cause"><h3 class="pl-k">Causa ou fundamento</h3><p class="mt-1 whitespace-pre-line leading-6">{{ complaint.root_cause }}</p></div>
            <div v-if="complaint.corrective_action"><h3 class="pl-k">Medidas e justificação</h3><p class="mt-1 whitespace-pre-line leading-6">{{ complaint.corrective_action }}</p></div>
            <div v-if="complaint.response" class="min-w-0 border-t border-[var(--pl-line)] pt-4">
              <h3 class="font-semibold">{{ resolved || closed ? 'Resposta comunicada' : 'Proposta de resposta · Não publicada' }}</h3>
              <p class="mt-2 whitespace-pre-wrap leading-6">{{ complaint.response }}</p>
              <p v-if="complaint.proposed_at" class="pl-muted mt-2 text-xs">Proposta por {{ complaint.proposer }} · {{ formatDate(complaint.proposed_at, true) }}</p>
              <p v-if="complaint.reviewer" class="pl-muted mt-1 text-xs">{{ complaint.resolved_at ? 'Revista por' : 'Aguarda revisão de' }} {{ complaint.reviewer }}</p>
            </div>
            <p v-if="complaint.follow_up_notes" class="whitespace-pre-line leading-6"><strong>Seguimento</strong> · {{ complaint.follow_up_notes }}</p>
          </div>
        </section>

        <ComplaintHistory :events="events" :history="history" />
      </div>
      <aside class="min-w-0 space-y-5">
        <section class="pl-panel min-w-0" aria-labelledby="complaint-facts">
          <div class="pl-panel-head">
            <h2 id="complaint-facts" class="font-semibold">Responsável e prazos</h2>
            <button v-if="canWork && active && (!disconnected || complaint.response_due_on)" type="button" class="ds-link text-sm" @click="work('assign')">Alterar</button>
          </div>
          <dl class="pl-facts"><div v-for="[label, value] in facts" :key="label" class="pl-fact"><dt>{{ label }}</dt><dd class="wrap-anywhere">{{ value }}</dd></div></dl>
        </section>
        <ComplaintLinks :complaint="complaint" :editable="editable" :can-open="canOpenCase" :links="links" :dependencies="dependencies" :suggestions="nonConformities" @work="work" />
        <LinkedImprovements :items="linkedImprovements" source-type="complaint" :source-id="complaint.id" />
        <ReviewDecisions :decisions="reviewDecisions" source-type="complaint" :source-id="complaint.id" />
      </aside>
    </div>

    <NextStepBar v-if="canWork" :label="next.title">
      {{ next.detail }}
      <template #actions>
        <button v-if="editable && !resolved" type="button" class="ds-button ds-button-ghost" @click="work('note')"><Plus aria-hidden="true" />Nota interna</button>
        <button v-if="complaint.in_approval" type="button" class="ds-button ds-button-secondary" @click="work('return')">{{ canReview ? 'Devolver' : 'Retirar proposta' }}</button>
        <button v-if="resolved && !disconnected" type="button" class="ds-button ds-button-ghost" @click="work('reopen')">Reabrir</button>
        <button v-if="canClose && next.action !== 'close'" type="button" class="ds-button ds-button-secondary" @click="work('close')">Encerrar</button>
        <button v-if="primary" type="button" class="ds-button ds-button-primary" @click="work(primary.action)">{{ primary.label }}</button>
      </template>
    </NextStepBar>
    <ComplaintTreatment v-if="panel" :key="panel" :complaint="complaint" :operation="panel" :today="today" :operator-id="operatorId" :team="team" :disconnected="disconnected" :seen="unread" :revision="revision"
      :links="links" :dependencies="dependencies" :source="source" @closed="panel = null" />
  </div>
</template>
