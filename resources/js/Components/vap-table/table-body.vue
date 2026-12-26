<template>
  <tbody class="ds-table-body divide-y divide-[var(--ds-border)]">
    <tr
      v-for="row in rows"
      :key="row.id"
      :class="[
        'ds-table-row transition-colors duration-150',
        isSelected(row.id)
          ? 'bg-[rgb(var(--primary-50-rgb)/0.65)] hover:bg-[rgb(var(--primary-50-rgb)/0.9)] dark:bg-[rgb(var(--primary-500-rgb)/0.12)] dark:hover:bg-[rgb(var(--primary-500-rgb)/0.18)]'
          : 'hover:bg-[var(--ds-panel-subtle)]'
      ]"
    >
      <!-- Checkbox Cell -->
      <td v-if="selectable" class="relative w-14 px-5 py-4">
        <label class="flex min-h-11 min-w-11 items-center justify-center sm:min-h-0 sm:min-w-0">
          <CheckboxInput
            type="checkbox"
            :value="row.id"
            :checked="isSelected(row.id)"
            @change="toggleSelectRow"
            class="ds-checkbox"
            :aria-label="isSelected(row.id) ? $t('Deselect record :id', { id: row.id }) : $t('Select record :id', { id: row.id })"
          />
          <span class="sr-only"><slot name="selection-label" :row="row" /></span>
        </label>
      </td>

      <!-- Data Cells -->
      <td
        v-for="column in columns"
        :key="column.field"
        class="ds-table-cell px-5 py-4"
        :class="[
          'text-[var(--ds-text-muted)]',
          column.align === 'right' ? 'text-right' : 'text-left',
          column.nowrap === false ? 'whitespace-normal' : 'whitespace-nowrap'
        ]"
      >
        <slot v-if="$slots['column-' + column.field]" :name="'column-' + column.field" :row="row" />
        <div class="flex items-center" v-else-if="column.type === 'badge'">
          <span
            :class="[
              'inline-flex items-center rounded-full px-2 py-1 text-xs font-medium',
              getBadgeClass(row[column.field])
            ]"
          >
            {{ getBadgeText(row[column.field]) }}
          </span>
        </div>

        <div v-else-if="column.type === 'date'" class="font-medium text-[var(--ds-text-muted)]">
          {{ formatDate(row[column.field]) }}
        </div>

        <div v-else-if="column.type === 'currency'" class="font-medium text-[var(--ds-text-muted)]">
          {{ formatCurrency(row[column.field]) }}
        </div>

        <div v-else-if="column.type === 'status'" class="flex items-center gap-2">
          <span
            class="inline-block h-2 w-2 rounded-full"
            :class="getStatusColor(row[column.field])"
          />
          <span class="font-medium text-[var(--ds-text-muted)]">
            {{ row[column.field] }}
          </span>
        </div>

        <div v-else-if="column.type === 'avatar'" class="flex items-center">
          <div class="flex-shrink-0">
            <img
              v-if="row[column.avatar_field]"
              :src="row[column.avatar_field]"
              :alt="row[column.field]"
              class="h-8 w-8 rounded-full"
            />
            <div
              v-else
              class="flex h-8 w-8 items-center justify-center rounded-full bg-[rgb(var(--primary-800-rgb))] dark:bg-[rgb(var(--primary-500-rgb))]"
            >
              <span class="text-xs font-semibold text-white uppercase">
                {{ getInitials(row[column.field]) }}
              </span>
            </div>
          </div>
          <div class="ml-3">
            <div class="font-medium text-[var(--ds-text-muted)]">
              {{ row[column.field] }}
            </div>
            <div v-if="column.subtitle_field" class="text-sm text-[var(--ds-text-soft)]">
              {{ row[column.subtitle_field] }}
            </div>
          </div>
        </div>

        <span v-else>{{ row[column.field] ?? '—' }}</span>

        <!-- Subtitle for the cell if defined -->
        <div
          v-if="column.subtitle_field && column.type !== 'avatar'"
          class="mt-1 text-xs font-medium text-[var(--ds-text-soft)]"
        >
          {{ row[column.subtitle_field] }}
        </div>
      </td>

    </tr>
  </tbody>
</template>

<script setup>
import { computed } from 'vue';
import { trans } from 'laravel-vue-i18n';
import { usePage } from '@inertiajs/vue3';
import { laboratoryTime, laboratoryTimeZone } from "@/Utils/presentation.mjs";

const props = defineProps({
  rows: {
    type: Array,
    default: () => [],
  },
  columns: {
    type: Array,
    default: () => [],
  },
  selectable: Boolean,
  selectedRows: {
    type: Array,
    default: () => [],
  }
});

const emit = defineEmits(['toggle-select-row']);

const isSelected = (id) => props.selectedRows.some(rowId => String(rowId) === String(id));

const toggleSelectRow = (event) => {
  emit('toggle-select-row', event);
};

// Helper functions for different column types
const getBadgeClass = (value) => {
  if (['active', 'published', 'completed'].includes(value)) return 'ds-badge ds-badge-success';
  if (value === 'cancelled') return 'ds-badge ds-badge-danger';
  return 'ds-badge ds-badge-neutral';
};

const getBadgeText = (value) => {
  const badgeTexts = {
    active: trans('Activo'),
    inactive: trans('Inactivo'),
    pending: trans('Pendente'),
    completed: trans('Concluído'),
    cancelled: trans('Cancelado'),
    draft: trans('Rascunho'),
    published: trans('Publicado'),
  };
  return badgeTexts[value] || value;
};

const page = usePage();
const locale = computed(() => page.props.auth?.user?.language === 'en' ? 'en-US' : 'pt-AO');
const currency = computed(() => new Intl.NumberFormat(locale.value, { style: 'currency', currency: 'AOA' }));
const dates = computed(() => new Intl.DateTimeFormat(locale.value, {
  year: 'numeric', month: '2-digit', day: '2-digit', timeZone: laboratoryTimeZone,
}));

function formatDate(value) {
  if (!value) return '—';
  if (!/^\d{4}-\d{2}-\d{2}/.test(value)) return value;
  const date = laboratoryTime(value);
  return Number.isNaN(date.getTime()) ? value : dates.value.format(date);
}

function formatCurrency(value) {
  if (value === null || value === undefined || value === '') return '—';
  return Number.isFinite(Number(value)) ? currency.value.format(value) : value;
}

const getStatusColor = (status) => {
  if (status === 'active' || status === 'completed') return 'bg-[var(--lims-release)]';
  if (status === 'cancelled') return 'bg-[var(--lims-hold)]';
  return 'bg-[var(--ds-text-soft)]';
};

const getInitials = (name) => {
  if (!name) return '??';
  return name
    .split(' ')
    .map(word => word.charAt(0))
    .slice(0, 2)
    .join('')
    .toUpperCase();
};
</script>
