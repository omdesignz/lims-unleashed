<script setup>
import { onBeforeUnmount, ref, watch } from 'vue'
import Combobox from '@/Components/combobox.vue'
import { formatDate } from '@/Utils/presentation.mjs'

const props = defineProps({
  lab: { type: Number, required: true },
  error: { type: String, default: '' },
})
const control = defineModel({ type: Object, default: null })
const choice = ref(null)
const loading = ref(false)
const failed = ref(false)
const retry = ref(0)
let request
onBeforeUnmount(() => request?.abort())

async function controls(query, signal) {
  const url = route('vap-inventory.reagents.controls', { context_lab_id: props.lab, ...query })
  const response = await fetch(url, { signal, headers: { Accept: 'application/json' } })
  if (!response.ok) throw new Error('Não foi possível consultar a ficha de controlo.')
  return response.json()
}
async function search(query) {
  request?.abort()
  request = new AbortController()
  const records = await controls({ search: query.trim().slice(0, 120) }, request.signal)
  return records.map(row => ({
    value: row.id,
    label: [row.code || '#' + row.id, row.name].filter(Boolean).join(' · '),
    optionDetail: row.received ? 'Recepção · ' + formatDate(row.received) : '',
  }))
}

watch([choice, retry], async ([next], _, onCleanup) => {
  const selection = new AbortController()
  onCleanup(() => selection.abort())
  control.value = null
  failed.value = false
  loading.value = Boolean(next)
  if (!next) return
  try {
    const [record] = await controls({ entry: next.value }, selection.signal)
    if (!selection.signal.aborted) {
      if (!record?.revision || record.id !== next.value) throw new Error('Ficha indisponível.')
      control.value = record
    }
  } catch {
    if (!selection.signal.aborted) failed.value = true
  } finally {
    if (!selection.signal.aborted) loading.value = false
  }
})
</script>

<template>
  <div class="grid min-w-0 content-start gap-2">
    <Combobox v-model="choice" title-label="Ficha de CQ interno" :load-options="search" :has-error="Boolean(error || failed)"
      placeholder="Código, nome ou lote" no-results-label="Nenhum controlo interno nesta pesquisa." />
    <p v-if="loading" role="status" class="text-xs text-[var(--pl-muted)]">A confirmar a ficha…</p>
    <p v-else-if="failed || error" role="alert" class="ds-field-error">
      {{ error || 'Não foi possível confirmar a ficha. Verifique a selecção.' }}
      <button v-if="choice" type="button" class="ds-link" @click="retry++">Actualizar ficha</button>
    </p>
    <p v-else-if="control?.decided" class="pl-banner pl-banner-warn text-sm">Esta ficha já tem uma decisão. O novo consumo exige uma revisão.</p>
    <p v-else-if="control" class="text-xs text-[var(--pl-muted)]">O registo desconta o saldo e abre a ficha com o consumo associado.</p>
  </div>
</template>
