<script setup>
import { computed } from 'vue'
import BaseSelect from '@/Components/base/BaseSelect.vue'
import { withUnit } from '@/Support/inventory.mjs'
import { selectedSource, sourceLabel, sources } from '@/Support/inventoryLots.mjs'

const props = defineProps({
  position: { type: Object, default: null },
  unit: { type: String, default: '' },
  date: { type: String, default: '' },
  error: { type: String, default: '' },
})
const selected = defineModel({ type: [String, Number], default: '' })
const options = computed(() => sources(props.position, props.date))
const choice = computed(() => selectedSource(props.position, selected.value, props.date))
const suggested = computed(() => options.value.find(row => !row.blocked))
</script>

<template>
  <div v-if="position" class="min-w-0 space-y-2 text-sm">
    <BaseSelect v-if="position.batches?.length || selected" v-model="selected" label="Lote de origem"
      :error="error || choice.blocked" :hint="suggested?.id && suggested.id === Number(selected) ? 'Primeiro lote disponível por ordem de validade.' : ''">
      <option v-if="!options.some(row => row.value === '')" value="" disabled>Seleccione um lote</option>
      <option v-for="row in options" :key="row.value" :value="row.value" :disabled="!!row.blocked">{{ sourceLabel(row, unit) }}</option>
    </BaseSelect>
    <p v-else-if="error || choice.blocked" role="alert" class="ds-field-error">{{ error || choice.blocked }}</p>
    <p v-if="Number(position.blocked_quantity) > 0" class="text-xs text-[var(--pl-muted)]">
      {{ withUnit(position.blocked_quantity, unit) }} indisponíveis para saída.
    </p>
  </div>
</template>
