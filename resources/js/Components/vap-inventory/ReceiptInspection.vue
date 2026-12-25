<script setup>
import { computed } from 'vue'
import BaseInput from '@/Components/base/BaseInput.vue'
import DateTimePicker from '@/Components/base/DateTimePicker.vue'
import CheckboxInput from '@/Components/base/CheckboxInput.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import { receiptHold, suggestedMaterialUse } from '@/Support/inventoryLots.mjs'

const props = defineProps({
  line: { type: Object, required: true },
  blocked: Boolean,
  reporting: Boolean,
  single: Boolean,
})
const entry = defineModel({ type: Object, required: true })
const mode = computed(() => props.line.item?.consumption_mode || suggestedMaterialUse(props.line.item?.category))
const hold = computed(() => receiptHold(props.line, entry.value, props.blocked, props.reporting))
</script>

<template>
  <fieldset class="min-w-0 space-y-3 border-t border-[var(--pl-line)] pt-3">
    <legend class="sr-only">Inspecção de {{ line.item?.name }}</legend>
    <div class="flex flex-wrap items-center justify-between gap-2">
      <span class="text-sm font-medium">{{ single ? 'Inspecção do lote' : line.item?.name }}</span>
      <StatusChip :tone="hold ? 'wait' : 'ok'">{{ hold ? 'Quarentena' : 'Aceite' }}</StatusChip>
    </div>
    <div class="grid gap-3 sm:grid-cols-2">
      <BaseInput v-model="entry.batch_number" :label="entry.is_reference_material ? 'Lote do produtor' : 'Lote do fornecedor'"
        :required="entry.is_reference_material" maxlength="120" :placeholder="entry.is_reference_material ? 'Conforme o documento' : 'Automático se estiver vazio'" />
      <DateTimePicker v-model="entry.expiry_date" label="Validade" type="date" />
    </div>
    <label v-if="['reference', 'reagent', 'consumable'].includes(mode)" class="flex items-center gap-2 text-sm">
      <CheckboxInput v-model="entry.is_reference_material" :disabled="mode === 'reference'" class="ds-checkbox" />
      Material de referência
    </label>
    <label class="flex items-center gap-2 text-sm">
      <CheckboxInput v-model="entry.quarantine" type="checkbox" class="ds-checkbox" />
      Manter em quarentena para inspecção
    </label>
    <BaseInput v-model="entry.inspection" :required="entry.quarantine" maxlength="500"
      :label="entry.quarantine ? 'Motivo da quarentena' : 'Nota de inspecção'" placeholder="Condição da entrega ou documento verificado" />
    <p v-if="hold" role="status" class="pl-banner pl-banner-warn text-sm">{{ hold }}. A quantidade entra no saldo físico e fica bloqueada até à libertação.</p>
  </fieldset>
</template>
