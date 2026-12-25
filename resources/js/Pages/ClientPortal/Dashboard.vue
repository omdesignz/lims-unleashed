<script setup>
import { portalComplaintState } from '@/Support/complaints.mjs'
import { computed, ref } from 'vue'
import { Link } from '@inertiajs/vue3'
import {
  ArrowRight, ArrowUpRight, Banknote, ChartColumn, ChevronDown, ClipboardList, Compass,
  FileCheck2, FileText, FlaskConical, MailOpen, MessageSquareText, Plus, Printer, Receipt, ShieldAlert, Truck,
} from '@lucide/vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import PreparedAnalysisRequests from '@/Components/portal/PreparedAnalysisRequests.vue'
import LaboratoryContacts from '@/Components/portal/LaboratoryContacts.vue'
import PlanoChart from '@/Components/plano/PlanoChart.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import PortalLayout from '@/Shared/Layouts/PortalLayout.vue'
import { canPrintSampleLabels } from '@/Support/sampleLabels.mjs'
import { formatCurrency, formatDate, requestStatuses } from '@/Utils/presentation.mjs'

defineOptions({ layout: PortalLayout })
const props = defineProps({
  auth: Object,
  stats: Object,
  charts: Object,
  services: Array,
  recentRequests: Object,
  laboratories: Array,
  invitation_count: Number,
  prepared_requests: Array,
  unread_requests: Number,
  complaints_to_answer: Number,
  feedback: Object,
})

const site = computed(() => props.auth.user)
const requests = computed(() => props.recentRequests.data)
const shortcuts = [
  { type: 'analysis_request', label: 'Solicitar análise', icon: FlaskConical },
  { type: 'collection_request', label: 'Pedir colheita', icon: Truck },
  { type: 'general_support', label: 'Pedir informação', icon: MessageSquareText },
  { type: 'complaint', label: 'Apresentar reclamação', icon: ShieldAlert },
]
const metricCards = computed(() => [
  { label: 'Pedidos abertos', value: props.stats.open_requests, icon: ClipboardList, href: route('portal.requests.index', { status_filter: 'open' }) },
  { label: 'Colheitas', value: props.stats.collections, icon: Truck, href: route('portal.collections') },
  { label: 'Certificados', value: props.stats.qualitycertificates, icon: FileCheck2, href: route('portal.qualitycertificates') },
  { label: 'Saldo vencido', value: formatCurrency(props.stats.overdue), icon: Banknote, href: route('portal.invoices'), overdue: props.stats.overdue !== 'AOA 0.00' },
])
const documents = computed(() => [
  { label: 'Facturas', value: props.stats.invoices, href: route('portal.invoices'), icon: Banknote },
  { label: 'Recibos', value: props.stats.receipts, href: route('portal.receipts'), icon: Receipt },
  { label: 'Notas de crédito', value: props.stats.creditnotes, href: route('portal.creditnotes'), icon: FileText },
  { label: 'Guias contratuais', value: props.stats.contractguides, href: route('portal.contractguides'), icon: ClipboardList },
])

const steps = [
  {
    name: 'Pedir', title: 'Prepare o primeiro pedido',
    text: 'Se o laboratório preparou as análises, escolha «Completar pedido» e indique as amostras. Para começar de novo, escolha o serviço e o laboratório. Se não o encontrar, peça um convite para este local.',
    action: 'Escolher serviço', route: 'portal.services',
  },
  {
    name: 'Acompanhar', title: 'Guarde a referência',
    text: 'Abra a conversa em Pedidos para falar com o laboratório. Pode corrigir os dados das amostras até à aprovação. Com o pedido aprovado, imprima as etiquetas QR e acompanhe cada entrega.',
    action: 'Consultar pedidos', route: 'portal.requests.index',
  },
  {
    name: 'Consultar', title: 'Obtenha os documentos',
    text: 'Procure o certificado pelo código da amostra. Quando o laboratório o disponibilizar, confira o local, a referência e a data antes de descarregar o PDF.',
    action: 'Ver certificados', route: 'portal.qualitycertificates',
  },
]
const step = ref(0)
const selected = computed(() => steps[step.value])
const activityOpen = ref(false)
</script>

<template>
  <div class="portal-overview space-y-6">
    <PageHeader title="Área do cliente">
      <template #lede>
        <Link :href="route('portal.profile')" class="inline-flex items-center gap-2 text-sm font-medium hover:underline">
          <span class="[overflow-wrap:anywhere]">{{ site.name || site.customer }}</span>
          <ArrowUpRight class="size-4 shrink-0" aria-hidden="true" />
        </Link>
      </template>
      <template #actions>
        <div class="md:hidden">
          <Link :href="route('portal.requests.index', { new: 1 })" class="ds-button ds-button-primary"><Plus aria-hidden="true" />Novo pedido</Link>
        </div>
        <Link :href="route('portal.services')" class="ds-button ds-button-secondary">Todos os serviços<ArrowRight aria-hidden="true" /></Link>
      </template>
    </PageHeader>

    <section class="portal-launch" aria-labelledby="launch-heading">
      <h2 id="launch-heading" class="pl-d2">Como podemos ajudar?</h2>
      <div class="mt-4 flex flex-wrap gap-2">
        <Link v-for="item in shortcuts" :key="item.type" :href="route('portal.requests.index', { service: item.type, new: 1 })"
          class="ds-button ds-button-secondary"><component :is="item.icon" aria-hidden="true" />{{ item.label }}</Link>
      </div>
    </section>

    <Link v-if="feedback?.receipt" :href="feedback.receipt.url" class="pl-banner flex flex-wrap items-center justify-between gap-3 text-sm">
      <strong role="status">Obrigado. Recebemos a sua avaliação {{ feedback.receipt.reference }}.</strong>
      <span class="ds-link">Ver avaliação e seguimento <ArrowRight class="inline size-4" aria-hidden="true" /></span>
    </Link>
    <PreparedAnalysisRequests :requests="prepared_requests" />
    <div v-if="unread_requests || invitation_count || complaints_to_answer || feedback?.pending || feedback?.waiting" class="divide-y divide-[var(--pl-line)] border border-[var(--pl-line)] px-4">
      <Link v-if="feedback?.waiting || feedback?.pending" :href="route('portal.ratings.index')" class="pl-acc flex min-h-14 items-center gap-3 py-3 text-sm font-bold">
        <MessageSquareText class="size-5 shrink-0" aria-hidden="true" />
        <span>{{ [feedback.waiting ? 'Respostas do laboratório para confirmar (' + feedback.waiting + ')' : '', feedback.pending ? 'Serviços por avaliar (' + feedback.pending + ')' : ''].filter(Boolean).join(' · ') }}</span>
        <ArrowRight class="ml-auto size-4 shrink-0" aria-hidden="true" />
      </Link>
      <Link v-if="complaints_to_answer" :href="route('portal.requests.index', { status_filter: 'reply' })" class="pl-acc flex min-h-14 items-center gap-3 py-3 text-sm font-bold">
        <MessageSquareText class="size-5 shrink-0" aria-hidden="true" />
        {{ complaints_to_answer === 1 ? '1 reclamação aguarda a sua resposta' : complaints_to_answer + ' reclamações aguardam a sua resposta' }}
        <ArrowRight class="ml-auto size-4 shrink-0" aria-hidden="true" />
      </Link>
      <Link v-if="unread_requests" :href="route('portal.requests.index', { status_filter: 'unread' })" class="pl-acc flex min-h-14 items-center gap-3 py-3 text-sm font-bold">
        <MailOpen class="size-5 shrink-0" aria-hidden="true" />{{ unread_requests === 1 ? '1 pedido com mensagens por ler' : unread_requests + ' pedidos com mensagens por ler' }}
        <ArrowRight class="ml-auto size-4 shrink-0" aria-hidden="true" />
      </Link>
      <Link v-if="invitation_count" :href="route('portal.requests.index', { new: 1 })" class="pl-acc flex min-h-14 items-center gap-3 py-3 text-sm font-bold">
        <Plus class="size-5 shrink-0" aria-hidden="true" />Convites disponíveis ({{ invitation_count }}) · Criar pedido
        <ArrowRight class="ml-auto size-4 shrink-0" aria-hidden="true" />
      </Link>
    </div>

    <nav class="pl-cells" aria-label="Resumo da actividade">
      <Link v-for="item in metricCards" :key="item.label" class="pl-cell" :class="{ 'pl-cell-bad': item.overdue }" :href="item.href">
        <span class="pl-cell-label"><component :is="item.icon" aria-hidden="true" />{{ item.label }}</span>
        <strong class="pl-cell-value [overflow-wrap:anywhere]">{{ item.value }}</strong>
      </Link>
    </nav>

    <div class="grid items-start gap-6 xl:grid-cols-[minmax(0,1fr)_17rem]">
      <div class="min-w-0 space-y-6">
        <details class="portal-guide group" :open="!requests.length">
          <summary class="flex min-h-12 cursor-pointer list-none items-center gap-3 px-4 py-3 text-sm font-bold">
            <Compass class="size-5" aria-hidden="true" />Primeiros passos no portal
            <ChevronDown class="ml-auto size-4 group-open:rotate-180" aria-hidden="true" />
          </summary>
          <div class="border-t border-[var(--pl-line)] px-4 pb-4 sm:px-6 sm:pb-5">
            <div role="group" aria-label="Etapas do primeiro pedido" class="portal-guide-steps">
              <button v-for="(item, number) in steps" :key="item.name" type="button" :aria-pressed="step === number" @click="step = number">
                <span>{{ number + 1 }}</span>{{ item.name }}
              </button>
            </div>
            <div aria-live="polite">
              <h2 class="pl-d3">{{ selected.title }}</h2>
              <p class="mt-2 text-sm leading-6 text-[var(--pl-muted)]">{{ selected.text }}</p>
            </div>
            <Link :href="route(selected.route)" class="pl-acc mt-2 inline-flex min-h-12 items-center gap-2">
              {{ selected.action }}<ArrowRight class="size-4" aria-hidden="true" />
            </Link>
          </div>
        </details>

        <section aria-labelledby="portal-recent">
          <header class="flex flex-wrap items-center justify-between gap-2 border-b border-[var(--pl-line)] pb-2">
            <h2 id="portal-recent" class="pl-d3">Pedidos recentes</h2>
            <Link v-if="requests.length" :href="route('portal.requests.index')" class="pl-acc inline-flex min-h-12 items-center gap-2">Ver todos<ArrowRight class="size-4" aria-hidden="true" /></Link>
          </header>
          <p v-if="!requests.length" class="py-4 text-sm text-[var(--pl-muted)]">Ainda não há pedidos para este local. Depois do envio, verá aqui a referência e o estado de cada pedido.</p>
          <article v-for="request in requests" :key="request.id" class="flex flex-wrap items-center gap-3 border-b border-[var(--pl-line)] py-4">
            <Link :href="request.can_contact && request.lab_name ? route('portal.requests.conversation', request.id) : route('portal.requests.index', { search: request.reference || request.title })"
              class="flex min-w-0 flex-auto flex-wrap items-center justify-between gap-3 text-sm hover:bg-[var(--pl-layer)]">
              <span class="min-w-0 [overflow-wrap:anywhere]">
                <span class="mb-1 block text-xs text-[var(--pl-muted)]"><span class="pl-num">{{ request.reference || 'REQ-' + request.id }}</span> · {{ formatDate(request.last_message_at || request.submitted_at || request.created_at) }}</span>
                <strong>{{ request.title || 'Pedido sem título' }}</strong>
                <span v-if="request.lab_name" class="mt-1 block text-[var(--pl-muted)]">{{ request.lab_name }}</span>
                <span v-if="request.complaint" class="pl-acc mt-2 block font-semibold">{{ request.complaint.reference }} · {{ portalComplaintState(request.complaint).label }}</span>
                <span v-if="request.intake?.awaiting_correction" class="pl-acc mt-2 block font-semibold">Correcção solicitada</span>
                <span v-else-if="request.unread_messages" class="pl-acc mt-2 flex items-center gap-2 font-semibold"><MessageSquareText class="size-4" aria-hidden="true" />Mensagens por ler ({{ request.unread_messages }})</span>
              </span>
              <StatusChip v-if="request.complaint" :tone="portalComplaintState(request.complaint).tone">Reclamação</StatusChip>
              <StatusChip v-else :tone="requestStatuses[request.status]?.tone">{{ requestStatuses[request.status]?.label ?? 'Por confirmar' }}</StatusChip>
            </Link>
            <Link v-if="!$page.props.impersonation && canPrintSampleLabels(request)" :href="route('portal.requests.labels', request.id)" class="ds-button ds-button-secondary">
              <Printer aria-hidden="true" />Imprimir etiquetas
            </Link>
          </article>
        </section>

        <details v-if="requests.length" @toggle="activityOpen = $event.target.open">
          <summary class="flex min-h-12 cursor-pointer items-center gap-2 border-y border-[var(--pl-line)] text-sm font-semibold">
            <ChartColumn class="size-4" aria-hidden="true" />Actividade dos últimos sete meses
            <ChevronDown class="ml-auto size-4" :class="{ 'rotate-180': activityOpen }" aria-hidden="true" />
          </summary>
          <PlanoChart v-if="activityOpen" class="mt-4" kind="column" label="Pedidos por mês e serviço"
            :categories="charts.request_trend.categories" :series="charts.request_trend.series" :height="240" stacked />
        </details>
      </div>

      <aside class="space-y-6">
        <LaboratoryContacts :laboratories="laboratories" />
        <nav aria-label="Documentos da conta">
          <h2 class="pl-d3 border-b border-[var(--pl-line)] pb-3">Documentos da conta</h2>
          <Link v-for="item in documents" :key="item.label" :href="item.href" class="portal-shortcut">
            <component :is="item.icon" class="size-4" aria-hidden="true" />{{ item.label }}
            <span class="pl-num ml-auto">{{ item.value }}</span>
          </Link>
        </nav>
        <Link v-if="feedback" :href="route('portal.ratings.index')" class="portal-shortcut"><MessageSquareText class="size-4" aria-hidden="true" />Avaliações e respostas</Link>
        <nav aria-label="Serviços disponíveis">
          <h2 class="pl-d3 border-b border-[var(--pl-line)] pb-3">Serviços</h2>
          <Link v-for="service in services" :key="service.type" :href="route('portal.requests.index', { service: service.type, new: 1 })" class="portal-shortcut">
            {{ service.title }}<ArrowUpRight class="ml-auto size-4" aria-hidden="true" />
          </Link>
        </nav>
      </aside>
    </div>
  </div>
</template>
