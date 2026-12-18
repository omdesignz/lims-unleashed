<script setup>
import { formatDate, requestStatuses } from "@/Utils/presentation.mjs";
import StatusChip from "@/Components/plano/StatusChip.vue";
import Pagination from "@/Components/pagination.vue";
import PageHeader from "@/Components/plano/PageHeader.vue";
import PortalRequestForm from "@/Components/portal/PortalRequestForm.vue";
import ConfirmDialog from "@/Components/confirm-dialog.vue";
import SlideOver from "@/Components/slide-over.vue";
import PortalLayout from "@/Shared/Layouts/PortalLayout.vue";
import { router, useForm } from "@inertiajs/vue3";
import {
  Download as ArrowDownTrayIcon,
  CircleCheck as CheckCircleIcon,
  FileText as DocumentTextIcon,
  Search as MagnifyingGlassIcon,
  Plus as PlusIcon,
  X as XMarkIcon,
} from "@lucide/vue";
import debounce from "lodash-es/debounce.js";
import { computed, onUnmounted, reactive, ref, watch } from "vue";

defineOptions({ layout: PortalLayout });

const props = defineProps({
  status_counts: { type: Object, required: true },
  invitations: { type: Array, default: () => [] },
  established_laboratories: { type: Array, default: () => [] },
  record: { type: Object, default: () => ({ data: [], meta: {} }) },
  request_categories: { type: Array, default: () => [] },
  service_catalog: { type: Array, default: () => [] },
  analysis_profiles: { type: Array, default: () => [] },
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
  request_type: props.query?.request_type || "",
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
  return {
    request_type: type,
    invitation: props.established_laboratories.length ? "" : props.invitations[0]?.token || "",
    destination_lab_id: props.established_laboratories[0]?.id || null,
    title: props.prefill?.title || "",
    description: "",
    email: warehouse?.email || "",
    contact: warehouse?.primary_phone || warehouse?.alternative_phone || "",
    category_id: null,
    priority: "normal",
    preferred_date: "",
    details: buildDefaultDetails(),
  };
}

const form = useForm(initialFormData());
const hasDestinations = computed(() => props.established_laboratories.length > 0 || props.invitations.length > 0);
const selectedDestination = computed({
  get: () => form.invitation ? `invitation:${form.invitation}` : form.destination_lab_id ? `lab:${form.destination_lab_id}` : "",
  set: (value) => {
    form.invitation = value.startsWith("invitation:") ? value.slice(11) : "";
    form.destination_lab_id = value.startsWith("lab:") ? Number(value.slice(4)) : null;
    form.clearErrors("invitation", "destination_lab_id");
  },
});
const requests = computed(() => props.record.data.map(request => ({ ...request, lines: requestDetailLines(request) })));
const selectedService = computed(() => props.service_catalog.find((service) => service.type === form.request_type));
const totalRecords = computed(() => props.record?.meta?.total ?? requests.value.length);
const metrics = computed(() => [
  { label: "Pedidos", value: totalRecords.value },
  { label: "Pendentes", value: props.status_counts.pending },
  { label: "Em tratamento", value: props.status_counts.in_progress },
  { label: "Concluídos", value: props.status_counts.completed },
]);
const confirmation = ref(null);
const actionForm = useForm({});

function confirmAction() {
  const pending = confirmation.value;
  if (!pending || actionForm.processing) return;
  const options = { preserveScroll: true, onSuccess: () => { confirmation.value = null; } };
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
    form.title = props.service_catalog.find((service) => service.type === type)?.title || "";
  }

  form.clearErrors();
  isPanelOpen.value = true;
}

function closeRequestPanel() {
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
  if (!form.title || props.service_catalog.some(service => service.title === form.title)) {
    form.title = selectedService.value?.title ?? "";
  }
  const items = form.details.items?.length ? form.details.items : [{ name: "", quantity: 1, lot: "" }];
  const samples = form.details.samples?.length ? form.details.samples : [];
  form.details = { ...buildDefaultDetails(), items, samples };
}

function submitRequest() {
  if (form.processing || !selectedDestination.value || !hasDestinations.value) return;
  form.transform((data) => ({
    ...data,
    details: {
      ...data.details,
      items: (data.details.items || []).filter((item) => item.name || item.lot),
      samples: (data.details.samples || []).filter(isMeaningfulBatchSample),
    },
  })).post(route("portal.request.store"), {
    preserveScroll: true,
    onSuccess: () => {
      const defaults = initialFormData();
      form.defaults(defaults);
      form.reset();
      closeRequestPanel();
    },
  });
}

function isMeaningfulBatchSample(sample) {
  return Boolean(sample?.sample_name || sample?.product_name || sample?.matrix || sample?.lot || sample?.packaging || sample?.quantity || sample?.notes);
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

function requestDetailLines(request) {
  const details = request.extra_data || {};
  const lines = [];

  if (details.sample_name) lines.push(`Amostra: ${details.sample_name}`);
  if (details.product_name) lines.push(`Produto: ${details.product_name}`);
  if (details.matrix) lines.push(`Matriz: ${details.matrix}`);
  if (details.lot) lines.push(`Lote: ${details.lot}`);
  if (details.document_type) lines.push(`Documento: ${details.document_type}`);
  if (details.document_reference) lines.push(`Referência: ${details.document_reference}`);
  if (details.invoice_reference) lines.push(`Facturação: ${details.invoice_reference}`);
  if (details.certificate_reference) lines.push(`Certificado: ${details.certificate_reference}`);
  if (details.collection_location) lines.push(`Local: ${details.collection_location}`);
  if (Array.isArray(details.requested_profiles) && details.requested_profiles.length) lines.push(`Perfis: ${details.requested_profiles.length}`);
  if (Number(details.sample_count) > 0) lines.push(`Amostras em lote: ${details.sample_count}`);
  if (Array.isArray(details.items) && details.items.length) lines.push(`Itens de colheita: ${details.items.length}`);

  return lines.slice(0, 6);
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
            <option value="">Todos</option><option value="open">Em aberto</option>
            <option v-for="(state, value) in requestStatuses" :key="value" :value="value">{{ state.label }}</option>
          </BaseSelect>
        </div>
        <div class="ds-field-group min-w-0">
          <label for="portal-requests-type" class="ds-field-label">Serviço</label>
          <BaseSelect id="portal-requests-type" v-model="filters.request_type" class="ds-field">
            <option value="">Todos</option>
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
            <div class="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
              <div class="min-w-0 flex-1">
                <div class="flex flex-wrap items-center gap-2"><span class="font-mono text-xs font-bold text-[var(--ds-text-muted)]">{{ request.reference || `REQ-${request.id}` }}</span><StatusChip :tone="requestStatuses[request.status]?.tone">{{ requestStatuses[request.status]?.label ?? "Por confirmar" }}</StatusChip><span class="ds-chip">{{ typeLabel(request.request_type) }}</span><span class="ds-chip">Prioridade {{ priorityLabel(request.priority) }}</span></div>
                <h3 class="mt-3 break-words text-base font-bold text-[var(--ds-text)]">{{ request.title || "Pedido sem título" }}</h3>
                <p v-if="request.lab_name" class="ds-copy mt-1 text-sm">Laboratório: {{ request.lab_name }}</p>
                <p class="ds-copy mt-1 max-w-3xl text-sm">{{ request.description }}</p>
              </div>
              <div class="flex flex-wrap gap-2">
                <button v-if="!['completed', 'cancelled'].includes(request.status)" type="button" class="ds-button ds-button-secondary"
                  @click="confirmation = { ...request, complete: true }"><CheckCircleIcon class="size-4" aria-hidden="true" />Concluir</button>
                <button v-if="request.status !== 'cancelled'" type="button" class="ds-button ds-button-secondary"
                  @click="confirmation = { ...request, complete: false }"><XMarkIcon class="size-4" aria-hidden="true" />Cancelar pedido</button>
              </div>
            </div>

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

    <ConfirmDialog v-if="confirmation" :title="confirmation.complete ? 'Concluir este pedido?' : 'Cancelar este pedido?'"
      :description="confirmation.complete ? 'O pedido ficará marcado como resolvido.' : 'O pedido será retirado do histórico activo.'"
      :variant="confirmation.complete ? 'success' : 'danger'" :disabled="actionForm.processing" keep-open-on-confirm
      :confirm="confirmation.complete ? 'Concluir pedido' : 'Cancelar pedido'" cancel="Voltar"
      @confirmed="confirmAction" @canceled="confirmation = null; actionForm.clearErrors()">
      <p class="mt-3 break-words text-sm font-semibold">{{ confirmation.reference }} · {{ confirmation.title }}</p>
      <p v-if="actionForm.hasErrors" class="ds-field-error" role="alert">{{ Object.values(actionForm.errors)[0] }}</p>
    </ConfirmDialog>

    <SlideOver v-if="isPanelOpen" :disabled="form.processing" title="Novo pedido" :description="selectedService?.description || 'Descreva a necessidade para triagem pela equipa do laboratório.'" @close="closeRequestPanel">
      <template #content>
        <form id="portal-request-form" @submit.prevent="submitRequest">
          <div class="space-y-3 p-5 sm:p-6">
            <label for="portal-service-invitation" class="ds-field-group">
              <span class="ds-field-label">Laboratório destinatário</span>
              <BaseSelect id="portal-service-invitation" v-model="selectedDestination" class="ds-field" :disabled="!hasDestinations" :aria-invalid="Boolean(form.errors.invitation || form.errors.destination_lab_id)" aria-describedby="portal-invitation-help">
                <option value="">Seleccione um laboratório</option>
                <optgroup v-if="established_laboratories.length" label="Laboratórios com histórico nesta conta">
                  <option v-for="laboratory in established_laboratories" :key="laboratory.id" :value="`lab:${laboratory.id}`">{{ laboratory.name }}</option>
                </optgroup>
                <option v-for="invitation in invitations" :key="invitation.token" :value="`invitation:${invitation.token}`">Convite · {{ invitation.lab_name }} · válido até {{ formatDate(invitation.expires_at) }}</option>
              </BaseSelect>
            </label>
            <p id="portal-invitation-help" class="ds-copy text-sm">{{ hasDestinations ? "O pedido será partilhado apenas com o laboratório seleccionado. Pode contactar novamente os laboratórios com histórico nesta conta; para um novo laboratório, utilize um convite." : "Esta conta ainda não tem laboratórios associados nem convites disponíveis. Peça ao laboratório um convite para iniciar o contacto." }}</p>
            <p v-if="form.errors.invitation || form.errors.destination_lab_id" class="ds-field-error" role="alert">{{ form.errors.invitation || form.errors.destination_lab_id }}</p>
          </div>
          <div v-if="form.errors.duplicate_submission" class="m-5 rounded-lg border border-rose-200 bg-rose-50 px-4 py-3 text-sm font-semibold text-rose-700 sm:m-6 dark:border-rose-400/20 dark:bg-rose-500/10 dark:text-rose-200">{{ form.errors.duplicate_submission }}</div>
          <PortalRequestForm :form="form" :services="service_catalog" :categories="request_categories" :profiles="analysis_profiles" :products="products" :matrixes="matrixes" :packaging-categories="packaging_categories" :warehouse="props.warehouse?.data ?? props.warehouse" @request-type-change="handleRequestTypeChange" />
        </form>
      </template>
      <template #action_buttons>
        <div class="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end"><button type="button" class="ds-button ds-button-secondary" :disabled="form.processing" @click="closeRequestPanel">Fechar</button><button type="submit" form="portal-request-form" class="ds-button ds-button-primary" :disabled="form.processing || !selectedDestination || !hasDestinations">{{ form.processing ? "A submeter..." : "Submeter pedido" }}</button></div>
      </template>
    </SlideOver>
  </div>
</template>
