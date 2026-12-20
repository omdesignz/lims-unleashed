<script setup>
import { useForm } from '@inertiajs/vue3'
import FormPanel from '@/Components/plano/FormPanel.vue'
import RecordSelect from '@/Components/plano/RecordSelect.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'

const props = defineProps({ validation: { type: Object, default: () => ({}) }, labId: { type: Number, required: true }, kinds: { type: Object, required: true }, people: { type: Array, default: () => [] }, parameters: { type: Array, default: () => [] } })
const emit = defineEmits(['closed'])
const given = props.validation
const plain = value => (value === null || value === undefined ? '' : String(value).replace('.', ','))
const form = useForm({
  title: given.title ?? '', kind: given.kind ?? 'verification', parameter_id: given.parameter_id ?? null, method: given.method ?? '', matrix: given.matrix ?? '', unit: given.unit ?? '',
  range_min: plain(given.range_min), range_max: plain(given.range_max), requirements: given.requirements ?? '', responsible_id: given.responsible_id ?? null, review_due_at: given.review_due_at ?? '',
})
const hints = { verification: 'O método é de uma norma. Confirma-se que o laboratório o consegue cumprir.', validation: 'O método foi criado, adaptado ou usado fora do âmbito da norma.' }
function submit() {
  form.transform(data => ({ ...data, context_lab_id: props.labId, ...(given.id && { revision: given.revision }) }))
  const options = { preserveScroll: true, onSuccess: () => emit('closed') }
  if (given.id) form.put(route('method-validations.update', given.id), options)
  else form.post(route('method-validations.store'), options)
}
</script>

<template>
  <FormPanel :form="form" :title="given.id ? 'Editar estudo' : 'Novo estudo de método'" size="wide" :save="given.id ? 'Guardar' : 'Abrir estudo'" @submit="submit" @closed="emit('closed')">
    <p v-if="given.status === 'approved'" class="pl-banner text-sm">Mudar o método, a matriz, o intervalo ou os requisitos retira a aprovação.</p>
    <section class="pl-form-section"><header><h3>Método</h3></header><div class="pl-form-grid">
      <div class="pl-choices pl-span-2"><label v-for="(label, key) in kinds" :key="key" class="pl-choice"><RadioInput v-model="form.kind" name="validation-kind" :value="key" /><span><strong>{{ label }}</strong><small>{{ hints[key] }}</small></span></label></div>
      <BaseInput v-model="form.title" class="pl-span-2" label="Título" placeholder="Ex.: Chumbo em água de consumo por ICP-MS" maxlength="200" required :error="form.errors.title" />
      <RecordSelect v-model="form.parameter_id" :records="parameters" label="Parâmetro" :error="form.errors.parameter_id" />
      <BaseInput v-model="form.method" label="Método" placeholder="Ex.: ISO 17294-2" maxlength="200" :error="form.errors.method" />
      <BaseInput v-model="form.matrix" label="Matriz" maxlength="120" :error="form.errors.matrix" />
      <BaseInput v-model="form.unit" label="Unidade" maxlength="30" :error="form.errors.unit" />
      <BaseInput v-model="form.range_min" label="Intervalo, de" inputmode="decimal" :error="form.errors.range_min" />
      <BaseInput v-model="form.range_max" label="Intervalo, até" inputmode="decimal" :error="form.errors.range_max" />
      <BaseTextarea v-model="form.requirements" class="pl-span-2" label="O que o uso exige" :rows="3" maxlength="5000" placeholder="Ex.: LQ abaixo de 30 % do valor paramétrico; recuperação entre 90 e 110 %" :error="form.errors.requirements" />
      <RecordSelect v-model="form.responsible_id" :records="people" label="Responsável" :error="form.errors.responsible_id" />
      <BaseInput v-model="form.review_due_at" label="Rever até" type="date" :error="form.errors.review_due_at" />
    </div></section>
  </FormPanel>
</template>
