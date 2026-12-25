<script setup>
import { computed, useId } from 'vue'
import Combobox from '@/Components/combobox.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import { loadSelectOptions } from '@/Utils/selectOptions'
import { equipmentOption, equipmentState } from '@/Support/resultEquipment'

/**
 * The equipment used for a result. The choice shows its metrological state, so
 * equipment that is not released for testing is seen before the result is sent
 * (the server refuses it in any case).
 */
const props = defineProps({
  modelValue: { type: Object, default: null },
  label: { type: String, default: 'Equipamento utilizado' },
  hint: { type: String, default: '' },
  error: { type: String, default: '' },
  readOnly: { type: Boolean, default: false },
})

const emit = defineEmits(['update:modelValue'])
const labelId = `result-equipment-${useId()}`
const state = computed(() => equipmentState(props.modelValue))

function loadEquipment(query, setOptions) {
  return loadSelectOptions(route('results.equipment-options'), query, setOptions, equipmentOption)
}
</script>

<template>
  <div class="ds-field-group">
    <span :id="labelId" class="ds-field-label">{{ label }}</span>
    <Combobox
      v-if="!readOnly"
      :model-value="modelValue"
      class="mt-2"
      :has-error="Boolean(error)"
      :load-options="loadEquipment"
      :aria-labelledby="labelId"
      placeholder="Procure por código, nome ou número de série"
      @update:model-value="emit('update:modelValue', $event)"
    />
    <p v-else class="mt-2 text-sm font-semibold text-[var(--pl-fg)]">{{ modelValue?.label || 'Não registado' }}</p>
    <p v-if="state" class="mt-2 flex flex-wrap items-center gap-2 text-xs text-[var(--pl-muted)]">
      <StatusChip :tone="state.tone">{{ state.label }}</StatusChip>
      <span v-if="state.detail">{{ state.detail }}</span>
    </p>
    <p v-else-if="hint && !error" class="ds-field-hint">{{ hint }}</p>
    <p v-if="error" class="ds-field-error" role="alert">{{ error }}</p>
  </div>
</template>
