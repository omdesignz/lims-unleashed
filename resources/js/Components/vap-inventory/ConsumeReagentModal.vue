<template>
  <SlideOver v-if="show" size="narrow" title="Registar consumo" :description="item.name" :disabled="form.processing" @closed="emit('close')">
    <template #content>
      <form id="consume-reagent-form" class="space-y-6 p-6" @submit.prevent="submit">
        <p v-if="!availableInventory.length" class="pl-banner pl-banner-warn text-sm">Nenhum armazém tem saldo disponível para consumo.</p>
        <div class="grid gap-4 sm:grid-cols-2">
          <BaseSelect v-model="form.warehouse_id" label="Armazém" required :error="form.errors.warehouse_id">
            <option value="">Escolha o armazém</option>
            <option v-for="stock in availableInventory" :key="stock.warehouse_id" :value="stock.warehouse_id">{{ stock.warehouse?.name || 'Armazém' }}</option>
          </BaseSelect>
          <LotPicker v-model="form.batch_id" :position="selectedInventory" :date="form.date" :unit="unit" :error="form.errors.batch_id" />
        </div>

        <div v-if="source.material_certificate" class="grid gap-1 text-sm wrap-anywhere">
          <p class="pl-muted">Certificado · {{ source.material_certificate.number }} · v{{ source.material_certificate.version }} · {{ source.material_certificate.producer }}</p>
          <Link v-if="canUseInControl && !source.blocked" class="ds-link justify-self-start"
            :href="route('vap-inventory.reagents.consumption.create', { item_id: item.id, warehouse_id: form.warehouse_id, batch_id: source.id, quality: 1 })">
            Usar em CQ interno
          </Link>
        </div>
        <BaseInput v-model="form.quantity_used" type="number" inputmode="decimal" step="0.0001" min="0.0001" required
          :label="`Quantidade usada${unit ? ` (${unit})` : ''}`" :max="source.max" :error="form.errors.quantity_used || (selectedInventory && Number(form.quantity_used) > source.max ? 'Saldo insuficiente na origem seleccionada.' : '')"
          :hint="selectedInventory ? 'Disponível na origem · ' + withUnit(source.max, unit) : ''" />
        <StockChange v-if="selectedInventory" :position="{ ...selectedInventory, qty_available: selectedInventory.usable_quantity }" :after="after" :unit="unit" :label="selectedInventory.warehouse?.name" />

        <div class="grid gap-4 sm:grid-cols-2">
          <DateTimePicker v-model="form.date" label="Data" required :max="laboratoryDate(new Date())" :error="form.errors.date" />
          <DateTimePicker v-model="form.used_at" type="time" label="Hora" :error="form.errors.used_at" />
          <BaseInput v-model="form.used_by" label="Usado por" required maxlength="255" :error="form.errors.used_by" />
          <BaseSelect v-model="form.usage_type" label="Para quê" :error="form.errors.usage_type">
            <option v-for="type in usageTypes" :key="type.value" :value="type.value">{{ type.label }}</option>
          </BaseSelect>
        </div>
        <UsageEquipment v-model="form.equipment_id" :options="equipmentOptions" :error="form.errors.equipment_id" />
        <BaseInput v-model="form.project" label="Ensaio ou projecto" maxlength="255" :error="form.errors.project" />
        <BaseTextarea v-model="form.remarks" label="Observações" :rows="2" :error="form.errors.remarks" />

        <p v-if="form.errors.reagent_id || form.errors.consumption" class="pl-banner pl-banner-bad" role="alert">{{ form.errors.reagent_id || form.errors.consumption }}</p>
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
import LotPicker from '@/Components/vap-inventory/LotPicker.vue'
import { selectedSource, suggestedBatch } from '@/Support/inventoryLots.mjs'
import UsageEquipment from '@/Components/vap-inventory/UsageEquipment.vue'
import { computed, watch } from 'vue'
import { Link, useForm, usePage } from '@inertiajs/vue3'
import BaseInput from '@/Components/base/BaseInput.vue'
import BaseSelect from '@/Components/base/BaseSelect.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import DateTimePicker from '@/Components/base/DateTimePicker.vue'
import SlideOver from '@/Components/slide-over.vue'
import StockChange from '@/Components/vap-inventory/StockChange.vue'
import { withUnit } from '@/Support/inventory.mjs'
import { laboratoryDate } from '@/Utils/presentation.mjs'

const props = defineProps({
  show: Boolean, canUseInControl: Boolean,
  item: { type: Object, default: () => ({}) },
  inventory: { type: Array, default: () => [] },
  equipmentOptions: { type: Array, default: () => [] },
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
  used_by: '', used_at: now(), project: '', usage_type: 'testing', remarks: '', equipment_id: '',
})

const unit = computed(() => props.item?.unit?.code || '')
const availableInventory = computed(() => props.inventory.filter(stock => Number(stock.usable_quantity) > 0))
const selectedInventory = computed(() => availableInventory.value.find(stock => stock.warehouse_id === Number(form.warehouse_id)) ?? null)
const source = computed(() => selectedSource(selectedInventory.value, form.batch_id, form.date))
const after = computed(() => selectedInventory.value && Number(form.quantity_used) > 0
  ? Math.round((Number(selectedInventory.value.usable_quantity) - Number(form.quantity_used)) * 10000) / 10000
  : null)
const isFormValid = computed(() => Boolean(form.date && form.used_by) && after.value !== null && after.value >= 0
  && Number(form.quantity_used) <= source.value.max)

watch(() => props.show, (show) => {
  if (!show) return
  form.reset()
  form.clearErrors()
  Object.assign(form, { date: laboratoryDate(new Date()), used_at: now(), used_by: page.props.auth?.user?.name ?? '' })
  if (availableInventory.value.length === 1) form.warehouse_id = availableInventory.value[0].warehouse_id
})
watch(selectedInventory, () => {
  form.batch_id = suggestedBatch(selectedInventory.value, form.date)
})

const submit = () => {
  if (!isFormValid.value) return

  form.transform(data => ({
    ...data,
    batch_id: data.batch_id || null,
    ...(source.value.material_certificate ? { material_certificate_id: source.value.material_certificate.id } : {}),
    equipment_id: data.equipment_id || null,
    used_at: data.used_at ? `${data.date}T${data.used_at}:00` : null,
  })).post(route('vap-inventory.reagents.consume', props.item.id), {
    preserveScroll: true,
    onSuccess: () => emit('success'),
  })
}
</script>
