<script setup>
import { computed } from 'vue'
import { useForm } from '@inertiajs/vue3'
import FormPanel from '@/Components/plano/FormPanel.vue'
import RecordSelect from '@/Components/plano/RecordSelect.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import { plain } from '@/Support/uncertainty.mjs'

/** What is being measured, at what level, and how its uncertainty is reported. */
const props = defineProps({
  budget: { type: Object, required: true },
  labId: { type: Number, required: true },
  parameters: { type: Array, default: () => [] },
  expressions: { type: Object, required: true },
})
const emit = defineEmits(['closed'])
const given = props.budget
const form = useForm({
  title: given.title ?? '', parameter_id: given.parameter_id ?? null, method: given.method ?? '', matrix: given.matrix ?? '', unit: given.unit ?? '',
  level: plain(given.level), range_min: plain(given.range_min), range_max: plain(given.range_max), expression: given.expression ?? 'absolute',
  target_uncertainty: plain(given.target_uncertainty), review_due_at: given.review_due_at ?? '', notes: given.notes ?? '',
})
const unit = computed(() => (form.expression === 'relative' ? '%' : form.unit))
function parameterPicked(id) {
  form.parameter_id = id
  if (!form.title) form.title = props.parameters.find(parameter => parameter.id === id)?.name ?? ''
}
function submit() {
  form.transform(data => ({ ...data, context_lab_id: props.labId, ...(given.id && { revision: given.revision }) }))
  const options = { preserveScroll: true, onSuccess: () => emit('closed') }
  if (given.id) form.put(route('uncertainty-budgets.update', given.id), options)
  else form.post(route('uncertainty-budgets.store'), options)
}
</script>

<template>
  <FormPanel :form="form" :title="budget.id ? 'Editar orçamento' : 'Novo orçamento'" :save="budget.id ? 'Guardar' : 'Abrir orçamento'" :description="budget.status === 'approved' ? 'Alterar o ensaio, o nível ou a unidade pede nova aprovação.' : ''" @submit="submit" @closed="$emit('closed')">
    <div class="pl-form-grid">
      <RecordSelect :model-value="form.parameter_id" class="pl-span-2" :records="parameters" label="Parâmetro" :error="form.errors.parameter_id" @update:model-value="parameterPicked" />
      <BaseInput v-model="form.title" class="pl-span-2" label="Grandeza medida" placeholder="Ex.: Chumbo em água de consumo" :error="form.errors.title" maxlength="200" required />
      <BaseInput v-model="form.method" label="Método" placeholder="Ex.: ISO 17294-2" :error="form.errors.method" maxlength="200" />
      <BaseInput v-model="form.matrix" label="Matriz" :error="form.errors.matrix" maxlength="120" />
      <BaseInput v-model="form.unit" label="Unidade" placeholder="Ex.: µg/L" :error="form.errors.unit" maxlength="30" />
      <BaseInput v-model="form.level" label="Nível do cálculo" inputmode="decimal" placeholder="Valor usado nas fontes" :error="form.errors.level" />
    </div>
    <fieldset>
      <legend class="ds-field-label mb-2">Como se declara a incerteza</legend>
      <div class="pl-choices">
        <label v-for="(label, value) in expressions" :key="value" class="pl-choice"><RadioInput v-model="form.expression" name="expression" :value="value" /><span><strong>{{ label }}</strong><small>{{ value === 'absolute' ? 'O mesmo valor em todo o intervalo, como ± 0,2 mg/L.' : 'Cresce com o resultado, como ± 8 %.' }}</small></span></label>
      </div>
    </fieldset>
    <div class="pl-form-grid">
      <BaseInput v-model="form.range_min" label="Aplica-se a resultados de" inputmode="decimal" :error="form.errors.range_min" />
      <BaseInput v-model="form.range_max" label="até" inputmode="decimal" :error="form.errors.range_max" />
      <BaseInput v-model="form.target_uncertainty" :label="unit ? `Máximo admitido (${unit})` : 'Máximo admitido'" inputmode="decimal" :error="form.errors.target_uncertainty" />
      <BaseInput v-model="form.review_due_at" label="Rever até" type="date" :error="form.errors.review_due_at" />
    </div>
    <BaseTextarea v-model="form.notes" label="Notas" :rows="3" maxlength="5000" :error="form.errors.notes" />
  </FormPanel>
</template>
