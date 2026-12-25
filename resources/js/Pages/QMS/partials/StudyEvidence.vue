<script setup>
import { computed } from 'vue'
import { X } from '@lucide/vue'
import { coverage, exact, guides, propertyOf, referenceFields } from '@/Support/methodValidation.mjs'
import { toNumber } from '@/Support/calibration.mjs'
import { formatDate } from '@/Utils/presentation.mjs'
import ValidationSourcePicker from './ValidationSourcePicker.vue'

const props = defineProps({ form: Object, validation: Object, access: Object, original: Object })
const emit = defineEmits(['busy'])
const form = props.form
const reference = form.characteristic === 'trueness'
const originChoices = [
  ['', reference ? 'Indicar referência' : 'Sem material'],
  ['usage', 'Ligar consumo'],
  ...(props.access.consume ? [['material', 'Usar existências']] : []),
]
const property = computed(() => propertyOf(form))
const values = computed(() => referenceFields(form))
const remaining = computed(() => toNumber(form.quantity_used) == null ? null : Number((+form.material.quantity - toNumber(form.quantity_used)).toFixed(4)))
const supportsImport = guides[form.characteristic] && form.characteristic !== 'linearity'
const controlError = computed(() => Object.entries(form.errors).find(([key]) => key === 'controls' || key.startsWith('controls.'))?.[1])
function origin(key) {
  if (form.origin === key) return
  form.origin = key
  select(null)
  form.reference_value = ''
  form.reference_uncertainty = ''
}
function select(item) {
  form.material = item
  form.quantity_used = ''
  form.property_index = item?.properties.length === 1 && reference ? 0 : null
  form.reference_factor = coverage(property.value)
  form.reference_uncertainty = ''
  form.clearErrors('material_use_id', 'batch_id', 'quantity_used', 'material_certificate_id', 'property_index', 'reference_factor')
  if (item?.date) form.performed_at = item.date
}
function selectProperty(index) {
  form.property_index = index === '' ? null : Number(index)
  form.reference_factor = coverage(property.value)
  form.reference_uncertainty = ''
}
function addControl(entry) {
  if (!entry || form.controls.some(record => record.id === entry.id)) return
  form.controls = [...form.controls, entry]
  if (!entry.importable) form.from_controls = false
  form.clearErrors('controls')
}
function removeControl(id) {
  form.controls = form.controls.filter(row => row.id !== id)
  if (!form.controls.length) form.from_controls = false
}
</script>

<template>
  <div class="grid min-w-0 gap-6">
    <section v-if="reference || access.material" class="pl-form-section">
      <header><h3>Material de referência</h3></header>
      <div class="grid min-w-0 gap-4">
        <div v-if="access.material" role="group" aria-label="Origem do material" class="flex flex-wrap gap-2">
          <button v-for="[key, label] in originChoices" :key="key" type="button" class="ds-button"
            :class="form.origin === key ? 'ds-button-primary' : 'ds-button-secondary'" :aria-pressed="form.origin === key" @click="origin(key)">{{ label }}</button>
        </div>
        <p v-if="original.material && (form.origin !== 'usage' || form.material?.id !== original.material.id)" class="pl-banner text-sm">
          O consumo #{{ original.material.id }} mantém-se no inventário. Para o anular, use a ficha do consumo.
        </p>
        <template v-if="form.origin">
          <ValidationSourcePicker :key="form.origin" :validation="validation" :kind="form.origin" :model-value="form.material"
            :error="form.errors.batch_id || form.errors.material_use_id || form.errors.material_certificate_id" @update:model-value="select" />
          <p v-if="form.origin === 'usage'" class="text-sm text-[var(--pl-muted)]">O registo usa a data do consumo e mantém o saldo das existências.</p>
          <div v-if="form.material" class="grid gap-3 text-sm wrap-anywhere">
            <div class="grid gap-1">
              <a :href="form.material.url || form.material.certificate.url" target="_blank" rel="noopener" class="w-fit font-semibold underline underline-offset-4">
                {{ form.material.certificate.number }} · v{{ form.material.certificate.version }} · {{ form.material.certificate.producer }}
              </a>
              <p class="text-[var(--pl-muted)]">{{ [form.material.warehouse, form.material.matrix, form.material.expiry && 'Validade ' + formatDate(form.material.expiry)].filter(Boolean).join(' · ') }}</p>
            </div>
            <template v-if="form.origin === 'material'">
              <BaseInput v-model="form.quantity_used" :label="'Quantidade usada (' + (form.material.unit || 'un.') + ')'" inputmode="decimal" required :error="form.errors.quantity_used" />
              <p class="pl-banner text-sm" role="status">
                Ao guardar, será registada uma saída de existências. Saldo actual de {{ exact(+form.material.quantity) }} {{ form.material.unit }}.
                <strong v-if="remaining != null">{{ remaining < 0 ? 'Saldo insuficiente.' : 'Saldo previsto de ' + exact(remaining) + ' ' + form.material.unit + '.' }}</strong>
              </p>
            </template>
            <p v-else>#{{ form.material.id }} · {{ formatDate(form.material.date) }} · {{ exact(+form.material.quantity) }} {{ form.material.unit }}</p>
            <template v-if="reference">
              <BaseSelect v-if="!form.material.saved" :model-value="form.property_index ?? ''" label="Propriedade certificada" required :error="form.errors.property_index" @update:model-value="selectProperty">
                <option value="">Escolher propriedade</option>
                <option v-for="(row, index) in form.material.properties" :key="index" :value="index">{{ row.name }} · {{ exact(row.value) }} {{ row.unit }}</option>
              </BaseSelect>
              <p v-else-if="form.errors.property_index" class="ds-field-error">{{ form.errors.property_index }}</p>
              <div v-if="property" class="grid gap-3">
                <p>{{ property.name }} · {{ exact(property.value) }} {{ property.unit }}
                  <template v-if="property.uncertainty"> · U = {{ exact(property.uncertainty) }} {{ property.unit }} · {{ property.coverage }}</template>
                </p>
                <BaseInput v-if="property.uncertainty" v-model="form.reference_factor" label="Factor de cobertura do certificado (k)" required inputmode="decimal" :error="form.errors.reference_factor" />
                <BaseInput v-else v-model="form.reference_uncertainty" label="Incerteza-padrão da referência" required inputmode="decimal" :error="form.errors.reference_uncertainty" />
                <p v-if="property.uncertainty" role="status">Incerteza-padrão (U / k) <strong>{{ exact(values.reference_uncertainty) }} {{ property.unit }}</strong></p>
              </div>
            </template>
          </div>
        </template>
        <div v-else-if="reference" class="pl-form-grid">
          <BaseInput v-model="form.reference_value" :label="'Valor de referência (' + validation.unit + ')'" required inputmode="decimal" :error="form.errors.reference_value" />
          <BaseInput v-model="form.reference_uncertainty" label="Incerteza-padrão" required inputmode="decimal" :error="form.errors.reference_uncertainty" />
          <p class="pl-span-2 text-sm text-[var(--pl-muted)]">Identifique nas notas o documento que sustenta o valor e a incerteza.</p>
        </div>
      </div>
    </section>
    <section v-if="access.controls && validation.parameter_id" class="pl-form-section">
      <header><h3>Controlo interno</h3></header>
      <div class="grid min-w-0 gap-3">
        <p class="text-sm text-[var(--pl-muted)]">Associe decisões de libertação ou de tendência com resultados aprovados de {{ validation.parameter?.name }}.</p>
        <ValidationSourcePicker v-if="form.controls.length < 30" :validation="validation" kind="control" :excluded="form.controls"
          :error="controlError" @update:model-value="addControl" @busy="emit('busy', $event)" />
        <ul v-if="form.controls.length" class="divide-y divide-[var(--pl-line)] border-y border-[var(--pl-line)] text-sm">
          <li v-for="row in form.controls" :key="row.id" class="flex items-start justify-between gap-2 py-3">
            <div class="grid gap-1 wrap-anywhere">
              <strong>{{ row.code || row.name }} · {{ row.decision === 'released' ? 'Libertado' : 'Tendência' }}</strong>
              <span>{{ row.date && formatDate(row.date) }} · {{ row.results.map(item => item.value + ' ' + (item.unit || '')).join(' · ') }}</span>
              <span v-if="row.changed" class="ds-field-error">Decisão alterada. Retire a ligação e volte a confirmar.</span>
              <span v-else-if="!row.importable" class="text-[var(--pl-muted)]">Apenas evidência. Confira o valor e a unidade.</span>
            </div>
            <button type="button" class="ds-button ds-button-ghost" :aria-label="'Retirar ' + (row.code || row.name)" @click="removeControl(row.id)"><X aria-hidden="true" class="size-4" /></button>
          </li>
        </ul>
        <label v-if="supportsImport && form.controls.length" class="flex items-start gap-2 text-sm">
          <CheckboxInput v-model="form.from_controls" class="mt-0.5 size-4 shrink-0" :disabled="form.controls.some(row => !row.importable || row.changed)" />
          <span>Usar os valores aprovados como leituras <span class="block text-xs text-[var(--pl-muted)]">Uma série por ficha, na unidade do método. As leituras manuais ficam de fora.</span></span>
        </label>
      </div>
    </section>
  </div>
</template>
