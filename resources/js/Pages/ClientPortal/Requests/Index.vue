<script setup>
import { useComplaintFiles } from "@/Composables/useComplaintFiles";
import { portalComplaintState } from "@/Support/complaints.mjs";
import { analysisChoices, analysisIssue, analysisTitle, intakeSummary, requestCompletion } from "@/Support/analysisRequest.mjs";
import { canPrintSampleLabels } from "@/Support/sampleLabels.mjs";
import { detailsForService, requestDetailLines } from "@/Support/requestDetails.mjs";
import { formatDate, requestStatuses } from "@/Utils/presentation.mjs";
import Combobox from "@/Components/combobox.vue";
import SampleList from "@/Components/customer-requests/SampleList.vue";
import StatusChip from "@/Components/plano/StatusChip.vue";
import Pagination from "@/Components/pagination.vue";
import PageHeader from "@/Components/plano/PageHeader.vue";
import PreparedAnalysisRequests from "@/Components/portal/PreparedAnalysisRequests.vue";
import PortalRequestForm from "@/Components/portal/PortalRequestForm.vue";
import ConfirmDialog from "@/Components/confirm-dialog.vue";
import SlideOver from "@/Components/slide-over.vue";
import PortalLayout from "@/Shared/Layouts/PortalLayout.vue";
import { Link, router, useForm } from "@inertiajs/vue3";
import {
  Download as ArrowDownTrayIcon,
  CircleCheck as CheckCircleIcon,
  FileText as DocumentTextIcon,
  Search as MagnifyingGlassIcon,
  MessagesSquare,
  Plus as PlusIcon,
  Printer,
  X as XMarkIcon,
} from "@lucide/vue";
import debounce from "lodash-es/debounce.js";
import { computed, nextTick, onUnmounted, reactive, ref, watch } from "vue";

defineOptions({ layout: PortalLayout });

const props = defineProps({
  status_counts: { type: Object, required: true },
  invitations: { type: Array, default: () => [] },
  prepared_requests: { type: Array, default: () => [] },
  established_laboratories: { type: Array, default: () => [] },
  record: { type: Object, default: () => ({ data: [], meta: {} }) },
  request_categories: { type: Array, default: () => [] },
  service_catalog: { type: Array, default: () => [] },
  analysis_profiles: { type: Array, default: () => [] },
  profile_details: { type: [Array, Object], default: () => ({}) },
  products: { type: Array, default: () => [] },
  matrixes: { type: Array, default: () => [] },
  packaging_categories: { type: Array, default: () => [] },
  warehouse: { type: Object, default: () => ({}) },
  query: { type: Object, default: () => ({}) },
  prefill: { type: Object, default: () => ({}) },
});

const isPanelOpen = ref(Boolean(props.prefill?.open_form));
const filters = reactive({
  search: props.query?.search || "",
  status_filter: props.query?.status_filter || "",
  request_type: props.query?.status_filter === 'reply' ? "" : props.query?.request_type || "",
});

function buildDefaultDetails() {
  return {
    sample_name: "",
    matrix: "",
    matrix_id: null,
    product_name: "",
    product_id: null,
    lot: "",
    packaging: "",
    packaging_id: null,
    quantity: "",
    notes: "",
    collection_required: false,
    requested_profiles: [],
    samples: [],
    collection_location: "",
    collection_address: "",
    collection_contact_name: "",
    collection_contact_phone: "",
    preferred_time_window: "",
    items: [{ name: "", quantity: 1, lot: "" }],
    document_reference: "",
    document_type: "",
    invoice_reference: "",
    certificate_reference: "",
  };
}

function initialFormData(type = props.prefill?.request_type || "general_support") {
  const warehouse = props.warehouse?.data ?? props.warehouse;
  const labs = props.established_laboratories;
  const prepared = props.prefill?.invitation;
  const prior = props.prefill?.correction;
  const selectedLab = prepared ? null : props.prefill?.lab ? labs.find(lab => lab.id === props.prefill.lab) : labs.length === 1 ? labs[0] : null;
  const details = buildDefaultDetails();
  if (type === "analysis_request" && props.prefill?.details) {
    Object.assign(details, props.prefill.details);
    if (prior) details.samples = (details.samples ?? []).map(row => ({ ...row }));
    details.requested_profiles = (details.requested_profiles ?? []).map(Number);
  }
  const referenceField = { certificate_support: "certificate_reference", document_request: "document_reference", billing_support: "invoice_reference" }[type];
  if (referenceField && props.prefill?.reference) details[referenceField] = props.prefill.reference;
  return {
    request_type: type,
    invitation: prepared || (!labs.length && !props.prefill?.lab && props.invitations.length === 1 ? props.invitations[0].token : ""),
    destination_lab_id: prior ? props.prefill.lab : selectedLab?.id || null,
    title: type === "complaint" && props.prefill?.title === "Registar reclamação" ? "" : props.prefill?.title || "",
    complaint_category: "other",
    subject_reference: type === "complaint" ? props.prefill?.reference || "" : "",
    subject_request_id: props.prefill?.about?.id || null,
    expected_outcome: "",
    attachment_files: [],
    description: "",
    email: prior?.email || warehouse?.email || "",
    contact: prior?.contact || warehouse?.primary_phone || warehouse?.alternative_phone || "",
    category_id: prior?.category_id ?? null,
    priority: prior?.priority ?? "normal",
    preferred_date: prior?.preferred_date ?? "",
    details,
  };
}

const form = useForm(initialFormData());
const { fileError } = useComplaintFiles(form);
const reviewing = ref(false);
const complaint = computed(() => form.request_type === "complaint");
const analysis = computed(() => form.request_type === "analysis_request");
const choices = computed(() => analysisChoices(form.details, {
  products: props.products, matrixes: props.matrixes, profiles: props.analysis_profiles, profileDetails: props.profile_details,
}));
const correction = computed(() => props.prefill?.correction);
const destinationName = computed(() => correction.value?.lab_name || (form.invitation
  ? props.invitations.find(item => item.token === form.invitation)?.lab_name
  : props.established_laboratories.find(item => item.id === form.destination_lab_id)?.name));
const hasDestinations = computed(() => Boolean(correction.value) || props.established_laboratories.length > 0 || props.invitations.length > 0);
const origin = ref(props.prefill?.about ?? null);
const reviewDestination = ref(false);
const recipientConfirmed = ref(false);
function destinationLab() {
  return form.invitation ? props.invitations.find(item => item.token === form.invitation)?.lab_id : form.destination_lab_id;
}
function chooseOrigin(item) {
  if (!form.title.trim() || form.title === origin.value?.title) form.title = item?.title ?? "";
  origin.value = item;
  form.subject_request_id = item?.id ?? null;
  form.clearErrors("subject_request_id", "title");
}
const selectedDestination = computed({
  get: () => form.invitation ? `invitation:${form.invitation}` : form.destination_lab_id ? `lab:${form.destination_lab_id}` : "",
  set: (value) => {
    const previousLab = destinationLab() || (form.subject_request_id ? props.prefill.lab : null);
    form.invitation = value.startsWith("invitation:") ? value.slice(11) : "";
    form.destination_lab_id = value.startsWith("lab:") ? Number(value.slice(4)) : null;
    if (previousLab !== destinationLab()) {
      if (form.subject_request_id) chooseOrigin(null);
      if (form.request_type === "complaint" && previousLab && (form.description || form.attachment_files.length || form.expected_outcome || form.subject_reference)) {
        reviewDestination.value = true;
        recipientConfirmed.value = false;
      }
    }
    form.clearErrors("invitation", "destination_lab_id");
  },
});
async function loadOrigins(search) {
  const laboratory = destinationLab();
  if (!laboratory) return [];
  const response = await fetch(route("portal.requests.complaint.origins", { laboratory, search }), { headers: { Accept: "application/json" } });
  if (!response.ok) throw new Error("Unable to load previous requests");
  return (await response.json()).map(item => ({
    value: item.id, label: item.reference || "REQ-" + item.id,
    optionDetail: [item.title, item.submitted_at && formatDate(item.submitted_at), item.active_complaint && "Reclamação em curso"].filter(Boolean).join(" · "),
    item,
  }));
}
const requests = computed(() => props.record.data.map(request => ({ ...request, lines: requestDetailLines(request.extra_data ?? {}) })));
const selectedService = computed(() => props.service_catalog.find((service) => service.type === form.request_type));
const editingSelection = ref(false);
const prefilled = computed(() => analysis.value && (props.prefill.invitation || props.prefill.repeat_reference));
const compactSelection = computed(() => Boolean(prefilled.value && choices.value.reusable && destinationName.value
  && !editingSelection.value && !Object.keys(form.errors).some(key => /^(invitation|destination_lab_id|request_type|details\.(product|matrix|requested_profiles))/.test(key))));
const requestTitle = computed(() => analysis.value ? analysisTitle(form.details, form.title, selectedService.value?.title) : form.title);
const totalRecords = computed(() => props.record?.meta?.total ?? requests.value.length);
const metrics = computed(() => [
  { label: "Pedidos", value: totalRecords.value },
  { label: "Pendentes", value: props.status_counts.pending },
  { label: "Em tratamento", value: props.status_counts.in_progress },
  { label: "Concluídos", value: props.status_counts.completed },
]);
const confirmation = ref(null);
const actionForm = useForm({ end_delivery_after: null });

function confirmAction() {
  const pending = confirmation.value;
  if (!pending || actionForm.processing) return;
  const options = { preserveScroll: true, onSuccess: () => { confirmation.value = null; } };
  actionForm.end_delivery_after = pending.completion?.count ?? null;
  if (pending.complete) {
    actionForm.post(route("portal.request.markAsDone", pending.id), options);
  } else {
    actionForm.delete(route("portal.request.destroy", pending.id), options);
  }
}

const cleanFilters = computed(() => Object.fromEntries(
  Object.entries(filters).filter(([, value]) => value !== "" && value !== null && value !== undefined),
));
const exportUrl = computed(() => route("portal.request.export", cleanFilters.value));

const applyFilters = debounce(() => {
  router.get(route("portal.requests.index"), cleanFilters.value, {
    preserveState: true,
    preserveScroll: true,
    replace: true,
  });
}, 350);
watch(() => filters.status_filter, value => {
  if (value === "reply") filters.request_type = "";
});
watch(filters, applyFilters);
onUnmounted(() => applyFilters.cancel());

function openRequestPanel(type = form.request_type) {
  applyFilters.cancel();
  const priorTitle = selectedService.value?.title;
  if (form.request_type !== type) {
    form.request_type = type;
    handleRequestTypeChange();
  }
  if (!form.title || form.title === priorTitle) {
    form.title = type === "complaint" ? "" : props.service_catalog.find((service) => service.type === type)?.title || "";
  }

  form.clearErrors();
  isPanelOpen.value = true;
}

function closeRequestPanel() {
  if (correction.value) {
    router.visit(route("portal.requests.conversation", correction.value.id), { replace: true });
    return;
  }
  reviewing.value = false;
  isPanelOpen.value = false;
  form.clearErrors();
  if (props.prefill.open_form) {
    router.replace({ url: route("portal.requests.index", cleanFilters.value), preserveState: true, preserveScroll: true });
  }
}

function resetFilters() {
  filters.search = "";
  filters.status_filter = "";
  filters.request_type = "";
}

function handleRequestTypeChange() {
  reviewing.value = false;
  if (!form.title || props.service_catalog.some(service => service.title === form.title)) {
    form.title = complaint.value ? "" : selectedService.value?.title ?? "";
  }
  form.priority = "normal";
  if (!complaint.value) {
    form.attachment_files = [];
    if (form.subject_request_id) chooseOrigin(null);
    reviewDestination.value = false;
    recipientConfirmed.value = false;
  }
  const detailErrors = Object.keys(form.errors).filter(key => key.startsWith("details."));
  if (detailErrors.length) form.clearErrors(...detailErrors);
}

function setReview(value) {
  reviewing.value = value;
  nextTick(() => document.getElementById(value ? "review-heading" : correction.value ? "portal-request-form" : compactSelection.value ? "analysis-summary" : "portal-service-invitation")?.focus());
}

function focusRequestError() {
  nextTick(() => {
    const row = Object.keys(form.errors)[0]?.match(/^details\.samples\.(\d+)/)?.[1];
    const target = row != null && document.getElementById("sample-row-" + row);
    (target || document.getElementById("request-error"))?.focus();
  });
}

let complaintSubmission = null;
function submitRequest() {
  if (form.processing || !selectedDestination.value || !hasDestinations.value) return;
  if (analysis.value && !reviewing.value) {
    form.clearErrors();
    const issue = analysisIssue(form, choices.value, props.packaging_categories);
    if (issue) {
      form.setError(...issue);
      focusRequestError();
      return;
    }
    setReview(true);
    return;
  }
  if (complaint.value && reviewDestination.value && !recipientConfirmed.value) {
    form.setError("recipient", "Confirme o novo laboratório antes de enviar a reclamação.");
    focusRequestError();
    return;
  }
  if (complaint.value && fileError.value) {
    form.setError("attachment_files", fileError.value);
    focusRequestError();
    return;
  }
  if (complaint.value) complaintSubmission ??= globalThis.crypto?.randomUUID?.();
  form.transform(({ invitation, destination_lab_id, complaint_category, subject_reference, subject_request_id, expected_outcome, attachment_files, ...data }) => ({
    ...data,
    ...(complaint.value && { complaint_submission: complaintSubmission, complaint_category, subject_reference, subject_request_id, expected_outcome, attachment_files, preferred_date: null, category_id: null }),
    ...(correction.value ? { revision: correction.value.revision } : { invitation, destination_lab_id }),
    title: requestTitle.value,
    description: analysis.value ? null : data.description,
    details: detailsForService(data.request_type, data.details),
  }));
  const options = {
    preserveScroll: "errors",
    onSuccess: () => { complaintSubmission = null; isPanelOpen.value = false; },
    onNetworkError: () => {
      form.setError("request", "Falha de ligação. Os dados foram mantidos. Volte a enviar quando recuperar a ligação.");
      focusRequestError();
      return false;
    },
    onHttpException: response => {
      form.setError("request", response.status === 413 ? "Os ficheiros excedem o limite de envio. Reduza o tamanho dos documentos." : "Não foi possível enviar. Confirme se a sessão ainda está activa.");
      focusRequestError();
      return false;
    },
    onError: () => {
      reviewing.value = false;
      focusRequestError();
    },
  };
  if (correction.value) {
    form.patch(route("portal.requests.revise", correction.value.id), options);
  } else {
    form.post(route("portal.request.store"), options);
  }
}

function priorityLabel(priority) {
  return { low: "Baixa", normal: "Normal", high: "Alta" }[priority] || "Normal";
}

function typeLabel(type) {
  return props.service_catalog.find(service => service.type === type)?.label || "Serviço";
}

function responseTime(value) {
  if (!Number.isFinite(value)) {
    return "Aguarda resposta";
  }

  return new Intl.NumberFormat("pt-AO", { style: "unit", unit: value >= 24 ? "day" : "hour", maximumFractionDigits: 1 })
    .format(value >= 24 ? value / 24 : value);
}

</script>

<template>
  <div class="space-y-6">
    <PageHeader title="Pedidos do cliente">
      <template #actions>
        <a :href="exportUrl" class="ds-button ds-button-secondary"><ArrowDownTrayIcon class="h-4 w-4" />Exportar CSV</a>
        <button type="button" class="ds-button ds-button-primary" @click="openRequestPanel()"><PlusIcon class="h-4 w-4" />Novo pedido</button>
      </template>
    </PageHeader>

    <PreparedAnalysisRequests :requests="prepared_requests" />
    <dl class="pl-cells">
      <div v-for="metric in metrics" :key="metric.label" class="pl-cell">
        <dt class="pl-k pl-muted">{{ metric.label }}</dt>
        <dd class="pl-cell-value">{{ metric.value }}</dd>
      </div>
    </dl>

    <form role="search" aria-label="Filtrar pedidos" class="grid items-end gap-3 sm:grid-cols-4" @submit.prevent="applyFilters.flush()">
      <div class="ds-field-group sm:col-span-2">
        <label for="portal-requests-search" class="ds-field-label">Procurar</label>
        <div class="relative">
          <MagnifyingGlassIcon class="pointer-events-none absolute left-3 top-3 h-4 w-4 text-[var(--pl-muted)]" aria-hidden="true" />
          <BaseInput id="portal-requests-search" v-model="filters.search" type="search" class="ds-field pl-10" maxlength="255" placeholder="Referência, título ou descrição" />
        </div>
      </div>
      <div class="grid grid-cols-2 gap-3 sm:col-span-2">
        <div class="ds-field-group min-w-0">
          <label for="portal-requests-status" class="ds-field-label">Estado</label>
          <BaseSelect id="portal-requests-status" v-model="filters.status_filter" class="ds-field">
            <option value="">Todos</option><option value="open">Em aberto</option><option value="unread">Mensagens por ler</option>
            <option value="reply">Reclamações a responder</option>
            <option v-for="(state, value) in requestStatuses" :key="value" :value="value">{{ state.label }}</option>
          </BaseSelect>
        </div>
        <div class="ds-field-group min-w-0">
          <label for="portal-requests-type" class="ds-field-label">Serviço</label>
          <BaseSelect id="portal-requests-type" v-model="filters.request_type" class="ds-field" :disabled="filters.status_filter === 'reply'">
            <option value="">{{ filters.status_filter === 'reply' ? 'Reclamações' : 'Todos' }}</option>
            <option v-for="service in service_catalog" :key="service.type" :value="service.type">{{ service.title }}</option>
          </BaseSelect>
        </div>
      </div>
    </form>
    <div class="grid items-start gap-6 xl:grid-cols-[minmax(0,1fr)_16rem]">
      <section class="ds-card min-w-0 overflow-hidden">
        <header class="flex min-h-12 flex-wrap items-center justify-between gap-2 border-b border-[var(--pl-line)] px-4">
          <h2 class="text-base font-bold">Histórico de pedidos</h2>
          <button v-if="Object.keys(cleanFilters).length" type="button" class="pl-acc min-h-12" @click="resetFilters">Limpar filtros</button>
        </header>

        <div v-if="requests.length" class="divide-y divide-[var(--ds-border)]">
          <article v-for="request in requests" :key="request.id" class="p-4 sm:p-5">
            <div class="flex flex-col gap-4">
              <div class="min-w-0 flex-1">
                <div class="flex flex-wrap items-center gap-2"><span class="font-mono text-xs font-bold text-[var(--ds-text-muted)]">{{ request.reference || `REQ-${request.id}` }}</span><StatusChip v-if="request.complaint" :tone="portalComplaintState(request.complaint).tone">{{ portalComplaintState(request.complaint).label }}</StatusChip><StatusChip v-else :tone="requestStatuses[request.status]?.tone">{{ requestStatuses[request.status]?.label ?? "Por confirmar" }}</StatusChip><span class="ds-chip">{{ typeLabel(request.request_type) }}</span><span class="ds-chip">Prioridade {{ priorityLabel(request.priority) }}</span></div>
                <h3 class="mt-3 break-words text-base font-bold text-[var(--ds-text)]">{{ request.title || "Pedido sem título" }}</h3>
                <p v-if="request.complaint" class="pl-acc mt-2 text-sm"><strong>{{ request.complaint.reference }}</strong> · {{ portalComplaintState(request.complaint).hint }}</p>
                <p v-if="request.lab_name" class="ds-copy mt-1 text-sm">Laboratório: {{ request.lab_name }}</p>
                <p class="ds-copy mt-1 max-w-3xl text-sm wrap-anywhere">{{ request.description }}</p>
                <p v-if="request.last_message_at" class="pl-muted mt-2 text-xs">Última mensagem · {{ formatDate(request.last_message_at, true) }}</p>
              </div>
              <div class="flex flex-wrap gap-2">
                <Link v-if="!$page.props.impersonation && canPrintSampleLabels(request)" :href="route('portal.requests.labels', request.id)" class="ds-button ds-button-secondary">
                  <Printer aria-hidden="true" />Imprimir etiquetas
                </Link>
                <Link v-if="request.can_contact && request.intake?.awaiting_correction" :href="route('portal.requests.index', { revise: request.id })" class="ds-button ds-button-secondary">Corrigir dados</Link>
                <Link v-else-if="request.can_contact && request.intake" :href="route('portal.requests.index', { repeat: request.id })" class="ds-button ds-button-secondary">Repetir análises</Link>
                <Link v-if="request.can_contact && request.lab_name" :href="route('portal.requests.conversation', request.id)" class="ds-button ds-button-primary">
                  <MessagesSquare aria-hidden="true" />{{ request.unread_messages ? `Por ler (${request.unread_messages})` : request.complaint ? 'Acompanhar reclamação' : 'Conversa' }}
                </Link>
                <button v-if="request.request_type !== 'complaint' && !['completed', 'cancelled'].includes(request.status) && request.intake?.can_complete !== false" type="button" class="ds-button ds-button-secondary"
                  @click="confirmation = { ...request, complete: true, completion: requestCompletion(request.intake) }">
                  <CheckCircleIcon class="size-4" aria-hidden="true" />{{ requestCompletion(request.intake).action }}
                </button>
                <button v-if="request.request_type !== 'complaint' && !['completed', 'cancelled'].includes(request.status) && request.intake?.can_cancel !== false" type="button" class="ds-button ds-button-secondary"
                  @click="confirmation = { ...request, complete: false }"><XMarkIcon class="size-4" aria-hidden="true" />Cancelar pedido</button>
              </div>
            </div>

            <p v-if="request.intake && (request.intake.approved_at || request.intake.received)" class="mt-3 text-sm font-medium">
              {{ request.intake.approved_at ? 'Pedido aprovado · ' : '' }}{{ intakeSummary(request.intake) }}
            </p>
            <details class="mt-3"><summary class="cursor-pointer py-3 text-sm font-semibold text-[var(--pl-accent-text)]">Dados do pedido</summary>
            <dl class="grid gap-4 sm:grid-cols-2">
              <div><dt class="ds-field-label">Submetido</dt><dd class="mt-2 text-sm font-bold text-[var(--ds-text)]">{{ formatDate(request.submitted_at || request.created_at, true) }}</dd></div>
              <div><dt class="ds-field-label">Data preferencial</dt><dd class="mt-2 text-sm font-bold text-[var(--ds-text)]">{{ formatDate(request.preferred_date) }}</dd></div>
              <div><dt class="ds-field-label">Contacto</dt><dd class="mt-2 break-words text-sm font-bold text-[var(--ds-text)]">{{ request.contact || request.email || "Não indicado" }}</dd></div>
              <div><dt class="ds-field-label">Tempo de resposta</dt><dd class="mt-2 text-sm font-bold text-[var(--ds-text)]">{{ responseTime(request.response_time) }}</dd></div>
            </dl>

            <div v-if="request.lines.length" class="mt-4 border-l-2 border-[rgb(var(--primary-300-rgb))] pl-4"><p class="ds-field-label">Dados técnicos</p><ul class="mt-2 grid gap-x-5 gap-y-1 text-sm font-semibold text-[var(--ds-text-muted)] sm:grid-cols-2"><li v-for="line in request.lines" :key="line">{{ line }}</li></ul></div>
            </details>
          </article>
        </div>
        <div v-else class="ds-empty-state m-5 py-12 text-center sm:m-6"><DocumentTextIcon class="mx-auto h-9 w-9 text-[var(--ds-text-soft)]" /><h3 class="mt-3 text-sm font-bold text-[var(--ds-text)]">Sem pedidos encontrados</h3><p class="ds-copy mx-auto mt-1 max-w-md text-sm">Ajuste os filtros ou registe um novo pedido.</p><button type="button" class="ds-button ds-button-primary mt-5" @click="openRequestPanel()"><PlusIcon class="h-4 w-4" />Novo pedido</button></div>
        <Pagination v-if="record.meta" v-bind="record.meta" />
      </section>
      <aside aria-labelledby="request-services">
        <h2 id="request-services" class="pl-d3 border-b border-[var(--pl-line)] pb-3">Serviços disponíveis</h2>
        <button v-for="service in service_catalog" :key="service.type" type="button"
          class="portal-shortcut w-full justify-between text-left" @click="openRequestPanel(service.type)">
          {{ service.title }}<PlusIcon aria-hidden="true" class="size-4 shrink-0" />
        </button>
      </aside>
    </div>

    <ConfirmDialog v-if="confirmation" :title="confirmation.completion?.question ?? 'Cancelar este pedido?'"
      :description="confirmation.completion?.description ?? (confirmation.intake ? 'O laboratório deixará de aguardar as amostras e o pedido será retirado do histórico activo.' : 'O pedido será retirado do histórico activo.')"
      :variant="confirmation.complete && !confirmation.completion?.count ? 'success' : 'danger'" :disabled="actionForm.processing" keep-open-on-confirm
      :confirm="confirmation.completion?.action ?? 'Cancelar pedido'" cancel="Voltar"
      @confirmed="confirmAction" @canceled="confirmation = null; actionForm.clearErrors()">
      <p class="mt-3 break-words text-sm font-semibold">{{ confirmation.reference || 'REQ-' + confirmation.id }} · {{ confirmation.title }}</p>
      <p v-if="actionForm.hasErrors" class="ds-field-error" role="alert">{{ Object.values(actionForm.errors)[0] }}</p>
    </ConfirmDialog>

    <SlideOver v-if="isPanelOpen" :disabled="form.processing" :size="['analysis_request', 'collection_request'].includes(form.request_type) ? 'wide' : 'narrow'" :title="complaint ? 'Apresentar reclamação' : correction ? 'Corrigir pedido' : prefilled ? (prefill.invitation ? 'Completar pedido' : 'Repetir análises') : 'Novo pedido'"
      :description="correction ? correction.reference + ' · ' + correction.lab_name : prefilled ? 'Confirme as análises e indique os dados das amostras.' : selectedService?.description || 'Descreva o pedido para a equipa do laboratório.'" @close="closeRequestPanel">
      <template #content>
        <form id="portal-request-form" tabindex="-1" @submit.prevent="submitRequest">
          <p v-if="form.hasErrors" id="request-error" tabindex="-1" class="ds-field-error m-5" role="alert">{{ Object.values(form.errors)[0] }}</p>
          <Link v-if="form.errors.complaint_submission" class="ds-link mx-5" :href="route('portal.requests.index', { request_type: 'complaint' })">Consultar reclamações</Link>
          <Link v-if="correction && form.errors.revision" class="ds-link mx-5" :href="route('portal.requests.conversation', correction.id)">Consultar pedido actualizado</Link>
          <section v-if="reviewing" class="space-y-5 p-5 sm:p-6" aria-labelledby="review-heading">
            <div>
              <p class="pl-k pl-muted">Confirmar envio</p>
              <h2 id="review-heading" tabindex="-1" class="pl-d3 mt-2">Rever pedido para {{ destinationName }}</h2>
              <p class="mt-2 text-sm font-medium wrap-anywhere">{{ requestTitle }} · Prioridade {{ priorityLabel(form.priority) }}</p>
              <p v-if="correction" class="ds-copy mt-2 text-sm">A correcção mantém a referência e a conversa. O laboratório verá a nova versão para aprovação.</p>
              <p v-else class="ds-copy mt-2 text-sm">O laboratório vai confirmar o pedido antes de registar a recepção das amostras.</p>
            </div>
            <div class="grid gap-4 border-y border-[var(--pl-line)] py-4 text-sm sm:grid-cols-2">
              <div><p class="ds-field-label">Produto e matriz</p>
                <p class="mt-1 font-semibold">{{ [choices.product?.name || form.details.product_name, choices.matrix?.description || form.details.matrix].filter(Boolean).join(' · ') || 'A confirmar com a equipa' }}</p>
              </div>
              <div><p class="ds-field-label">Entrega</p>
                <p class="mt-1 font-semibold">{{ form.details.collection_required ? 'Recolha solicitada ao laboratório' : 'Entrega pelo cliente' }}</p>
                <p v-if="form.preferred_date" class="mt-1">{{ formatDate(form.preferred_date) }}</p>
              </div>
              <div class="sm:col-span-2"><p class="ds-field-label">Perfis de análise</p>
                <p class="mt-1 font-semibold">{{ choices.selected.map(item => item.name).join(' · ') }}</p>
                <p v-if="choices.parameters.length" class="ds-copy mt-2">{{ choices.parameters.map(item => item.name).join(' · ') }}</p>
              </div>
            </div>
            <div>
              <h3 class="font-semibold">Amostras a enviar · {{ form.details.samples.length || 1 }}</h3>
              <SampleList v-slot="{ sample, index }" :samples="form.details.samples.length ? form.details.samples : [form.details]">
                <div class="py-3">
                  <strong class="mr-2">{{ index + 1 }}. {{ sample.sample_name || form.details.product_name || 'Amostra' }}</strong>
                  {{ [sample.lot && 'Lote ' + sample.lot, sample.quantity, sample.packaging || form.details.packaging].filter(Boolean).join(' · ') }}
                  <p v-if="form.details.samples.length && sample.notes" class="ds-copy mt-1">{{ sample.notes }}</p>
                </div>
              </SampleList>
              <p v-if="form.details.notes" class="mt-2 whitespace-pre-wrap text-sm wrap-anywhere">{{ form.details.notes }}</p>
            </div>
            <p class="ds-copy border-t border-[var(--pl-line)] pt-4 text-sm wrap-anywhere">{{ form.email }} · {{ form.contact }}</p>
          </section>
          <div v-show="!reviewing">
            <template v-if="correction">
              <div v-if="!correction.feedback" class="mx-5 my-4 border-l-2 border-[var(--pl-accent)] pl-3 text-sm">Actualize os dados antes da aprovação. A equipa verá a alteração na conversa.</div>
            </template>
            <div v-else-if="compactSelection" id="analysis-summary" tabindex="-1" class="space-y-2 border-b border-[var(--pl-line)] p-5 text-sm wrap-anywhere sm:px-6">
              <p class="pl-muted">{{ destinationName }} · {{ prefill.repeat_reference || 'Pedido preparado pelo laboratório' }}</p>
              <h2 class="pl-d3">{{ choices.product.name }} <span class="pl-muted text-sm font-normal">· {{ choices.matrix.description }}</span></h2>
              <p>{{ choices.selected.map(item => item.name).join(' · ') }}</p>
              <div class="flex flex-wrap items-center justify-between gap-2">
                <strong>{{ choices.selected.length }} {{ choices.selected.length === 1 ? 'perfil' : 'perfis' }} · {{ choices.parameters.length }} {{ choices.parameters.length === 1 ? 'parâmetro' : 'parâmetros' }}</strong>
                <button type="button" class="ds-link min-h-10" @click="editingSelection = true">Alterar selecção</button>
              </div>
            </div>
            <div v-else class="space-y-3 p-5 sm:p-6">
              <p v-if="analysis && prefill.invitation && form.invitation === prefill.invitation" class="border-l-2 border-[var(--pl-accent)] pl-3 text-sm">
                {{ destinationName }} preparou este pedido. Confirme a selecção e indique os dados das amostras.
              </p>
              <p v-if="analysis && prefill.repeat_reference" class="border-l-2 border-[var(--pl-accent)] pl-3 text-sm">
                Perfis de {{ prefill.repeat_reference }}. Indique os dados das novas amostras e confirme a selecção.
              </p>
              <label for="portal-service-invitation" class="ds-field-group">
                <span class="ds-field-label">Laboratório destinatário</span>
                <BaseSelect id="portal-service-invitation" v-model="selectedDestination" class="ds-field" :disabled="!hasDestinations" :aria-invalid="Boolean(form.errors.invitation || form.errors.destination_lab_id)" aria-describedby="portal-invitation-help">
                  <option value="">Seleccione um laboratório</option>
                  <optgroup v-if="established_laboratories.length" label="Laboratórios com histórico nesta conta">
                    <option v-for="laboratory in established_laboratories" :key="laboratory.id" :value="`lab:${laboratory.id}`">{{ laboratory.name }}</option>
                  </optgroup>
                  <option v-for="invitation in invitations" :key="invitation.token" :value="`invitation:${invitation.token}`">{{ invitation.product_name || 'Convite' }} · {{ invitation.lab_name }} · válido até {{ formatDate(invitation.expires_at) }}</option>
                </BaseSelect>
              </label>
              <p id="portal-invitation-help" class="ds-copy text-sm">{{ hasDestinations ? "Só o laboratório seleccionado receberá o pedido." : "Esta conta ainda não tem laboratórios associados nem convites disponíveis. Peça ao laboratório um convite para iniciar o contacto." }}</p>
              <p v-if="form.errors.invitation || form.errors.destination_lab_id" class="ds-field-error" role="alert">{{ form.errors.invitation || form.errors.destination_lab_id }}</p>
              <template v-if="complaint">
                <label v-if="reviewDestination && destinationName" class="flex items-start gap-3 text-sm leading-6">
                  <CheckboxInput v-model="recipientConfirmed" class="ds-checkbox mt-1 shrink-0" @update:model-value="form.clearErrors('recipient')" />
                  <span>O destinatário mudou. Confirmo que o relato e os documentos se destinam a <strong>{{ destinationName }}</strong>.</span>
                </label>
                <div v-if="origin && form.subject_request_id" class="grid min-w-0 gap-2 border-l-2 border-[var(--pl-accent)] pl-3 text-sm wrap-anywhere">
                  <div class="flex flex-wrap items-center justify-between gap-2">
                    <span>Sobre o pedido <strong>{{ origin.reference || 'REQ-' + origin.id }}</strong> · {{ origin.title }}</span>
                    <button type="button" class="ds-link min-h-10" @click="chooseOrigin(null)">Desassociar</button>
                  </div>
                  <p v-if="origin.active_complaint" class="leading-6">
                    Já há uma reclamação em curso sobre este pedido. Se for o mesmo assunto, continue a conversa em
                    <Link :href="route('portal.requests.conversation', origin.active_complaint.ticket_id)" class="ds-link">{{ origin.active_complaint.reference }} · {{ origin.active_complaint.title }}</Link>.
                  </p>
                </div>
                <Combobox v-else-if="destinationLab() && !$page.props.impersonation" :key="destinationLab()" title-label="Pedido de origem (opcional)" :load-options="loadOrigins"
                  placeholder="Pesquisar por referência, assunto ou lote" no-results-label="Sem pedidos correspondentes neste laboratório."
                  :has-error="Boolean(form.errors.subject_request_id)" :disable-input="form.processing" @update:model-value="chooseOrigin($event?.item ?? null)" />
                <p v-if="form.errors.subject_request_id" role="alert" class="ds-field-error">{{ form.errors.subject_request_id }}</p>
              </template>
            </div>
            <div v-if="!hasDestinations" class="space-y-4 p-5 text-sm sm:p-6">
              <h3 class="pl-d3">Como obter um convite</h3>
              <p>Indique à equipa o e-mail desta conta para que possa enviar o convite. Quando o receber, volte a abrir o formulário.</p>
              <strong class="block select-all wrap-anywhere">{{ (warehouse?.data ?? warehouse)?.email }}</strong>
              <Link :href="route('portal.faqs')" class="ds-link">Perguntas frequentes</Link>
            </div>
            <PortalRequestForm v-else :form="form" :compact-selection="compactSelection" :correcting="Boolean(correction)" :feedback="correction?.feedback" :services="service_catalog" :categories="request_categories" :profiles="analysis_profiles" :profile-details="profile_details" :products="products" :matrixes="matrixes" :packaging-categories="packaging_categories" :warehouse="props.warehouse?.data ?? props.warehouse" @request-type-change="handleRequestTypeChange" />
          </div>
        </form>
      </template>
      <template #action_buttons>
        <div class="flex flex-wrap justify-end gap-2">
          <button v-if="reviewing" type="button" class="ds-button ds-button-secondary" :disabled="form.processing" @click="setReview(false)">Editar dados</button>
          <button v-else type="button" class="ds-button ds-button-secondary" :disabled="form.processing" @click="closeRequestPanel">Fechar</button>
          <button v-if="hasDestinations" type="submit" form="portal-request-form" class="ds-button ds-button-primary" :disabled="form.processing || !selectedDestination || !hasDestinations">{{ form.processing ? "A submeter..." : analysis && !reviewing ? "Rever pedido" : correction ? "Enviar correcção" : complaint ? "Enviar reclamação" : "Submeter pedido" }}</button>
        </div>
      </template>
    </SlideOver>
  </div>
</template>
