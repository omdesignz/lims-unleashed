<script setup>
import BaseTextarea from '@/Components/base/BaseTextarea.vue'

defineProps({
  label: { type: String, required: true }, modelValue: [String, Number], displayValue: [String, Number],
  rows: { type: Number, default: 3 }, editing: Boolean, multiline: Boolean, monospace: Boolean, wide: Boolean,
  type: { type: String, default: 'text' }, placeholder: String, error: String,
  emptyLabel: { type: String, default: 'Não configurado' },
})
defineEmits(['update:modelValue'])
</script>

<template>
  <div class="min-w-0" :class="{ 'md:col-span-2': wide }">
    <BaseTextarea v-if="editing && multiline" :label="label" :model-value="modelValue" :rows="rows" :error="error" :placeholder="placeholder"
      :class="{ 'font-mono': monospace }" :spellcheck="monospace ? false : undefined" :autocomplete="monospace ? 'off' : undefined"
      @update:model-value="$emit('update:modelValue', $event)" />
    <BaseInput v-else-if="editing" :label="label" :model-value="modelValue" :type="type" :placeholder="placeholder"
      :error="error" @update:model-value="$emit('update:modelValue', $event)" />
    <dl v-else class="space-y-1">
      <dt class="text-sm text-[var(--pl-muted)]">{{ label }}</dt>
      <dd class="wrap-anywhere whitespace-pre-line text-sm font-medium" :class="{ 'font-mono': monospace }">
        {{ displayValue || modelValue || emptyLabel }}
      </dd>
    </dl>
  </div>
</template>
