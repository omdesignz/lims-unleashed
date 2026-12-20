<template>
  <div class="pl-page" data-template="dossier">
    <PageHeader
      :crumbs="[{ title: 'Propostas', url: route('vap-proposals.index') }, { title: proposal.proposal_number }]"
      :title="proposal.proposal_number"
      :lede="[proposal.customer?.name, proposal.warehouse?.address || proposal.warehouse?.name, formatCurrency(proposal.total)].filter(Boolean).join(' · ')"
    >
      <template #badges>
        <StatusChip :tone="state.tone">{{ state.label }}</StatusChip>
        <StatusChip v-if="!proposal.is_original" tone="wait">{{ $t('gestlab.general.labels.vap_proposals.show.revision') }}</StatusChip>
      </template>
      <template #actions>
        <a v-if="proposal.has_document" :href="route('vap-proposals.download.pdf', proposal.id)" class="ds-button ds-button-secondary">
          <ArrowDownTrayIcon class="h-4 w-4" />
          {{ $t('gestlab.general.labels.vap_proposals.show.download_pdf') }}
        </a>
        <a v-else :href="route('vap-proposals.download.pdf', proposal.id)" target="_blank" rel="noopener" class="ds-button ds-button-secondary">
          {{ $t('gestlab.general.labels.vap_proposals.show.actions.generate_pdf') }}<span class="sr-only"> (abre noutra janela)</span>
        </a>
        <Link v-if="canDuplicate" :href="route('vap-proposals.create', { from: proposal.id })" class="ds-button ds-button-secondary"><Copy class="h-4 w-4" aria-hidden="true" /> Duplicar</Link>
        <Link v-if="canRevise" :href="route('vap-proposals.edit', proposal.id)" class="ds-button ds-button-quiet">
          {{ $t('gestlab.general.labels.vap_proposals.show.revise') }}
        </Link>
      </template>
    </PageHeader>

    <Journey v-if="journey.length" class="mb-10" :steps="journey" label="Percurso da proposta" />

    <div class="pl-dossier-grid">
      <div class="grid min-w-0 gap-6">
        <section v-if="laboratoryDossier" class="pl-panel" aria-labelledby="execution-title">
          <div class="pl-panel-head">
            <h2 id="execution-title" class="pl-k">Execução laboratorial</h2>
            <StatusChip tone="run">{{ laboratoryDossier.stage.label }}</StatusChip>
          </div>
          <p class="border-b border-[var(--pl-line)] p-4 text-sm text-[var(--pl-muted)]">{{ laboratoryDossier.stage.description }}</p>
          <DataTable v-if="laboratoryDossier.samples.length">
            <thead><tr><th scope="col">Amostra</th><th scope="col">Código laboratorial</th><th scope="col">Produto</th><th scope="col"><span class="sr-only">Abrir</span></th></tr></thead>
            <tbody>
              <tr v-for="sample in laboratoryDossier.samples" :key="sample.id">
                <td><span class="pl-num font-medium">{{ sample.code || 'Por gerar' }}</span><span class="block text-xs text-[var(--pl-muted)]">{{ sample.name }}</span></td>
                <td class="pl-num">{{ sample.lab_code || 'Pendente' }}</td>
                <td>{{ sample.product || 'Âmbito por definir' }}</td>
                <td class="text-right"><Link :href="sample.show_url" class="pl-k pl-acc">Abrir →</Link></td>
              </tr>
            </tbody>
          </DataTable>
          <p v-else class="p-4 text-sm text-[var(--pl-muted)]">Ainda não há amostras recebidas para esta proposta.</p>
          <dl class="pl-facts pl-facts-2 border-t border-[var(--pl-line)]">
            <div class="pl-fact"><dt>Amostras recebidas</dt><dd class="pl-num">{{ laboratoryDossier.counts.accessioned_samples }} / {{ laboratoryDossier.counts.samples }}</dd></div>
            <div class="pl-fact"><dt>Análises</dt><dd class="pl-num">{{ laboratoryDossier.counts.analyses }}</dd></div>
            <div class="pl-fact"><dt>Resultados aprovados</dt><dd class="pl-num">{{ laboratoryDossier.counts.approved_results }} / {{ laboratoryDossier.counts.results }}</dd></div>
            <div class="pl-fact"><dt>Boletins validados</dt><dd class="pl-num">{{ laboratoryDossier.counts.validated_reports }} / {{ laboratoryDossier.counts.reports }}</dd></div>
          </dl>
        </section>

        <section class="pl-panel" aria-labelledby="items-title">
          <div class="pl-panel-head">
            <h2 id="items-title" class="pl-k">{{ $t('gestlab.general.labels.vap_proposals.show.items.title') }}</h2>
            <span class="pl-k pl-faint">{{ proposalItems.length }} {{ proposalItems.length === 1 ? $t('gestlab.general.labels.vap_proposals.row.single_item') : $t('gestlab.general.labels.vap_proposals.row.multiple_items') }}</span>
          </div>
          <DataTable v-if="proposalItems.length">
            <thead>
              <tr>
                <th scope="col">Serviço</th>
                <th scope="col" class="text-right">Qtd.</th>
                <th scope="col" class="text-right">{{ $t('gestlab.general.labels.vap_proposals.show.items.unit_price') }}</th>
                <th scope="col" class="text-right">{{ $t('gestlab.general.labels.vap_proposals.show.items.total') }}</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="(item, index) in proposalItems" :key="item.id || index">
                <td class="!whitespace-normal">
                  <span class="font-medium">{{ item.item_description }}</span>
                  <span v-if="itemContext(item)" class="block text-xs text-[var(--pl-muted)]">{{ itemContext(item) }}</span>
                  <span v-if="item.obs" class="block text-xs text-[var(--pl-muted)]">{{ item.obs }}</span>
                </td>
                <td class="pl-num text-right">{{ formatQuantity(item.qty) }} {{ item.unit?.code || item.unit?.symbol || '' }}</td>
                <td class="pl-num text-right">
                  {{ formatCurrency(item.unit_price) }}
                  <span v-if="Number(item.discount_amount) > 0" class="block text-xs text-[var(--pl-muted)]">desconto −{{ formatCurrency(item.discount_amount) }}</span>
                </td>
                <td class="pl-num text-right">
                  <span class="font-medium">{{ formatCurrency(item.total) }}</span>
                  <span class="block text-xs text-[var(--pl-muted)]">{{ itemTax(item) }}</span>
                </td>
              </tr>
            </tbody>
          </DataTable>
          <p v-else class="p-4 text-sm text-[var(--pl-muted)]">Esta proposta não tem serviços.</p>
          <dl class="pl-facts border-t border-[var(--pl-line)]">
            <div v-for="[label, value] in totals" :key="label" class="pl-fact"><dt>{{ label }}</dt><dd class="pl-num text-right">{{ value }}</dd></div>
            <div class="pl-fact"><dt>{{ $t('gestlab.general.labels.vap_proposals.show.items.grand_total') }}</dt><dd class="pl-num text-right text-lg font-semibold">{{ formatCurrency(proposal.total) }}</dd></div>
          </dl>
        </section>

        <section v-if="proposal.compliance_agreement" class="pl-panel" aria-labelledby="compliance-title">
          <div class="pl-panel-head">
            <h2 id="compliance-title" class="pl-k">{{ $t('gestlab.general.labels.vap_proposals.show.compliance.title') }} · ISO 17025</h2>
            <StatusChip :tone="proposal.compliance_agreement.acknowledged_at ? 'ok' : 'wait'">
              {{ proposal.compliance_agreement.acknowledged_at ? $t('gestlab.general.labels.vap_proposals.show.compliance.signed') : 'Por aceitar' }}
            </StatusChip>
          </div>
          <ul class="text-sm">
            <li v-for="[label, accepted] in complianceChecks" :key="label" class="flex items-center justify-between gap-6 border-b border-[var(--pl-line)] px-4 py-3 last:border-b-0">
              <span class="max-w-prose">{{ label }}</span>
              <span class="shrink-0 font-medium" :class="accepted ? 'text-[var(--pl-ok)]' : 'text-[var(--pl-muted)]'">{{ accepted ? 'Aceite' : 'Por aceitar' }}</span>
            </li>
          </ul>
          <p v-if="proposal.compliance_agreement.acknowledged_at" class="border-t border-[var(--pl-line)] px-4 py-3 text-sm text-[var(--pl-muted)]">
            {{ $t('gestlab.general.labels.vap_proposals.show.compliance.signed_on') }} {{ formatDateTime(proposal.compliance_agreement.acknowledged_at) }}<template v-if="proposal.compliance_agreement.client_ip"> · IP {{ proposal.compliance_agreement.client_ip }}</template>
          </p>
        </section>

        <section v-if="movements.length > 0" class="pl-panel" aria-labelledby="history-title">
          <div class="pl-panel-head"><h2 id="history-title" class="pl-k">Histórico</h2></div>
          <ol class="pl-history">
            <li v-for="movement in movements" :key="movement.id" :data-tone="movement.tone">
              <div class="flex flex-wrap items-baseline justify-between gap-x-6 gap-y-1">
                <h3>{{ movement.title }}</h3>
                <time class="pl-num text-xs text-[var(--pl-muted)]" :datetime="movement.at">{{ formatDateTime(movement.at) }}</time>
              </div>
              <p class="text-xs text-[var(--pl-muted)]">{{ movement.actor }}</p>
              <p v-if="movement.reason" class="mt-2 max-w-prose text-sm">{{ movement.reason }}</p>
              <p v-for="change in movement.changes" :key="change.label" class="pl-num mt-1 flex flex-wrap items-center gap-2 text-sm">
                {{ change.label }} <s class="text-[var(--pl-muted)]">{{ change.from }}</s><ArrowRightIcon class="h-3 w-3" aria-hidden="true" /><span class="sr-only">passou a</span>{{ change.to }}
              </p>
            </li>
          </ol>
        </section>
      </div>

      <aside class="grid min-w-0 gap-6">
        <section class="pl-panel">
          <div class="pl-panel-head"><h2 class="pl-k">Dossier</h2><span class="pl-k pl-faint">{{ proposal.department?.name || '—' }}</span></div>
          <dl class="pl-facts">
            <div v-for="[label, value] in facts" :key="label" class="pl-fact"><dt>{{ label }}</dt><dd>{{ value || '—' }}</dd></div>
          </dl>
          <div v-if="proposal.obs" class="grid gap-2 border-t border-[var(--pl-line)] p-4">
            <h3 class="pl-k pl-muted">{{ $t('gestlab.general.labels.vap_proposals.show.details.observations') }}</h3>
            <p class="whitespace-pre-wrap text-sm">{{ proposal.obs }}</p>
          </div>
        </section>

        <section v-if="publicLink" class="pl-panel">
          <div class="pl-panel-head"><h2 class="pl-k">{{ $t('gestlab.general.labels.vap_proposals.show.actions.share') }}</h2></div>
          <div class="grid gap-3 p-4">
            <p class="text-sm text-[var(--pl-muted)]">O cliente consulta, aceita ou rejeita a proposta nesta ligação.</p>
            <div class="flex flex-wrap items-center gap-3">
              <button type="button" class="ds-button ds-button-secondary" aria-live="polite" @click="copy(publicLink)">
                {{ copied ? $t('gestlab.general.labels.vap_proposals.show.copied') : $t('gestlab.general.labels.vap_proposals.show.copy') }}
              </button>
              <a :href="publicLink" target="_blank" rel="noopener" class="pl-k pl-acc">{{ $t('gestlab.general.labels.vap_proposals.show.actions.view_public_link') }} →<span class="sr-only"> (abre noutra janela)</span></a>
            </div>
          </div>
        </section>

        <section v-if="proposal.template" class="pl-panel">
          <div class="pl-panel-head"><h2 class="pl-k">{{ $t('gestlab.general.labels.vap_proposals.show.template.title') }}</h2></div>
          <div class="grid gap-2 p-4">
            <p class="font-medium">{{ proposal.template.name }}</p>
            <p class="line-clamp-4 text-sm text-[var(--pl-muted)]">{{ resolvedTemplateSummary }}</p>
            <button type="button" class="pl-k pl-acc justify-self-start" @click="showTemplatePreview = true">{{ $t('gestlab.general.labels.vap_proposals.show.view_full_template') }} →</button>
          </div>
        </section>
      </aside>
    </div>

    <NextStepBar>
      {{ nextStep.text }}
      <template #actions>
        <button v-if="canSend" type="button" class="ds-button ds-button-primary" @click="showSendModal = true">
          {{ $t('gestlab.general.labels.vap_proposals.show.send_to_client') }}
        </button>
        <button v-else-if="canRemind" type="button" class="ds-button ds-button-primary" :disabled="contactedToday" @click="showReminder = true">{{ contactedToday ? 'Cliente contactado hoje' : 'Lembrar cliente' }}</button>
        <template v-else-if="laboratoryDossier?.primary_action">
          <button v-if="laboratoryDossier.primary_action.disabled" type="button" class="ds-button ds-button-secondary" disabled>{{ laboratoryDossier.primary_action.label }}</button>
          <Link v-else-if="laboratoryDossier.primary_action.method === 'post'" :href="laboratoryDossier.primary_action.url" method="post" as="button" class="ds-button ds-button-primary">{{ laboratoryDossier.primary_action.label }}</Link>
          <Link v-else :href="laboratoryDossier.primary_action.url" class="ds-button ds-button-primary">{{ laboratoryDossier.primary_action.label }}</Link>
        </template>
        <Link v-else-if="canDuplicate && (proposal.is_expired || proposal.status === 'REJECTED')" :href="route('vap-proposals.create', { from: proposal.id })" class="ds-button ds-button-primary">Preparar nova proposta</Link>
      </template>
    </NextStepBar>

    <ConfirmDialog v-if="showSendModal && canSend" keep-open-on-confirm variant="question"
      :title="$t('gestlab.general.labels.vap_proposals.show.send_modal.title')"
      :description="$t('gestlab.general.labels.vap_proposals.show.send_modal.message')"
      :disabled="send.processing"
      :confirm="send.processing ? $t('gestlab.general.labels.vap_proposals.show.send_modal.sending') : $t('gestlab.general.labels.vap_proposals.show.send_modal.confirm')"
      @canceled="showSendModal = false" @confirmed="confirmSend">
      <dl class="space-y-2 bg-[var(--ds-panel-subtle)] p-4 text-sm">
        <div>
          <dt class="pl-k">{{ $t('gestlab.general.labels.vap_proposals.editor.customer') }}</dt>
          <dd class="mt-1 break-words">{{ proposal.customer?.name }} · {{ proposal.warehouse?.address || proposal.warehouse?.name }}</dd>
        </div>
        <div>
          <dt class="pl-k">{{ proposal.proposal_number }}</dt>
          <dd class="mt-1 text-xl font-semibold">{{ formatCurrency(proposal.total) }}</dd>
        </div>
      </dl>
      <p v-if="send.hasErrors" role="alert" class="ds-field-error">{{ Object.values(send.errors)[0] }}</p>
    </ConfirmDialog>

    <ConfirmDialog v-if="showReminder && canRemind" keep-open-on-confirm variant="question"
      title="Lembrar o cliente?"
      :description="`${proposal.customer?.name || 'O cliente'} recebe por correio electrónico a ligação para a proposta ${proposal.proposal_number}${proposal.expiry_date ? `, válida até ${formatDate(proposal.expiry_date)}` : ''}.`"
      :disabled="reminder.processing"
      :confirm="reminder.processing ? 'A enviar…' : 'Enviar lembrete'"
      @canceled="showReminder = false" @confirmed="confirmReminder">
      <p v-if="reminder.hasErrors" role="alert" class="ds-field-error">{{ Object.values(reminder.errors)[0] }}</p>
    </ConfirmDialog>

    <Modal :show="showTemplatePreview" max-width="4xl" @close="showTemplatePreview = false">
      <div class="grid gap-4 p-6">
        <div class="flex items-start justify-between gap-4">
          <div>
            <p class="pl-k pl-muted">{{ $t('gestlab.general.labels.vap_proposals.show.resolved_preview') }}</p>
            <DialogTitle class="pl-d3 mt-1">{{ proposal.template?.name }}</DialogTitle>
            <p class="mt-1 text-sm text-[var(--pl-muted)]">{{ $t('gestlab.general.labels.vap_proposals.show.resolved_preview_description') }}</p>
          </div>
          <button type="button" class="ds-icon-button" aria-label="Fechar" @click="showTemplatePreview = false"><XMarkIcon class="h-5 w-5" /></button>
        </div>
        <DocumentPreview class="pl-panel" title="Pré-visualização da proposta" :content="resolvedTemplateContent" />
      </div>
    </Modal>
  </div>
</template>

<script setup>
import { useClipboardFeedback } from '@/Composables/useClipboardFeedback'
import DocumentPreview from '@/Components/documents/DocumentPreview.vue'
import { computed, ref } from 'vue'
import { counted, formatDate as localDate, formatCurrency, formatQuantity, timeFromNow } from '@/Utils/presentation.mjs'
import { describeMovement, proposalState } from '@/Support/proposals.mjs'
import { Link, useForm } from '@inertiajs/vue3'
import toast from '@/Stores/toast'
import { trans } from 'laravel-vue-i18n'
import { Copy, Download as ArrowDownTrayIcon, ArrowRight as ArrowRightIcon, X as XMarkIcon } from '@lucide/vue'
import ConfirmDialog from '@/Components/confirm-dialog.vue'
import { DialogTitle } from '@headlessui/vue'
import Modal from '@/Components/modal.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import NextStepBar from '@/Components/plano/NextStepBar.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import Journey from '@/Components/plano/Journey.vue'

/**
 * The proposal dossier: what was offered, to whom, what the customer decided and,
 * once accepted, how far the laboratory has carried it. One next step at a time.
 */
const props = defineProps({
  proposal: { type: Object, required: true },
  history: { type: Array, default: () => [] },
  revision: String,
  canSend: { type: Boolean, default: false },
  canRevise: { type: Boolean, default: false },
  canDuplicate: { type: Boolean, default: false },
  canRemind: { type: Boolean, default: false },
  contactedToday: { type: Boolean, default: false },
  parsedTemplateContent: { type: String, default: '' },
  laboratoryDossier: { type: Object, default: null },
})

const showSendModal = ref(false)
const showTemplatePreview = ref(false)
const showReminder = ref(false)
const send = useForm({ revision: props.revision })
const reminder = useForm({})
const { copy, copied } = useClipboardFeedback()

const proposalItems = computed(() => props.proposal.items || [])
const resolvedTemplateContent = computed(() => props.parsedTemplateContent || props.proposal.template?.content || '')
const resolvedTemplateSummary = computed(() => stripHtml(resolvedTemplateContent.value) || trans('gestlab.general.labels.vap_proposals.show.empty_template'))
const publicLink = computed(() => (props.proposal.unique_hash ? route('vap-proposals.public.show', props.proposal.unique_hash) : ''))

const state = computed(() => proposalState(props.proposal))
const movements = computed(() => props.history.map(entry => describeMovement(entry, props.proposal.customer?.name)))
// The history is newest first: the first match is the last time something happened.
const lastTime = (...events) => props.history.find(({ event }) => events.includes(event))?.created_at

const itemContext = item => [
  item.itemable_type ? getItemableTypeLabel(item.itemable_type) : null,
  item.standard?.code || item.standard?.description,
  item.exemption_code,
].filter(Boolean).join(' · ')
const itemTax = item => Number(item.tax_amount) > 0
  ? `+ ${formatCurrency(item.tax_amount)} de imposto (${formatQuantity(item.tax_percentage)}%)`
  : 'Isento de imposto'

const facts = computed(() => [
  [trans('gestlab.general.labels.vap_proposals.show.details.customer'), [props.proposal.customer?.name, props.proposal.customer?.code].filter(Boolean).join(' · ')],
  [trans('gestlab.general.labels.vap_proposals.show.details.warehouse'), props.proposal.warehouse?.address || props.proposal.warehouse?.name],
  [trans('gestlab.general.labels.vap_proposals.show.details.service_location'), props.proposal.service_location],
  [trans('gestlab.general.labels.vap_proposals.show.details.created_by'), props.proposal.user?.name],
  [trans('gestlab.general.labels.vap_proposals.show.details.created_on'), formatDate(props.proposal.created_at)],
  [trans('gestlab.general.labels.vap_proposals.show.details.expires_on'), expiry()],
  [trans('gestlab.general.labels.vap_proposals.show.details.pricing_mode'), props.proposal.use_matrix_price ? trans('gestlab.general.labels.vap_proposals.show.matrix') : trans('gestlab.general.labels.vap_proposals.show.parameter')],
  [trans('gestlab.general.labels.vap_proposals.show.details.withhold_tax'), props.proposal.withhold_tax ? trans('gestlab.general.status.yes') : trans('gestlab.general.status.no')],
])

function expiry() {
  const { expiry_date: date, days_until_expiry: days } = props.proposal
  if (!date) return 'Sem validade definida'
  if (['ACCEPTED', 'REJECTED'].includes(props.proposal.status)) return formatDate(date)
  return `${formatDate(date)} · ${days < 0 ? `há ${counted(-days, 'dia')}` : days === 0 ? 'hoje' : `faltam ${counted(days, 'dia')}`}`
}

const totals = computed(() => [
  [trans('gestlab.general.labels.vap_proposals.show.items.subtotal'), formatCurrency(props.proposal.sub_total)],
  [trans('gestlab.general.labels.vap_proposals.show.items.total_discount'), Number(props.proposal.discount) > 0 ? `−${formatCurrency(props.proposal.discount)}` : '—'],
  [trans('gestlab.general.labels.vap_proposals.show.items.total_tax'), formatCurrency(props.proposal.tax)],
  ...(Number(props.proposal.withholding_tax_amount) > 0 ? [[trans('gestlab.general.labels.vap_proposals.show.items.withholding_tax'), formatCurrency(props.proposal.withholding_tax_amount)]] : []),
])

const complianceChecks = computed(() => [
  [trans('gestlab.general.labels.vap_proposals.show.compliance.confidentiality'), props.proposal.compliance_agreement?.confidentiality],
  [trans('gestlab.general.labels.vap_proposals.show.compliance.impartiality'), props.proposal.compliance_agreement?.impartiality],
  [trans('gestlab.general.labels.vap_proposals.show.compliance.nondisclosure'), props.proposal.compliance_agreement?.nondisclosure],
])

const journey = computed(() => {
  const commercial = [
    { label: 'Proposta', state: 'done', title: props.proposal.is_original ? 'Criada' : 'Revista', note: formatDate(props.proposal.created_at) },
  ]
  const { status, is_expired: expired } = props.proposal
  const sent = ['SENT', 'VIEWED', 'ACCEPTED', 'REJECTED', 'EXPIRED'].includes(status)
  const decided = ['ACCEPTED', 'REJECTED'].includes(status)
  const viewedAt = lastTime('viewed_by_client')
  const decidedAt = props.proposal.compliance_agreement?.acknowledged_at || lastTime('accepted', 'rejected')
  commercial.push({ label: 'Envio', state: sent ? 'done' : expired ? 'todo' : 'current', title: sent ? 'Enviada' : expired ? 'Não enviada' : 'Por enviar', note: lastTime('sent') ? formatDate(lastTime('sent')) : '—' })
  // Once the work is accepted the journey goes on in the laboratory; that the customer opened it is in the history.
  if (!props.laboratoryDossier) commercial.push({
    label: 'Consulta', state: decided || status === 'VIEWED' ? 'done' : status === 'SENT' && !expired ? 'current' : 'todo',
    title: decided || status === 'VIEWED' ? 'Vista pelo cliente' : 'Por abrir', note: viewedAt ? formatDate(viewedAt) : '—',
  })
  commercial.push({
    label: 'Decisão', state: decided || expired ? 'done' : status === 'VIEWED' ? 'current' : 'todo',
    title: expired ? 'Expirada' : { ACCEPTED: 'Aceite', REJECTED: 'Rejeitada' }[status] || 'Do cliente',
    note: expired ? formatDate(props.proposal.expiry_date) : decidedAt ? formatDate(decidedAt) : '—',
  })

  const steps = (props.laboratoryDossier?.steps || []).filter(({ key }) => key !== 'accepted').map((step) => ({
    label: step.label,
    state: { complete: 'done', current: 'current' }[step.status] || 'todo',
    title: step.status === 'complete' ? 'Concluído' : step.status === 'current' ? 'Em curso' : '—',
    note: '—',
  }))

  return [...commercial, ...steps]
})

const nextStep = computed(() => {
  if (props.canSend) {
    return { text: props.proposal.status === 'REVISED' ? 'Revisão registada. Envie a nova versão ao cliente.' : 'Reveja os serviços e os totais e envie a proposta ao cliente.' }
  }
  if (props.laboratoryDossier?.primary_action) {
    return { text: props.laboratoryDossier.primary_action.description }
  }

  if (props.proposal.is_expired) {
    return { text: ['PENDING', 'REVISED'].includes(props.proposal.status) ? 'A validade terminou antes do envio ao cliente.' : 'A proposta expirou sem decisão do cliente.' }
  }
  const contacted = lastTime('reminded', 'sent')
  return {
    text: {
      SENT: contacted ? `Cliente contactado ${timeFromNow(contacted)}. Ainda não abriu a proposta.` : 'A aguardar que o cliente abra a proposta.',
      VIEWED: lastTime('viewed_by_client') ? `O cliente abriu a proposta ${timeFromNow(lastTime('viewed_by_client'))}. Falta a decisão.` : 'O cliente abriu a proposta. Falta a decisão.',
      REJECTED: 'O cliente rejeitou a proposta. Reveja-a ou prepare outra a partir dela.',
      ACCEPTED: 'Proposta aceite. A execução laboratorial segue no dossier.',
    }[props.proposal.status] || 'Sem acções pendentes.',
  }
})

const formatDate = date => date ? localDate(date) : '—'
const formatDateTime = date => date ? localDate(date, true) : '—'

function stripHtml(html) {
  if (!html) {
    return ''
  }

  const text = html.replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim()

  return text.length > 220 ? `${text.substring(0, 220)}…` : text
}

function getItemableTypeLabel(itemableType) {
  if (itemableType === 'matrix') {
    return trans('gestlab.general.labels.vap_proposals.show.matrix')
  }
  if (itemableType === 'parameter') {
    return trans('gestlab.general.labels.vap_proposals.show.parameter')
  }

  return itemableType.split('\\').pop()
}

function confirmReminder() {
  if (!props.canRemind || reminder.processing) return
  reminder.clearErrors()
  reminder.post(route('vap-proposals.remind', props.proposal.id), {
    preserveScroll: true,
    onSuccess: () => { showReminder.value = false },
    onNetworkError: () => reminder.setError('reminder', 'Sem ligação. Verifique o histórico antes de repetir o lembrete.'),
    onHttpException: () => { reminder.setError('reminder', 'Não foi possível confirmar o envio. Actualize a página e verifique o histórico.'); return false },
  })
}

function confirmSend() {
  if (!props.canSend || send.processing) return
  send.clearErrors()
  send.revision = props.revision
  send.post(route('vap-proposals.send', props.proposal.id), {
    preserveScroll: true,
    onSuccess: () => { showSendModal.value = false },
    onError: errors => {
      if (errors.revision) {
        showSendModal.value = false
        toast.error(errors.revision)
      }
    },
    onNetworkError: () => send.setError('request', trans('gestlab.general.labels.vap_proposals.show.send_modal.unconfirmed')),
    onHttpException: () => { send.setError('request', trans('gestlab.general.labels.vap_proposals.show.send_modal.unconfirmed')); return false },
  })
}
</script>
