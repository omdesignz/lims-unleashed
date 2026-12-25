<template>
  <SlideOver v-if="show" size="narrow" title="Transferir existências" :description="item.name" :disabled="form.processing" @closed="emit('close')">
    <template #content>
      <form id="transfer-stock-form" class="space-y-6 p-6" @submit.prevent="submit">
        <div class="grid gap-4 sm:grid-cols-2">
          <BaseSelect v-model="form.source_id" label="Sai de" required :error="form.errors.source_id">
            <option value="">Escolha o armazém</option>
            <option v-for="stock in sources" :key="stock.warehouse_id" :value="stock.warehouse_id">{{ stock.warehouse?.name || 'Armazém' }} · {{ withUnit(stock.usable_quantity, unit) }}</option>
          </BaseSelect>
          <BaseSelect v-model="form.destination_id" label="Vai para" required :error="form.errors.destination_id">
            <option value="">Escolha o armazém</option>
            <option v-for="warehouse in destinations" :key="warehouse.id" :value="warehouse.id">{{ warehouse.name }}</option>
          </BaseSelect>
        </div>
        <p v-if="!sources.length" class="pl-banner pl-banner-warn text-sm">Nenhum armazém tem existências deste item para transferir.</p>

        <LotPicker v-model="form.batch_id" :position="source" :date="form.sent_date" :unit="unit" :error="form.errors.batch_id" />
        <BaseInput v-model="form.qty" :max="selected.max" :hint="source ? 'Máximo na origem · ' + withUnit(selected.max, unit) : ''" type="number" inputmode="decimal" step="0.0001" min="0.0001" required :label="`Quantidade${unit ? ` (${unit})` : ''}`" :error="form.errors.qty" />
        <StockChange v-if="source" :position="{ ...source, qty_available: source.usable_quantity }" :after="after" :unit="unit" :label="source.warehouse?.name" />

        <div class="grid gap-4 sm:grid-cols-2">
          <DateTimePicker v-model="form.sent_date" label="Data de saída" :max="laboratoryDate(new Date())" :error="form.errors.sent_date" />
          <DateTimePicker v-model="form.expected_date" label="Chegada prevista" :min="form.sent_date" :error="form.errors.expected_date" />
        </div>
        <BaseTextarea v-model="form.obs" label="Observações" :rows="3" :error="form.errors.obs" hint="A quantidade fica reservada na origem até o destino confirmar a recepção." />
      </form>
    </template>
    <template #action_buttons>
      <div class="flex justify-end gap-3">
        <button type="button" class="ds-button ds-button-secondary" :disabled="form.processing" @click="emit('close')">Cancelar</button>
        <button type="submit" form="transfer-stock-form" class="ds-button ds-button-primary" :disabled="form.processing || !isFormValid">{{ form.processing ? 'A guardar…' : 'Criar transferência' }}</button>
      </div>
    </template>
  </SlideOver>
</template>

<script setup>
import LotPicker from '@/Components/vap-inventory/LotPicker.vue'
import { selectedSource, suggestedBatch } from '@/Support/inventoryLots.mjs'
import { computed, watch } from 'vue'
import { useForm } from '@inertiajs/vue3'
import BaseInput from '@/Components/base/BaseInput.vue'
import BaseSelect from '@/Components/base/BaseSelect.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import DateTimePicker from '@/Components/base/DateTimePicker.vue'
import SlideOver from '@/Components/slide-over.vue'
import StockChange from '@/Components/vap-inventory/StockChange.vue'
import { withUnit } from '@/Support/inventory.mjs'
import { laboratoryDate } from '@/Utils/presentation.mjs'

const props = defineProps({
  show: Boolean,
  item: { type: Object, default: () => ({}) },
  inventory: { type: Array, default: () => [] },
  /** Every active warehouse: the item may go where it has never been. */
  warehouses: { type: Array, default: () => [] },
})
const emit = defineEmits(['close', 'success'])

const form = useForm({ item_id: props.item?.id, source_id: '', batch_id: '', destination_id: '', qty: '', expected_date: '', sent_date: laboratoryDate(new Date()), obs: '' })
const unit = computed(() => props.item?.unit?.code || '')
const sources = computed(() => props.inventory.filter(stock => Number(stock.usable_quantity) > 0))
const destinations = computed(() => props.warehouses.filter(warehouse => warehouse.id !== Number(form.source_id)))
const source = computed(() => sources.value.find(stock => stock.warehouse_id === Number(form.source_id)) ?? null)
const selected = computed(() => selectedSource(source.value, form.batch_id, form.sent_date))
const after = computed(() => source.value && Number(form.qty) > 0 ? Math.round((Number(source.value.usable_quantity) - Number(form.qty)) * 10000) / 10000 : null)
const isFormValid = computed(() => Boolean(form.destination_id) && after.value !== null && after.value >= 0 && Number(form.qty) <= selected.value.max)

watch(() => props.show, (show) => {
  if (!show) return
  form.reset()
  form.clearErrors()
  form.sent_date = laboratoryDate(new Date())
  if (sources.value.length === 1) form.source_id = sources.value[0].warehouse_id
})
watch(source, (position) => { form.batch_id = suggestedBatch(position, form.sent_date) })
watch(() => form.source_id, (id) => { if (Number(id) === Number(form.destination_id)) form.destination_id = '' })

const submit = () => {
  if (!isFormValid.value) return

  form.post(route('vap-inventory.transfers.store'), {
    preserveScroll: true,
    onSuccess: () => emit('success'),
  })
}
</script>
