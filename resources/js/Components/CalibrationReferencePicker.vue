<script setup>
import { computed, ref, watch } from 'vue'
import Combobox from '@/Components/combobox.vue'
import { fetchReferences, referenceOptions } from '@/Support/calibrationTrace.mjs'
import { formatDate } from '@/Utils/presentation.mjs'

const props = defineProps({
  date: { type: String, default: '' },
  exclude: { type: Number, default: null },
  discipline: { type: String, default: null },
  unit: { type: String, default: '' },
  error: { type: String, default: '' },
  title: { type: String, default: 'Padrões utilizados' },
  required: Boolean,
})
const ids = defineModel({ type: Array, required: true })
const records = ref([])
const loading = ref(false)
const failed = ref(false)
const reload = ref(0)
const options = computed(() => referenceOptions(records.value, props.exclude, props.discipline))
const selection = computed({
  get: () => ids.value.map(id => options.value.find(item => item.value === id) ?? { value: id, label: 'Certificado indisponível · ' + id }),
  set: rows => { ids.value = rows.map(row => row.value) },
})
watch([() => props.date, reload], async ([day], old, onCleanup) => {
  const request = new AbortController()
  onCleanup(() => request.abort())
  if (old?.[0] && old[0] !== day) ids.value = []
  failed.value = false
  loading.value = Boolean(day)
  records.value = []
  if (!day) return
  try {
    const data = await fetchReferences(route('calibration.standards.references'), day, request.signal)
    if (!request.signal.aborted) records.value = data
  } catch {
    if (!request.signal.aborted) failed.value = true
  } finally {
    if (!request.signal.aborted) loading.value = false
  }
}, { immediate: true })
</script>

<template>
  <div class="grid min-w-0 gap-2">
    <Combobox v-model="selection" :title-label="title" multiple :options="options"
      :disable-input="!date || loading || failed" :loading="loading" :has-error="Boolean(error)" :required="required"
      :placeholder="date ? 'Código, padrão ou certificado' : 'Indique primeiro a data'"
      :no-results-label="options.length ? 'Sem outros padrões para esta pesquisa.' : 'Sem padrões disponíveis nesta data.'" />
    <p v-if="failed" role="alert" class="ds-field-error">Não foi possível consultar os padrões. <button type="button" class="ds-link" @click="reload++">Tentar de novo</button></p>
    <p v-else-if="date && !loading && !options.length" class="pl-muted text-xs">Sem padrões disponíveis para esta data.</p>
    <p v-if="error" class="ds-field-error" role="alert">{{ error }}</p>
    <ul v-if="!loading && !failed && selection.length" class="grid min-w-0 gap-1 text-xs pl-muted">
      <li v-for="pair in selection" :key="pair.value" class="wrap-anywhere">
        <template v-if="pair.item">{{ pair.item.code }} · {{ pair.item.unit }} · {{ pair.item.certificate.issuer }} · Válido até {{ formatDate(pair.item.certificate.due_at) }}
          <p v-if="unit && unit !== pair.item.unit" class="mt-1 font-medium text-[var(--pl-ink)]">Descreva no método a conversão de {{ pair.item.unit }} para {{ unit }}.</p>
        </template>
        <span v-else class="ds-field-error">Retire o certificado indisponível e confirme a origem.</span>
      </li>
    </ul>
  </div>
</template>
