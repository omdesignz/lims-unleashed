<script setup>
import { computed, reactive, ref, useId, useSlots, watch } from "vue";
import Pagination from "@/Components/pagination.vue";
import selectFilter from "@/Components/select-filter.vue";
import emptyState from "@/Components/empty-state.vue";
import selectAction from "@/Components/select-action.vue";
import confirmDialog from "@/Components/confirm-dialog.vue";
import { Link, router, usePage } from "@inertiajs/vue3";
import { Plus as PlusIcon, Search, X as XMarkIcon } from "@lucide/vue";
import { usePermission } from "@/Composables/usePermissions";
import { trans } from "laravel-vue-i18n";

const { hasPermission } = usePermission();

const props = defineProps({
  record: {
    type: Object,
    default: () => ({
      data: [],
      meta: {},
    }),
  },
  createAction: {
    type: Boolean,
    default: true,
  },
  hasQr: {
    type: Boolean,
    default: false,
  },
  slideOverEdit: Boolean,
  dateFilter: Boolean,
  fields: {
    type: Array,
    default: () => [],
  },
  actions: {
    type: Array,
    default: () => [],
  },
  model: {
    type: String,
    default: "",
  },
  abilities: {
    type: Array,
    default: () => [],
  },
  query: {
    type: [Object, Array],
    default: () => ({}),
  },
  filterOptions: {
    type: Array,
    default: () => [],
  },
  actionMethods: {
    type: Object,
    default: () => ({}),
  },
  actionProcessing: Boolean,
  archiveHandler: Function,
  actionConfirmation: {
    type: Object,
    default: () => ({}),
  },
});

const emit = defineEmits(["execute-action", "slideover-on", "create-record"]);
const canCreate = computed(() => props.createAction && hasPermission('add_' + props.model));

// With no query string the server sends an empty list, whose `filter` is the array method.
const page = usePage();
const currentFilters = new URLSearchParams(page.url.split("?")[1]);
const initialQuery = Array.isArray(props.query) ? {} : props.query ?? {};
const query = reactive({
  search: String(initialQuery.search ?? currentFilters.get("search") ?? ""),
  filter: initialQuery.filter ?? currentFilters.get("filter"),
  date: { start: initialQuery.date?.start ?? "", end: initialQuery.date?.end ?? "" },
});

const actionId = ref(null);
// Why the server refused to archive or restore, when it did.
const refusal = computed(() => page.props.errors?.recordIds ?? page.props.errors?.record ?? "");
const recordId = ref(null);
const recordUrl = ref(null);
const showDeleteConfirmation = ref(false);
const isProcessingAction = ref(false);

const confirmationDialogTitle = computed(() => {
  return props.actionConfirmation[actionId.value]?.title ?? trans("gestlab.actions.confirmation_dialog_title." + actionId.value);
});

const confirmationDialogDescription = computed(() => {
  return props.actionConfirmation[actionId.value]?.description ?? trans(
    "gestlab.actions.confirmation_dialog_description." + actionId.value,
  );
});

const selectable = computed(() => props.record.data.filter((record) => record.action_capabilities?.select !== false));
const selectedRecordIds = computed(() => {
  return selectable.value
    .filter((record) => record.selected)
    .map((record) => record.id);
});

const displayFields = computed(() => {
  return props.fields.filter((field) => {
    return field.value !== "actions" && field.type !== "actions";
  });
});

const allVisibleSelected = computed(() => {
  return (
    selectable.value.length > 0 &&
    selectable.value.every((record) => Boolean(record.selected))
  );
});

const hasActiveQuery = computed(() => Boolean(query.search || query.filter || query.date.start || query.date.end));
const dateHint = computed(() => {
  const { start, end } = query.date;
  if (!props.dateFilter || (!start && !end)) return "";
  if (!start || !end) return "Indique o início e o fim do período.";
  return start > end ? "A data final deve ser igual ou posterior à inicial." : "";
});

const searchId = `records-search-${useId()}`;

const defaultFilterOptions = [
  {
    id: null,
    label: "gestlab.filter.filter",
  },
  {
    id: "trashed",
    label: "gestlab.filter.excluded",
  },
];

const filters = computed(() => {
  return props.filterOptions.length ? props.filterOptions : defaultFilterOptions;
});

watch(query, (_, __, onCleanup) => {
  if (dateHint.value) return;
  const timer = window.setTimeout(() => {
    const url = new URL(page.url, window.location.origin);
    for (const key of ["page", "search", "filter", "trashed", "date", "date[start]", "date[end]"]) {
      url.searchParams.delete(key);
    }
    const data = {};
    if (query.search.trim()) data.search = query.search.trim();
    if (query.filter) data.filter = query.filter;
    if (props.dateFilter && query.date.start) data.date = { ...query.date };
    router.get(url.pathname + url.search, data, {
      preserveState: true,
      preserveScroll: true,
      replace: true,
    });
  }, 300);
  onCleanup(() => window.clearTimeout(timer));
});

const slots = useSlots();

/**
 * A cell with nothing recorded. Phones leave it out of the stacked record instead
 * of listing a column of dashes; wide screens keep the dash so the grid stays
 * aligned. A cell with its own slot may render other fields, so it always shows.
 */
function isBlankCell(field, row) {
  if (slots[`cell-${field.value}`]) {
    return false;
  }

  const value = row[field.value];

  return value === null || value === undefined || (typeof value === "string" && ["", "—", "-"].includes(value.trim()));
}

function executeAction(selected) {
  emit("execute-action", selected);
}

function changeFilter(filterId) {
  query.filter = filterId;
}

function toggleSelectAll() {
  const nextValue = !allVisibleSelected.value;

  selectable.value.forEach((record) => {
    record.selected = nextValue;
  });
}

function clearSelection() {
  props.record.data.forEach((record) => {
    record.selected = false;
  });
}

function requestRowAction(record, action) {
  recordId.value = record.id;
  actionId.value = action;
  recordUrl.value = record.links[`${action}_path`];
  showDeleteConfirmation.value = true;
}

function clearQueryFilters() {
  query.search = "";
  query.filter = null;
  query.date = { start: "", end: "" };
}

function editRecord(record) {
  if (props.slideOverEdit) {
    emit("slideover-on", record);
    return;
  }

  router.visit(record.links.edit_path, {
    preserveScroll: true,
  });
}

function confirmAction() {
  processAction(actionId.value);
}

function processAction(currentActionId) {
  if (props.actionProcessing || isProcessingAction.value || !["delete", "restore"].includes(currentActionId)) return;

  if (props.archiveHandler) {
    props.archiveHandler(currentActionId, [recordId.value]);
    showDeleteConfirmation.value = false;
    return;
  }

  isProcessingAction.value = true;
  router.visit(recordUrl.value, {
    method: props.actionMethods[currentActionId] ?? "get",
    data: { recordIds: [recordId.value] },
    preserveState: false,
    preserveScroll: true,
    onSuccess: () => {
      actionId.value = null;
      recordId.value = null;
      recordUrl.value = null;
    },
    onFinish: () => { isProcessingAction.value = false; },
  });
  showDeleteConfirmation.value = false;
}

</script>

<template>
  <div class="pl-records">
    <form class="pl-filter" role="search" @submit.prevent>
      <label :for="searchId" class="pl-filter-prompt"><Search aria-hidden="true" /><span class="sr-only">Pesquisar</span></label>
      <BaseInput
        :id="searchId"
        v-model="query.search"
        type="search"
        data-bare
        class="pl-filter-input"
        :placeholder="$t('gestlab.general.search_input_placeholder')"
      />

      <select-filter
        v-if="filters.length > 1"
        :filters="filters"
        :model-value="query.filter"
        @execute="changeFilter"
      />

      <button v-if="hasActiveQuery" type="button" class="ds-chip" @click="clearQueryFilters">
        {{ $t("gestlab.general.buttons.clear") }}
        <XMarkIcon class="h-3.5 w-3.5" aria-hidden="true" />
      </button>

      <div v-if="dateFilter" class="pl-filter-dates grid gap-2 sm:grid-cols-2">
        <BaseInput v-model="query.date.start" type="date" label="Início" />
        <BaseInput v-model="query.date.end" type="date" label="Fim" :min="query.date.start" />
        <p v-if="dateHint" role="status" class="text-sm sm:col-span-2">{{ dateHint }}</p>
      </div>

      <button v-if="canCreate" type="button" class="ds-button ds-button-primary ml-auto" @click="$emit('create-record')">
        <PlusIcon class="h-4 w-4" aria-hidden="true" />
        {{ $t("gestlab.general.buttons.new_record") }}
      </button>
    </form>

    <p v-if="refusal" role="alert" class="ds-field-error">{{ refusal }}</p>

    <section class="pl-panel" :aria-label="$t('gestlab.general.titles.records_list')" :aria-busy="actionProcessing || isProcessingAction">
      <DataTable v-if="record.data.length" class="pl-stack-table">
        <thead>
          <tr>
            <th scope="col" class="md:w-10">
              <label class="pl-stack-select">
                <span class="md:sr-only">{{ $t("gestlab.general.buttons.select_all") }}</span>
                <CheckboxInput
                  :disabled="!selectable.length"
                  :checked="allVisibleSelected"
                  :indeterminate="selectedRecordIds.length > 0 && !allVisibleSelected"
                  @change="toggleSelectAll"
                />
              </label>
            </th>
            <th v-if="props.hasQr" scope="col"><span class="sr-only">QR</span></th>
            <th v-for="field in displayFields" :key="field.value" scope="col">{{ $t(field.name) }}</th>
            <th scope="col"><span class="sr-only">{{ $t("gestlab.actions.action") }}</span></th>
          </tr>
        </thead>

        <tbody>
          <tr v-for="row in record.data" :key="row.id" :data-selected="Boolean(row.selected)" :data-archived="row.deleted || undefined">
            <td class="pl-stack-check">
              <label>
                <CheckboxInput
                  v-model="row.selected"
                  :disabled="row.action_capabilities?.select === false"
                  :aria-label="`Seleccionar ${row[displayFields[0]?.value] ?? row.id}`"
                />
              </label>
            </td>

            <td v-if="props.hasQr" data-label="QR">
              <slot name="qr" :data="row" class="h-24 w-24"></slot>
            </td>

            <td
              v-for="(field, index) in displayFields"
              :key="`${row.id}-${field.value}`"
              :data-label="$t(field.name)"
              :data-blank="index > 0 && isBlankCell(field, row) ? '' : undefined"
              :class="index === 0 ? 'pl-stack-lead font-medium' : ''"
            >
              <slot :name="'cell-' + field.value" :data="row" :value="row[field.value]">
                {{ row[field.value] ?? "—" }}
              </slot>
            </td>

            <td class="pl-stack-actions">
              <div class="flex flex-wrap items-center justify-end gap-1">
                <button
                  v-if="row.action_capabilities?.restore !== false && row.deleted && hasPermission('restore_' + props.model)"
                  type="button"
                  :disabled="actionProcessing || isProcessingAction"
                  class="ds-table-action"
                  @click="requestRowAction(row, 'restore')"
                >
                  {{ $t("gestlab.actions.restore") }}
                </button>

                <button
                  v-if="row.action_capabilities?.edit !== false && !row.deleted && hasPermission('edit_' + props.model)"
                  type="button"
                  class="ds-table-action"
                  @click="editRecord(row)"
                >
                  {{ $t("gestlab.actions.edit") }}
                </button>

                <Link
                  v-if="!row.deleted && hasPermission('add_' + props.model) && !row?.placed_analysis && row.links.collection_type === 'programmed'"
                  :href="row.links.place_analysis_path"
                  method="post"
                  as="button"
                  preserve-scroll
                  class="ds-table-action"
                >
                  {{ $t("gestlab.actions.insert") }}
                </Link>

                <button
                  v-if="row.action_capabilities?.delete !== false && !row.deleted && hasPermission('delete_' + props.model)"
                  type="button"
                  :disabled="actionProcessing || isProcessingAction"
                  class="ds-table-action ds-table-action-danger"
                  @click="requestRowAction(row, 'delete')"
                >
                  {{ $t("gestlab.actions.delete") }}
                </button>

                <a
                  v-if="!row.deleted && hasPermission('view_' + props.model) && row?.links?.pdf_path"
                  :href="row.links.pdf_path"
                  target="_blank"
                  class="ds-table-action"
                >
                  PDF
                </a>

                <a
                  v-if="!row.deleted && hasPermission('view_' + props.model) && row?.links?.pdf_collection_term"
                  :href="row.links.pdf_collection_term"
                  target="_blank"
                  class="ds-table-action"
                >
                  {{ $t("gestlab.general.labels.collection_term") }}
                </a>

                <slot name="actions" :id="row.id" :is-active="row.is_active" :data="row" />
              </div>
            </td>
          </tr>
        </tbody>
      </DataTable>

      <empty-state
        v-else
        class="m-4"
        :name="$t('gestlab.general.labels.no_records')"
        :description="canCreate ? $t('gestlab.general.labels.start_creating') : ''"
        :show-create="canCreate"
        @create-record="$emit('create-record')"
      />
    </section>

    <Pagination
      v-if="props.record.data.length"
      class="mt-6"
      :links="props.record.meta.links"
      :from="props.record.meta.from"
      :to="props.record.meta.to"
      :total="props.record.meta.total"
      :current_page="props.record.meta.current_page"
      :last_page="props.record.meta.last_page"
    />

    <select-action
      :record-ids="selectedRecordIds"
      :records="record.data"
      :actions="actions"
      :processing="actionProcessing || isProcessingAction"
      @execute="executeAction"
      @clear="clearSelection"
    />

    <!-- Confirm dialog -->
    <confirm-dialog
      v-if="showDeleteConfirmation"
      :title="confirmationDialogTitle"
      :description="confirmationDialogDescription"
      confirm="Sim"
      cancel="Não"
      @canceled="showDeleteConfirmation = false"
      @close="showDeleteConfirmation = false"
      @confirmed="confirmAction"
    />
  </div>
</template>
