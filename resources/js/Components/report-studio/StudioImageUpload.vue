<script setup>
import { ref } from 'vue'
import { CloudUpload } from '@lucide/vue'

defineProps({
  limits: { type: Object, required: true },
  busy: Boolean,
  label: { type: String, required: true },
})
const emit = defineEmits(['files'])
const dragging = ref(false)

function receive(files) {
  dragging.value = false
  emit('files', Array.from(files))
}
</script>

<template>
  <label
    class="flex min-w-0 cursor-pointer flex-wrap items-center gap-3 border border-dashed border-[var(--pl-line-strong)] p-4 text-sm focus-within:outline-2 focus-within:outline-[var(--pl-accent)]"
    :class="{ 'bg-[var(--pl-raised)]': dragging, 'opacity-60': busy }"
    @dragover.prevent="dragging = true"
    @dragleave="dragging = false"
    @drop.prevent="receive($event.dataTransfer.files)"
  >
    <CloudUpload class="size-5 shrink-0 text-[var(--pl-accent)]" aria-hidden="true" />
    <span class="min-w-0 flex-1">
      <strong class="block font-semibold">{{ label }}</strong>
      <span class="block text-xs text-[var(--pl-muted)]">{{ Object.values(limits.formats).join(' · ') }} · Até {{ limits.maxKilobytes / 1024 }} MB</span>
    </span>
    <FileInput class="sr-only" :disabled="busy" :accept="Object.keys(limits.formats).join(',')"
      @change="receive($event.target.files); $event.target.value = ''" />
  </label>
</template>
