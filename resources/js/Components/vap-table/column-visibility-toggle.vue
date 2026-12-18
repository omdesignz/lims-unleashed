<template>
  <Menu as="div" class="inline-block text-left sm:relative">
    <MenuButton
      :class="[
        'ds-button ds-button-secondary h-10',
        props.compact ? 'w-12 px-0' : 'gap-2 px-4',
      ]"
      :title="$t('gestlab.general.labels.columns')"
    >
      <EyeIcon class="h-5 w-5 text-[rgb(var(--primary-800-rgb))] dark:text-[rgb(var(--primary-200-rgb))]" aria-hidden="true" />
      <span :class="props.compact ? 'sr-only' : ''">
        {{ $t('gestlab.general.labels.columns') }}
      </span>
    </MenuButton>

    <transition
      enter-active-class="transition ease-out duration-150"
      enter-from-class="transform opacity-0 scale-[0.97]"
      enter-to-class="transform opacity-100 scale-100"
      leave-active-class="transition ease-out duration-100"
      leave-from-class="transform opacity-100 scale-100"
      leave-to-class="transform opacity-0 scale-[0.97]"
    >
      <MenuItems class="ds-card absolute inset-x-0 z-20 mt-2 overflow-hidden focus:outline-none sm:left-auto sm:w-80">
        <div class="ds-surface-subtle border-b px-4 py-4">
          <p class="ds-kicker">
            {{ $t('gestlab.general.labels.columns') }}
          </p>
          <p class="mt-1 text-sm font-semibold text-[var(--ds-text)] dark:text-[var(--ds-panel)]">
            {{ visibleColumnsCount }} / {{ props.columns.length }}
          </p>
        </div>

        <div class="max-h-80 space-y-1 overflow-y-auto p-2">
          <MenuItem
            v-for="column in props.columns"
            :key="column.field"
            :disabled="column.visible && visibleColumnsCount === 1"
            v-slot="{ active }"
          >
            <button
              type="button"
              :disabled="column.visible && visibleColumnsCount === 1"
              class="flex min-h-11 w-full items-center justify-between gap-3 px-3 py-2 text-left text-sm disabled:cursor-not-allowed"
              :class="active ? 'bg-[var(--pl-layer)]' : ''"
              :aria-pressed="column.visible"
              @click.prevent="toggleColumnVisibility(column.field)"
            >
              <span>{{ $t(column.label) }}</span>
              <EyeIcon v-if="column.visible" class="size-4 shrink-0 text-[var(--pl-accent-text)]" aria-hidden="true" />
              <EyeSlashIcon v-else class="size-4 shrink-0 text-[var(--pl-muted)]" aria-hidden="true" />
            </button>
          </MenuItem>
        </div>
      </MenuItems>
    </transition>
  </Menu>
</template>

<script setup>
import { computed } from 'vue';
import { Menu, MenuButton, MenuItem, MenuItems } from '@headlessui/vue';
import {
  Eye as EyeIcon,
  EyeOff as EyeSlashIcon,
} from "@lucide/vue";

const props = defineProps({
  columns: {
    type: Array,
    default: () => [],
  },
  compact: {
    type: Boolean,
    default: false,
  },
});

const emit = defineEmits(['update-columns']);

const visibleColumnsCount = computed(() => props.columns.filter(column => column.visible).length);

function toggleColumnVisibility(field) {
  emit('update-columns', props.columns.map(column => column.field === field
    ? { ...column, visible: !column.visible }
    : column));
}
</script>
