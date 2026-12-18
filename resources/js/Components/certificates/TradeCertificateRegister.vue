<script setup>
import ConfirmDialog from "@/Components/confirm-dialog.vue";
import PageHeader from "@/Components/plano/PageHeader.vue";
import ArchiveMutationFeedback from "@/Components/archive-mutation-feedback.vue";
import { useRecordArchive } from "@/Composables/useRecordArchive";
import RecordsTable from "@/Components/records-table.vue";
import { usePermission } from "@/Composables/usePermissions";
import { Link, router } from "@inertiajs/vue3";
import { FileCheck as DocumentCheckIcon } from "@lucide/vue";
import { formatDate } from "@/Utils/presentation.mjs";
import { trans } from "laravel-vue-i18n";
import { computed, ref } from "vue";

const props = defineProps({
  kind: { type: String, required: true, validator: (value) => ["import", "export"].includes(value) },
  record: { type: Object, default: () => ({ data: [], meta: {} }) },
  fields: { type: Array, default: () => [] },
  model: String,
  query: { type: [Object, Array], default: () => ({}) },
});

const { hasPermission } = usePermission();

const config = computed(() => props.kind === "import"
  ? {
      routePrefix: "importcertificates",
      routeParameter: "importcertificate",
      translationPrefix: "gestlab.general.labels.import_certificates",
      permissionKey: "import_certificates",
    }
  : {
      routePrefix: "exportcertificates",
      routeParameter: "exportcertificate",
      translationPrefix: "gestlab.general.labels.export_certificates",
      permissionKey: "export_certificates",
    });

const archived = computed(() => props.query.filter === "trashed");
const selectedAction = ref(null);
const pendingIDs = ref([]);
const showBulkConfirmation = ref(false);
const archive = useRecordArchive({
  destroyUrl: () => route(`${config.value.routePrefix}.destroy`),
  restoreUrl: () => route(`${config.value.routePrefix}.restore`),
  onSuccess: () => {
    pendingIDs.value = [];
    selectedAction.value = null;
    pageRecords.value.forEach(record => { record.selected = false; });
  },
});
const pageRecords = computed(() => props.record?.data || []);
const selectedRecordIds = computed(() => pageRecords.value.filter((record) => record.selected).map((record) => record.id));
const confirmationDialogTitle = computed(() => trans(`gestlab.actions.confirmation_dialog_title.${selectedAction.value}`));
const confirmationDialogDescription = computed(() => trans(`gestlab.actions.confirmation_dialog_description.${selectedAction.value}`));

const actions = computed(() => [
  { id: null, label: "gestlab.actions.bulk_actions_text" },
  ...(!archived.value && hasPermission(`delete_${config.value.permissionKey}`) ? [{ id: "delete", label: "gestlab.actions.delete" }] : []),
  ...(archived.value && hasPermission(`restore_${config.value.permissionKey}`) ? [{ id: "restore", label: "gestlab.actions.restore" }] : []),
]);

function createRecord() {
  router.get(route(`${config.value.routePrefix}.create`));
}

function prepareBulkAction(action) {
  if (archive.processing.value || !['delete', 'restore'].includes(action) || !selectedRecordIds.value.length
    || !hasPermission(`${action === 'delete' ? 'delete' : 'restore'}_${config.value.permissionKey}`)) return;
  pendingIDs.value = [...selectedRecordIds.value];
  selectedAction.value = action;
  showBulkConfirmation.value = true;
}

function resetBulkAction() {
  showBulkConfirmation.value = false;
  selectedAction.value = null;
}

function executeBulkAction() {
  if (archive.processing.value) return;
  showBulkConfirmation.value = false;
  archiveRecord(selectedAction.value, pendingIDs.value);
}

function archiveRecord(operation, ids) {
  if (!hasPermission(`${operation === 'delete' ? 'delete' : 'restore'}_${config.value.permissionKey}`)) return;
  archive.submit(operation, ids);
}
</script>

<template>
  <div class="pl-page space-y-6">
    <PageHeader :title="trans(`${config.translationPrefix}.page_title`)" :lede="trans(`${config.translationPrefix}.overview_description`)">
      <template #actions>
        <button v-if="hasPermission(`add_${config.permissionKey}`)" type="button" class="ds-button ds-button-primary" @click="createRecord">
          <DocumentCheckIcon class="h-4 w-4" />
          Novo certificado
        </button>
      </template>
    </PageHeader>

    <ArchiveMutationFeedback :processing="archive.processing.value" :message="archive.message.value" :failed="archive.failed.value" @refresh="router.reload()" />
    <RecordsTable
      :action-processing="archive.processing.value"
      :archive-handler="archiveRecord"
      :record="record"
      :model="model"
      :fields="fields"
      :query="query"
      :filter-options="[{ id: null, label: 'Activos' }, { id: 'trashed', label: 'Arquivados' }]"
      :actions="actions"
      @execute-action="prepareBulkAction"
      :create-action="false"
    >
      <template #cell-cert_no="{ data, value }">
        <span v-if="data.deleted">{{ value || `N.º ${data.id}` }}</span>
        <Link v-else :href="route(`${config.routePrefix}.show`, { [config.routeParameter]: data.id })"
          class="font-semibold text-[var(--pl-accent-text)] hover:underline">{{ value || `N.º ${data.id}` }}</Link>
      </template>
      <template #cell-date="{ value }">{{ formatDate(value) }}</template>
      <template #cell-importer="{ data, value }">
        <span>
          {{ value || "—" }}
          <span v-if="data.importer_warehouse" class="pl-muted block text-xs">{{ data.importer_warehouse }}</span>
        </span>
      </template>
      <template #cell-exporter="{ data, value }">
        <span>
          {{ value || "—" }}
          <span v-if="data.exporter_warehouse" class="pl-muted block text-xs">{{ data.exporter_warehouse }}</span>
        </span>
      </template>
      <template #cell-country_origin="{ data, value }">
        {{ [value, data.country_destination].filter(Boolean).join(" → ") || "—" }}
      </template>
    </RecordsTable>

    <ConfirmDialog
      v-if="showBulkConfirmation"
      :title="confirmationDialogTitle"
      :description="confirmationDialogDescription"
      :variant="selectedAction === 'restore' ? 'question' : 'danger'"
      :confirm="trans('gestlab.general.buttons.yes')"
      :cancel="trans('gestlab.general.buttons.no')"
      @canceled="resetBulkAction"
      @confirmed="executeBulkAction"
    />
  </div>
</template>
