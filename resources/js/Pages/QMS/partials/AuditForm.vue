<script setup>
import { computed } from 'vue'
import { useForm } from '@inertiajs/vue3'
import FormPanel from '@/Components/plano/FormPanel.vue'
import RecordSelect from '@/Components/plano/RecordSelect.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import ClausePicker from './ClausePicker.vue'

/** Who audits what, when, and against which clauses. */
const props = defineProps({
  audit: { type: Object, default: () => ({}) },
  labId: { type: Number, required: true },
  kinds: { type: Object, required: true },
  clauses: { type: Array, default: () => [] },
  people: { type: Array, default: () => [] },
  departments: { type: Array, default: () => [] },
})
const emit = defineEmits(['closed'])
const given = props.audit
const form = useForm({
  title: given.title ?? '', kind: given.kind ?? 'internal', criteria: given.criteria ?? 'ISO/IEC 17025:2017', scope: given.scope ?? '', department_id: given.department_id ?? null,
  lead_auditor_id: given.lead_auditor_id ?? null, auditor_ids: given.auditor_ids ?? [], external_auditor: given.external_auditor ?? '', auditee_id: given.auditee_id ?? null,
  planned_from: given.planned_from ?? '', planned_until: given.planned_until ?? '', clauses: given.clauses ?? [],
})
const hints = { internal: 'Feita pelo laboratório, por quem não responde pela área.', witness: 'Alguém vê o ensaio a ser feito, do princípio ao fim.', external: 'Feita por um cliente, um acreditador ou outra entidade.' }
const unaware = computed(() => props.people.filter(person => person.id !== form.auditee_id))
function submit() {
  form.transform(({ clauses, ...data }) => ({ ...data, planned_until: data.planned_until || data.planned_from, context_lab_id: props.labId, ...(given.id ? { revision: given.revision } : { clauses }) }))
  const options = { preserveScroll: true, onSuccess: () => emit('closed') }
  if (given.id) form.put(route('internal-audits.update', given.id), options)
  else form.post(route('internal-audits.store'), options)
}
</script>

<template>
  <FormPanel :form="form" :title="given.id ? 'Editar auditoria' : 'Planear auditoria'" :save="given.id ? 'Guardar' : 'Planear'" size="wide" :general="['revision', 'context_lab_id', 'history', 'audit']" @submit="submit" @closed="emit('closed')">
    <section class="pl-form-section"><header><h3>O que se audita</h3></header><div class="pl-form-grid">
      <BaseInput v-model="form.title" class="pl-span-2" label="Título" placeholder="Ex.: Recepção e conservação de amostras" maxlength="200" required :error="form.errors.title" />
      <div class="pl-choices pl-span-2" style="--choice: 170px"><label v-for="(label, key) in kinds" :key="key" class="pl-choice"><RadioInput v-model="form.kind" name="audit-kind" :value="key" /><span><strong>{{ label }}</strong><small>{{ hints[key] }}</small></span></label></div>
      <BaseInput v-model="form.criteria" label="Critérios" maxlength="500" :error="form.errors.criteria" />
      <RecordSelect v-model="form.department_id" :records="departments" label="Área" :error="form.errors.department_id" />
      <BaseTextarea v-model="form.scope" class="pl-span-2" label="Âmbito" :rows="2" maxlength="5000" placeholder="O que fica dentro e o que fica de fora" :error="form.errors.scope" />
    </div></section>
    <section class="pl-form-section"><header><h3>Quando e quem</h3></header><div class="pl-form-grid">
      <BaseInput v-model="form.planned_from" label="Início previsto" type="date" required :error="form.errors.planned_from" />
      <BaseInput v-model="form.planned_until" label="Fim previsto" type="date" :error="form.errors.planned_until" />
      <RecordSelect v-model="form.auditee_id" :records="people" label="Responde pela área" :error="form.errors.auditee_id" />
      <BaseInput v-if="form.kind === 'external'" v-model="form.external_auditor" label="Entidade auditora" maxlength="200" :error="form.errors.external_auditor" />
      <RecordSelect v-else v-model="form.lead_auditor_id" :records="unaware" label="Auditor coordenador" :error="form.errors.lead_auditor_id" />
      <RecordSelect v-if="form.kind !== 'external'" v-model="form.auditor_ids" class="pl-span-2" multiple :records="unaware.filter(person => person.id !== form.lead_auditor_id)" label="Outros auditores" :error="form.errors.auditor_ids" />
    </div></section>
    <section v-if="!given.id" class="pl-form-section"><header><h3>Lista de verificação</h3></header><ClausePicker v-model="form.clauses" :clauses="clauses" :error="form.errors.clauses" /></section>
  </FormPanel>
</template>
