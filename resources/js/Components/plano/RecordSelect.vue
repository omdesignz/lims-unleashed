<script setup>
import { computed } from 'vue'
import Combobox from '@/Components/combobox.vue'

/** Picks one record, or several, from a list of `{ id, name, code?, optionDetail? }` and hands back ids. */
const props = defineProps({
  modelValue: { type: [Number, String, Array, null], default: null },
  records: { type: Array, default: () => [] },
  label: { type: String, required: true },
  placeholder: { type: String, default: '' },
  multiple: Boolean,
  error: { type: String, default: '' },
  disabled: Boolean,
})
const emit = defineEmits(['update:modelValue'])
const options = computed(() => props.records.map(record => ({
  value: record.id,
  label: record.code ? `${record.code} · ${record.name}` : record.name,
  optionDetail: record.optionDetail,
})))
const selected = computed(() => (props.multiple
  ? options.value.filter(option => (props.modelValue ?? []).includes(option.value))
  : options.value.find(option => option.value === props.modelValue) ?? null))
// A record that left the list is still set: it must be seen to be replaced.
const lost = computed(() => !props.multiple && props.modelValue !== null && !selected.value)
</script>

<template>
  <div class="min-w-0">
    <Combobox :title-label="label" :placeholder="placeholder || 'Escolher'" :multiple="multiple" :options="options" :has-error="error || false" :disable-input="disabled" :model-value="selected"
      @update:model-value="emit('update:modelValue', multiple ? ($event ?? []).map(option => option.value) : $event?.value ?? null)" />
    <p v-if="lost" class="ds-field-error">O registo associado já não está disponível. Escolha outro ou <button type="button" class="underline" @click="emit('update:modelValue', null)">remova a associação</button>.</p>
  </div>
</template>
