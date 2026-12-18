<script setup>
import ArchiveMutationFeedback from '@/Components/archive-mutation-feedback.vue';
import { useRecordArchive } from '@/Composables/useRecordArchive';
import Layout from "@/Shared/Layouts/Layout.vue";
import RecordsTable from '@/Components/records-table.vue';
import confirmDialog from "@/Components/confirm-dialog.vue";
import InvoicePaymentDialog from '@/Components/documents/InvoicePaymentDialog.vue';
import { ref, computed } from "vue";
import { router, Link } from "@inertiajs/vue3";
import { trans } from 'laravel-vue-i18n';
import { usePermission } from '@/Composables/usePermissions'
import { commercialDocumentThemeClasses } from "@/Composables/useCommercialDocumentTheme";
import { Eye as EyeIcon, Banknote } from "@lucide/vue";
import ModuleHero from '@/Components/base/ModuleHero.vue'

const { hasPermission } = usePermission();

const invoiceFilterOptions = [
  {
    id: null,
    label: 'gestlab.general.labels.invoices.filters.all',
  },
  {
    id: 'unpaid',
    label: 'gestlab.general.labels.invoices.filters.unpaid',
  },
  {
    id: 'paid',
    label: 'gestlab.general.labels.invoices.filters.paid',
  },
  {
    id: 'trashed',
    label: 'gestlab.filter.excluded',
  },
];


const props = defineProps({
    record: Object,
    fields: Array,
    model: String,
    abilities: Array,
    query: Object,
    slideOverEdit: {
      type: Boolean,
      default: false
    }
});

defineOptions({
  layout: Layout
});

const paymentRecord = ref(null);

function recordPayment(invoice) {
  if (invoice.payment_status === 'unpaid' && !invoice.deleted && hasPermission('edit_invoices') && !archive.processing.value) {
    paymentRecord.value = invoice;
  }
}

const actionId = ref(null);


const confirmationDialogTitle = computed(() => {
  return trans('gestlab.actions.confirmation_dialog_title.' + actionId.value);
})


const confirmationDialogDescription = computed(() => {
  return trans('gestlab.actions.confirmation_dialog_description.' + actionId.value);
})


const actions = computed(() => [
  { id: null, label: 'gestlab.actions.bulk_actions_text' },
  ...(hasPermission('delete_invoices') ? [{ id: 'delete', label: 'gestlab.actions.delete' }] : []),
  ...(hasPermission('restore_invoices') ? [{ id: 'restore', label: 'gestlab.actions.restore' }] : []),
]);

const handleEdit = () => {
  router.get(route('invoices.create'));
}

const showDeleteConfirmation = ref(false);


const pendingIDs = ref([]);
const archive = useRecordArchive({
  destroyUrl: () => route('invoices.destroy'),
  restoreUrl: () => route('invoices.restore'),
  onSuccess: () => {
    pendingIDs.value = [];
    actionId.value = null;
    props.record.data.forEach(record => { record.selected = false; });
  },
});

function requestArchive(operation) {
  if (archive.processing.value || !['delete', 'restore'].includes(operation)
    || !hasPermission((operation === 'delete' ? 'delete_' : 'restore_') + 'invoices')) return;
  const ids = props.record.data.filter(record => record.selected).map(record => record.id);
  if (!ids.length) return;
  pendingIDs.value = [...ids];
  actionId.value = operation;
  showDeleteConfirmation.value = true;
}

function archiveRecord(operation, ids) {
  if (!hasPermission((operation === 'delete' ? 'delete_' : 'restore_') + 'invoices')) return;
  archive.submit(operation, ids);
}

function confirmAction() {
  if (archive.processing.value) return;
  showDeleteConfirmation.value = false;
  archiveRecord(actionId.value, pendingIDs.value);
}
</script>
<template>
<div class="pl-page space-y-6" :class="commercialDocumentThemeClasses">
<ModuleHero
  :eyebrow="$t('gestlab.general.labels.commercial_documents.commercial_area')"
  :title="$t('gestlab.general.labels.invoices.page_title')"
  :description="$t('gestlab.general.labels.invoices.index_description')"
/>

<ArchiveMutationFeedback :processing="archive.processing.value" :message="archive.message.value" :failed="archive.failed.value" @refresh="router.reload()" />
<records-table :action-processing="archive.processing.value" :archive-handler="archiveRecord" :record="props.record" :model="props.model" :abilities="props.abilities" :fields="props.fields" :slideOverEdit="props.slideOverEdit" :query="props.query" :filter-options="invoiceFilterOptions" :actions="actions" @execute-action="requestArchive" @create-record="handleEdit">
  <template v-slot:actions="id">
    <Link :href="route('invoices.show', { invoice: id.id })" class="ds-table-action" :aria-label="'Abrir factura ' + id.data.inv_no">
      <EyeIcon class="size-5" aria-hidden="true" />
    </Link>
    <button v-if="!id.data.deleted && id.data.payment_status === 'unpaid' && hasPermission('edit_invoices')" type="button"
      :disabled="archive.processing.value" class="ds-table-action" :aria-label="'Registar pagamento da factura ' + id.data.inv_no" @click="recordPayment(id.data)">
      <Banknote class="size-5" aria-hidden="true" />
    </button>
  </template>
</records-table>

<confirm-dialog @canceled="showDeleteConfirmation=false" @close="showDeleteConfirmation=false" @confirmed="confirmAction" v-if="showDeleteConfirmation" :title="confirmationDialogTitle" :description="confirmationDialogDescription" :confirm="trans('gestlab.general.buttons.yes')" :cancel="trans('gestlab.general.buttons.no')" />
<InvoicePaymentDialog v-if="paymentRecord" :invoice="paymentRecord" :open="true" @update:open="paymentRecord = null" />
</div>
</template>
