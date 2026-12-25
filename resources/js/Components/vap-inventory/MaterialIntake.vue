<script setup>
import { computed, onBeforeUnmount, ref } from 'vue'
import { Link } from '@inertiajs/vue3'
import { ArrowRight } from '@lucide/vue'
import SlideOver from '@/Components/slide-over.vue'
import Combobox from '@/Components/combobox.vue'
import { withUnit } from '@/Support/inventory.mjs'

const props = defineProps({ lab: { type: Number, required: true }, canManage: Boolean, canReceive: Boolean, canCreate: Boolean })
const emit = defineEmits(['close', 'identify'])
const paths = [
  { key: 'order', label: 'Compra', title: 'Linha por receber', placeholder: 'Pedido ou item',
    note: 'Escolha o artigo recebido. No pedido, confirme a quantidade e indique o lote do produtor. Receba cada lote em separado.', visible: props.canReceive },
  { key: 'lot', label: 'Lote existente', title: 'Lote a identificar', placeholder: 'QR, lote ou item',
    note: 'Pode identificar um lote recebido ainda fechado, sem consumos ou transferências. A identificação coloca o saldo em quarentena.', visible: props.canManage },
  { key: 'loose', label: 'Sem lote', title: 'Saldo a identificar', placeholder: 'Nome ou código do item',
    note: 'Escolha o armazém onde já existe saldo sem lote. A identificação mantém a quantidade física e reserva a parcela para verificação.', visible: props.canManage },
].filter(path => path.visible)
const path = ref(paths[0])
const choice = ref(null)
const selected = computed(() => choice.value?.item)
let request
onBeforeUnmount(() => request?.abort())
function choose(next) {
  request?.abort()
  choice.value = null
  path.value = next
}
async function search(term) {
  request?.abort()
  request = new AbortController()
  const url = route('vap-inventory.reference-materials.intake', { context_lab_id: props.lab, kind: path.value.key, search: term.trim() })
  const response = await fetch(url, { signal: request.signal, headers: { Accept: 'application/json' } })
  if (!response.ok) throw new Error('Não foi possível consultar os registos.')
  const records = await response.json()
  return records.map(item => ({
    item, value: item.id, label: [item.number, item.name].filter(Boolean).join(' · '),
    optionDetail: item.warehouse + ' · ' + withUnit(item.quantity, item.unit),
  }))
}
</script>

<template>
  <SlideOver title="Registar entrada" description="Materiais de referência" size="narrow" @closed="emit('close')">
    <template #content>
      <div class="grid min-w-0 gap-5 p-5 sm:p-7">
        <div v-if="paths.length > 1" class="pl-segmented flex-wrap justify-self-start" role="group" aria-label="Origem do material">
          <button v-for="row in paths" :key="row.key" type="button" :aria-pressed="path.key === row.key" @click="choose(row)">{{ row.label }}</button>
        </div>
        <p class="text-sm pl-muted">{{ path.note }}</p>
        <Combobox :key="path.key" v-model="choice" :title-label="path.title" :load-options="search" :placeholder="path.placeholder"
          no-results-label="Sem registos elegíveis. Confirme se o item admite consumos por lote." />
        <p v-if="selected" class="pl-banner text-sm wrap-anywhere">{{ choice.optionDetail }}</p>
        <div v-if="canCreate" class="grid gap-1 border-t border-[var(--pl-line)] pt-4 text-sm">
          <p class="pl-muted">Para materiais novos, defina o tipo no catálogo antes da compra.</p>
          <Link class="ds-link justify-self-start" :href="route('vap-inventory.items.create', { inventory_type: 'material', reference: 1 })">Criar material no catálogo</Link>
        </div>
      </div>
    </template>
    <template #action_buttons>
      <div class="flex flex-wrap justify-end gap-2">
        <button type="button" class="ds-button ds-button-quiet" @click="emit('close')">Cancelar</button>
        <Link v-if="selected?.url" :href="selected.url" class="ds-button ds-button-primary">{{ path.key === 'order' ? 'Receber item' : 'Identificar lote' }} <ArrowRight aria-hidden="true" /></Link>
        <button v-else type="button" class="ds-button ds-button-primary" :disabled="!selected" @click="emit('identify', selected)">Continuar</button>
      </div>
    </template>
  </SlideOver>
</template>
