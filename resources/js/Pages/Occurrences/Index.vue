<script setup>
import ConfirmDialog from "@/Components/confirm-dialog.vue";
import PageHeader from "@/Components/plano/PageHeader.vue";
import LaneBoard from "@/Components/plano/LaneBoard.vue";
import RecordTicket from "@/Components/plano/RecordTicket.vue";
import StateCells from "@/Components/plano/StateCells.vue";
import StatusChip from "@/Components/plano/StatusChip.vue";
import RecordsTable from "@/Components/records-table.vue";
import { usePermission } from "@/Composables/usePermissions";
import OccurrenceImportForm from "@/Pages/Occurrences/occurrences-import-form.vue";
import Layout from "@/Shared/Layouts/Layout.vue";
import { occurrenceStages } from "@/Support/occurrences.mjs";
import { formatDate } from "@/Utils/presentation.mjs";
import { Link, router } from "@inertiajs/vue3";
import {
  Eye as EyeIcon,
  FileUp,
  Kanban,
  List,
  Plus as PlusIcon,
} from "@lucide/vue";
import { trans } from "laravel-vue-i18n";
import { computed, ref } from "vue";

defineOptions({ layout: Layout });

const props = defineProps({
  record: { type: Object, default: () => ({ data: [], meta: {} }) },
  fields: { type: Array, default: () => [] },
  model: String,
  abilities: { type: Array, default: () => [] },
  query: { type: Object, default: () => ({}) },
  slideOverEdit: { type: Boolean, default: false },
  stats: { type: Object, default: () => ({}) },
  board: { type: Array, default: () => [] },
});

const { hasPermission } = usePermission();
const selectedAction = ref(null);
const showActionConfirmation = ref(false);
const isSubmitting = ref(false);
const showImport = ref(false);

// --- Views ---------------------------------------------------------------------
// The board answers "what needs work"; the register answers "where is that record".
// With no query string the server sends an empty list, whose `filter` is the array method.
const filters = computed(() => (Array.isArray(props.query) ? {} : props.query ?? {}));
const stage = computed(() => filters.value.stage || "");
const isFiltering = computed(() => Boolean(filters.value.search || filters.value.filter || filters.value.date?.start || stage.value));
const view = ref(isFiltering.value || (props.record?.meta?.current_page ?? 1) > 1 ? "list" : "board");
const cells = computed(() => [
  { key: "", label: "Todas", value: props.stats.total },
  ...Object.entries(occurrenceStages).map(([key, item]) => ({ key, label: item.plural ?? item.label, value: props.stats[key] })),
  { key: "overdue", label: "Fora do prazo", value: props.stats.overdue, tone: props.stats.overdue ? "bad" : undefined },
]);
const lanes = computed(() => props.board.map((lane) => ({ ...lane, ...occurrenceStages[lane.key] })));

function showStage(key) {
  view.value = "list";
  const { search, filter, date } = filters.value;
  router.get(route("occurrences.index"), Object.fromEntries(Object.entries({ search, filter, date, stage: key }).filter(([, value]) => value)), {
    preserveState: true,
    preserveScroll: true,
    replace: true,
  });
}

// --- Records on this page --------------------------------------------------------
const pageRecords = computed(() => props.record?.data || []);

const actions = [
  { id: null, label: "gestlab.actions.bulk_actions_text" },
  { id: "delete", label: "gestlab.actions.delete" },
  { id: "restore", label: "gestlab.actions.restore" },
];

const confirmationDialogTitle = computed(() =>
  trans(`gestlab.actions.confirmation_dialog_title.${selectedAction.value}`),
);
const confirmationDialogDescription = computed(() =>
  trans(`gestlab.actions.confirmation_dialog_description.${selectedAction.value}`),
);

function requestBulkAction(action) {
  if (isSubmitting.value) return;
  selectedAction.value = action;
  showActionConfirmation.value = true;
}

function closeActionConfirmation() {
  selectedAction.value = null;
  showActionConfirmation.value = false;
}

function executeBulkAction() {
  if (isSubmitting.value) return;
  const recordIds = pageRecords.value
    .filter((occurrence) => occurrence.selected)
    .map((occurrence) => occurrence.id);

  if (!recordIds.length || !["delete", "restore"].includes(selectedAction.value)) {
    closeActionConfirmation();
    return;
  }

  isSubmitting.value = true;
  router.post(route(`occurrences.${selectedAction.value === 'delete' ? 'destroy' : 'restore'}`), { recordIds }, {
    preserveScroll: true,
    onFinish: () => {
      isSubmitting.value = false;
      closeActionConfirmation();
    },
  });
}
</script>

<template>
  <div class="pl-page space-y-6">
    <PageHeader :title="$t('gestlab.general.labels.occurrences.page_title')" lede="Registo, triagem e acompanhamento do que correu fora do previsto.">
      <template v-if="hasPermission('add_occurrences')" #actions>
        <button
          type="button"
          class="ds-button ds-button-secondary"
          aria-controls="occurrence-import"
          :aria-expanded="showImport"
          @click="showImport = !showImport"
        >
          <FileUp class="h-4 w-4" aria-hidden="true" />
          {{ showImport ? 'Fechar importação' : 'Importar CSV' }}
        </button>
        <Link
          :href="route('occurrences.create')"
          class="ds-button ds-button-primary whitespace-nowrap"
        >
          <PlusIcon class="h-4 w-4" />
          Nova ocorrência
        </Link>
      </template>
    </PageHeader>

    <OccurrenceImportForm v-if="hasPermission('add_occurrences')" v-show="showImport" id="occurrence-import" />

    <StateCells :model-value="stage" :items="cells" label="Filtrar por etapa" @update:model-value="showStage" />

    <div class="pl-tabs" role="group" aria-label="Modo de leitura">
      <button type="button" class="pl-tab" :aria-pressed="view === 'board'" @click="view = 'board'"><Kanban aria-hidden="true" /> Quadro</button>
      <button type="button" class="pl-tab" :aria-pressed="view === 'list'" @click="view = 'list'"><List aria-hidden="true" /> Registo</button>
    </div>

    <LaneBoard v-if="view === 'board'" :lanes="lanes" label="Ocorrências por etapa" @more="showStage($event.key)">
      <template #default="{ record: occurrence, lane }">
        <RecordTicket :href="route('occurrences.show', { occurrence: occurrence.id })" :title="occurrence.title || 'Sem descrição'" :reference="occurrence.reference" :tone="occurrence.is_overdue ? 'bad' : undefined">
          <template #default>{{ [occurrence.category, occurrence.department].filter(Boolean).join(' · ') || 'Por classificar' }}</template>
          <template #meta>
            <span>{{ occurrence.owner || 'Sem responsável' }}</span>
            <time v-if="lane.key === 'closed'" :datetime="occurrence.closed_at">{{ formatDate(occurrence.closed_at) }}</time>
            <span v-else-if="occurrence.is_overdue" class="font-medium text-[var(--pl-bad)]">Prazo: {{ formatDate(occurrence.due_at) }}</span>
            <span v-else>{{ occurrence.due_at ? `Até ${formatDate(occurrence.due_at)}` : `Desde ${formatDate(occurrence.reported_at)}` }}</span>
          </template>
        </RecordTicket>
      </template>
    </LaneBoard>

    <RecordsTable
      date-filter
      v-else
      :record="record"
      :model="model"
      :abilities="abilities"
      :fields="fields"
      :slide-over-edit="false"
      :query="query"
      :actions="actions"
      :create-action="false"
      :action-methods="{ delete: 'post', restore: 'post' }"
      :action-processing="isSubmitting"
      @execute-action="requestBulkAction"
    >
      <template #cell-occurrence_no="{ data }">
        <Link v-if="!data.deleted" :href="route('occurrences.show', { occurrence: data.id })" class="pl-num font-medium hover:text-[var(--pl-accent-text)]">{{ data.occurrence_no }}</Link>
        <span v-else class="pl-num">{{ data.occurrence_no }}</span>
        <span class="mt-1 block"><StatusChip :tone="occurrenceStages[data.stage]?.tone">{{ occurrenceStages[data.stage]?.label }}</StatusChip></span>
      </template>
      <template #cell-date_reported="{ value }"><span class="pl-num">{{ formatDate(value) }}</span></template>
      <template #cell-date_resolved="{ value }"><span class="pl-num">{{ value ? formatDate(value) : '—' }}</span></template>
      <template #cell-implementation_date="{ data }">
        <span class="pl-num" :class="{ 'font-medium text-[var(--pl-bad)]': data.implementation_date_overdue }">{{ data.implementation_date ? formatDate(data.implementation_date) : '—' }}</span>
      </template>
      <template #actions="{ id, data }">
        <Link v-if="!data?.deleted" :href="route('occurrences.show', { occurrence: id })" class="ds-table-action" title="Abrir dossier" :aria-label="`Abrir o dossier de ${data.occurrence_no}`">
          <EyeIcon class="h-4 w-4" aria-hidden="true" />
        </Link>
      </template>
    </RecordsTable>

    <p v-if="isSubmitting" role="status" class="ds-copy text-sm">A actualizar ocorrências…</p>

    <ConfirmDialog
      v-if="showActionConfirmation"
      :title="confirmationDialogTitle"
      :description="confirmationDialogDescription"
      :variant="selectedAction === 'restore' ? 'question' : 'danger'"
      confirm="Sim"
      cancel="Não"
      @canceled="closeActionConfirmation"
      @confirmed="executeBulkAction"
    />
  </div>
</template>
