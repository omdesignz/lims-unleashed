<script setup>
import { computed, nextTick, ref } from 'vue'
import { Link, useForm } from '@inertiajs/vue3'
import { Pencil } from '@lucide/vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import { answers, needsEvidence } from '@/Support/audits.mjs'
import { stageOf, stages } from '@/Support/nonConformity.mjs'

/** One question, answered where it is read. «Conforme» saves at once; a finding first asks what was seen. */
const props = defineProps({
  check: { type: Object, required: true },
  audit: { type: Object, required: true },
  editable: Boolean,
  canOpenNonConformity: Boolean,
  canOpenRisk: Boolean,
})
defineEmits(['edit'])

const form = useForm({ verdict: props.check.verdict, evidence: props.check.evidence ?? '' })
const writing = ref(false)
const field = ref(null)
const shown = computed(() => (writing.value || form.processing ? form.verdict : props.check.verdict))
const message = computed(() => Object.values(form.errors)[0])

function choose(verdict) {
  if (form.processing) return
  form.clearErrors()
  if (!writing.value) form.evidence = props.check.evidence ?? ''
  form.verdict = shown.value === verdict ? null : verdict
  if (form.verdict !== null && needsEvidence(form.verdict) && !form.evidence.trim()) {
    writing.value = true
    nextTick(() => field.value?.$el.querySelector('textarea')?.focus())
  } else save()
}
function save() {
  form.transform(data => ({ ...data, clause: props.check.clause, question: props.check.question, non_conformity_id: props.check.non_conformity_id, context_lab_id: props.audit.lab_id, revision: props.check.revision }))
    .put(route('internal-audits.checks.update', [props.audit.id, props.check.id]), { preserveScroll: true, onSuccess: () => { writing.value = false } })
}
function write() {
  form.verdict = props.check.verdict
  form.evidence = props.check.evidence ?? ''
  writing.value = true
  nextTick(() => field.value?.$el.querySelector('textarea')?.focus())
}
</script>

<template>
  <li class="qn" :aria-busy="form.processing || undefined">
    <div class="qn-text">
      <p>{{ check.question }}</p>
      <small class="pl-num">{{ check.reference }}{{ check.clause && check.clause !== check.family ? ` · ${check.clause}` : '' }}</small>
      <button v-if="editable" type="button" class="qn-edit ds-icon-button" :aria-label="`Editar a questão ${check.reference}`" @click="$emit('edit', check)"><Pencil aria-hidden="true" class="size-3.5" /></button>
    </div>
    <div v-if="editable" class="qn-answers" role="group" :aria-label="`Resposta à questão ${check.reference}`"><button v-for="(answer, key) in answers" :key="key" type="button" :data-tone="answer.tone" :aria-pressed="shown === key" :title="answer.label" :aria-label="answer.label" :disabled="form.processing" @click="choose(key)">{{ answer.short }}</button></div>
    <StatusChip v-else-if="check.verdict" class="justify-self-end" :tone="answers[check.verdict].tone">{{ answers[check.verdict].label }}</StatusChip>
    <span v-else class="justify-self-end text-sm text-[var(--pl-faint)]">Sem resposta</span>

    <form v-if="writing" class="qn-evidence" @submit.prevent="save">
      <BaseTextarea ref="field" v-model="form.evidence" :label="form.verdict ? `O que viu (${answers[form.verdict].label.toLowerCase()})` : 'O que viu'" :rows="2" maxlength="10000" :error="message" />
      <div class="flex gap-2"><button type="submit" class="ds-button ds-button-primary" :disabled="form.processing">{{ form.processing ? 'A guardar…' : 'Guardar' }}</button><button type="button" class="ds-button ds-button-ghost" :disabled="form.processing" @click="writing = false; form.clearErrors()">Cancelar</button></div>
    </form>
    <template v-else>
      <p v-if="message" class="qn-evidence ds-field-error" role="alert">{{ message }}</p>
      <div v-if="check.evidence || check.verdict" class="qn-evidence">
        <p v-if="check.evidence" class="whitespace-pre-line wrap-anywhere">{{ check.evidence }}</p>
        <p class="qn-links">
          <button v-if="editable && check.verdict" type="button" class="ds-link" @click="write">{{ check.evidence ? 'Alterar' : 'Escrever o que viu' }}</button>
          <template v-if="check.non_conformity"><Link :href="route('vap_non_conformities.show', check.non_conformity.id)" class="ds-link">{{ check.non_conformity.nc_number }}</Link><StatusChip :tone="stages[stageOf(check.non_conformity)]?.tone">{{ stages[stageOf(check.non_conformity)]?.label }}</StatusChip></template>
          <Link v-else-if="check.verdict === 'nonconform' && canOpenNonConformity" :href="route('vap_non_conformities.create', { audit_check: check.id })" class="ds-link">Abrir não conformidade</Link>
          <Link v-if="['observation', 'opportunity'].includes(check.verdict) && canOpenRisk" :href="route('risks.index', { audit_check: check.id })" class="ds-link">{{ check.verdict === 'opportunity' ? 'Registar a oportunidade' : 'Registar como risco' }}</Link>
        </p>
      </div>
    </template>
  </li>
</template>

<style scoped>
.qn { display: grid; grid-template-columns: minmax(0, 1fr) auto; align-items: start; gap: 8px 24px; padding: 14px 20px; font-size: var(--type-body); }
.qn[aria-busy] { opacity: 0.7; }
.qn + .qn { border-top: 1px solid var(--pl-line); }
.qn-text { position: relative; padding-right: 36px; }
.qn-text small { color: var(--pl-muted); font-size: var(--type-caption); }
.qn-edit { position: absolute; top: -6px; right: 0; opacity: 0; }
.qn:hover .qn-edit, .qn:focus-within .qn-edit { opacity: 1; }
.qn-answers { display: flex; border: 1px solid var(--pl-line-strong); }
.qn-answers > button { min-width: 46px; min-height: 34px; padding: 0 8px; color: var(--pl-muted); font: 500 var(--type-caption)/1 var(--pl-mono); }
.qn-answers > button + button { border-left: 1px solid var(--pl-line); }
.qn-answers > button:hover { background: var(--pl-layer); color: var(--pl-fg); }
.qn-answers > [aria-pressed='true'] { background: var(--pl-accent); color: var(--pl-accent-ink); }
.qn-answers > [aria-pressed='true'][data-tone='ok'] { background: var(--pl-ok); color: var(--pl-bg); }
.qn-answers > [aria-pressed='true'][data-tone='bad'] { background: var(--pl-bad); color: var(--pl-bg); }
.qn-answers > [aria-pressed='true'][data-tone='neutral'] { background: var(--pl-fg); color: var(--pl-bg); }
.qn-evidence { display: grid; grid-column: 1 / -1; gap: 10px; border-left: 2px solid var(--pl-line-strong); padding-left: 14px; }
.qn-links { display: flex; flex-wrap: wrap; align-items: center; gap: 6px 16px; }
@media (hover: none) { .qn-edit { opacity: 1; } }
@media (max-width: 767px) { .qn { grid-template-columns: minmax(0, 1fr); } .qn-answers > button { min-height: 44px; flex: 1; min-width: 0; } .qn > .justify-self-end { justify-self: start; } }
</style>
