<script setup>
import { VueDraggableNext } from 'vue-draggable-next'
import { GripVertical } from '@lucide/vue'

defineProps({
  element: { type: Object, required: true },
})
</script>

<template>
  <li>
    <div class="ds-command-palette-item">
      <component v-if="element.icon" :is="element.icon" class="size-5 shrink-0 text-[var(--pl-accent)]" aria-hidden="true" />
      <span class="min-w-0 flex-1 break-words text-sm font-semibold">{{ element.title }}</span>
      <GripVertical class="size-4 shrink-0 text-[var(--ds-text-muted)]" aria-hidden="true" />
    </div>
    <VueDraggableNext v-if="element.children" :list="element.children" group="items" tag="ul" class="px-4 py-3">
      <MenuItem v-for="child in element.children" :key="child.id ?? child.title" :element="child" />
    </VueDraggableNext>
  </li>
</template>
