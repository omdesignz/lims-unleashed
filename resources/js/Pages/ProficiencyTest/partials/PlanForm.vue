<script setup>
import { useForm } from '@inertiajs/vue3'
import BaseInput from '@/Components/base/BaseInput.vue'
import BaseSelect from '@/Components/base/BaseSelect.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import FormPanel from '@/Components/plano/FormPanel.vue'

/** One line of the participation plan: what is taken to rounds, how often and why. */
const props = defineProps({
  entry: { type: Object, required: true },
  operation: { type: String, default: 'configure' },
  team: { type: Array, required: true },
  contextLabId: { type: Number, required: true },
})
const emit = defineEmits(['closed'])
const existing = Boolean(props.entry.id)
const titles = { configure: existing ? 'Editar linha do plano' : 'Acrescentar ao plano', pause: 'Suspender no plano', resume: 'Retomar no plano' }
const configuring = props.operation === 'configure'
const form = useForm({
  operation: props.operation, context_lab_id: props.contextLabId, reason: '',
  ...(existing ? { revision: props.entry.revision } : {}),
  ...(configuring ? {
    parameter: props.entry.parameter ?? '', matrix: props.entry.matrix ?? '', method: props.entry.method ?? '', unit: props.entry.unit ?? '',
    interval_months: props.entry.interval_months ?? 12, rationale: props.entry.rationale ?? '', alternative: props.entry.alternative ?? '',
    owner_id: props.entry.owner_id ?? '',
  } : {}),
})
function submit() {
  const options = { preserveScroll: true, onSuccess: () => emit('closed') }
  if (existing) form.put(route('proficiency_tests.plan.update', props.entry.id), options)
  else form.post(route('proficiency_tests.plan.store'), options)
}
</script>

<template>
  <FormPanel :form="form" :title="titles[operation]" :description="existing ? entry.label : 'Parâmetro que o laboratório leva a rondas externas.'" :general="['revision', 'context_lab_id', 'history', 'operation']" @submit="submit" @closed="emit('closed')">
    <template v-if="configuring">
      <div class="pl-form-grid">
        <BaseInput v-model="form.parameter" class="pl-span-2" label="Parâmetro" maxlength="255" required :error="form.errors.parameter" />
        <BaseInput v-model="form.matrix" label="Matriz" placeholder="Ex.: água de consumo" maxlength="255" :error="form.errors.matrix" />
        <BaseInput v-model="form.method" label="Método" maxlength="255" :error="form.errors.method" />
        <BaseInput v-model="form.unit" label="Unidade" maxlength="100" :error="form.errors.unit" />
        <BaseInput v-model="form.interval_months" type="number" min="1" max="60" label="Participar a cada (meses)" required :error="form.errors.interval_months" />
      </div>
      <BaseSelect v-model="form.owner_id" label="Quem acompanha" placeholder="Escolher pessoa" required :error="form.errors.owner_id">
        <option v-for="member in team" :key="member.id" :value="member.id">{{ member.name }}</option>
      </BaseSelect>
      <BaseTextarea v-model="form.rationale" label="Porquê esta periodicidade" hint="Risco do método, volume de ensaios, resultados anteriores ou exigência do acreditador." required :rows="3" maxlength="2000" :error="form.errors.rationale" />
      <BaseTextarea v-model="form.alternative" label="Alternativa quando não há rondas" hint="Deixe vazio se houver provedor. Ex.: comparação com outro laboratório, material de referência certificado." :rows="2" maxlength="2000" :error="form.errors.alternative" />
    </template>
    <p v-else-if="operation === 'pause'" class="pl-banner pl-banner-warn text-sm">A linha deixa de pedir rondas. As participações já feitas continuam no histórico.</p>
    <BaseTextarea v-if="existing" v-model="form.reason" label="Motivo da alteração" required :rows="2" maxlength="2000" :error="form.errors.reason" />
  </FormPanel>
</template>
