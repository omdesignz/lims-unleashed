<script setup>
import ConfirmDialog from "@/Components/confirm-dialog.vue";
import PageHeader from "@/Components/plano/PageHeader.vue";
import StatusChip from "@/Components/plano/StatusChip.vue";
import { formatDate, requestStatuses } from "@/Utils/presentation.mjs";
import AnalysisSelection from "@/Components/portal/AnalysisSelection.vue";
import RecordSelect from "@/Components/plano/RecordSelect.vue";
import CustomerRequestForm from "@/Components/customer-requests/CustomerRequestForm.vue";
import RecordsTable from "@/Components/records-table.vue";
import SlideOver from "@/Components/slide-over.vue";
import { usePermission } from "@/Composables/usePermissions";
import Layout from "@/Shared/Layouts/Layout.vue";
import { Link, router, useForm } from "@inertiajs/vue3";
import {
  Plus as PlusIcon,
  MailPlus,
  MessagesSquare,
} from "@lucide/vue";
import { computed, ref } from "vue";
import { trans } from "laravel-vue-i18n";

defineOptions({
  layout: Layout,
});

const props = defineProps({
  record: {
    type: Object,
    default: () => ({ data: [], meta: {} }),
  },
  fields: {
    type: Array,
    default: () => [],
  },
  model: String,
  invitationCatalogue: Object,
  abilities: {
    type: Array,
    default: () => [],
  },
  query: {
    type: Object,
    default: () => ({}),
  },
  slideOverEdit: {
    type: Boolean,
    default: false,
  },
});

const { hasPermission } = usePermission();
const isPanelOpen = ref(false);
const showActionConfirmation = ref(false);
const selectedAction = ref(null);

const emptyForm = () => ({
  email: "",
  contact: "",
  description: "",
  category_id: null,
  customer_id: null,
  warehouse_id: null,
  id: null,
});

const form = useForm(emptyForm());
const invitationForm = useForm({ recipient_email: "", details: null });
const loadingCatalogue = ref(false);
const inviting = ref(false);
const filters = [
  { id: null, label: "gestlab.filter.filter" },
  { id: "unread", label: "Mensagens por ler" },
  { id: "complaints", label: "Reclamações" },
  { id: "review", label: "Análises por aprovar" },
  { id: "correction", label: "Aguarda o cliente" },
  { id: "receipt", label: "Amostras por receber" },
  { id: "trashed", label: "gestlab.filter.excluded" },
];

function prepareAnalysis(enabled) {
  invitationForm.clearErrors();
  invitationForm.details = enabled ? {
    product_id: null, requested_profiles: [], packaging_id: null, collection_required: false,
  } : null;
  if (!enabled || props.invitationCatalogue || loadingCatalogue.value) return;
  loadingCatalogue.value = true;
  router.reload({
    only: ["invitationCatalogue"],
    onFinish: () => { loadingCatalogue.value = false; },
  });
}

function issueInvitation() {
  if (invitationForm.processing) return;
  invitationForm.post(route("customerrequests.invitations.store"), {
    preserveScroll: true,
    onSuccess: () => invitationForm.reset(),
  });
}

const panelTitle = computed(() => form.id ? `Editar pedido #${form.id}` : "Novo pedido de cliente");
const panelDescription = computed(() => form.id
  ? "Actualize a classificação e os dados de contacto. O cliente, local e laboratório permanecem fixos."
  : "Registe uma nova necessidade para triagem comercial e laboratorial.");

const confirmationDialogTitle = computed(() => {
  return trans(`gestlab.actions.confirmation_dialog_title.${selectedAction.value}`);
});

const confirmationDialogDescription = computed(() => {
  return trans(`gestlab.actions.confirmation_dialog_description.${selectedAction.value}`);
});

const pageRecords = computed(() => props.record?.data || []);

const actions = [
  { id: null, label: "gestlab.actions.bulk_actions_text" },
  { id: "delete", label: "gestlab.actions.delete" },
  { id: "restore", label: "gestlab.actions.restore" },
];

function openCreatePanel() {
  form.defaults(emptyForm());
  form.reset();
  form.clearErrors();
  isPanelOpen.value = true;
}

function openEditPanel(data) {
  form.defaults({
    email: data.email || "",
    contact: data.contact || "",
    description: data.description || "",
    category_id: data.category_id ? { value: data.category_id, label: data.category } : null,
    customer_id: data.customer_id ? { value: data.customer_id, label: data.customer } : null,
    warehouse_id: data.warehouse_id ? { value: data.warehouse_id, label: data.warehouse } : null,
    id: data.id,
  });
  form.reset();
  form.clearErrors();
  isPanelOpen.value = true;
}

function closePanel() {
  isPanelOpen.value = false;
  form.clearErrors();
}

function submit() {
  const options = {
    preserveScroll: true,
    onSuccess: () => {
      closePanel();
      form.defaults(emptyForm());
      form.reset();
    },
  };

  if (form.id) {
    form.put(route("customerrequests.update", { request: form.id }), options);
    return;
  }

  form.post(route("customerrequests.store"), options);
}

function requestBulkAction(action) {
  selectedAction.value = action;
  showActionConfirmation.value = true;
}

function executeBulkAction() {
  const recordIds = pageRecords.value.filter((record) => record.selected).map((record) => record.id);

  if (!recordIds.length || !["delete", "restore"].includes(selectedAction.value)) {
    showActionConfirmation.value = false;
    return;
  }

  router.visit(
    route(`customerrequests.${selectedAction.value === 'delete' ? 'destroy' : 'restore'}`),
    {
      method: selectedAction.value === "delete" ? "delete" : "post",
      data: { recordIds },
      preserveScroll: true,
      onFinish: () => {
        showActionConfirmation.value = false;
        selectedAction.value = null;
      },
    },
  );
}
</script>

<template>
  <div class="pl-page space-y-6">
    <PageHeader :title="$t('gestlab.general.labels.customer_requests.page_title')" lede="Consulte os pedidos e responda aos clientes do laboratório activo.">
      <template #actions>
        <button v-if="hasPermission('add_customer_requests')" type="button" class="ds-button ds-button-secondary"
          :aria-expanded="inviting" aria-controls="service-invitation" @click="inviting = !inviting">
          <MailPlus aria-hidden="true" />Convidar cliente
        </button>
        <button
          v-if="hasPermission('add_customer_requests')"
          type="button"
          class="ds-button ds-button-primary"
          @click="openCreatePanel"
        >
          <PlusIcon class="h-4 w-4" />
          Novo pedido
        </button>
      </template>
    </PageHeader>

    <section v-if="hasPermission('add_customer_requests')" v-show="inviting" id="service-invitation" class="ds-panel p-5 sm:p-6" aria-labelledby="service-invitation-heading">
      <h2 id="service-invitation-heading" class="ds-heading text-base">Convidar cliente pelo portal</h2>
      <p class="ds-copy mt-1 text-sm">Convite de uso único, válido por 30 dias. O pedido fica privado neste laboratório.</p>
      <form class="mt-4 space-y-3" @submit.prevent="issueInvitation">
        <label class="ds-field-group" for="service-invitation-email">
          <span class="ds-field-label">Email da conta verificada do portal</span>
          <BaseInput id="service-invitation-email" v-model="invitationForm.recipient_email" type="email" required autocomplete="off" class="ds-field" :aria-invalid="Boolean(invitationForm.errors.recipient_email)" aria-describedby="service-invitation-error" />
        </label>
        <p v-if="invitationForm.errors.recipient_email" id="service-invitation-error" class="ds-field-error" role="alert">{{ invitationForm.errors.recipient_email }}</p>
        <label class="flex min-h-11 items-center gap-3 text-sm font-medium">
          <CheckboxInput :model-value="Boolean(invitationForm.details)" class="ds-checkbox" :disabled="invitationForm.processing" @update:model-value="prepareAnalysis" />
          Pré-preencher um pedido de análises
        </label>
        <div v-if="invitationForm.details" class="space-y-4 border-y border-[var(--pl-line)] py-5">
          <template v-if="invitationCatalogue">
            <AnalysisSelection :form="invitationForm" staff :profiles="invitationCatalogue.analysis_profiles"
              :profile-details="invitationCatalogue.profile_details" :products="invitationCatalogue.products" :matrixes="invitationCatalogue.matrixes" />
            <div class="grid items-center gap-4 sm:grid-cols-2">
              <RecordSelect v-model="invitationForm.details.packaging_id" :records="invitationCatalogue.packaging_categories" label="Embalagem sugerida"
                placeholder="Escolher embalagem" :error="invitationForm.errors['details.packaging_id']" />
              <label class="flex min-h-11 items-center gap-3 text-sm font-medium">
                <CheckboxInput v-model="invitationForm.details.collection_required" class="ds-checkbox" />Sugerir recolha pelo laboratório
              </label>
            </div>
            <p class="ds-copy text-sm">O cliente confirma a selecção e preenche os lotes, as quantidades e os dados de entrega no portal.</p>
          </template>
          <p v-else-if="loadingCatalogue" class="ds-copy text-sm" role="status">A carregar o catálogo…</p>
          <p v-else class="ds-field-error" role="alert">Não foi possível carregar o catálogo. <button type="button" class="ds-link" @click="prepareAnalysis(true)">Tentar de novo</button></p>
          <p v-if="invitationForm.errors.details" class="ds-field-error" role="alert">{{ invitationForm.errors.details }}</p>
        </div>
        <p v-if="invitationForm.recentlySuccessful" role="status" class="ds-copy">Convite disponível na conta do portal.</p>
        <button type="submit" class="ds-button ds-button-secondary" :disabled="invitationForm.processing || (invitationForm.details && (!invitationForm.details.product_id || !invitationForm.details.requested_profiles.length))" :aria-busy="invitationForm.processing">{{ invitationForm.processing ? "A emitir…" : "Emitir convite" }}</button>
      </form>
    </section>

    <RecordsTable
      :record="props.record"
      :model="props.model"
      :abilities="props.abilities"
      :fields="props.fields"
      :slide-over-edit="props.slideOverEdit"
      :query="props.query"
      :filter-options="filters"
      :actions="actions"
      :action-methods="{ delete: 'delete', restore: 'post' }"
      :create-action="false"
      @execute-action="requestBulkAction"
      @create-record="openCreatePanel"
      @slideover-on="openEditPanel"
    >
      <template #cell-description="{ data }">
        <div class="grid min-w-48 max-w-lg gap-1 whitespace-normal wrap-anywhere">
          <div class="flex flex-wrap items-center gap-2">
            <span class="pl-num text-xs">{{ data.reference || 'REQ-' + data.id }}</span>
            <StatusChip v-if="data.request_type === 'complaint'" tone="wait">Reclamação</StatusChip>
            <StatusChip v-else-if="requestStatuses[data.status]" :tone="requestStatuses[data.status].tone">{{ requestStatuses[data.status].label }}</StatusChip>
          </div>
          <strong v-if="data.title">{{ data.title }}</strong>
          <span :class="{ 'line-clamp-2': data.can_contact }">{{ data.description }}</span>
          <Link v-if="data.complaint?.url" :href="data.complaint.url" class="ds-link inline-flex min-h-10 items-center" @click.stop>
            Abrir reclamação {{ data.complaint.reference }}
          </Link>
          <Link v-if="data.can_contact && data.intake && hasPermission('add_samples') && ['pending', 'in_progress'].includes(data.status)"
            :href="route('vap_samples.review', data.id)" class="ds-link inline-flex min-h-10 items-center" @click.stop>
            {{ data.intake.awaiting_correction ? 'Aguarda correcção' : data.intake.received === data.intake.total ? 'Recepção concluída' : data.intake.approved_at ? 'Recepção · ' + data.intake.received + ' / ' + data.intake.total : 'Rever pedido de análises' }}
          </Link>
          <Link v-if="data.can_contact" :href="route('customerrequests.conversation', data.id)" class="ds-link inline-flex min-h-10 items-center gap-2" @click.stop>
            <MessagesSquare class="size-4 shrink-0" aria-hidden="true" />
            {{ data.unread_messages ? `Por ler (${data.unread_messages})` : 'Conversa com o cliente' }}
          </Link>
          <span v-if="data.last_message_at" class="pl-muted text-xs">Última mensagem · {{ formatDate(data.last_message_at, true) }}</span>
        </div>
      </template>
    </RecordsTable>

    <SlideOver
      v-if="isPanelOpen"
      :title="panelTitle"
      :description="panelDescription"
      @close="closePanel"
    >
      <template #content>
        <form id="customer-request-form" @submit.prevent="submit">
          <CustomerRequestForm :form="form" />
        </form>
      </template>

      <template #action_buttons>
        <div class="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
          <button type="button" class="ds-button ds-button-secondary" @click="closePanel">
            {{ $t('gestlab.general.buttons.cancel') }}
          </button>
          <button
            type="submit"
            form="customer-request-form"
            class="ds-button ds-button-primary"
            :disabled="form.processing || !form.isDirty"
          >
            {{ form.processing ? "A guardar..." : form.id ? "Guardar alterações" : "Registar pedido" }}
          </button>
        </div>
      </template>
    </SlideOver>

    <ConfirmDialog
      v-if="showActionConfirmation"
      :title="confirmationDialogTitle"
      :description="confirmationDialogDescription"
      :variant="selectedAction === 'restore' ? 'question' : 'danger'"
      confirm="Sim"
      cancel="Não"
      @canceled="showActionConfirmation = false"
      @confirmed="executeBulkAction"
    />
  </div>
</template>
