<script setup>
import { computed } from 'vue'
import { useForm } from '@inertiajs/vue3'
import { ArrowRight } from '@lucide/vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import FormPanel from '@/Components/plano/FormPanel.vue'
import AuditEvidenceFiles from './AuditEvidenceFiles.vue'
import { answers, auditEvidenceError, needsEvidence } from '@/Support/audits.mjs'

const props = defineProps({
  audit: { type: Object, required: true },
  check: { type: Object, required: true },
  next: { type: Object, default: null },
  initial: { type: String, default: null },
  previous: { type: String, default: null },
})
const emit = defineEmits(['closed', 'saved'])
const form = useForm({ verdict: props.check.verdict ?? '', evidence: props.check.evidence ?? '', attachment_files: [] })
if (props.initial) form.verdict = props.initial
const finding = computed(() => needsEvidence(form.verdict))
const hints = {
  conform: 'Indique o registo, a entrevista ou o documento que consultou.',
  nonconform: 'Descreva o requisito, o desvio observado e os registos afectados. Poderá abrir uma não conformidade com estes dados.',
  observation: 'Registe o que observou e o possível impacto.',
  opportunity: 'Descreva a melhoria e onde pode ser aplicada.',
  not_applicable: 'Explique porque a questão fica fora do âmbito.',
}
function save(advance) {
  if (form.processing) return
  form.clearErrors()
  if (!form.verdict) return form.setError('verdict', 'Escolha uma resposta.')
  if (finding.value && !form.evidence.trim()) return form.setError('evidence', 'Registe a evidência desta constatação.')
  if (auditEvidenceError(form.attachment_files)) return
  const { clause, question, revision, id } = props.check
  const uploading = form.attachment_files.length > 0
  form.transform(data => ({ ...data, revision, clause, question, context_lab_id: props.audit.lab_id, ...(uploading ? { _method: 'put' } : {}) }))
    .submit(uploading ? 'post' : 'put', route('internal-audits.checks.update', [props.audit.id, id]), {
      preserveScroll: true, onSuccess: () => emit('saved', id, advance),
      onHttpException: () => { form.setError('audit', 'Não foi possível guardar a resposta. Confirme os ficheiros e tente novamente.'); return false },
      onNetworkError: () => { form.setError('audit', 'Ligação interrompida. Confirme se a resposta ficou guardada.'); return false },
    })
}
</script>

<template>
  <FormPanel :form="form" :title="check.reference" :description="check.clause ? 'Cláusula ' + check.clause : audit.title"
    :general="['revision', 'context_lab_id', 'history', 'audit', 'clause', 'question']" save="Guardar" @submit="save(false)" @closed="emit('closed')">
    <p v-if="previous" role="status" class="text-sm text-[var(--pl-ok)]">Resposta a {{ previous }} guardada.</p>
    <h3 class="font-semibold wrap-anywhere">{{ check.question }}</h3>
    <fieldset class="grid gap-2">
      <legend class="ds-field-label mb-2">Resposta</legend>
      <label v-for="(answer, key) in answers" :key="key" class="flex min-h-11 cursor-pointer items-center gap-3 border border-[var(--pl-line)] px-3 py-2 text-sm has-checked:border-[var(--pl-accent)] has-checked:bg-[var(--pl-layer)]">
        <RadioInput v-model="form.verdict" name="verdict" :value="key" />
        <span>{{ answer.label }}</span>
      </label>
      <p v-if="form.errors.verdict" role="alert" class="ds-field-error">{{ form.errors.verdict }}</p>
    </fieldset>
    <BaseTextarea v-model="form.evidence" label="Evidência" :rows="5" maxlength="10000" :required="finding" :error="form.errors.evidence" :hint="hints[form.verdict] || ''" />
    <AuditEvidenceFiles v-model="form.attachment_files" :form="form" :disabled="form.processing" :existing="check.files" />
    <p v-if="next" class="text-xs text-[var(--pl-muted)]">A seguir · {{ next.reference }} · {{ next.question }}</p>
    <template v-if="next" #extra>
      <button type="button" class="ds-button ds-button-secondary" :disabled="form.processing" @click="save(true)">Guardar e avançar <ArrowRight aria-hidden="true" /></button>
    </template>
  </FormPanel>
</template>
