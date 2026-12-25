<script setup>
import { onUnmounted } from 'vue'
import { useHttp } from '@inertiajs/vue3'
import Combobox from '@/Components/combobox.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import { instrumentOption } from '@/Support/environment.mjs'

const instrument = defineModel({ type: Object, default: null })
defineProps({ error: String, disabled: Boolean })
const lookup = useHttp({})
async function choices(term) {
  const items = await lookup.get(route('vap-inventory.equipment.choices', { q: term }))
  return items.filter(row => !row.retired).map(instrumentOption)
}
onUnmounted(() => lookup.cancel())
</script>

<template>
  <div class="grid min-w-0 gap-2">
    <Combobox v-model="instrument" title-label="Equipamento de medição" :disable-input="disabled" :load-options="choices"
      placeholder="Nome, código ou número de série" :has-error="error || false" />
    <p v-if="error" class="ds-field-error" role="alert">{{ error }}</p>
    <div v-if="instrument" class="flex flex-wrap items-center gap-2 text-sm">
      <StatusChip :tone="instrument.ready ? 'ok' : 'bad'">{{ instrument.optionDetail }}</StatusChip>
      <p v-if="!instrument.ready">Escolha um instrumento disponível.</p>
      <p v-else class="pl-muted">A ficha será verificada ao guardar.</p>
    </div>
  </div>
</template>
