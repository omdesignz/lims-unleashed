<script setup>
import { computed, ref, watch } from 'vue'
import { receiptSelection, sampleWindow } from '@/Support/analysisRequest.mjs'

const props = defineProps({
  busy: Boolean,
  closed: Boolean,
  samples: { type: Array, required: true },
})
const selected = defineModel('selected', { type: Array })
const query = ref('')
const page = ref(1)
const delivery = ref('all')
const received = computed(() => props.samples.filter(sample => sample.received).length)
const partial = computed(() => received.value > 0 && received.value < props.samples.length)
const filters = computed(() => [
  { value: 'all', label: 'Todas', count: props.samples.length },
  { value: 'pending', label: props.closed ? 'Não entregues' : 'Por receber', count: props.samples.length - received.value },
  { value: 'received', label: 'Recebidas', count: received.value },
])
const searchLabel = computed(() => props.samples.some(sample => sample.receipt)
  ? 'Nome, lote ou código' : 'Pesquisar por nome ou lote')
const view = computed(() => sampleWindow(props.samples, page.value, 10, query.value, delivery.value))
const selection = computed(() => receiptSelection(view.value.matches, selected.value ?? []))
const label = computed(() => {
  const count = selection.value.indexes.length
  if (selection.value.limited) return 'Seleccionar primeiras ' + count
  if (query.value.trim() || selected.value?.length) return 'Adicionar à selecção (' + count + ')'
  return 'Seleccionar todas'
})
watch([query, delivery], () => { page.value = 1 })
watch(partial, value => { if (!value) delivery.value = 'all' })
</script>

<template>
  <div class="mt-2 text-sm">
    <div v-if="partial" class="flex border-b border-[var(--pl-line)]" role="group" aria-label="Estado da entrega">
      <button v-for="filter in filters" :key="filter.value" type="button" class="-mb-px flex min-h-11 flex-1 items-center justify-center gap-1 border-b py-2 max-sm:flex-col max-sm:text-xs"
        :class="delivery === filter.value ? 'border-[var(--pl-accent)] font-semibold text-[var(--pl-accent-text)]' : 'pl-muted border-transparent'"
        :aria-pressed="delivery === filter.value" :aria-label="filter.label + ' (' + filter.count + ')'" @click="delivery = filter.value">
        <span>{{ filter.label }}</span><span class="pl-num">{{ filter.count }}</span>
      </button>
    </div>
    <div v-if="samples.length > 10" class="space-y-2 py-2">
      <BaseInput v-model="query" type="search" class="ds-field" :placeholder="searchLabel"
        :aria-label="searchLabel" @keydown.enter.prevent />
      <nav class="flex flex-wrap items-center justify-between gap-2" aria-label="Amostras do pedido">
        <button type="button" class="ds-link min-h-10 disabled:opacity-50" :disabled="view.current === 1" @click="page = view.current - 1">Anteriores</button>
        <span class="pl-num" aria-live="polite">{{ view.matches.length ? view.first + '–' + view.last + ' de ' + view.matches.length : 'Sem resultados' }}</span>
        <button type="button" class="ds-link min-h-10 disabled:opacity-50" :disabled="view.current === view.pages" @click="page = view.current + 1">Seguintes</button>
      </nav>
    </div>
    <slot name="selection" :matches="view.matches" :filtered="Boolean(query.trim())" />
    <div v-if="selected && samples.length > 1" class="flex flex-wrap items-center justify-between gap-x-3">
      <span class="pl-muted" role="status">{{ selected.length }} seleccionadas<span v-if="samples.length > 50"> · Máximo de 50 por recepção</span></span>
      <button v-if="selection.indexes.length" type="button" class="ds-link min-h-10" :disabled="busy"
        @click="selected = [...selected, ...selection.indexes]">{{ label }}</button>
      <button v-if="selected.length" type="button" class="ds-link min-h-10" :disabled="busy" @click="selected = []">Limpar selecção</button>
    </div>
    <ol class="divide-y divide-[var(--pl-line)]">
      <li v-for="{ sample, index } in view.rows" :key="index" class="wrap-anywhere">
        <slot :sample="sample" :index="index" />
      </li>
    </ol>
  </div>
</template>
