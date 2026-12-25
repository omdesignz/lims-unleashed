<script setup>
import { computed } from 'vue'
import { router, useForm } from '@inertiajs/vue3'
import FormPanel from '@/Components/plano/FormPanel.vue'
import RecordSelect from '@/Components/plano/RecordSelect.vue'
import Combobox from '@/Components/combobox.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import { auditEvidenceError } from '@/Support/audits.mjs'
import AuditEvidenceFiles from './AuditEvidenceFiles.vue'
import { formatDate } from '@/Utils/presentation.mjs'

const props = defineProps({
  audit: { type: Object, required: true },
  check: { type: Object, required: true },
  operation: { type: String, required: true },
  reviewers: { type: Array, default: () => [] },
  cases: { type: Array, default: () => [] },
})
const emit = defineEmits(['closed', 'saved'])
const actions = {
  plan: ['Planear seguimento', 'O que será revisto e como?', 'Guardar plano'],
  note: ['Registar evolução', 'Evidência ou ponto de situação', 'Registar'],
  complete: ['Concluir seguimento', 'Evidência revista e conclusão', 'Confirmar conclusão'],
  reopen: ['Reabrir seguimento', 'Motivo da reabertura', 'Reabrir'],
  link: ['Ligar não conformidade', 'Porque corresponde a esta constatação?', 'Ligar dossier'],
  unlink: ['Retirar ligação', 'Motivo da correcção', 'Retirar ligação'],
}
const [title, label, save] = actions[props.operation]
const suggested = props.check.non_conformity
const review = props.check.follow_up
const lead = props.reviewers.find(member => member.id === props.audit.lead_auditor_id)
const option = record => ({ value: record.id, label: record.code + ' · ' + record.name, revision: record.workflow_revision })
const form = useForm({
  owner_id: review.owner_id || lead?.id || null, due_on: review.due_on || '',
  note: props.operation === 'plan' ? (review.plan || '') : '',
  attachment_files: [],
  candidate: suggested?.suggested ? option({ ...suggested, code: suggested.nc_number, name: suggested.title }) : null,
})
const link = computed(() => props.operation === 'link')
function loadCases(text, apply) {
  if (!text.trim()) return props.cases.map(option)
  return new Promise((resolve, reject) => {
    router.get(route('internal-audits.show', props.audit.id), { finding: props.check.id, candidate: text.trim().slice(0, 160) }, {
      only: ['nonConformities'], preserveState: true, preserveScroll: true, preserveUrl: true, replace: true,
      onSuccess: page => { apply(page.props.nonConformities.map(option)); resolve() },
      onCancel: () => resolve([]), onError: () => reject(new Error()),
      onHttpException: () => { reject(new Error()); return false },
      onNetworkError: () => { reject(new Error()); return false },
    })
  })
}
function submit() {
  if (link.value && !form.candidate) return form.setError('non_conformity_id', 'Escolha o dossier a ligar.')
  if (auditEvidenceError(form.attachment_files)) return
  const { operation, audit, check } = props
  form.transform(data => ({
    ...(data.attachment_files.length ? { attachment_files: data.attachment_files } : {}),
    operation, note: data.note, context_lab_id: audit.lab_id, revision: check.revision,
    ...(operation === 'plan' ? { owner_id: data.owner_id, due_on: data.due_on } : {}),
    ...(link.value ? { non_conformity_id: data.candidate.value, case_revision: data.candidate.revision }
      : suggested && review.linked ? { case_revision: suggested.workflow_revision } : {}),
  })).post(route('internal-audits.checks.follow-up', [audit.id, check.id]), {
    preserveScroll: true, onSuccess: () => emit('saved', check.id),
    onHttpException: () => { form.setError('source', 'Reveja as permissões e a versão da constatação.'); return false },
    onNetworkError: () => { form.setError('source', 'Ligação interrompida. Confirme se a alteração foi registada.'); return false },
  })
}
</script>

<template>
  <FormPanel :form="form" :title="title" :save="save" :description="check.reference + ' · ' + audit.title"
    :general="['revision', 'context_lab_id', 'history', 'source', 'operation', 'case_revision', 'audit']" @submit="submit" @closed="emit('closed')">
    <div class="grid gap-1 text-sm">
      <strong class="wrap-anywhere">{{ check.question }}</strong>
      <p class="whitespace-pre-line wrap-anywhere">{{ check.evidence }}</p>
    </div>
    <template v-if="operation === 'plan'">
      <RecordSelect v-model="form.owner_id" :records="reviewers" label="Responsável pelo seguimento" :error="form.errors.owner_id" />
      <BaseInput v-model="form.due_on" label="Data de revisão" type="date" required :error="form.errors.due_on" />
      <p v-if="suggested?.due_on" class="text-sm text-[var(--pl-muted)]">O prazo de revisão é independente do prazo do dossier {{ suggested.nc_number }} ({{ formatDate(suggested.due_on) }}).</p>
    </template>
    <template v-if="link">
      <p class="text-sm text-[var(--pl-muted)]">Procure pelo número ou título. A ligação preserva a investigação, as acções e a origem do dossier.</p>
      <Combobox v-model="form.candidate" title-label="Não conformidade" placeholder="Número ou título" :load-options="loadCases" :has-error="form.errors.non_conformity_id || false" no-results-label="Nenhum dossier disponível" />
      <a v-if="form.candidate" :href="route('vap_non_conformities.show', form.candidate.value)" class="ds-link text-sm" target="_blank" rel="noopener">Consultar dossier noutra janela</a>
    </template>
    <p v-if="operation === 'unlink'" class="pl-banner text-sm">O dossier {{ suggested?.nc_number }} e as suas acções mantêm-se. Esta decisão fica no histórico.</p>
    <div v-if="operation === 'complete' && suggested" class="grid gap-3 text-sm">
      <strong>{{ suggested.nc_number }} · Encerrada em {{ formatDate(suggested.closed_at) }}</strong>
      <div v-for="action in suggested.actions" :key="action.id" class="grid gap-1 border-l-2 border-[var(--pl-ok)] pl-3 wrap-anywhere">
        <p>{{ action.corrective_action }}</p>
        <p class="text-[var(--pl-muted)]">{{ action.effectiveness_criterion }}</p>
        <p>{{ action.evidence }}</p>
        <p class="text-xs">{{ action.checked_by }} · {{ formatDate(action.checked_at, true) }}</p>
      </div>
      <p v-if="!suggested.actions.length">{{ suggested.verification_evidence }}</p>
    </div>
    <p v-else-if="operation === 'complete'" class="text-sm text-[var(--pl-muted)]">Explique o resultado da revisão ou justifique porque dispensa outras medidas.</p>
    <BaseTextarea v-model="form.note" :label="label" :rows="4" maxlength="5000" required :error="form.errors.note" />
    <AuditEvidenceFiles v-if="['note', 'complete'].includes(operation)" v-model="form.attachment_files" :form="form" :disabled="form.processing" />
  </FormPanel>
</template>
