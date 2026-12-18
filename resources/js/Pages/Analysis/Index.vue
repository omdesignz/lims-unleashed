<script setup>
import Layout from "@/Shared/Layouts/Layout.vue";
import PageHeader from "@/Components/plano/PageHeader.vue";
import ConfirmDialog from "@/Components/confirm-dialog.vue";
import VapTable from "@/Components/vap-table/table.vue";
import { usePermission } from "@/Composables/usePermissions";
import { computed, ref } from "vue";
import { Link, router, useForm } from "@inertiajs/vue3";
import {
  Archive as ArchiveBoxIcon,
  Repeat as ArrowPathRoundedSquareIcon,
  ClipboardCheck as ClipboardDocumentCheckIcon,
  FileCheck as DocumentCheckIcon,
  FileSearch as DocumentMagnifyingGlassIcon,
  FilePlus as DocumentPlusIcon,
  SquarePen as PencilSquareIcon,
} from "@lucide/vue";

defineOptions({
  layout: Layout,
});

const props = defineProps({
  record: {
    type: Object,
    default: () => ({ data: [], meta: {} }),
  },
  departments: {
    type: Array,
    default: () => [],
  },
  fields: {
    type: Array,
    default: () => [],
  },
  model: String,
  abilities: {
    type: Array,
    default: () => [],
  },
  query: {
    type: Object,
    default: () => ({}),
  },
  // The laboratory's approval chain; with two approvals there is no verification queue.
  approval_stages: {
    type: Array,
    default: () => ["analyze", "verify", "approve"],
  },
  trashedFilter: {
    type: Boolean,
    default: false,
  },
  trashedOptions: {
    type: Object,
    default: () => ({}),
  },
  initialFilters: {
    type: Object,
    default: () => ({}),
  },
  initialSortField: {
    type: String,
    default: "",
  },
  initialSortDirection: {
    type: String,
    default: "asc",
  },
  initialIncludes: {
    type: Array,
    default: () => [],
  },
  initialGlobalFilter: {
    type: String,
    default: "",
  },
  slideOverEdit: {
    type: Boolean,
    default: false,
  },
});

const { hasPermission } = usePermission();
const showConfirmation = ref(false);
const pendingAction = ref(null);
const pendingActionType = ref(null);
const pendingRecord = ref(null);
const selectedIDs = ref([]);
const archivalForm = useForm({ recordIds: [] });

const resultActions = computed(() => [
  { value: "insert", label: "Inserir", icon: DocumentPlusIcon },
  { value: "verify", label: "Verificar", icon: DocumentMagnifyingGlassIcon },
  { value: "approve", label: "Aprovar", icon: DocumentCheckIcon },
  { value: "archived", label: "Concluídas", icon: ArchiveBoxIcon },
].filter((item) => item.value !== "verify" || props.approval_stages.includes("verify")));

const stage = computed(() => props.query.category ?? "insert");
const tableColumns = [
  {
    field: "sample_entry",
    label: "gestlab.general.labels.analysis.sample_entry",
    type: "custom",
    visible: true,
  },
  ...props.fields.map((field) => ({
    ...field,
    field: field.value,
    label: field.name,
    visible: true,
    sortKey: field.filter_field,
    sortable: ["department.name", "col_date", "status"].includes(field.filter_field),
  })),
];

const actions = computed(() => [
  { id: "delete", label: "Arquivar" },
  { id: "restore", label: "gestlab.actions.restore" },
].filter(({ id }) => hasPermission(id + "_" + props.model)));

const confirmLabel = computed(() => pendingAction.value === "restore" ? "Repor" : "Arquivar");
const confirmationDialogTitle = computed(() => {
  const target = pendingActionType.value === "bulk"
    ? `${selectedIDs.value.length} análise${selectedIDs.value.length === 1 ? "" : "s"}`
    : pendingRecord.value?.sample_entry?.code || pendingRecord.value?.cl || "análise";
  return `${confirmLabel.value} ${target}?`;
});

const confirmationDialogDescription = computed(() => pendingAction.value === "restore"
  ? "Os registos voltam a ficar disponíveis na fila de trabalho."
  : "Os registos saem da fila activa e podem ser recuperados no arquivo.");

function changeQueue(filters) {
  router.get(route("analysis.index"), { ...props.query, ...filters, page: 1 }, {
    preserveScroll: true,
    preserveState: true,
    replace: true,
    onSuccess: () => { selectedIDs.value = []; },
  });
}

function openAnalysis(row) {
  if (!row?.links?.edit_path) {
    return;
  }

  router.get(row.links.edit_path);
}

function requestConfirmation(actionName, actionType, row = null) {
  if (archivalForm.processing || !["delete", "restore"].includes(actionName)) {
    return;
  }

  archivalForm.clearErrors();
  pendingAction.value = actionName;
  pendingActionType.value = actionType;
  pendingRecord.value = row;
  showConfirmation.value = true;
}

function resetConfirmation() {
  showConfirmation.value = false;
  pendingAction.value = null;
  pendingActionType.value = null;
  pendingRecord.value = null;
}

function confirmAction() {
  if (archivalForm.processing || !["delete", "restore"].includes(pendingAction.value)) {
    return;
  }

  const isBulk = pendingActionType.value === "bulk";
  const recordIds = isBulk ? selectedIDs.value : [pendingRecord.value?.id].filter(Boolean);

  if (!recordIds.length) {
    resetConfirmation();
    return;
  }

  archivalForm.recordIds = [...recordIds];
  archivalForm.post(route(pendingAction.value === "restore" ? "analysis.restore" : "analysis.destroy"), {
    preserveState: "errors",
    preserveScroll: true,
    onFinish: resetConfirmation,
  });
}

function handleBulkAction(event) {
  requestConfirmation(event.action, event.actionType);
}
</script>

<template>
  <div class="pl-page space-y-6">
    <PageHeader title="Fila de análises">
      <template #badges>
        <span role="status" class="text-sm font-medium text-[var(--pl-muted)]">
          {{ archivalForm.processing ? "A actualizar o arquivo…" : "" }}
        </span>
      </template>
      <template #actions>
        <BaseSelect
          id="analysis-department"
          aria-label="Departamento"
          class="w-full sm:w-64"
          :model-value="query.department ?? ''"
          :options="[{ value: '', label: 'Todos os departamentos' }, ...departments]"
          placeholder="Todos os departamentos"
          @update:model-value="changeQueue({ department: $event })"
        />
        <Link :href="route('analysis.data-exports.index', { department_id: query.department || undefined })" class="ds-button ds-button-secondary">
          <ClipboardDocumentCheckIcon class="hidden h-4 w-4 sm:block" aria-hidden="true" />
          Folha diária
        </Link>
      </template>
    </PageHeader>

    <section aria-label="Lista de trabalho" :aria-busy="archivalForm.processing">
      <nav class="pl-stages" aria-label="Etapas de análise">
        <button
          v-for="item in resultActions"
          :key="item.value"
          type="button"
          :aria-current="stage === item.value ? 'step' : undefined"
          @click="stage !== item.value && changeQueue({ category: item.value })"
        >
          <component :is="item.icon" class="h-4 w-4" aria-hidden="true" />
          {{ $t(item.label) }}
        </button>
      </nav>

      <div class="min-w-0">
        <div v-if="archivalForm.hasErrors" role="alert" class="ds-panel px-5 py-4">
          <p v-for="(message, field) in archivalForm.errors" :key="field" class="ds-field-error">{{ message }}</p>
        </div>
        <VapTable
          :model="model"
          :abilities="abilities"
          :data="record.data"
          :columns="tableColumns"
          :initial-filters="initialFilters"
          :initial-sort-field="initialSortField"
          :initial-sort-direction="initialSortDirection"
          :initial-includes="initialIncludes"
          :trashed-filter="trashedFilter"
          :trashed-options="trashedOptions"
          :slide-over-edit="slideOverEdit"
          :pagination="record.meta"
          :actions="actions"
          :action-processing="archivalForm.processing"
          :create-action="false"
          :initial-global-filter="initialGlobalFilter"
          @update-selected-ids="selectedIDs = $event"
          @execute-bulk-action="handleBulkAction"
        >
          <template #column-sample_entry="{ row }">
            <div class="min-w-0">
              <Link
                v-if="row.sample_entry?.show_url"
                :href="row.sample_entry.show_url"
                class="ds-table-action max-w-full"
              >
                <ClipboardDocumentCheckIcon class="h-4 w-4 shrink-0" aria-hidden="true" />
                <span class="min-w-0">
                  <span class="block break-words">
                    {{ row.sample_entry.code || row.sample_entry.name || $t("gestlab.general.labels.analysis.sample_entry") }}
                  </span>
                  <span class="block break-words text-xs text-[var(--ds-text-soft)]">
                    {{ row.sample?.code || row.entry_origin?.label || "Sem código de amostra" }}
                  </span>
                </span>
              </Link>
              <span v-else class="ds-chip">
                <span class="lims-status-dot lims-status-dot-hold" />
                {{ row.entry_origin?.label || $t("gestlab.general.labels.analysis.legacy_record") }}
              </span>
            </div>
          </template>

          <template #column-status="{ row }">
            <span class="ds-chip">
              <span
                class="lims-status-dot"
                :class="row.status ? 'lims-status-dot-release' : 'lims-status-dot-hold'"
              />
              {{ row.status ? "Activa" : "Pendente" }}
            </span>
          </template>

          <template #column-actions="{ row }">
            <div class="flex items-center justify-end gap-1">
              <button
                v-if="row.deleted && hasPermission('restore_' + model)"
                type="button"
                class="ds-icon-button"
                :title="$t('gestlab.actions.restore')"
                :disabled="archivalForm.processing"
                @click="requestConfirmation('restore', 'single', row)"
              >
                <ArrowPathRoundedSquareIcon class="h-4 w-4" />
                <span class="sr-only">{{ $t("gestlab.actions.restore") }}</span>
              </button>

              <button
                v-if="!row.deleted && hasPermission('edit_' + model)"
                type="button"
                class="ds-icon-button"
                :title="$t('gestlab.actions.edit')"
                @click="openAnalysis(row)"
              >
                <PencilSquareIcon class="h-4 w-4" />
                <span class="sr-only">{{ $t("gestlab.actions.edit") }}</span>
              </button>

              <button
                v-if="!row.deleted && hasPermission('delete_' + model)"
                type="button"
                class="ds-icon-button"
                title="Arquivar análise"
                :disabled="archivalForm.processing"
                @click="requestConfirmation('delete', 'single', row)"
              >
                <ArchiveBoxIcon class="h-4 w-4" />
                <span class="sr-only">Arquivar análise</span>
              </button>
            </div>
          </template>
        </VapTable>
      </div>
    </section>

    <ConfirmDialog
      v-if="showConfirmation"
      :title="confirmationDialogTitle"
      :description="confirmationDialogDescription"
      :confirm="confirmLabel"
      cancel="Cancelar"
      @canceled="resetConfirmation"
      @close="resetConfirmation"
      @confirmed="confirmAction"
    />
  </div>
</template>
