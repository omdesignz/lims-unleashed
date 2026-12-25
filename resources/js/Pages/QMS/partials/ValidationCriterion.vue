<script setup>
import { computed } from 'vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import { guides } from '@/Support/methodValidation.mjs'

const props = defineProps({
  row: { type: Object, required: true }, unit: String, errors: { type: Object, default: () => ({}) }, prefix: { type: String, default: '' },
})
const guide = computed(() => guides[props.row.characteristic])
const suffix = computed(() => [guide.value?.unit ?? props.unit].filter(Boolean).map(value => ' (' + value + ')').join(''))
const error = key => props.errors[props.prefix + key]
</script>

<template>
  <div class="pl-form-grid">
    <p v-if="error('criteria')" class="ds-field-error pl-span-2" role="alert">{{ error('criteria') }}</p>
    <template v-if="guide">
      <p class="pl-span-2 text-sm text-[var(--pl-muted)]">{{ guide.measure }} · {{ guide.readings }}</p>
      <BaseInput v-if="guide.limits.includes('min')" v-model="row.limit_min" :label="'Mínimo' + suffix" inputmode="decimal" :error="error('limit_min')" />
      <BaseInput v-if="guide.limits.includes('max')" v-model="row.limit_max" :label="'Máximo' + suffix" inputmode="decimal" :error="error('limit_max')" />
      <BaseInput v-model="row.minimum_count" type="number" :label="row.characteristic === 'linearity' ? 'Mínimo de pontos' : 'Mínimo de leituras'" step="1"
        :min="row.characteristic === 'linearity' ? 3 : 2" :max="row.characteristic === 'linearity' ? 200 : 40000" placeholder="Opcional" :error="error('minimum_count')" />
    </template>
    <BaseTextarea v-model="row.criterion" class="pl-span-2" :label="guide ? 'Condições de avaliação' : 'Critério de aceitação'" :rows="2"
      :placeholder="guide ? 'Opcional' : 'Que observações confirmam o cumprimento?'" maxlength="1500" :error="error('criterion')" />
  </div>
</template>
