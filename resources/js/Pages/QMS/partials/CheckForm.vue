<script setup>
import { Trash2 } from '@lucide/vue'
import { useForm } from '@inertiajs/vue3'
import FormPanel from '@/Components/plano/FormPanel.vue'
import RecordSelect from '@/Components/plano/RecordSelect.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'

/** The question itself, and the non-conformity already open for what was found. */
const props = defineProps({ check: { type: Object, required: true }, audit: { type: Object, required: true }, nonConformities: { type: Array, default: () => [] } })
const emit = defineEmits(['closed'])
const form = useForm({ clause: props.check.clause ?? '', question: props.check.question ?? '', non_conformity_id: props.check.non_conformity_id ?? null })
const context = () => ({ context_lab_id: props.audit.lab_id, ...(props.check.id && { revision: props.check.revision }) })
const options = { preserveScroll: true, onSuccess: () => emit('closed') }
function submit() {
  form.transform(data => ({ ...data, verdict: props.check.verdict ?? null, evidence: props.check.evidence ?? null, ...context() }))
  if (props.check.id) form.put(route('internal-audits.checks.update', [props.audit.id, props.check.id]), options)
  else form.post(route('internal-audits.checks.store', props.audit.id), options)
}
const remove = () => form.transform(context).delete(route('internal-audits.checks.destroy', [props.audit.id, props.check.id]), options)
</script>

<template>
  <FormPanel :form="form" :title="check.id ? `Questão ${check.reference}` : 'Nova questão'" :general="['revision', 'context_lab_id', 'history', 'audit', 'evidence']" @submit="submit" @closed="emit('closed')">
    <BaseTextarea v-model="form.question" label="Questão" :rows="3" maxlength="2000" required :error="form.errors.question" />
    <BaseInput v-model="form.clause" label="Cláusula" placeholder="Ex.: 7.8.2" maxlength="20" :error="form.errors.clause" />
    <RecordSelect v-if="check.verdict === 'nonconform'" v-model="form.non_conformity_id" :records="nonConformities" label="Não conformidade já aberta" placeholder="Reconhecida pela referência" :error="form.errors.non_conformity_id" />
    <template v-if="check.id" #extra><button type="button" class="ds-button ds-button-ghost" :disabled="form.processing" @click="remove"><Trash2 aria-hidden="true" class="size-4" /> Retirar</button></template>
  </FormPanel>
</template>
