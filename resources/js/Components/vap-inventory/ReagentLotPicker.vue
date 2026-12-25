<script setup>
import { computed, onBeforeUnmount } from 'vue'
import Combobox from '@/Components/combobox.vue'
import { lotChoice, lotProblem } from '@/Support/reagentPreparation.mjs'

const props = defineProps({
  lab: { type: Number, required: true },
  date: { type: String, default: '' },
  otherIds: { type: Array, default: () => [] },
  label: { type: String, default: 'Lote de origem' },
  error: { type: String, default: '' },
  quality: Boolean,
})
const lot = defineModel({ type: Object, default: null })
const selection = computed({
  get: () => lotChoice(lot.value, props.date, props.otherIds),
  set: choice => { lot.value = choice?.lot ?? null },
})
const message = computed(() => props.error || (lot.value && lotProblem(lot.value, props.date, props.otherIds)))
let request
onBeforeUnmount(() => request?.abort())
async function search(query) {
  request?.abort()
  request = new AbortController()
  const url = route('vap-inventory.reagents.sources', {
    context_lab_id: props.lab, search: query.trim(), quality: props.quality ? 1 : 0,
  })
  const response = await fetch(url, { signal: request.signal, headers: { Accept: 'application/json' } })
  if (!response.ok) throw new Error('Não foi possível consultar os lotes.')
  const rows = await response.json()
  return rows.map(row => lotChoice(row, props.date, props.otherIds))
}
</script>

<template>
  <div class="grid min-w-0 content-start gap-2">
    <Combobox v-model="selection" :title-label="label" :required="true" :load-options="search" :has-error="Boolean(message)"
      placeholder="QR, lote, certificado ou item" no-results-label="Nenhum lote encontrado neste laboratório." />
    <p v-if="message" role="alert" class="ds-field-error">{{ message }}</p>
    <p v-if="selection && !selection.disabled" class="text-xs text-[var(--pl-muted)] wrap-anywhere">{{ selection.optionDetail }}</p>
  </div>
</template>
