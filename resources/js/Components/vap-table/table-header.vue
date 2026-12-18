<template>
  <thead class="hidden sm:table-header-group ds-table-head border-b border-[var(--ds-border)]">
    <tr>
      <!-- Checkbox Header -->
      <th v-if="selectable" scope="col" class="relative w-14 px-5 py-3">
        <div class="flex items-center">
          <CheckboxInput
            type="checkbox"
            :checked="allSelected"
            :indeterminate="partlySelected"
            @change="toggleSelectAll"
            class="ds-checkbox"
            :aria-label="allSelected ? $t('Deselect all') : $t('Select all')"
          />
        </div>
      </th>

      <!-- Column Headers -->
      <th
        v-for="column in columns"
        :key="column.field"
        scope="col"
        class="ds-table-heading px-5 py-3 text-left"
        :aria-sort="sortField === (column.sortKey || column.field) ? (sortDirection === 'asc' ? 'ascending' : 'descending') : undefined"
      >
        <button
          v-if="column.sortable"
          type="button"
          class="flex min-h-10 items-center gap-2 hover:text-[var(--pl-accent-text)]"
          @click="changeSort(column.sortKey || column.field)"
        >
          {{ $t(column.label) }}
          <ArrowUpDown v-if="sortField !== (column.sortKey || column.field)" class="size-4" aria-hidden="true" />
          <ArrowLongDownIcon v-else-if="sortDirection === 'desc'" class="size-4" aria-hidden="true" />
          <ArrowLongUpIcon v-else class="size-4" aria-hidden="true" />
        </button>
        <span v-else>{{ $t(column.label) }}</span>
      </th>
    </tr>
  </thead>
</template>

<script setup>
import {
  ArrowUpDown,
  ArrowDown as ArrowLongDownIcon,
  ArrowUp as ArrowLongUpIcon,
} from "@lucide/vue";

const props = defineProps({
  columns: {
    type: Array,
    default: () => [],
  },
  sortField: String,
  sortDirection: String,
  selectable: Boolean,
  partlySelected: Boolean,
  allSelected: Boolean
});

const emit = defineEmits(['toggle-select-all', 'change-sort']);

const toggleSelectAll = (event) => {
  emit('toggle-select-all', event);
};

const changeSort = (field) => {
  emit('change-sort', field);
};
</script>
