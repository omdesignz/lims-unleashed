<script setup>
defineProps({ modelValue: Object, label: { type: String, default: 'Período' } })
const emit = defineEmits(['update:modelValue'])

function change(start, end) {
  emit('update:modelValue', start || end ? { start: start || null, end: end || null } : null)
}
</script>

<template>
  <fieldset class="grid min-w-0 grid-cols-[repeat(auto-fit,minmax(min(100%,10rem),1fr))] gap-2">
    <legend class="sr-only">{{ label }}</legend>
    <DateTimePicker label="De" :model-value="modelValue?.start" :max="modelValue?.end"
      @update:model-value="change($event, modelValue?.end)" />
    <DateTimePicker label="Até" :model-value="modelValue?.end" :min="modelValue?.start"
      @update:model-value="change(modelValue?.start, $event)" />
  </fieldset>
</template>
