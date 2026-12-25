<script setup>
import { computed, onBeforeUnmount, ref } from 'vue'
import Combobox from '@/Components/combobox.vue'
import { exact } from '@/Support/methodValidation.mjs'
import { formatDate } from '@/Utils/presentation.mjs'

const props = defineProps({
  validation: { type: Object, required: true }, kind: { type: String, required: true },
  uncertainty: Boolean, modelValue: Object, excluded: { type: Array, default: () => [] }, error: String,
})
const emit = defineEmits(['update:modelValue', 'busy'])
const details = {
  material: ['Lote libertado', 'Procurar por material, lote ou certificado', 'Sem lotes libertados com saldo e validade.'],
  usage: ['Consumo existente', 'Lote, projecto ou número de consumo', 'Sem consumos disponíveis para associar.'],
  control: ['Ficha de controlo interno', 'Código, nome ou lote', 'Sem decisões para este parâmetro.'],
  budget: ['Orçamento do parâmetro', 'Título, referência ou método', 'Sem orçamentos para este parâmetro.'],
}
const message = ref('')
const busy = ref(false)
const refresh = ref(0)
let request
let detail
onBeforeUnmount(() => {
  request?.abort()
  detail?.abort()
})
async function lookup(parameters, signal) {
  const url = props.uncertainty ? route('uncertainty-budgets.controls', {
    budget: props.validation.id, context_lab_id: props.validation.lab_id, ...parameters,
  }) : route('method-validations.options', {
    validation: props.validation.id, context_lab_id: props.validation.lab_id, kind: props.kind, ...parameters,
  })
  const response = await fetch(url, { signal, headers: { Accept: 'application/json' } })
  if (!response.ok) throw new Error('Não foi possível consultar os registos.')
  return response.json()
}
function option(row) {
  const base = { value: row.id, row }
  if (props.kind === 'control') return {
    ...base, label: [row.code, row.name].filter(Boolean).join(' · '), optionDetail: row.date && formatDate(row.date),
    disabled: props.excluded.some(other => other.id === row.id),
  }
  if (props.kind === 'budget') return {
    ...base, label: row.reference + (row.version ? ' · v' + row.version : '') + ' · ' + row.title, disabled: !!row.issue,
    optionDetail: row.issue || [row.method, row.matrix, row.unit, 'Aprovado a ' + formatDate(row.approved)].filter(Boolean).join(' · '),
  }
  return {
    ...base, label: [row.date && '#' + row.id, row.lot, row.name].filter(Boolean).join(' · '),
    optionDetail: [row.certificate.number + ' v' + row.certificate.version, row.warehouse, row.date && formatDate(row.date), exact(+row.quantity) + ' ' + (row.unit || '')].filter(Boolean).join(' · '),
  }
}
const selected = computed(() => props.modelValue ? option(props.modelValue) : null)
async function search(term) {
  request?.abort()
  request = new AbortController()
  return (await lookup({ search: term.trim() }, request.signal)).map(option)
}
async function choose(item) {
  if (props.kind !== 'control' || !item) return emit('update:modelValue', item?.row ?? null)
  if (busy.value || props.excluded.some(row => row.id === item.value)) return
  busy.value = true
  emit('busy', true)
  message.value = ''
  detail = new AbortController()
  try {
    const [row] = await lookup({ entry: item.value }, detail.signal)
    if (row) emit('update:modelValue', row)
    else message.value = 'A decisão precisa de revisão. Abra a ficha de controlo para conferir a evidência.'
  } catch (error) {
    if (error.name !== 'AbortError') message.value = 'Não foi possível confirmar os resultados. Tente novamente.'
  } finally {
    busy.value = false
    emit('busy', false)
    refresh.value++
  }
}
</script>

<template>
  <div class="grid min-w-0 gap-1">
    <Combobox :key="refresh" :model-value="selected" :title-label="details[kind][0]" :placeholder="details[kind][1]" :no-results-label="details[kind][2]"
      :load-options="search" :disable-input="busy" :loading="busy" :has-error="message || error || false" @update:model-value="choose" />
    <p v-if="busy" class="text-sm text-[var(--pl-muted)]" role="status">A confirmar a decisão e as leituras…</p>
  </div>
</template>
