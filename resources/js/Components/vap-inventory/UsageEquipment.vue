<script setup>
import BaseSelect from '@/Components/base/BaseSelect.vue'
defineProps({ options: { type: Array, required: true }, error: { type: String, default: '' } })
const selected = defineModel({ type: [String, Number], default: '' })
</script>

<template>
  <BaseSelect v-if="options.length || error" v-model="selected" label="Equipamento associado" :error="error"
    hint="O consumo ficará também na ficha do equipamento.">
    <option value="">Sem equipamento</option>
    <option v-for="device in options" :key="device.id" :value="device.id" :disabled="!device.ready">
      {{ [device.internal_code || device.code, device.name, device.ready ? '' : device.status].filter(Boolean).join(' · ') }}
    </option>
  </BaseSelect>
</template>
