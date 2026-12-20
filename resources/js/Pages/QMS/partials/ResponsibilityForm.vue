<script setup>
import { computed } from 'vue'
import { useForm } from '@inertiajs/vue3'
import SlideOver from '@/Components/slide-over.vue'
import FormPanel from '@/Components/plano/FormPanel.vue'
import RecordSelect from '@/Components/plano/RecordSelect.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import { payload, roles, stateLabels } from '@/Support/responsibilities.mjs'
import { formatDate } from '@/Utils/presentation.mjs'

/** One activity and everyone in it. People who may not change the matrix read the same record. */
const props = defineProps({
  entry: { type: Object, required: true },
  labId: { type: Number, required: true },
  users: { type: Array, default: () => [] },
  departments: { type: Array, default: () => [] },
  areas: { type: Array, default: () => [] },
  names: { type: Object, default: () => ({}) },
  canManage: Boolean,
})
const emit = defineEmits(['closed'])

const form = useForm(payload(props.entry))
function submit() {
  const options = { preserveScroll: true, onSuccess: () => emit('closed') }
  form.transform(data => ({ ...data, context_lab_id: props.labId, ...(props.entry.id && { revision: props.entry.revision }) }))
  if (props.entry.id) form.put(route('responsibility-matrix.update', props.entry.id), options)
  else form.post(route('responsibility-matrix.store'), options)
}
const people = ids => (ids ?? []).map(id => props.names[id]).filter(Boolean).join(', ')
const facts = computed(() => [
  ...['R', 'A', 'S'].map(role => [roles[role].label, props.names[props.entry[roles[role].field]]]),
  ['Consultados', [people(props.entry.consulted_user_ids), props.entry.consulted_roles].filter(Boolean).join('; ')],
  ['Informados', [people(props.entry.informed_user_ids), props.entry.informed_roles].filter(Boolean).join('; ')],
  ['Evidência a conservar', props.entry.evidence_requirement],
  ['Departamento', props.entry.department?.name],
  ['Em vigor', [props.entry.effective_from && `desde ${formatDate(props.entry.effective_from)}`, props.entry.effective_until && `até ${formatDate(props.entry.effective_until)}`].filter(Boolean).join(' ') || 'Sem prazo'],
])
</script>

<template>
  <SlideOver v-if="!canManage" size="narrow" :title="entry.activity" :description="[entry.clause, entry.process_area, stateLabels[entry.state]].filter(Boolean).join(' · ')" @closed="$emit('closed')">
    <template #content>
      <dl class="pl-facts m-6"><div v-for="[label, value] in facts" :key="label" class="pl-fact"><dt>{{ label }}</dt><dd class="whitespace-pre-line">{{ value || 'Não registado' }}</dd></div></dl>
    </template>
  </SlideOver>

  <FormPanel v-else :form="form" :title="entry.id ? 'Editar actividade' : 'Nova actividade'" :general="['revision', 'context_lab_id', 'history', 'consulted_user_ids.0', 'informed_user_ids.0']" @submit="submit" @closed="$emit('closed')">
    <div class="pl-form-grid">
      <BaseInput v-model="form.activity" class="pl-span-2" label="Actividade" placeholder="Ex.: Rever e autorizar relatórios" :error="form.errors.activity" maxlength="255" required />
      <BaseInput v-model="form.process_area" label="Área de processo" list="process-areas" :error="form.errors.process_area" maxlength="255" required />
      <BaseInput v-model="form.clause" label="Cláusula da ISO/IEC 17025" placeholder="Ex.: 7.8" :error="form.errors.clause" maxlength="20" />
      <datalist id="process-areas"><option v-for="area in areas" :key="area" :value="area" /></datalist>
    </div>
    <fieldset class="grid gap-5">
      <legend class="pl-k mb-3">Quem</legend>
      <RecordSelect v-model="form.responsible_user_id" :records="users" label="Responsável: executa a actividade" :error="form.errors.responsible_user_id" />
      <RecordSelect v-model="form.accountable_user_id" :records="users" label="Aprovador: responde pelo resultado" :error="form.errors.accountable_user_id" />
      <RecordSelect v-model="form.deputy_user_id" :records="users" label="Substituto: assume na ausência do responsável" :error="form.errors.deputy_user_id" />
      <RecordSelect v-model="form.consulted_user_ids" multiple :records="users" label="Consultados: dão parecer antes" :error="form.errors.consulted_user_ids" />
      <RecordSelect v-model="form.informed_user_ids" multiple :records="users" label="Informados: ficam a saber depois" :error="form.errors.informed_user_ids" />
      <div class="pl-form-grid">
        <BaseInput v-model="form.consulted_roles" label="Outras funções consultadas" placeholder="Ex.: Cliente" :error="form.errors.consulted_roles" maxlength="255" />
        <BaseInput v-model="form.informed_roles" label="Outras funções informadas" placeholder="Ex.: Recepção" :error="form.errors.informed_roles" maxlength="255" />
      </div>
    </fieldset>
    <BaseTextarea v-model="form.evidence_requirement" label="Evidência a conservar" :rows="2" maxlength="5000" :error="form.errors.evidence_requirement" />
    <div class="pl-form-grid">
      <RecordSelect v-model="form.department_id" class="pl-span-2" :records="departments" label="Departamento" :error="form.errors.department_id" />
      <BaseInput v-model="form.effective_from" label="Em vigor desde" type="date" :error="form.errors.effective_from" />
      <BaseInput v-model="form.effective_until" label="Em vigor até" type="date" :min="form.effective_from" :error="form.errors.effective_until" />
    </div>
    <label class="inline-flex items-center gap-3 text-sm font-semibold"><CheckboxInput v-model="form.is_active" class="ds-checkbox" /> Actividade activa</label>
    <template #extra><slot name="archive" /></template>
  </FormPanel>
</template>
