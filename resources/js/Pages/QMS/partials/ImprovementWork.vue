<script setup>
import { computed } from 'vue'
import { useForm } from '@inertiajs/vue3'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import FormPanel from '@/Components/plano/FormPanel.vue'
import RecordSelect from '@/Components/plano/RecordSelect.vue'
import EvidenceFiles from './AuditEvidenceFiles.vue'
import ImprovementPlan from './ImprovementPlan.vue'
import ImprovementVerification from './ImprovementVerification.vue'
import ImprovementSource from './ImprovementSource.vue'
import { auditEvidenceError } from '@/Support/audits.mjs'
import { reviewErrors } from '@/Support/managementReviews.mjs'
import { eligibleBaselines, firstReading, independentReviewers, measureFields, sourceFields, verificationFields } from '@/Support/improvements.mjs'
import { formatDate, shiftCalendarDay } from '@/Utils/presentation.mjs'

const props = defineProps({
  item: { type: Object, required: true }, operation: { type: String, required: true },
  subject: { type: Object, default: null }, people: { type: Array, required: true },
  sourceTypes: { type: [Object, Array], required: true }, today: { type: String, required: true },
})
const emit = defineEmits(['closed'])
const { item, operation, subject, today } = props
const options = {
  plan: ['Preparar plano', 'Aprovar plano'],
  complete: ['Registar execução', 'Concluir acção', 'O que foi feito e que evidência existe?'],
  verify: ['Verificar eficácia', 'Registar decisão'],
  reassign: ['Reatribuir acção ou ajustar prazo', 'Guardar alterações', 'Motivo da alteração'],
  reschedule: ['Ajustar coordenação e verificação', 'Actualizar plano', 'Motivo da alteração'],
  revise: ['Rever plano', 'Devolver para revisão', 'Por que deve mudar o plano?'],
  reopen: ['Reabrir melhoria', 'Reabrir melhoria', 'Motivo da reabertura'],
  note: ['Acrescentar evidência', 'Guardar registo', 'Ponto de situação'],
  link: ['Associar origem', 'Associar origem'],
  unlink: ['Retirar ligação', 'Retirar ligação', 'Por que motivo retira esta ligação?'],
  dismiss: ['Não prosseguir', 'Confirmar decisão', 'Fundamento da decisão'],
}
const [title, save, note] = options[operation]
const attach = ['complete', 'verify', 'note'].includes(operation)
const preferred = eligibleBaselines(item.links).find(row => row.id === item.objective_id) ?? eligibleBaselines(item.links)[0]
const current = item.actions.filter(row => row.cycle === item.cycle)
const ownerId = operation === 'reassign' ? subject.owner_id : item.owner_id
const fallback = shiftCalendarDay(today, 7)
const form = useForm({
  note: '', attachment_files: [], lookup: Object.keys(props.sourceTypes)[0] || '', candidate: null,
  owner_id: props.people.find(person => person.id === ownerId)?.id ?? null,
  reviewer_id: props.people.find(person => person.id === item.reviewer_id)?.id ?? null,
  verify_on: operation === 'reschedule' && item.verify_on >= today ? item.verify_on : shiftCalendarDay(today, 14),
  due_on: subject?.due_on >= today ? subject.due_on : today,
  measure: preferred && (!item.cycle || item.objective_id) ? 'objective' : 'manual', metric_link_id: preferred?.link_id ?? null,
  indicator: item.indicator ?? '', unit: item.unit ?? '', direction: item.direction ?? 'at_least',
  baseline: item.result ?? item.baseline ?? '', target: item.target ?? '', method: item.method ?? '',
  required_links: item.links.filter(row => row.required).map(row => row.link_id),
  actions: [{ key: 1, description: '', owner_id: props.people.some(person => person.id === ownerId) ? ownerId : null, due_on: fallback }],
  outcome: '', result: '', next_steps: '', confirmation_start: item.confirmations[0]?.period_start ?? '',
})
const reviewers = computed(() => independentReviewers(props.people, form.owner_id, current).filter(row => !item.coordinators.includes(row.id)))
const pendingDeadline = [today, ...current.filter(row => !row.completed_at).map(row => row.due_on)].sort().at(-1)
const reviewMinimum = [today, item.read_on || firstReading(item.baseline_period?.metric.frequency, pendingDeadline) || pendingDeadline].sort().at(-1)
if (operation === 'reschedule' && form.verify_on < reviewMinimum) form.verify_on = reviewMinimum
const general = ['revision', 'context_lab_id', 'request', 'operation', 'history', 'action_id', 'link_id', 'evidence_stamp', 'required_links',
  'measure', 'confirmation_revision', 'attachment_files', 'status']
function submit() {
  if (form.processing) return
  if (operation === 'link' && !form.candidate) return form.setError('source_id', 'Escolha o registo de origem.')
  const error = auditEvidenceError(form.attachment_files)
  if (error) return form.setError('attachment_files', error)
  form.transform(data => {
    const team = { owner_id: data.owner_id, reviewer_id: data.reviewer_id, verify_on: data.verify_on }
    const payload = {
      context_lab_id: item.lab_id, revision: item.revision, operation,
      ...(note || operation === 'verify' ? { note: data.note } : {}),
      ...(data.attachment_files.length ? { attachment_files: data.attachment_files } : {}),
    }
    switch (operation) {
      case 'plan': return {
        ...payload, ...team, ...measureFields(data), method: data.method, evidence_stamp: item.evidence_stamp, required_links: data.required_links,
        actions: data.actions.map(({ description, owner_id, due_on }) => ({ description, owner_id, due_on })),
      }
      case 'complete': return { ...payload, action_id: subject.id }
      case 'reassign': return { ...payload, action_id: subject.id, owner_id: data.owner_id, due_on: data.due_on }
      case 'reschedule': return { ...payload, ...team }
      case 'verify': return { ...payload, ...verificationFields(item, data) }
      case 'link': return { ...payload, ...sourceFields(data.candidate.source) }
      case 'unlink': return { ...payload, link_id: subject.link_id }
      default: return payload
    }
  }).post(route('improvements.work', item.id), { preserveScroll: true, preserveState: 'errors', onSuccess: () => emit('closed'), ...reviewErrors(form) })
}
</script>

<template>
  <FormPanel :form="form" :title="title" :save="save" :description="item.reference + ' · ' + item.title" :size="['plan', 'verify'].includes(operation) ? 'wide' : 'narrow'"
    :general="general" @submit="submit" @closed="emit('closed')">
    <ImprovementPlan v-if="operation === 'plan'" :form="form" :item="item" :today="today" :people="people" />
    <ImprovementVerification v-else-if="operation === 'verify'" :form="form" :item="item" />
    <ImprovementSource v-else-if="operation === 'link'" :form="form" :types="sourceTypes" :links="item.links" :url="item.url" />
    <div v-else-if="operation === 'unlink'" class="grid min-w-0 gap-2 text-sm wrap-anywhere">
      <strong>{{ subject.reference }} · {{ subject.title }}</strong>
      <p>O registo de origem fica intacto. A ligação anterior mantém-se no histórico com as mesmas restrições de acesso.</p>
    </div>
    <template v-else-if="['complete', 'reassign'].includes(operation)">
      <div class="grid min-w-0 gap-1 text-sm wrap-anywhere">
        <strong>{{ subject.description }}</strong>
        <p>{{ subject.owner }} · Até {{ formatDate(subject.due_on) }}</p>
      </div>
      <template v-if="operation === 'reassign'">
        <RecordSelect v-model="form.owner_id" label="Quem executa" required :records="people.filter(row => row.id !== item.reviewer_id)" :error="form.errors.owner_id" />
        <BaseInput v-model="form.due_on" label="Concluir até" type="date" :min="today" :max="item.verify_on" required :error="form.errors.due_on"
          :hint="'Para ultrapassar ' + formatDate(item.verify_on) + ', ajuste primeiro a verificação.'" />
      </template>
      <p v-else-if="item.total - item.done === 1" class="ds-field-hint">Esta é a última acção. A melhoria seguirá para verificação por {{ item.reviewer }}.</p>
    </template>
    <template v-else-if="operation === 'reschedule'">
      <RecordSelect v-model="form.owner_id" label="Quem coordena" required :records="people" :error="form.errors.owner_id" />
      <RecordSelect v-model="form.reviewer_id" label="Quem verifica" required :records="reviewers" :error="form.errors.reviewer_id" />
      <BaseInput v-model="form.verify_on" label="Verificar a partir de" type="date" :min="reviewMinimum" required :error="form.errors.verify_on" />
      <p class="ds-field-hint">O coordenador e os executantes deste ciclo não podem verificar a eficácia.</p>
    </template>
    <p v-else-if="operation === 'dismiss'" class="text-sm">A proposta sairá da fila de trabalho. O motivo fica registado e a equipa de qualidade poderá reabri-la.</p>
    <p v-else-if="['revise', 'reopen'].includes(operation)" class="text-sm">O histórico fica disponível. {{ item.cycle ? 'O próximo plano inicia um novo ciclo de acções e verificação.' : 'A proposta volta à avaliação.' }}</p>
    <BaseTextarea v-if="note" v-model="form.note" :label="note" required maxlength="4000" :error="form.errors.note" />
    <EvidenceFiles v-if="attach" v-model="form.attachment_files" :form="form" :disabled="form.processing" />
  </FormPanel>
</template>
