<template>
  <SlideOver v-if="show" size="narrow" title="Ajustar existências" :description="item.name" :disabled="form.processing" @closed="emit('close')">
    <template #content>
      <form id="adjust-stock-form" class="space-y-6 p-6" @submit.prevent="submit">
        <BaseSelect v-model="form.warehouse_id" label="Armazém" required :error="form.errors.warehouse_id">
          <option v-for="position in inventory" :key="position.warehouse_id" :value="position.warehouse_id">{{ position.warehouse?.name || 'Armazém' }}</option>
        </BaseSelect>
        <BaseSelect v-if="lots.length" v-model="form.batch_id" label="Lote" :error="form.errors.batch_id">
          <option value="">Fora de lote</option>
          <option v-for="lot in lots" :key="lot.id" :value="lot.id">{{ lot.batch_number }} · {{ withUnit(lot.qty_remaining, unit) }}{{ lot.expired ? ' · fora de validade' : '' }}</option>
        </BaseSelect>

        <fieldset class="min-w-0">
          <legend class="ds-field-label">O que aconteceu</legend>
          <div class="pl-segmented mt-2" role="radiogroup" aria-label="Tipo de ajuste">
            <button v-for="option in adjustments" :key="option.value" type="button" role="radio" :aria-checked="form.adjustment_type === option.value" @click="form.adjustment_type = option.value">{{ option.label }}</button>
          </div>
        </fieldset>

        <BaseInput v-model="form.quantity" type="number" inputmode="decimal" step="0.0001" :min="form.adjustment_type === 'set' ? 0 : 0.0001" required
          :label="`${adjustments.find(option => option.value === form.adjustment_type).field}${unit ? ` (${unit})` : ''}`" :error="form.errors.quantity" />
        <StockChange v-if="position" :position="position" :after="after" :unit="unit" :label="position.warehouse?.name" />

        <BaseSelect v-model="form.reason" label="Motivo" required :error="form.errors.reason">
          <option value="">Escolha o motivo</option>
          <option v-for="reason in adjustmentReasons" :key="reason.value" :value="reason.value">{{ reason.label }}</option>
        </BaseSelect>
        <BaseTextarea v-model="form.notes" label="Observações" :rows="3" :error="form.errors.notes" hint="Fica no histórico do item, com o seu nome e a hora." />
      </form>
    </template>
    <template #action_buttons>
      <div class="flex justify-end gap-3">
        <button type="button" class="ds-button ds-button-secondary" :disabled="form.processing" @click="emit('close')">Cancelar</button>
        <button type="submit" form="adjust-stock-form" class="ds-button ds-button-primary" :disabled="form.processing || !isFormValid">{{ form.processing ? 'A guardar…' : 'Guardar ajuste' }}</button>
      </div>
    </template>
  </SlideOver>
</template>

<script setup>
import { computed, watch } from 'vue'
import { useForm } from '@inertiajs/vue3'
import BaseInput from '@/Components/base/BaseInput.vue'
import BaseSelect from '@/Components/base/BaseSelect.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import SlideOver from '@/Components/slide-over.vue'
import StockChange from '@/Components/vap-inventory/StockChange.vue'
import { adjustmentReasons, usableLots, withUnit } from '@/Support/inventory.mjs'

const props = defineProps({
  show: Boolean,
  item: { type: Object, default: () => ({}) },
  inventory: { type: Array, default: () => [] },
})
const emit = defineEmits(['close', 'success'])

const adjustments = [
  { value: 'add', label: 'Entrou', field: 'Quantidade que entrou' },
  { value: 'remove', label: 'Saiu', field: 'Quantidade que saiu' },
  { value: 'set', label: 'Corrigir saldo', field: 'Saldo certo' },
]

const form = useForm({ warehouse_id: '', batch_id: '', adjustment_type: 'add', quantity: '', reason: '', notes: '' })
const unit = computed(() => (typeof props.item?.unit === 'object' ? props.item.unit?.code : props.item?.unit) || '')
const position = computed(() => props.inventory.find(stock => stock.warehouse_id === Number(form.warehouse_id)) ?? null)
const lots = computed(() => usableLots(position.value))
const lot = computed(() => lots.value.find(batch => batch.id === Number(form.batch_id)) ?? null)

// Correcting a lot moves the warehouse balance by the difference in that lot.
const after = computed(() => {
  if (!position.value || form.quantity === '' || form.quantity === null) return null
  const quantity = Number(form.quantity)
  const available = Number(position.value.qty_available)
  const change = { add: quantity, remove: -quantity, set: quantity - Number(lot.value ? lot.value.qty_remaining : available) }[form.adjustment_type]
  return Math.round((available + change) * 10000) / 10000
})
const isFormValid = computed(() => Boolean(position.value && form.reason) && after.value !== null && after.value >= 0)

watch(() => props.show, (show) => {
  if (!show) return
  form.reset()
  form.clearErrors()
  if (props.inventory.length === 1) form.warehouse_id = props.inventory[0].warehouse_id
})
watch(() => form.warehouse_id, () => { form.batch_id = '' })

const submit = () => {
  if (!isFormValid.value) return

  form.transform(data => ({ ...data, batch_id: data.batch_id || null })).post(route('vap-inventory.items.adjust-stock', props.item.id), {
    preserveScroll: true,
    onSuccess: () => emit('success'),
  })
}
</script>
