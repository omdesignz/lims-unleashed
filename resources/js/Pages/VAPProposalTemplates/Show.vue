<template>
  <div class="pl-page space-y-6" data-template="dossier">
    <PageHeader :trail="[{ title: $t('gestlab.general.labels.vap_proposal_templates.title'), url: route('vap-proposals.templates.index') }, { title: template.name }]"
      :title="template.name" :lede="template.description">
      <template #badges>
        <span class="ds-chip">{{ getCategoryLabel(template.category) }}</span>
        <span class="ds-badge" :class="templateActive ? 'ds-badge-success' : 'ds-badge-neutral'">
          {{ templateActive ? $t('gestlab.general.labels.vap_proposal_templates.active') : $t('gestlab.general.labels.vap_proposal_templates.inactive') }}
        </span>
      </template>
      <template #actions>
        <Link v-if="hasPermission('edit_proposal_templates')" class="ds-button ds-button-secondary" :href="route('vap-proposals.templates.edit', template.id)">
          <PencilSquareIcon class="size-4" aria-hidden="true" />{{ label('edit_template') }}
        </Link>
        <Link v-if="templateActive && lab && hasPermission('add_proposals')" class="ds-button ds-button-primary" :href="route('vap-proposals.create', { template_id: template.id })">
          <DocumentPlusIcon class="size-4" aria-hidden="true" />{{ label('use_this_template') }}
        </Link>
      </template>
    </PageHeader>

    <dl class="pl-cells">
      <div v-if="lab" class="pl-cell">
        <dt class="pl-k pl-muted">{{ $t('gestlab.general.labels.vap_proposal_templates.used') }}</dt>
        <dd class="pl-cell-value">{{ template.proposals_count }}</dd>
      </div>
      <div v-if="lab" class="pl-cell">
        <dt class="pl-k pl-muted">{{ $t('gestlab.general.labels.vap_proposal_templates.acceptance_rate') }}</dt>
        <dd class="pl-cell-value">{{ acceptanceRate(template.accepted_proposals_count, template.proposals_count) }}</dd>
      </div>
      <div class="pl-cell">
        <dt class="pl-k pl-muted">{{ label('created_by') }}</dt>
        <dd class="pl-cell-text"><span>{{ template.user?.name || '—' }}</span></dd>
      </div>
      <div class="pl-cell">
        <dt class="pl-k pl-muted">{{ label('updated_at') }}</dt>
        <dd class="pl-cell-text">{{ formatDate(template.updated_at, true) }}</dd>
      </div>
    </dl>

    <div class="grid items-start gap-4 xl:grid-cols-[minmax(0,1fr)_20rem]">
      <section class="ds-panel overflow-hidden">
        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-[var(--pl-line)] px-4 py-3">
          <h2 class="pl-d3">{{ label(showRawView ? 'raw_content' : 'content') }}</h2>
          <button type="button" class="ds-button ds-button-ghost" :aria-pressed="showRawView" @click="showRawView = !showRawView">
            <CodeBracketIcon class="size-4" aria-hidden="true" />{{ label(showRawView ? 'hide_raw' : 'show_raw') }}
          </button>
        </div>
        <div v-if="showRawView" class="grid gap-3 p-4">
          <textarea :value="template.content" :aria-label="label('raw_content')" rows="16" readonly class="ds-field w-full font-mono text-sm"></textarea>
          <button type="button" class="ds-button ds-button-secondary justify-self-end" @click="copy(template.content)">
            <DocumentDuplicateIcon class="size-4" aria-hidden="true" />{{ copied ? $t('gestlab.general.buttons.copied') : $t('gestlab.general.buttons.copy') }}
          </button>
        </div>
        <DocumentPreview v-else :title="label('content')" :content="template.content" />
      </section>

      <aside class="grid min-w-0 gap-4">
        <div class="ds-panel grid gap-3 p-4">
          <h2 class="pl-d3">{{ label('title') }}</h2>
          <p class="ds-copy">{{ label('created_at') }} · {{ formatDate(template.created_at, true) }}</p>
          <div class="flex flex-wrap items-center gap-2">
            <span class="ds-copy">{{ label('variables') }} · {{ templateVariables.length }}</span>
            <code v-for="key in templateVariables" :key="key" class="wrap-anywhere text-sm">{{ key }}</code>
          </div>
          <button v-if="hasPermission('edit_proposal_templates')" type="button" class="ds-button ds-button-secondary"
            @click="requestStatusToggle" :disabled="statusProcessing || archive.processing.value">
            <ArrowPathIcon class="size-4" aria-hidden="true" />
            {{ label(templateActive ? 'deactivate' : 'activate') }}
          </button>
          <p v-if="statusRefreshError" role="alert" class="ds-field-error">{{ statusRefreshError }}</p>
          <template v-if="hasPermission('export_proposal_templates')">
            <button type="button" @click="exporter.download(route('vap-proposals.templates.export', { format: 'json', template_id: template.id }))"
              class="ds-button ds-button-secondary" :disabled="exporter.processing.value">
              <ArrowDownTrayIcon class="size-4" aria-hidden="true" />{{ label('export_json') }}
            </button>
            <button type="button" @click="exporter.download(route('vap-proposals.templates.pdf', template.id))"
              class="ds-button ds-button-secondary" :disabled="exporter.processing.value">
              <DocumentArrowDownIcon class="size-4" aria-hidden="true" />{{ label('export_pdf') }}
            </button>
            <p v-if="exporter.error.value" role="alert" class="ds-field-error">{{ exporter.error.value }}</p>
          </template>
        </div>
        <details class="ds-panel p-4">
          <summary class="cursor-pointer font-semibold">{{ label('variable_reference') }}</summary>
          <p class="ds-copy my-3">{{ label('variable_help') }}</p>
          <dl class="grid max-h-96 gap-3 overflow-auto text-sm" tabindex="0" :aria-label="label('variable_reference')">
            <div v-for="(description, key) in availableVariables" :key="key" class="wrap-anywhere">
              <dt><code>{{ key }}</code></dt>
              <dd class="ds-copy">{{ description }}</dd>
            </div>
          </dl>
        </details>
        <div v-if="hasPermission('delete_proposal_templates')">
          <p v-if="template.proposals_count" class="ds-copy">{{ $t('gestlab.general.labels.vap_proposal_templates.show.cannot_delete', { count: template.proposals_count }) }}</p>
          <button v-else type="button" @click="confirmDelete" :disabled="statusProcessing || archive.processing.value" class="ds-button ds-button-ghost">
            <ArchiveIcon class="size-4" aria-hidden="true" />{{ $t('gestlab.general.labels.vap_proposal_templates.delete') }}
          </button>
        </div>
      </aside>
    </div>

    <section v-if="template.proposals_count > 0">
      <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
        <h2 class="pl-d3">{{ label('recent_proposals') }}</h2>
        <Link v-if="hasPermission('view_proposals')" :href="route('vap-proposals.index', { template_id: template.id })" class="ds-button ds-button-ghost">
          {{ label('view_all_proposals') }}<ArrowRightIcon class="size-4" aria-hidden="true" />
        </Link>
      </div>
      <dl class="pl-cells mb-4">
        <div v-for="(count, key) in { accepted: template.accepted_proposals_count, pending: template.pending_proposals_count, rejected: template.rejected_proposals_count, expired: template.expired_proposals_count }"
          :key="key" class="pl-cell">
          <dt class="pl-k pl-muted">{{ key === 'expired' ? $t('gestlab.general.labels.vap_proposals.status.expired') : label(key) }}</dt>
          <dd class="pl-cell-value">{{ count }}</dd>
        </div>
      </dl>
      <ul class="ds-panel divide-y divide-[var(--pl-line)]">
        <li v-for="proposal in recentProposals" :key="proposal.id" class="flex flex-wrap items-center justify-between gap-3 p-4">
          <div class="min-w-0 wrap-anywhere">
            <Link v-if="proposal.can_view" :href="route('vap-proposals.show', proposal.id)" class="pl-num font-semibold text-[var(--pl-accent-text)] hover:underline">{{ proposal.proposal_number }}</Link>
            <span v-else class="pl-num font-semibold">{{ proposal.proposal_number }}</span>
            <p class="ds-copy">{{ proposal.customer?.name || label('customer_unknown') }}</p>
          </div>
          <div class="flex flex-wrap items-center gap-3">
            <span class="ds-badge" :class="statusBadges[proposal.status]?.class">{{ statusBadges[proposal.status]?.text || proposal.status }}</span>
            <span class="pl-num">{{ formatCurrency(proposal.total) }}</span>
          </div>
        </li>
      </ul>
    </section>
  <ConfirmationModal
    v-if="showDeleteModal"
    variant="warning"
    :title="$t('gestlab.general.labels.vap_proposal_templates.show.delete_confirm_title')"
    :disabled="archive.processing.value"
    :confirm="archive.processing.value ? 'A arquivar…' : $t('gestlab.general.buttons.confirm')"
    keep-open-on-confirm
    @canceled="cancelDelete"
    @confirmed="deleteTemplate"
  >
    <template #default>
      <p class="text-sm text-slate-600 dark:text-slate-300">
        {{ $t('gestlab.general.labels.vap_proposal_templates.show.delete_confirm_message', { name: template.name }) }}
      </p>
      <p v-if="archive.processing.value" class="ds-copy mt-3 text-sm" role="status">A arquivar o modelo…</p>
      <p v-if="archive.failed.value" class="mt-3 text-sm text-red-700 dark:text-red-300" role="alert">{{ archive.message.value }}</p>
    </template>
  </ConfirmationModal>

  <!-- STATUS CONFIRMATION MODAL -->
  <ConfirmationModal
    v-if="showStatusModal"
    :title="pendingStatus?.is_active ? $t('gestlab.general.labels.vap_proposal_templates.show.status_modal_activate_title') : $t('gestlab.general.labels.vap_proposal_templates.show.status_modal_deactivate_title')"
    :variant="pendingStatus?.is_active ? 'success' : 'warning'"
    :disabled="statusProcessing"
    :confirm="statusProcessing ? 'A actualizar…' : $t('gestlab.general.buttons.confirm')"
    keep-open-on-confirm
    @canceled="cancelStatusToggle"
    @confirmed="toggleTemplateStatus"
  >
    <template #default>
      <p class="text-sm text-slate-600 dark:text-slate-300">
        {{
          pendingStatus?.is_active
            ? $t('gestlab.general.labels.vap_proposal_templates.show.status_modal_activate_content')
            : $t('gestlab.general.labels.vap_proposal_templates.show.status_modal_deactivate_content')
        }}
      </p>
      <p v-if="statusProcessing" class="ds-copy mt-3 text-sm" role="status">A actualizar o estado…</p>
      <p v-if="statusError" class="mt-3 text-sm text-red-700 dark:text-red-300" role="alert">{{ statusError }}</p>
    </template>
  </ConfirmationModal>
  </div>
</template>

<script setup>
import { useClipboardFeedback } from '@/Composables/useClipboardFeedback'
import { usePermission } from '@/Composables/usePermissions'
import { useFileDownload } from '@/Composables/useFileDownload'
import { acceptanceRate, getCategoryLabel } from '@/Components/proposal-template/catalogue'
import { formatCurrency, formatDate } from '@/Utils/presentation.mjs'
import DocumentPreview from '@/Components/documents/DocumentPreview.vue'
import { ref, computed, watch } from 'vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import { Link, router, useHttp, usePage } from '@inertiajs/vue3'
import { trans } from 'laravel-vue-i18n'
import {
  FilePlus as DocumentPlusIcon,
  Code as CodeBracketIcon,
  Copy as DocumentDuplicateIcon,
  ArrowRight as ArrowRightIcon,
  SquarePen as PencilSquareIcon,
  RefreshCw as ArrowPathIcon,
  Download as ArrowDownTrayIcon,
  FileDown as DocumentArrowDownIcon,
  Archive as ArchiveIcon,
} from '@lucide/vue'
import ConfirmationModal from '@/Components/confirm-dialog.vue'
import toast from '@/Stores/toast'
import { useRecordArchive } from '@/Composables/useRecordArchive'

const props = defineProps({
  template: { type: Object, required: true },
  variables: { type: Object, required: true },
  recentProposals: { type: Array, required: true },
})

const page = usePage()
const lab = computed(() => page.props.laboratory?.active_lab)
const { hasPermission } = usePermission()
const exporter = useFileDownload()
const label = key => trans('gestlab.general.labels.vap_proposal_templates.show.' + key)
const showRawView = ref(false)
const showDeleteModal = ref(false)
const showStatusModal = ref(false)
const pendingStatus = ref(null)
const statusError = ref('')
const statusRefreshError = ref('')
const confirmedStatus = ref(null)
const templateActive = computed(() => confirmedStatus.value?.id === props.template.id ? confirmedStatus.value.is_active : props.template.is_active)
watch(() => props.template, syncConfirmedTemplateStatus)
const statusSubmitting = ref(false)
const statusRequest = useHttp({ is_active: false })
const statusProcessing = computed(() => statusSubmitting.value || statusRequest.processing)
const pendingDeleteId = ref(null)
const archive = useRecordArchive({
  destroyUrl: ids => route('vap-proposals.templates.destroy', ids[0]),
  onSuccess: () => {
    showDeleteModal.value = false
    pendingDeleteId.value = null
  },
})
const { copied, copy } = useClipboardFeedback({
  success: trans('gestlab.general.labels.vap_proposal_templates.show.notifications.copy_success'),
  failure: trans('gestlab.general.labels.vap_proposal_templates.show.notifications.copy_error'),
})

const statusBadges = {
  PENDING: { class: 'ds-badge-warning', text: trans('gestlab.general.labels.vap_proposals.status.pending') },
  SENT: { class: 'ds-badge-info', text: trans('gestlab.general.labels.vap_proposals.status.sent') },
  VIEWED: { class: 'ds-badge-info', text: trans('gestlab.general.labels.vap_proposals.status.viewed') },
  ACCEPTED: { class: 'ds-badge-success', text: trans('gestlab.general.labels.vap_proposals.status.accepted') },
  REJECTED: { class: 'ds-badge-danger', text: trans('gestlab.general.labels.vap_proposals.status.rejected') },
  REVISED: { class: 'ds-badge-warning', text: trans('gestlab.general.labels.vap_proposals.status.revised') },
  EXPIRED: { class: 'ds-badge-neutral', text: trans('gestlab.general.labels.vap_proposals.status.expired') },
}

const templateVariables = computed(() => [...new Set(props.template.content?.match(/\{[\w.-]+\}/g) ?? [])].sort())
const availableVariables = computed(() => {
  const merged = { ...props.variables }
  for (const key of templateVariables.value) {
    merged[key] ??= trans('gestlab.general.labels.vap_proposal_templates.show.custom_variable', { name: key.slice(1, -1) })
  }
  return merged
})

function requestStatusToggle() {
  if (statusProcessing.value || archive.processing.value || showStatusModal.value || showDeleteModal.value) return
  pendingStatus.value = { id: props.template.id, is_active: !templateActive.value }
  statusError.value = ''
  statusRequest.clearErrors()
  showStatusModal.value = true
}

function cancelStatusToggle() {
  if (statusProcessing.value) return
  showStatusModal.value = false
  pendingStatus.value = null
}

function reportStatusRefreshFailure() {
  statusRefreshError.value = 'Estado guardado. Não foi possível actualizar os restantes dados. Actualize a página.'
  return false
}

function syncConfirmedTemplateStatus(template) {
  if (!confirmedStatus.value) return
  if (template.id !== confirmedStatus.value.id || template.is_active === confirmedStatus.value.is_active) {
    confirmedStatus.value = null
    return
  }
  reportStatusRefreshFailure()
}

async function toggleTemplateStatus() {
  if (statusProcessing.value || !pendingStatus.value) return
  const intent = { ...pendingStatus.value }
  statusError.value = ''
  statusRequest.clearErrors()
  statusSubmitting.value = true
  try {
    await statusRequest.transform(() => ({ is_active: intent.is_active })).put(route('vap-proposals.templates.toggle-status', intent.id), {
      onSuccess: payload => {
        if (payload?.success !== true || payload.is_active !== intent.is_active) {
          statusError.value = 'Não foi possível confirmar o estado solicitado. Actualize a página antes de tentar novamente.'
          return
        }
        showStatusModal.value = false
        pendingStatus.value = null
        confirmedStatus.value = { ...intent }
        toast.success(payload.is_active ? trans('gestlab.general.labels.vap_proposal_templates.show.notifications.activated') : trans('gestlab.general.labels.vap_proposal_templates.show.notifications.deactivated'))
        try {
          router.reload({ only: ['template'],
            onSuccess: () => {
              if (confirmedStatus.value?.id === props.template.id && props.template.is_active !== confirmedStatus.value.is_active) reportStatusRefreshFailure()
              else statusRefreshError.value = ''
            },
            onError: reportStatusRefreshFailure,
            onHttpException: reportStatusRefreshFailure,
            onNetworkError: reportStatusRefreshFailure,
            onCancel: reportStatusRefreshFailure,
          })
        } catch {
          reportStatusRefreshFailure()
        }
      },
      onError: errors => { statusError.value = Object.values(errors).flat().join(' ') || trans('gestlab.general.labels.vap_proposal_templates.show.notifications.status_error') },
      onHttpException: response => {
        statusError.value = [403, 404].includes(response.status)
          ? 'O modelo ou a autorização já não está disponível. Actualize a página.'
          : trans('gestlab.general.labels.vap_proposal_templates.show.notifications.status_error')
        return false
      },
      onNetworkError: () => {
        statusError.value = 'Falha de ligação. Não foi possível confirmar o estado. Tente novamente para aplicar a mesma decisão.'
        return false
      },
      onCancel: () => { statusError.value = 'Operação interrompida. Tente novamente para aplicar a mesma decisão.' },
    })
  } catch {
    if (!statusError.value) statusError.value = trans('gestlab.general.labels.vap_proposal_templates.show.notifications.status_request_error')
  } finally {
    statusSubmitting.value = false
  }
}

function confirmDelete() {
  if (statusProcessing.value || archive.processing.value || showStatusModal.value || showDeleteModal.value) return
  if (props.template.proposals_count > 0) {
    toast.warning(trans('gestlab.general.labels.vap_proposal_templates.show.notifications.cannot_delete_in_use'))
    return
  }
  pendingDeleteId.value = props.template.id
  archive.failed.value = false
  archive.message.value = ''
  showDeleteModal.value = true
}

function cancelDelete() {
  if (archive.processing.value) return
  showDeleteModal.value = false
  pendingDeleteId.value = null
}

function deleteTemplate() {
  if (archive.processing.value || !pendingDeleteId.value) return
  archive.submit('delete', [pendingDeleteId.value])
}

</script>
