<script setup>
import { computed, nextTick, ref, watch } from 'vue'
import { Link, router, useForm, usePage, usePoll } from '@inertiajs/vue3'
import { ArrowLeft, ArrowRight, CheckCheck, CircleCheck, Download, MessagesSquare, Printer, Send } from '@lucide/vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import ConfirmDialog from '@/Components/confirm-dialog.vue'
import { formatDate, requestStatuses } from '@/Utils/presentation.mjs'
import ComplaintFiles from './ComplaintFiles.vue'
import ComplaintProgress from './ComplaintProgress.vue'
import ComplaintReply from './ComplaintReply.vue'
import { complaintEvents, portalComplaintState } from '@/Support/complaints.mjs'
import SampleList from '@/Components/customer-requests/SampleList.vue'
import { intakeSummary, matchSampleReceipts, requestCompletion } from '@/Support/analysisRequest.mjs'
import { canPrintSampleLabels } from '@/Support/sampleLabels.mjs'
import { requestDetailLines } from '@/Support/requestDetails.mjs'

const props = defineProps({ portal: Boolean })
const page = usePage()
const ticket = computed(() => page.props.ticket)
const complaint = computed(() => ticket.value.complaint)
const sending = ref(false)
const register = useForm({})
const invitation = useForm({})
const messages = computed(() => page.props.messages)
const header = computed(() => ({ ...ticket.value.details, ...page.props.submission }))
const details = computed(() => requestDetailLines(header.value))
const rows = computed(() => page.props.submission?.rows ?? [])
const batch = ref(null)
const tracked = computed(() => matchSampleReceipts(rows.value, page.props.samples, ticket.value.intake))
const recent = computed(() => tracked.value ? page.props.samples.slice(-3) : page.props.samples)
const unread = computed(() => messages.value.filter(item => item.unread).map(item => item.id))
const open = computed(() => ['pending', 'in_progress'].includes(ticket.value.status))
const finish = computed(() => requestCompletion(ticket.value.intake))
const confirming = ref(null)
const reply = useForm({ body: '' })
const receipt = useForm({})
const completion = useForm({ end_delivery_after: null })
const composer = ref(null)
const routes = props.portal ? 'portal.requests' : 'customerrequests'
const counterpart = computed(() => props.portal ? ticket.value.laboratory : ticket.value.site)

usePoll(20000, {
  only: ['ticket', 'messages', 'older', 'newer', 'canRespond', 'samples', 'certificates', 'unread_requests'],
  onBefore: () => !page.props.newer && !sending.value && !reply.processing && !receipt.processing && !completion.processing && !invitation.processing && !document.hidden,
})

watch(() => ticket.value?.version, (version, previous) => {
  if (previous && version && version !== previous) router.reload({ only: ['submission'] })
})

function showDelivery() {
  batch.value.open = true
  const heading = batch.value.querySelector('summary')
  heading.focus({ preventScroll: true })
  heading.scrollIntoView({ block: 'center' })
}

function send() {
  if (!reply.body.trim() || reply.processing || !open.value) return
  reply.transform(data => ({ ...data, seen: unread.value })).post(route(routes + '.messages.store', ticket.value.id), {
    preserveScroll: true,
    onSuccess: async () => {
      reply.reset()
      await nextTick()
      composer.value?.scrollIntoView({ block: 'nearest' })
    },
  })
}

function markRead() {
  if (receipt.processing || !unread.value.length) return
  receipt.transform(() => ({ ids: unread.value })).post(route(routes + '.messages.read', ticket.value.id), { preserveScroll: true })
}

function complete() {
  if (completion.processing || !confirming.value) return
  completion.end_delivery_after = confirming.value.count
  completion.post(route('portal.request.markAsDone', ticket.value.id), {
    preserveScroll: true,
    onSuccess: () => { confirming.value = null },
  })
}
</script>

<template>
  <div class="space-y-5 wrap-anywhere">
    <Link :href="route(routes + '.index')" class="ds-link inline-flex min-h-11 items-center gap-2 text-sm"><ArrowLeft class="size-4" aria-hidden="true" />Todos os pedidos</Link>
    <PageHeader :title="ticket.title || 'Pedido de serviço'">
      <template #badges><StatusChip v-if="complaint" :tone="portalComplaintState(complaint).tone">{{ portalComplaintState(complaint).label }}</StatusChip><StatusChip v-else :tone="requestStatuses[ticket.status]?.tone">{{ requestStatuses[ticket.status]?.label || 'Por confirmar' }}</StatusChip></template>
      <template #lede><strong v-if="complaint" class="pl-num">{{ complaint.reference }} · </strong><span class="pl-num">{{ ticket.reference || 'REQ-' + ticket.id }}</span> · {{ counterpart }}</template>
      <template v-if="!page.props.impersonation && (ticket.feedback?.url || (portal && (complaint || canPrintSampleLabels(ticket))))" #actions>
        <Link v-if="ticket.feedback?.url" :href="ticket.feedback.url" class="ds-button"
          :class="portal && ticket.feedback.state === 'pending' ? 'ds-button-primary' : 'ds-button-secondary'">
          {{ ticket.feedback.state === 'pending' ? (portal ? 'Avaliar este pedido' : 'Convite pendente') : 'Consultar avaliação' }}
          {{ ticket.feedback.reference }} <ArrowRight aria-hidden="true" />
        </Link>
        <a v-if="portal && complaint" :href="route('portal.requests.complaint.receipt', ticket.id)" class="ds-button ds-button-secondary">
          <Download aria-hidden="true" />Comprovativo PDF
        </a>
        <Link v-else-if="portal && canPrintSampleLabels(ticket)" :href="route('portal.requests.labels', ticket.id)" class="ds-button ds-button-primary">
          <Printer aria-hidden="true" />Imprimir etiquetas
        </Link>
      </template>
    </PageHeader>

    <div v-if="ticket.can_register" class="pl-banner flex flex-wrap items-center justify-between gap-3 text-sm">
      <span>A reclamação ainda não tem um dossier da qualidade.</span>
      <button type="button" class="ds-button ds-button-primary" :disabled="register.processing" @click="register.post(route('complaints.from-request', ticket.id))">Criar dossier da reclamação</button>
    </div>
    <div v-if="complaint" class="flex flex-wrap items-start justify-between gap-4 border-l-2 border-[var(--pl-accent)] pl-4 text-sm">
      <div class="min-w-0 flex-1 basis-64">
        <p v-if="portal" class="font-medium">{{ portalComplaintState(complaint).hint }}</p>
        <p v-else>O tratamento e as respostas ao cliente ficam no dossier da qualidade.</p>
        <p v-if="complaint.response_due_on && complaint.status === 'in_review'" class="pl-muted mt-2">Resposta prevista até {{ formatDate(complaint.response_due_on) }}</p>
        <template v-if="complaint.response">
          <h2 class="mt-4 font-bold">Resposta do laboratório · {{ formatDate(complaint.resolved_at, true) }}</h2>
          <p class="mt-1 whitespace-pre-wrap leading-6">{{ complaint.response }}</p>
          <ComplaintFiles :files="complaint.response_files" />
        </template>
      </div>
      <a v-if="portal && page.props.canRespond && !page.props.newer" href="#complaint-reply" class="ds-button ds-button-secondary">{{ complaint.status === 'closed' ? 'Pedir nova análise' : 'Responder' }}<ArrowRight aria-hidden="true" /></a>
      <Link v-else-if="!portal && complaint.url" :href="complaint.url" class="ds-button ds-button-primary">Abrir reclamação<ArrowRight aria-hidden="true" /></Link>
    </div>
    <div v-if="open && ticket.intake?.awaiting_correction" class="flex flex-wrap items-center justify-between gap-3 border-l-2 border-[var(--pl-accent)] pl-4 text-sm">
      <strong>{{ portal ? 'O laboratório pediu uma correcção' : 'Aguarda correcção do cliente' }}</strong>
      <Link v-if="ticket.can_revise" class="ds-button ds-button-primary" :href="route('portal.requests.index', { revise: ticket.id })">Corrigir dados<ArrowRight aria-hidden="true" /></Link>
    </div>
    <div class="grid items-start gap-6 xl:grid-cols-[minmax(0,1fr)_16rem]">
      <section class="ds-panel min-w-0" aria-labelledby="thread-heading">
        <header class="flex flex-wrap items-center justify-between gap-2 border-b border-[var(--pl-line)] px-5 py-3">
          <h2 id="thread-heading" class="inline-flex min-h-10 items-center gap-2 font-bold"><MessagesSquare class="size-5" aria-hidden="true" />{{ portal ? 'Conversa com o laboratório' : 'Conversa com o cliente' }}</h2>
          <button v-if="unread.length && page.props.canRespond" type="button" class="ds-link inline-flex min-h-10 items-center gap-2 text-sm" :disabled="receipt.processing || reply.processing" @click="markRead">
            <CheckCheck class="size-4" aria-hidden="true" />Marcar como lidas ({{ unread.length }})
          </button>
        </header>
        <div class="space-y-5 p-4 text-sm sm:p-6">
          <div class="border-l-2 border-[var(--pl-accent)] pl-4">
            <p class="font-semibold">{{ ticket.version > 1 ? 'Pedido actualizado · Versão ' + ticket.version : 'Pedido inicial' }} <span class="pl-muted ml-1 text-xs font-normal">{{ formatDate(ticket.revised_at || ticket.submitted_at, true) }}</span></p>
            <p v-if="complaint" class="pl-muted mt-1">{{ [complaint.category, complaint.subject_reference].filter(Boolean).join(' · ') }}</p>
            <p class="mt-1 whitespace-pre-wrap leading-6">{{ ticket.description }}</p>
            <p v-if="complaint?.expected_outcome" class="mt-3 whitespace-pre-wrap leading-6"><strong>Solução pretendida</strong> · {{ complaint.expected_outcome }}</p>
            <ComplaintFiles :files="complaint?.files" />
            <ul v-if="details.length" class="pl-muted mt-3 space-y-1">
              <li v-for="line in details" :key="line">{{ line }}</li>
            </ul>
            <details v-if="rows.length" ref="batch" class="mt-2">
              <summary class="ds-link cursor-pointer py-3">{{ ticket.request_type === 'analysis_request' ? 'Consultar amostras do lote' : 'Consultar itens de colheita' }}</summary>
              <SampleList v-slot="{ sample, index }" :samples="tracked ?? rows" :closed="!open">
                <div class="py-2 leading-6">
                  <p>{{ index + 1 }}. {{ requestDetailLines(sample, header).join(' · ') }}</p>
                  <p v-if="sample.receipt" class="text-[var(--pl-ok)]">
                    Recebida · {{ sample.receipt.code }} · {{ formatDate(sample.receipt.received_at, true) }}
                  </p>
                  <p v-else-if="tracked" class="pl-muted">{{ open ? 'Por receber' : 'Não entregue' }}</p>
                </div>
              </SampleList>
            </details>
          </div>
          <Link v-if="page.props.older" class="ds-link inline-flex min-h-10 items-center gap-2" :href="page.props.older"><ArrowLeft class="size-4" aria-hidden="true" />Mensagens anteriores</Link>
          <p v-if="!messages.length" class="pl-muted">
            <template v-if="complaint">As próximas mensagens sobre a reclamação aparecerão aqui.</template>
            <template v-else-if="!open">Este pedido não tem mensagens.</template>
            <template v-else-if="!portal">Responda ao pedido ou peça os dados em falta ao cliente.</template>
            <template v-else-if="ticket.intake?.approved_at">Se tiver dúvidas sobre a entrega ou os resultados, escreva à equipa.</template>
            <template v-else>O laboratório recebeu o pedido. A resposta aparecerá aqui.</template>
          </p>
          <ol v-else aria-live="polite" class="space-y-4">
            <li v-for="message in messages" :key="message.id" class="max-w-[94%] p-4 sm:max-w-[85%]"
              :class="message.from_lab === portal ? 'border border-[var(--pl-line)]' : 'ml-auto bg-[var(--pl-layer)]'">
              <div class="flex flex-wrap items-baseline gap-x-3 gap-y-1">
                <strong>{{ complaintEvents[message.kind] || (message.from_lab ? 'Laboratório' : 'Cliente') }}</strong>
                <time :datetime="message.created_at" class="pl-muted text-xs">{{ formatDate(message.created_at, true) }}</time>
                <span v-if="message.unread" class="pl-acc text-xs font-bold">Por ler</span>
              </div>
              <p class="mt-1 whitespace-pre-wrap leading-6">{{ message.body }}</p>
              <ComplaintFiles :files="message.files" />
            </li>
          </ol>
          <Link v-if="page.props.newer" class="ds-link inline-flex min-h-10 items-center gap-2" :href="page.props.newer">Mensagens seguintes<ArrowRight class="size-4" aria-hidden="true" /></Link>
        </div>

        <ComplaintReply v-if="complaint && portal && page.props.canRespond && !page.props.newer" :key="ticket.id" :ticket="ticket" :unread="unread" @busy="sending = $event" />
        <form v-else-if="!complaint && open && page.props.canRespond && !page.props.newer" ref="composer" class="space-y-3 border-t border-[var(--pl-line)] p-4 sm:p-6" @submit.prevent="send">
          <label for="reply" class="ds-field-label">{{ portal ? 'Mensagem para o laboratório' : 'Resposta visível ao cliente' }}</label>
          <textarea id="reply" v-model="reply.body" class="ds-field min-h-28 resize-y" rows="3" maxlength="3000" required
            :disabled="reply.processing" :aria-invalid="Boolean(reply.errors.body)" aria-describedby="reply-info" placeholder="Escreva a sua mensagem…" />
          <p v-if="reply.hasErrors" role="alert" class="ds-field-error">{{ Object.values(reply.errors)[0] }}</p>
          <div class="flex flex-wrap items-center justify-between gap-3">
            <span id="reply-info" role="status" class="pl-muted text-xs">{{ reply.recentlySuccessful ? 'Mensagem enviada' : reply.body.length + ' / 3000' }}</span>
            <button type="submit" class="ds-button ds-button-primary" :disabled="!reply.body.trim() || reply.processing || receipt.processing">
              <Send aria-hidden="true" />{{ reply.processing ? 'A enviar…' : 'Enviar mensagem' }}
            </button>
          </div>
        </form>
        <p v-else-if="!open && !complaint" class="border-t border-[var(--pl-line)] p-5 text-sm">Pedido encerrado. Esta conversa está disponível para consulta.</p>
      </section>

      <aside class="min-w-0 space-y-5 text-sm">
        <ComplaintProgress v-if="complaint" :ticket="ticket" :portal="portal" />
        <section v-else>
          <h2 class="pl-d3 border-b border-[var(--pl-line)] pb-3">Acompanhamento</h2>
          <ol class="my-4 space-y-4">
            <li class="flex gap-2"><CircleCheck class="size-5 shrink-0 text-[var(--pl-ok)]" aria-hidden="true" /><div>Pedido recebido<p class="pl-muted text-xs">{{ formatDate(ticket.submitted_at, true) }}</p></div></li>
            <li v-if="ticket.intake?.approved_at" class="flex gap-2">
              <CircleCheck class="size-5 shrink-0 text-[var(--pl-ok)]" aria-hidden="true" />
              <div>Pedido aprovado<p class="pl-muted text-xs">{{ formatDate(ticket.intake.approved_at, true) }}</p></div>
            </li>
            <li v-if="ticket.approved_analysis" class="border-l-2 border-[var(--pl-line)] pl-4 text-sm wrap-anywhere">
              <strong>{{ ticket.approved_analysis.product_name }}</strong>
              <p class="pl-muted">{{ ticket.approved_analysis.matrix }}</p>
              <details>
                <summary class="ds-link cursor-pointer py-2">Análises aprovadas</summary>
                <div v-for="(profile, index) in ticket.approved_analysis.profiles" :key="index" class="mt-2">
                  <p class="font-semibold">{{ profile.name }}</p>
                  <p class="pl-muted">{{ profile.parameters.join(' · ') }}</p>
                </div>
              </details>
            </li>
            <li v-if="ticket.intake?.approved_at && (open || tracked) && (!ticket.intake.received || ticket.intake.total > 1)" class="font-medium">
              {{ !ticket.intake.received && ticket.intake.total > 1 ? 'Aguarda recepção das amostras' : intakeSummary(ticket.intake) }}
            </li>
            <li v-else-if="open && !ticket.intake?.approved_at" class="flex gap-2"><span class="mt-1 ml-1 size-3 shrink-0 rounded-full bg-[var(--pl-accent)]" />{{ ticket.status === 'pending' ? 'Aguarda análise do pedido' : 'Em tratamento pela equipa' }}</li>
            <li v-if="ticket.preferred_date && open" class="pl-muted">Data preferencial · {{ formatDate(ticket.preferred_date) }}</li>
            <li v-if="tracked">
              <button type="button" class="ds-link min-h-10" @click="showDelivery">Consultar entrega por amostra</button>
              <p v-if="page.props.samples.length > recent.length" class="pl-muted mt-2 text-xs">Últimas amostras recebidas</p>
            </li>
            <li v-for="sample in recent" :key="sample.code" class="flex gap-2">
              <CircleCheck class="size-5 shrink-0 text-[var(--pl-ok)]" aria-hidden="true" />
              <div class="min-w-0 wrap-anywhere">Amostra recebida · {{ sample.code }}
                <p v-if="sample.batch_index != null && page.props.submission.rows?.[sample.batch_index]" class="mt-1 text-xs">
                  {{ [page.props.submission.rows[sample.batch_index].sample_name, page.props.submission.rows[sample.batch_index].lot].filter(Boolean).join(' · ') }}
                </p>
                <p class="pl-muted text-xs">{{ formatDate(sample.received_at, true) }}</p></div>
            </li>
            <li v-if="!open">{{ requestStatuses[ticket.status]?.label }} <span v-if="ticket.resolved_at">· {{ formatDate(ticket.resolved_at, true) }}</span></li>
          </ol>
          <p v-if="!portal" class="pl-muted">{{ ticket.email }}<br />{{ ticket.contact }}</p>
          <a v-for="certificate in page.props.certificates" :key="certificate.id" class="portal-shortcut" :href="route('portal.qualitycertificates.getQualityCertificatePDF', { id: certificate.id })" target="_blank" rel="noopener">
            <Download class="size-4 shrink-0" aria-hidden="true" />Certificado {{ certificate.code }}
          </a>
        </section>
        <section v-if="ticket.feedback?.state === 'invite'" class="grid min-w-0 gap-3 border-t border-[var(--pl-line)] pt-4 text-sm">
          <h2 class="font-semibold">Avaliação do serviço</h2>
          <p class="pl-muted">Convide o cliente a avaliar este pedido no portal. Pode responder uma vez durante 30 dias.</p>
          <button type="button" class="ds-button ds-button-secondary" :disabled="invitation.processing" @click="invitation.post(route('ratings.requests.invite', ticket.id), { preserveScroll: true })">{{ invitation.processing ? 'A enviar…' : 'Convidar a avaliar' }}</button>
          <p v-if="invitation.hasErrors" role="alert" class="ds-field-error">{{ Object.values(invitation.errors)[0] }}</p>
        </section>
        <section v-if="page.props.relatedComplaints?.length" class="grid min-w-0 gap-3 border-t border-[var(--pl-line)] pt-4 text-sm">
          <h2 class="font-semibold">Reclamações sobre este pedido</h2>
          <Link v-for="item in page.props.relatedComplaints" :key="item.ticket_id" class="ds-link grid min-w-0 gap-1 wrap-anywhere" :href="route(routes + '.conversation', item.ticket_id)">
            <strong>{{ item.reference }} · {{ item.status === 'closed' ? 'Encerrada' : 'Acompanhar' }}</strong>
            <span>{{ item.title }}</span>
          </Link>
        </section>
        <Link v-if="ticket.can_review && open" class="ds-button ds-button-primary" :href="route('vap_samples.review', ticket.id)">
          {{ ticket.intake?.approved_at ? 'Consultar recepção' : 'Rever pedido de análises' }}<ArrowRight aria-hidden="true" />
        </Link>
        <template v-if="portal">
          <Link v-if="ticket.can_revise && !ticket.intake?.awaiting_correction" class="ds-button ds-button-secondary" :href="route('portal.requests.index', { revise: ticket.id })">Corrigir dados<ArrowRight aria-hidden="true" /></Link>
          <Link v-if="ticket.intake" class="ds-button ds-button-secondary" :href="route('portal.requests.index', { repeat: ticket.id })">Repetir análises<ArrowRight aria-hidden="true" /></Link>
          <button v-if="ticket.request_type !== 'complaint' && open && finish" class="ds-button ds-button-secondary" type="button" :disabled="reply.processing" @click="confirming = finish">{{ finish.action }}</button>
          <Link v-else-if="!open" :href="route('portal.services')" class="ds-button ds-button-primary">Novo pedido<ArrowRight aria-hidden="true" /></Link>
          <Link v-if="ticket.request_type !== 'complaint' && !page.props.impersonation" :href="route('portal.requests.index', { about: ticket.id })" class="portal-shortcut">Reclamar sobre este pedido<ArrowRight aria-hidden="true" class="ml-auto size-4" /></Link>
          <Link :href="route('portal.faqs')" class="portal-shortcut">Perguntas frequentes<ArrowRight aria-hidden="true" class="ml-auto size-4" /></Link>
        </template>
      </aside>
    </div>
    <ConfirmDialog v-if="confirming" :title="confirming.question" :description="confirming.description"
      :confirm="confirming.action" cancel="Voltar" :variant="confirming.count ? 'danger' : 'success'" :disabled="completion.processing" keep-open-on-confirm
      @confirmed="complete" @canceled="confirming = null; completion.clearErrors()">
      <p v-if="completion.hasErrors" class="ds-field-error" role="alert">{{ Object.values(completion.errors)[0] }}</p>
    </ConfirmDialog>
  </div>
</template>
