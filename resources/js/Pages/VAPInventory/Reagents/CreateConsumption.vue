<script setup>
import LotPicker from '@/Components/vap-inventory/LotPicker.vue'
import ReagentControlPicker from '@/Components/vap-inventory/ReagentControlPicker.vue'
import { balanceAfter, consumptionPayload, previousControlUse } from '@/Support/reagentPreparation.mjs'
import { itemStock } from '@/Support/inventory.mjs'
import { selectedSource, suggestedBatch } from '@/Support/inventoryLots.mjs'
import UsageEquipment from '@/Components/vap-inventory/UsageEquipment.vue'
import { formatDate, laboratoryDate } from '@/Utils/presentation.mjs'
import BaseInput from '@/Components/base/BaseInput.vue'
import BaseSelect from '@/Components/base/BaseSelect.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import ConfirmDialog from '@/Components/confirm-dialog.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import NextStepBar from '@/Components/plano/NextStepBar.vue'
import { Link, router, useForm } from '@inertiajs/vue3'
import { computed, ref, watch } from 'vue'

/**
 * New reagent consumption (Plano form). The quantity is taken from one warehouse
 * that holds the reagent; the technician defaults to the signed-in operator and
 * the submission is confirmed before stock is written off.
 */
const props = defineProps({
  today: { type: String, default: '' },
  qualityLab: { type: Number, default: null },
  prefill: { type: Object, default: () => ({}) },
  canClassify: Boolean,
  equipmentOptions: { type: Array, default: () => [] },
  reagents: {
    type: Array,
    default: () => [],
  },
  warehouses: {
    type: Array,
    default: () => [],
  },
  users: {
    type: Array,
    default: () => [],
  },
  backUrl: {
    type: String,
    default: '',
  },
})

const quantityFormatter = new Intl.NumberFormat('pt-PT', {
  maximumFractionDigits: 4,
})

const materials = computed(() => props.reagents.filter(row => row.material !== false))

const form = useForm({
  reagent_id: materials.value.find(row => row.id === props.prefill.item_id || row.id === props.prefill.reagent_id)?.id ?? '',
  warehouse_id: '',
  equipment_id: props.equipmentOptions.find(row => row.ready && row.id === props.prefill.equipment_id)?.id ?? '',
  batch_id: '',
  quantity_used: '',
  project: '',
  usage_type: props.prefill.quality && props.qualityLab ? 'internal_qc' : 'testing',
  used_by: props.users[0]?.name ?? '',
  date: props.today || laboratoryDate(new Date()),
  remarks: '',
})

const control = ref(null)
const linked = computed(() => form.usage_type === 'internal_qc')
watch(linked, () => {
  control.value = null
  form.clearErrors('revision', 'used_on', 'purpose', 'quantity', 'used_by', 'date', 'remarks')
})
const showSubmitConfirmation = ref(false)
const maxDate = props.today || laboratoryDate(new Date())
const registerUrl = route('vap-inventory.reagents.consumption.index')

const selectedReagent = computed(() => {
  return materials.value.find((reagent) => reagent.id == form.reagent_id)
})

const availableWarehouses = computed(() => props.warehouses
  .map(warehouse => {
    const position = selectedReagent.value?.positions?.find(stock => stock.warehouse_id === warehouse.id)
    return { ...warehouse, position, available_stock: position?.usable_quantity ?? 0 }
  })
  .filter(warehouse => Number(warehouse.position?.qty_available) > 0))
const position = computed(() => availableWarehouses.value.find(row => row.id === Number(form.warehouse_id))?.position)
const selected = computed(() => selectedSource(position.value, form.batch_id, form.date))
form.transform(data => consumptionPayload(data, props.qualityLab, control.value, selected.value.certificate))
const unit = computed(() => selectedReagent.value?.unit?.code || '')
const balance = computed(() => balanceAfter(form.quantity_used, selected.value.quantity ?? null))
const previous = computed(() => previousControlUse(control.value?.uses, selected.value.id, form.date, unit.value))
const quantityHint = computed(() => {
  if (selected.value.blocked) return ''
  const maximum = 'Disponível · ' + formatQuantity(selected.value.quantity) + ' ' + unit.value
  return balance.value.error ? maximum : maximum + ' · Restam ' + balance.value.remaining + ' ' + unit.value
})
const controlError = computed(() => {
  if (!linked.value) return ''
  if (!props.qualityLab || (!selectedReagent.value?.reagent && !selected.value.is_reference_material) || !selected.value.id || !selected.value.effective_expiry) return 'Escolha um lote de reagente ou material de referência com validade confirmada.'
  if (form.errors.context_lab_id || form.errors.revision) return form.errors.context_lab_id || form.errors.revision
  if (!control.value?.revision) return 'Seleccione a ficha de controlo interno.'
  if (control.value.received && form.date < control.value.received) return 'A data de utilização não pode preceder a recepção do controlo.'
  if (form.remarks.trim().length < 3 || form.remarks.length > 500) return 'Indique a finalidade no controlo, entre 3 e 500 caracteres.'
  return ''
})
const isFormValid = computed(() => Boolean(
  form.reagent_id && form.warehouse_id && !selected.value.blocked && !balance.value.error
  && !controlError.value && (linked.value || form.used_by.trim())
  && form.date && form.date <= maxDate
  && (!form.equipment_id || props.equipmentOptions.some(item => item.ready && item.id === Number(form.equipment_id)))
  && !form.processing,
))

const reagentHint = computed(() => {
  if (!selectedReagent.value) {
    return 'Escolha um reagente ou consumível activo no laboratório.'
  }

  return [
    selectedReagent.value.category?.name,
    selectedReagent.value.unit?.code,
    selectedReagent.value.reagent_expiry_date ? `Validade do item ${formatDate(selectedReagent.value.reagent_expiry_date)}` : '',
  ].filter(Boolean).join(' · ')
})

const nextStep = computed(() => {
  if (!form.reagent_id || !form.warehouse_id) {
    return 'Seleccione o item e o armazém para validar as existências.'
  }

  if (selected.value.blocked) return selected.value.blocked
  if (!form.quantity_used) return 'Indique a quantidade utilizada nesta origem.'
  if (balance.value.error) return balance.value.error
  if (controlError.value) return controlError.value
  return 'Saída de ' + balance.value.quantity + ' ' + unit.value + ' em ' + getWarehouseName(form.warehouse_id) + '. Ficam ' + balance.value.remaining + ' ' + unit.value + '.'
})

function formatQuantity(value) {
  const numericValue = Number(value ?? 0)

  if (!Number.isFinite(numericValue)) {
    return '0'
  }

  return quantityFormatter.format(numericValue)
}

function getWarehouseName(id) {
  const warehouse = props.warehouses.find((warehouseItem) => warehouseItem.id == id)

  return warehouse ? warehouse.name : 'N/A'
}

function chooseWarehouse(preferred, batch) {
  const available = availableWarehouses.value.filter(row => Number(row.available_stock) > 0)
  form.warehouse_id = availableWarehouses.value.find(row => row.id === preferred)?.id
    ?? (available.length === 1 ? available[0].id : '')
  form.batch_id = suggestedBatch(position.value, form.date, batch)
}

function updateControl(record) {
  control.value = record
  form.clearErrors('revision', 'used_on')
}

function onReagentChange() {
  form.quantity_used = ''
  form.clearErrors('warehouse_id', 'batch_id', 'quantity_used', 'reagent_id')
  chooseWarehouse()
}

function onWarehouseChange() {
  form.clearErrors('warehouse_id', 'batch_id', 'quantity_used')
  form.batch_id = suggestedBatch(position.value, form.date)
}

chooseWarehouse(props.prefill.warehouse_id, props.prefill.batch_id)

function submit() {
  if (!isFormValid.value) {
    return
  }

  showSubmitConfirmation.value = true
}

function confirmSubmit() {
  showSubmitConfirmation.value = false

  if (!isFormValid.value) return
  if (form.usage_type === 'internal_qc') {
    form.post(route('vap-inventory.reagents.quality', control.value.id), { preserveScroll: 'errors' })
    return
  }
  form.post(route('vap-inventory.reagents.consumption.store'), {
    preserveScroll: true,
    onSuccess: () => {
      form.reset()
    },
  })
}

function goBack() {
  router.visit(props.backUrl || route('dashboard'))
}
</script>

<template>
  <form class="pl-page" data-template="form" @submit.prevent="submit">
    <PageHeader
      :crumbs="[{ title: 'Inventário' }, { title: 'Consumos', url: backUrl === registerUrl ? registerUrl : undefined }, { title: 'Novo' }]"
      title="Registar consumo"
      lede="Escolha a origem, confira o saldo e confirme a saída."
    />

    <div v-if="!materials.length" class="pl-banner pl-banner-warn text-sm">
      <p>Não há reagentes ou consumíveis disponíveis neste laboratório. A utilização do material é definida na ficha do item.</p>
      <Link v-if="canClassify" class="ds-link" :href="route('vap-inventory.items.index', { inventory_type: 'material' })">Consultar materiais</Link>
    </div>

    <section class="pl-form-section">
      <header>
        <h2 class="pl-d3">Item e origem</h2>
        <p>Sugerimos o lote disponível que vence primeiro. Cada registo usa uma única origem.</p>
      </header>
      <div class="pl-form-grid">
        <BaseSelect
          v-model="form.reagent_id"
          label="Reagente ou consumível"
          :error="form.errors.reagent_id"
          :hint="reagentHint"
          required
          @change="onReagentChange"
        >
          <option value="">Seleccione um item</option>
          <option v-for="reagent in materials" :key="reagent.id" :value="reagent.id">
            {{ reagent.name }} ({{ reagent.code }})
            <template v-if="reagent.total_stock !== undefined">
              · Disponível {{ formatQuantity(itemStock(reagent.positions).available) }} de {{ formatQuantity(reagent.total_stock) }}
            </template>
          </option>
        </BaseSelect>

        <BaseSelect
          v-model="form.warehouse_id"
          label="Armazém"
          :error="form.errors.warehouse_id"
          :disabled="!form.reagent_id"
          required
          @change="onWarehouseChange"
        >
          <option value="">Seleccione um armazém</option>
          <option v-for="warehouse in availableWarehouses" :key="warehouse.id" :value="warehouse.id">
            {{ warehouse.name }}
            <template v-if="warehouse.available_stock !== undefined">
              · Disponível: {{ formatQuantity(warehouse.available_stock) }}
            </template>
          </option>
        </BaseSelect>

        <LotPicker v-if="position" v-model="form.batch_id" :position="position" :date="form.date" :unit="selectedReagent?.unit?.code" :error="form.errors.batch_id" />
        <p v-if="selected.certificate" class="text-sm pl-muted wrap-anywhere">
          Certificado · {{ selected.certificate.number }} · v{{ selected.certificate.version }} · {{ selected.certificate.producer }}
        </p>
        <p v-if="selectedReagent && !availableWarehouses.some(row => Number(row.available_stock) > 0)" class="pl-banner pl-banner-warn text-sm">
          Nenhum armazém tem saldo disponível. Confira a validade e a quarentena dos lotes.
        </p>

        <BaseInput
          v-model="form.quantity_used"
          inputmode="decimal"
          maxlength="19"
          :label="unit ? 'Quantidade usada · ' + unit : 'Quantidade usada'"
          :error="form.errors.quantity || form.errors.quantity_used || (!selected.blocked && form.quantity_used ? balance.error : '')"
          :hint="quantityHint"
          placeholder="0,0000"
          required
          @update:model-value="form.clearErrors('quantity', 'quantity_used')"
        />
      </div>
    </section>

    <section class="pl-form-section">
      <header>
        <h2 class="pl-d3">Responsável e data</h2>
        <p>Por omissão, o responsável é o operador com sessão iniciada. A data não pode ser futura.</p>
      </header>
      <div class="pl-form-grid">
        <BaseInput
          :model-value="linked ? users[0]?.name : form.used_by"
          :disabled="linked"
          @update:model-value="form.used_by = $event"
          type="text"
          label="Usado por"
          :error="form.errors.used_by"
          placeholder="Nome da pessoa que usou o item"
          required
        />

        <BaseInput
          v-model="form.date"
          type="date"
          label="Data"
          :min="control?.received"
          :max="maxDate"
          :error="form.errors.used_on || form.errors.date"
          required
        />

        <UsageEquipment v-model="form.equipment_id" :options="equipmentOptions" :error="form.errors.equipment_id" />
        <BaseSelect v-model="form.usage_type" label="Finalidade" :error="form.errors.usage_type">
          <option value="testing">Ensaios</option>
          <option v-if="qualityLab" value="internal_qc">CQ interno · associar à ficha</option>
          <option value="qc">{{ qualityLab ? 'Controlo de qualidade sem ficha' : 'Controlo de qualidade' }}</option>
          <option value="calibration">Calibração</option>
          <option value="maintenance">Manutenção</option>
          <option value="training">Formação</option>
          <option value="other">Outra</option>
        </BaseSelect>
        <ReagentControlPicker v-if="linked && qualityLab" :lab="qualityLab" :model-value="control" :error="form.errors.revision"
          @update:model-value="updateControl" />
        <BaseInput v-else v-model="form.project" label="Ensaio ou projecto" maxlength="255" :error="form.errors.project" />

        <p v-if="previous" class="pl-banner pl-banner-warn text-sm" role="status">{{ previous }}</p>
        <div class="pl-span-2">
          <BaseTextarea
            v-model="form.remarks"
            rows="3"
            :label="linked ? 'Finalidade no controlo' : 'Observações'"
            :required="linked"
            :maxlength="linked ? 500 : 1000"
            :error="form.errors.purpose || form.errors.remarks"
            :placeholder="linked ? 'Identifique o motivo do consumo' : 'Observação adicional sobre o consumo, ensaio, lote ou desvio'"
          />
        </div>
      </div>
    </section>

    <NextStepBar>
      {{ nextStep }}
      <template #actions>
        <button type="button" class="ds-button ds-button-quiet" @click="goBack">Cancelar</button>
        <button type="submit" class="ds-button ds-button-primary" :disabled="form.processing || !isFormValid">
          {{ form.processing ? 'A processar…' : 'Registar consumo' }}
        </button>
      </template>
    </NextStepBar>

    <confirm-dialog
      v-if="showSubmitConfirmation"
      title="Registar consumo"
      description="Confirme a saída controlada antes de abater existências do armazém seleccionado."
      confirm="Registar consumo"
      cancel="Rever dados"
      variant="warning"
      @confirmed="confirmSubmit"
      @canceled="showSubmitConfirmation = false"
    >
      <p v-if="previous" class="pl-banner pl-banner-warn mt-3 text-left text-sm">{{ previous }}</p>
      <dl class="pl-panel pl-facts mt-4 text-left">
        <div class="pl-fact"><dt>Item</dt><dd>{{ selectedReagent?.name || 'N/A' }}</dd></div>
        <div v-if="linked && control" class="pl-fact"><dt>CQ interno</dt><dd>{{ control.code || '#' + control.id }} · {{ control.name }}</dd></div>
        <div class="pl-fact"><dt>Origem</dt><dd>{{ getWarehouseName(form.warehouse_id) }} · {{ selected.batch_number || 'Sem lote' }}</dd></div>
        <div v-if="selected.effective_expiry" class="pl-fact"><dt>Validade</dt><dd>{{ formatDate(selected.effective_expiry) }}</dd></div>
        <div v-if="form.equipment_id" class="pl-fact"><dt>Equipamento</dt><dd>{{ equipmentOptions.find(row => row.id === Number(form.equipment_id))?.name }}</dd></div>
        <div class="pl-fact"><dt>A consumir</dt><dd class="pl-num">{{ balance.quantity }} {{ unit }}</dd></div>
        <div class="pl-fact"><dt>Restante</dt><dd class="pl-num">{{ balance.remaining }} {{ unit }}</dd></div>
      </dl>
    </confirm-dialog>
  </form>
</template>
