<template>
  <div class="pl-records">
    <!-- FILTER ROW -->
    <div class="pl-filter relative" role="search">
      <label :for="searchId" class="pl-filter-prompt"><Search aria-hidden="true" /><span class="sr-only">Pesquisar</span></label>
      <BaseInput
        :id="searchId"
        v-model="filters.globalFilter"
        type="search"
        data-bare
        :placeholder="$t('gestlab.general.search_input_placeholder')"
        class="pl-filter-input"
      />

      <button
        type="button"
        class="ds-button"
        :class="showFilterPanel ? 'ds-button-primary' : 'ds-button-quiet'"
        :aria-expanded="showFilterPanel"
        @click="showFilterPanel = !showFilterPanel"
      >
        <FunnelIcon class="h-4 w-4" aria-hidden="true" />
        {{ $t('gestlab.filter.filters') }}
        <span v-if="activeFilterCount" class="pl-num">{{ activeFilterCount }}</span>
      </button>

      <ColumnVisibilityToggle
        compact
        :columns="columns"
        @update-columns="updateColumns"
      />

      <div class="w-32">
        <BaseSelect
          v-model="perPage"
          @change="loadRecords(false)"
          class="ds-field py-0"
          aria-label="Registos por página"
        >
          <option value="10">10 / {{ $t('gestlab.general.labels.per_page_short') }}</option>
          <option value="25">25 / {{ $t('gestlab.general.labels.per_page_short') }}</option>
          <option value="50">50 / {{ $t('gestlab.general.labels.per_page_short') }}</option>
          <option value="100">100 / {{ $t('gestlab.general.labels.per_page_short') }}</option>
        </BaseSelect>
      </div>


      <button
        v-if="canCreate"
        type="button"
        class="ds-button ds-button-primary sm:ml-auto"
        @click="$emit('create-record')"
      >
        <PlusIcon class="h-4 w-4" aria-hidden="true" />
        {{ $t("gestlab.general.buttons.new_record") }}
      </button>
    </div>

    <!-- Active Filters -->
    <div v-if="activeFilterChips.length" class="flex flex-wrap items-center gap-2 border border-b-0 border-[var(--pl-line)] px-4 py-2">
      <span v-for="column in activeFilterChips" :key="column.field" class="ds-chip max-w-none">
        {{ $t(column.label) }}: {{ formatFilterValue(column, filters[column.filter_field]) }}
        <button type="button" :aria-label="`${$t('gestlab.general.buttons.clear')} ${$t(column.label)}`" @click="removeFilter(column.filter_field)">
          <XMarkIcon class="h-3 w-3" aria-hidden="true" />
        </button>
      </span>

      <button type="button" class="ds-table-action" @click="clearActiveFilters">
        {{ $t('gestlab.general.buttons.clear') }}
      </button>
    </div>

    <transition
      enter-active-class="transition-opacity duration-150 ease-out"
      enter-from-class="opacity-0"
      enter-to-class="opacity-100"
      leave-active-class="transition-opacity duration-100 ease-out"
      leave-from-class="opacity-100"
      leave-to-class="opacity-0"
    >
      <div
        v-show="showFilterPanel"
        class="border border-b-0 border-[var(--pl-line)] bg-[var(--pl-layer)] p-4 sm:p-5"
      >
        <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
          <div>
            <p class="ds-table-heading">
              {{ $t('gestlab.filter.available_filters') }}
            </p>
            <p class="mt-1 text-sm font-medium text-[var(--ds-text-muted)]">
              {{ visibleFilterableColumns.length }} {{ $t('gestlab.filter.filters') }}
            </p>
          </div>

          <button
            v-if="hasActiveFilters"
            type="button"
            class="ds-button ds-button-quiet"
            @click="clearActiveFilters"
          >
            <XMarkIcon class="h-3.5 w-3.5" />
            {{ $t('gestlab.general.buttons.clear') }}
          </button>
        </div>

        <div class="mt-4 flex flex-wrap gap-2">
          <button
            v-for="column in visibleFilterableColumns"
            :key="column.field"
            @click="toggleFilter(column.filter_field)"
            type="button"
            class="ds-chip"
            :class="isFilterActive(column.filter_field) ? '' : 'ds-chip-neutral'"
            :aria-pressed="isFilterActive(column.filter_field)"
          >
            {{ $t(column.label) }}
          </button>

          <button
            v-if="props.trashedFilter"
            @click="toggleFilter('trashed')"
            type="button"
            class="ds-chip"
            :class="isFilterActive('trashed') ? '' : 'ds-chip-neutral'"
            :aria-pressed="isFilterActive('trashed')"
          >
            {{ $t('gestlab.general.labels.trashed') }}
          </button>
        </div>

        <div v-if="hasActiveFilters" class="mt-5 border-t border-[var(--ds-border)] pt-5">
          <div class="grid grid-cols-1 gap-4 md:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4">
            <!-- Dynamic Filters -->
            <div
              v-for="column in visibleFilterableColumns.filter(item => isFilterActive(item.filter_field))"
              :key="column.field"
              :class="[
                'space-y-2',
                column.type === 'remote_select_multiple' ? 'md:col-span-2 lg:col-span-3' : '',
                column.type === 'date' ? 'md:col-span-2' : ''
              ]"
            >
              <p v-if="column.type === 'date'" class="ds-field-label">{{ $t(column.label) }}</p>
              <label v-else :for="column.field" class="ds-field-label block">
                {{ $t(column.label) }}
                <span v-if="column.required" class="text-red-500 ml-1">*</span>
              </label>

              <!-- String Filter -->
              <BaseInput
                v-if="column.type === 'string'"
                v-model="filters[column.filter_field]"
                :id="column.field"
                :name="column.field"
                type="text"
                :placeholder="$t('gestlab.general.search_input_placeholder')"
                class="ds-field"
              />

              <DateRangePicker
                v-if="column.type === 'date'"
                v-model="filters[column.filter_field]"
                :label="$t(column.label)"
              />

              <BaseSelect
                v-if="column.type === 'boolean'"
                :id="column.field"
                v-model="filters[column.filter_field]"
              >
                <option value="">Todos</option>
                <option value="1">{{ column.booleanLabels?.[0] ?? "Activo" }}</option>
                <option value="0">{{ column.booleanLabels?.[1] ?? "Inactivo" }}</option>
              </BaseSelect>

              <Combobox
                v-if="['select', 'remote_select', 'remote_select_multiple'].includes(column.type)"
                :id="column.field"
                v-model="filters[column.filter_field]"
                :input-label="$t(column.label)"
                :multiple="column.type === 'remote_select_multiple'"
                :options="column.type === 'select' ? column.options.map(option => ({ ...option, label: $t(option.label) })) : []"
                :load-options="column.type === 'select' ? undefined : (query, setOptions) => fetchSelectOptions(query, setOptions, column)"
              />
            </div>

            <!-- Trashed Filter -->
            <div v-if="props.trashedFilter && isFilterActive('trashed')" class="space-y-2">
              <label for="trashed" class="ds-field-label block">
                {{ $t('gestlab.general.labels.trashed') }}
              </label>
              <BaseSelect id="trashed" v-model="filters.trashed">
                <option value="">Apenas activos</option>
                <option v-for="option in trashedOptions" :key="option.value" :value="option.value">
                  {{ option.text || option.label }}
                </option>
              </BaseSelect>
            </div>
          </div>
        </div>

        <!-- Custom Filters Slot -->
        <div v-if="$slots['specific-filters']" class="mt-5">
          <slot name="specific-filters" />
        </div>
      </div>
    </transition>

    <!-- DATA TABLE CARD -->
    <DataTableShell :show-summary="Boolean(bulkActions.length && selectedRows.length)">
      <!-- Table Header -->
      <template #summary>
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
          <h2 class="flex items-center gap-2 text-sm font-semibold text-[var(--ds-text)]">
            <TableCellsIcon class="h-5 w-5" />
            {{ $t('gestlab.general.labels.selected_records') }}
            <span class="ds-badge ds-badge-neutral">
              {{ selectedRows.length }} de {{ props.data.length }}
            </span>
          </h2>
          <BulkActions
            :actions="bulkActions"
            :processing="props.actionProcessing"
            @bulk-action="handleBulkAction"
            class="text-sm self-start sm:self-auto"
          />
        </div>
      </template>

      <div v-if="props.data.length" class="sm:overflow-x-auto">
        <div v-if="bulkActions.length || sortableColumns.length" class="pl-mobile-table-tools">
          <label v-if="bulkActions.length" class="flex min-h-11 items-center gap-2 text-sm font-medium">
            <CheckboxInput
              :checked="allSelected"
              :indeterminate="selectedRows.length > 0 && !allSelected"
              @change="toggleSelectAll"
            />
            {{ $t('Select all') }}
          </label>
          <BaseSelect
            v-if="sortableColumns.length"
            aria-label="Ordenar por"
            :model-value="currentSort()"
            class="min-w-0 flex-1"
            @update:model-value="setSort"
          >
            <option value="">Ordenação inicial</option>
            <template v-for="column in sortableColumns" :key="column.field">
              <option :value="column.sortKey || column.field">{{ $t(column.label) }} ↑</option>
              <option :value="'-' + (column.sortKey || column.field)">{{ $t(column.label) }} ↓</option>
            </template>
          </BaseSelect>
        </div>
        <DataTable class="min-w-full divide-y divide-[var(--ds-border)]">
          <TableHeader
            :columns="visibleColumns"
            :sort-field="sortField"
            :sort-direction="sortDirection"
            :selectable="Boolean(bulkActions.length)"
            :all-selected="allSelected"
            :partly-selected="selectedRows.length > 0 && !allSelected"
            @toggle-select-all="toggleSelectAll"
            @change-sort="changeSort"
          />
          <TableBody
            :rows="props.data"
            :columns="visibleColumns"
            :selectable="Boolean(bulkActions.length)"
            :selected-rows="selectedRows"
            @toggle-select-row="toggleSelectRow"
          >
            <template #selection-label="{ row }">{{ recordTitle(row, visibleColumns, props.rowTitleField) }}</template>
            <template v-for="(_, name) in $slots" #[name]="slot">
              <slot :name="name" v-bind="slot" />
            </template>
          </TableBody>
        </DataTable>
      </div>
      <div v-else class="p-8 text-center" role="status">
        <TableCellsIcon class="mx-auto h-8 w-8 text-[var(--ds-text-soft)]" aria-hidden="true" />
        <p class="mt-3 text-base font-semibold">{{ $t('gestlab.general.titles.no_records') }}</p>
        <button v-if="hasQuery" class="ds-button ds-button-secondary mt-4" type="button" @click="resetSearch">
          Limpar pesquisa e filtros
        </button>
        <p v-else class="mt-2 text-sm text-[var(--pl-muted)]">
          {{ canCreate ? $t('gestlab.general.titles.start_creating') : 'Não há registos para mostrar nesta vista.' }}
        </p>
      </div>

      <template v-if="props.data.length || pagination.last_page > 1" #pagination>
        <Pagination
          :from="pagination.from"
          :to="pagination.to"
          :total="pagination.total"
          :current_page="pagination.current_page"
          :last_page="pagination.last_page"
        />
      </template>
    </DataTableShell>
  </div>
</template>

<script setup>
import { Search } from '@lucide/vue'
import { ref, computed, onBeforeUnmount, useId, watch } from 'vue';
import {
  X as XMarkIcon,
  Plus as PlusIcon,
  Funnel as FunnelIcon,
  Trash2 as TrashIcon,
  Table as TableCellsIcon,
} from "@lucide/vue";
import debounce from "lodash-es/debounce.js";
import { usePage, router } from "@inertiajs/vue3";

import ColumnVisibilityToggle from "@/Components/vap-table/column-visibility-toggle.vue";
import BulkActions from "@/Components/vap-table/bulk-actions.vue";
import DataTableShell from "@/Components/tables/DataTableShell.vue";
import TableHeader from "@/Components/vap-table/table-header.vue";
import TableBody from "@/Components/vap-table/table-body.vue";
import Pagination from "@/Components/pagination.vue";
import { usePermission } from "@/Composables/usePermissions";
import { loadSelectOptions } from "@/Utils/selectOptions";
import { recordTitle } from "@/Utils/recordTitle";
import DateRangePicker from "@/Components/base/DateRangePicker.vue";
import Combobox from '@/Components/combobox.vue';

const { hasPermission } = usePermission();

const page = usePage();
const searchId = `table-search-${useId()}`;

const props = defineProps({
  data: {
    type: Array,
    default: () => [],
  },
  columns: {
    type: Array,
    default: () => [],
  },
  rowTitleField: {
    type: String,
    default: "",
  },
  actions: {
    type: Array,
    default: () => [],
  },
  actionProcessing: Boolean,
  trashedFilter: Boolean,
  trashedOptions: Array,
  initialFilters: Object,
  initialSortField: String,
  initialSortDirection: String,
  initialIncludes: Array,
  initialGlobalFilter: String,
  pagination: {
    type: Object,
    default: () => ({}),
  },
  model: {
    type: String,
    default: "",
  },
  createAction: {
    type: Boolean,
    default: true,
  }
});

const emit = defineEmits(["execute-bulk-action", "slideover-on", "create-record", "update-selected-ids"]);

const columns = ref(props.columns);
const canCreate = computed(() => props.createAction && hasPermission('add_' + props.model));
const bulkActions = computed(() => props.actions.filter(action => action.id != null));
const filters = ref({
  ...(props.initialFilters || {}),
  globalFilter: props.initialGlobalFilter || props.initialFilters?.globalFilter || '',
});
const sortField = ref(props.initialSortField || '');
const sortDirection = ref(props.initialSortDirection || 'asc');
const includes = ref(props.initialIncludes || []);
const selectedRows = ref([]);
const activeFilters = ref([]);
const perPage = ref(props.pagination?.per_page || 10);
const showFilterPanel = ref(false);

const visibleColumns = computed(() => columns.value.filter(column => column.visible));
const visibleFilterableColumns = computed(() => visibleColumns.value.filter(column => column.filterable));
const allSelected = computed(() => props.data.length > 0 && props.data.every(row => isRowSelected(row.id)));
const sortableColumns = computed(() => visibleColumns.value.filter(column => column.sortable));
const hasQuery = computed(() => Object.values(filters.value).some(hasFilterValue));
const hasActiveFilters = computed(() => activeFilters.value.length > 0);
const activeFilterCount = computed(() => activeFilters.value.length);
const activeFilterChips = computed(() => [
  ...columns.value.filter(column => column.filterable),
  { field: 'trashed', filter_field: 'trashed', label: 'gestlab.general.labels.trashed' },
].filter(column => isFilterActive(column.filter_field) && hasFilterValue(filters.value[column.filter_field])));
const selectedRecordIds = computed(() => selectedRows.value.map(selectedRow => {
  const row = props.data.find(item => rowKey(item.id) === selectedRow);

  return row?.id ?? selectedRow;
}));

// Helper functions
const rowKey = id => String(id);

const isRowSelected = id => selectedRows.value.includes(rowKey(id));

const emitSelectedRows = () => {
  emit("update-selected-ids", selectedRecordIds.value);
};

const hasFilterValue = value => {
  if (Array.isArray(value)) {
    return value.length > 0;
  }

  if (value && typeof value === 'object') {
    return Object.values(value).some(item => item !== null && item !== undefined && item !== '');
  }

  return value !== null && value !== undefined && value !== '';
};

const currentSort = () => {
  return sortField.value
    ? (sortDirection.value === 'asc' ? sortField.value : `-${sortField.value}`)
    : '';
};

const formatFilterValue = (column, value) => {
  if (column.field === 'trashed') return props.trashedOptions?.find(option => option.value === value)?.text || value;
  if (column.type === 'boolean') return String(value) === '1' ? (column.booleanLabels?.[0] ?? 'Activo') : (column.booleanLabels?.[1] ?? 'Inactivo');
  if (Array.isArray(value)) {
    return value.join(', ');
  }
  if (typeof value === 'object' && value !== null) {
    if (value.label || value.text) return value.label || value.text;
    if (value.start || value.end) {
      return `${value.start || ''} - ${value.end || ''}`;
    }
    return JSON.stringify(value);
  }
  if (typeof value === 'boolean') {
    return value ? 'Sim' : 'Não';
  }
  return value;
};

const fetchSelectOptions = async (query, setOptions, column) => {
  return loadSelectOptions(
    column.config.url,
    query,
    setOptions,
    result => ({
      value: result[column.config.value],
      label: result[column.config.label],
    }),
  );
};

const setSort = (value) => {
  sortDirection.value = value.startsWith('-') ? 'desc' : 'asc';
  sortField.value = value.replace(/^-/, '');
};

const changeSort = (field) => {
  if (sortField.value !== field) return setSort(field);
  setSort(sortDirection.value === 'asc' ? '-' + field : '');
};

function loadRecords(preserveScroll = true) {
  updateQuery.cancel();
  const url = new URL(page.url, window.location.origin);
  for (const key of [...url.searchParams.keys()]) {
    if (/^(filter|sort|includes|globalFilter|per_page|page)(\[|$)/.test(key)) url.searchParams.delete(key);
  }
  const filter = Object.fromEntries(Object.entries(filters.value).filter(([, value]) => hasFilterValue(value)));
  router.get(url.pathname + url.search, {
    page: 1, per_page: perPage.value, filter,
    sort: currentSort(), includes: includes.value, globalFilter: filter.globalFilter || '',
  }, { preserveScroll, preserveState: true, replace: true });
}

const updateQuery = debounce(loadRecords, 300);

const toggleSelectAll = (event) => {
  if (event.target.checked) {
    selectedRows.value = props.data.map(item => rowKey(item.id));
  } else {
    selectedRows.value = [];
  }
  emitSelectedRows();
};

const toggleFilter = (field) => {
  showFilterPanel.value = true;

  if (activeFilters.value.includes(field)) {
    activeFilters.value = activeFilters.value.filter(f => f !== field);
    removeFilter(field);
  } else {
    activeFilters.value.push(field);
  }
};

const isFilterActive = (field) => {
  return activeFilters.value.includes(field);
};

const toggleSelectRow = (event) => {
  const id = rowKey(event.target.value);

  if (event.target.checked) {
    selectedRows.value = [...new Set([...selectedRows.value, id])];
  } else {
    selectedRows.value = selectedRows.value.filter(rowId => rowId !== id);
  }
  emitSelectedRows();
};

const handleBulkAction = (action) => {
  emit("execute-bulk-action", {
    action: action,
    actionType: 'bulk',
  });
};

const updateColumns = (updatedColumns) => {
  columns.value = updatedColumns;
};

const removeFilter = (field) => {
  filters.value[field] = '';
  if (field !== 'globalFilter') {
    activeFilters.value = activeFilters.value.filter(f => f !== field);
  }
};

const clearActiveFilters = () => {
  activeFilters.value.forEach(field => {
    filters.value[field] = '';
  });

  activeFilters.value = [];
};

const resetSearch = () => {
  filters.value = { globalFilter: '' };
  activeFilters.value = [];
};

const hydrateActiveFiltersFromValues = () => {
  const filterFields = visibleFilterableColumns.value
    .map(column => column.filter_field)
    .filter(field => hasFilterValue(filters.value[field]));

  if (props.trashedFilter && hasFilterValue(filters.value.trashed)) {
    filterFields.push('trashed');
  }

  activeFilters.value = [...new Set([...activeFilters.value, ...filterFields])];
};

// Watch for changes
watch(
  [() => filters.value, () => sortField.value, () => sortDirection.value, () => includes.value],
  () => updateQuery(),
  { deep: true }
);

watch(() => props.data, () => {
  if (selectedRows.value.length) {
    selectedRows.value = [];
    emitSelectedRows();
  }
});

watch(
  () => props.pagination?.per_page,
  value => {
    perPage.value = value || perPage.value;
  }
);

hydrateActiveFiltersFromValues();
onBeforeUnmount(() => updateQuery.cancel());
</script>
