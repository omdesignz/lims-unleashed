<template>
  <SlideOver v-if="show" size="narrow" title="Registar consumo" :description="item.name" :disabled="form.processing" @closed="emit('close')">
    <template #content>
      <form id="consume-reagent-form" class="space-y-6 p-6" @submit.prevent="submit">
        <p v-if="!availableInventory.length" class="pl-banner pl-banner-warn text-sm">Nenhum armazém tem existências deste item.</p>
        <div class="grid gap-4 sm:grid-cols-2">
          <BaseSelect v-model="form.warehouse_id" label="Armazém" required :error="form.errors.warehouse_id">
            <option value="">Escolha o armazém</option>
            <option v-for="stock in availableInventory" :key="stock.warehouse_id" :value="stock.warehouse_id">{{ stock.warehouse?.name || 'Armazém' }}</option>
          </BaseSelect>
          <BaseSelect v-if="lots.length" v-model="form.batch_id" label="Lote" :error="form.errors.batch_id" hint="O primeiro a vencer já está escolhido.">
            <option value="">Fora de lote</option>
            <option v-for="lot in lots" :key="lot.id" :value="lot.id">{{ lot.batch_number }} · {{ withUnit(lot.qty_remaining, unit) }}{{ lot.expiry_date ? ` · ${lot.expired ? 'venceu a' : 'até'} ${formatDate(lot.expiry_date)}` : '' }}</option>
          </BaseSelect>
        </div>

        <BaseInput v-model="form.quantity_used" type="number" inputmode="decimal" step="0.0001" min="0.0001" required
          :label="`Quantidade usada${unit ? ` (${unit})` : ''}`" :error="form.errors.quantity_used || (lot && Number(form.quantity_used) > Number(lot.qty_remaining) ? `O lote só tem ${withUnit(lot.qty_remaining, unit)}.` : '')" />
        <StockChange v-if="selectedInventory" :position="selectedInventory" :after="after" :unit="unit" :label="selectedInventory.warehouse?.name" />

        <div class="grid gap-4 sm:grid-cols-2">
          <DateTimePicker v-model="form.date" label="Data" required :max="laboratoryDate(new Date())" :error="form.errors.date" />
          <DateTimePicker v-model="form.used_at" type="time" label="Hora" :error="form.errors.used_at" />
          <BaseInput v-model="form.used_by" label="Usado por" required maxlength="255" :error="form.errors.used_by" />
          <BaseSelect v-model="form.usage_type" label="Para quê" :error="form.errors.usage_type">
            <option v-for="type in usageTypes" :key="type.value" :value="type.value">{{ type.label }}</option>
          </BaseSelect>
        </div>
        <BaseInput v-model="form.project" label="Ensaio ou projecto" maxlength="255" :error="form.errors.project" />
        <BaseTextarea v-model="form.remarks" label="Observações" :rows="2" :error="form.errors.remarks" />

        <div v-if="isExpired" class="pl-banner pl-banner-bad items-start">
          <div class="space-y-3 text-sm">
            <p><strong>Fora de validade.</strong> {{ lot?.expired ? `O lote ${lot.batch_number} venceu a ${formatDate(lot.expiry_date)}.` : `Este reagente venceu a ${formatDate(item.reagent_expiry_date)}.` }}</p>
            <label class="flex items-center gap-3"><CheckboxInput v-model="form.authorized_usage" type="checkbox" class="ds-checkbox" /> O uso fora de validade está autorizado</label>
          </div>
        </div>
      </form>
    </template>
    <template #action_buttons>
      <div class="flex justify-end gap-3">
        <button type="button" class="ds-button ds-button-secondary" :disabled="form.processing" @click="emit('close')">Cancelar</button>
        <button type="submit" form="consume-reagent-form" class="ds-button ds-button-primary" :disabled="form.processing || !isFormValid">{{ form.processing ? 'A guardar…' : 'Registar consumo' }}</button>
      </div>
    </template>
  </SlideOver>
</template>

<script setup>
import { computed, watch } from 'vue'
import { useForm, usePage } from '@inertiajs/vue3'
import BaseInput from '@/Components/base/BaseInput.vue'
import BaseSelect from '@/Components/base/BaseSelect.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import CheckboxInput from '@/Components/base/CheckboxInput.vue'
import DateTimePicker from '@/Components/base/DateTimePicker.vue'
import SlideOver from '@/Components/slide-over.vue'
import StockChange from '@/Components/vap-inventory/StockChange.vue'
import { usableLots, withUnit } from '@/Support/inventory.mjs'
import { formatDate, laboratoryDate } from '@/Utils/presentation.mjs'

const props = defineProps({
  show: Boolean,
  item: { type: Object, default: () => ({}) },
  inventory: { type: Array, default: () => [] },
  /** The item itself is past its date, whatever the lot. */
  expired: Boolean,
})
const emit = defineEmits(['close', 'success'])
const page = usePage()

const usageTypes = [
  { value: 'testing', label: 'Ensaios' },
  { value: 'qc', label: 'Controlo de qualidade' },
  { value: 'calibration', label: 'Calibração' },
  { value: 'experiment', label: 'Validação ou estudo' },
  { value: 'maintenance', label: 'Manutenção' },
  { value: 'production', label: 'Preparação de soluções' },
  { value: 'training', label: 'Formação' },
  { value: 'other', label: 'Outro' },
]

const now = () => laboratoryDate(new Date(), true).slice(11, 16)
const form = useForm({
  reagent_id: props.item?.id, warehouse_id: '', batch_id: null, date: laboratoryDate(new Date()), quantity_used: '',
  used_by: '', used_at: now(), project: '', usage_type: 'testing', remarks: '', authorized_usage: false,
})

const unit = computed(() => props.item?.unit?.code || '')
const availableInventory = computed(() => props.inventory.filter(stock => Number(stock.qty_available) > 0))
const selectedInventory = computed(() => availableInventory.value.find(stock => stock.warehouse_id === Number(form.warehouse_id)) ?? null)
const lots = computed(() => usableLots(selectedInventory.value))
const lot = computed(() => lots.value.find(batch => batch.id === Number(form.batch_id)) ?? null)
const isExpired = computed(() => lot.value ? lot.value.expired : props.expired)
const after = computed(() => selectedInventory.value && Number(form.quantity_used) > 0
  ? Math.round((Number(selectedInventory.value.qty_available) - Number(form.quantity_used)) * 10000) / 10000
  : null)
const isFormValid = computed(() => Boolean(form.date && form.used_by) && after.value !== null && after.value >= 0
  && (!lot.value || Number(form.quantity_used) <= Number(lot.value.qty_remaining))
  && (!isExpired.value || form.authorized_usage))

watch(() => props.show, (show) => {
  if (!show) return
  form.reset()
  form.clearErrors()
  Object.assign(form, { date: laboratoryDate(new Date()), used_at: now(), used_by: page.props.auth?.user?.name ?? '' })
  if (availableInventory.value.length === 1) form.warehouse_id = availableInventory.value[0].warehouse_id
})
watch(selectedInventory, () => {
  form.batch_id = lots.value[0]?.id ?? null
  form.authorized_usage = false
})

const submit = () => {
  if (!isFormValid.value) return

  form.transform(data => ({
    ...data,
    used_at: data.used_at ? `${data.date}T${data.used_at}:00` : null,
  })).post(route('vap-inventory.reagents.consume', props.item.id), {
    preserveScroll: true,
    onSuccess: () => emit('success'),
  })
}
</script>
