<script setup>
import { useForm } from '@inertiajs/vue3'
import BaseInput from '@/Components/base/BaseInput.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import DateTimePicker from '@/Components/base/DateTimePicker.vue'
import CheckboxInput from '@/Components/base/CheckboxInput.vue'
import SlideOver from '@/Components/slide-over.vue'
import { withUnit } from '@/Support/inventory.mjs'
import { laboratoryDate } from '@/Utils/presentation.mjs'

const props = defineProps({ canIdentifyMaterial: Boolean, controlled: Boolean, item: { type: Object, required: true }, position: { type: Object, required: true } })
const emit = defineEmits(['close'])
const today = laboratoryDate(new Date())
const form = useForm({
  batch_number: '', received_date: '', expiry_date: '', quantity: '', reason: '', quarantine: false,
  is_reference_material: props.item.consumption_mode === 'reference',
  expected_loose: props.position.loose_quantity,
})
function submit() {
  if (form.processing) return
  form.post(route('vap-inventory.lots.register', props.position.id), { onSuccess: () => emit('close') })
}
</script>

<template>
  <SlideOver size="narrow" title="Identificar lote" :description="item.name + ' · ' + position.warehouse.name" :disabled="form.processing" @closed="emit('close')">
    <template #content>
      <form id="identify-lot" class="grid gap-5 p-6" @submit.prevent="submit">
        <p class="pl-banner text-sm">Identifique até {{ withUnit(position.loose_quantity, item.unit?.code) }} sem lote. O saldo físico mantém-se.</p>
        <BaseInput v-model="form.batch_number" label="Número do lote" required maxlength="120" :error="form.errors.batch_number" />
        <BaseInput v-model="form.quantity" type="number" label="Quantidade a identificar" required min="0.0001" step="0.0001" :max="position.loose_quantity" :error="form.errors.quantity" />
        <div class="grid gap-4 sm:grid-cols-2">
          <DateTimePicker v-model="form.received_date" :required="form.is_reference_material" label="Recepção" type="date" :max="today" :error="form.errors.received_date" />
          <DateTimePicker v-model="form.expiry_date" label="Validade" type="date" :error="form.errors.expiry_date" />
        </div>
        <label v-if="canIdentifyMaterial" class="flex items-center gap-2 text-sm">
          <CheckboxInput v-model="form.is_reference_material" :disabled="item.consumption_mode === 'reference'" />
          Material de referência
        </label>
        <p v-if="form.is_reference_material" class="pl-banner text-sm">Indique o lote do produtor e a data de recepção. O saldo fica em quarentena até verificar o documento e libertar o lote.</p>
        <label v-else class="flex items-center gap-2 text-sm"><CheckboxInput v-model="form.quarantine" type="checkbox" /> Manter em quarentena</label>
        <p v-if="controlled && !form.is_reference_material" class="pl-banner text-sm">Este material exige controlo. O lote fica em quarentena até o laboratório decidir. Registe depois as amostras na ficha do lote.</p>
        <p v-else-if="!form.is_reference_material" class="text-sm text-[var(--pl-muted)]">Os lotes vencidos e os reagentes sem validade confirmada ficam em quarentena.</p>
        <BaseTextarea v-model="form.reason" label="Evidência da identificação" :rows="3" required minlength="5" maxlength="1500" placeholder="Documento de entrada ou etiqueta conferida" :error="form.errors.reason" />
      </form>
    </template>
    <template #action_buttons>
      <button type="button" class="ds-button ds-button-quiet" :disabled="form.processing" @click="emit('close')">Cancelar</button>
      <button form="identify-lot" type="submit" class="ds-button ds-button-primary" :disabled="form.processing">Identificar lote</button>
    </template>
  </SlideOver>
</template>
