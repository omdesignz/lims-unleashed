<script setup>
import { computed, watch } from 'vue'
import { router, useForm } from '@inertiajs/vue3'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import Combobox from '@/Components/combobox.vue'
import FormPanel from '@/Components/plano/FormPanel.vue'
import RecordSelect from '@/Components/plano/RecordSelect.vue'
import EvidenceFiles from '@/Pages/QMS/partials/AuditEvidenceFiles.vue'
import { auditEvidenceError } from '@/Support/audits.mjs'
import { decisionDates, reviewErrors } from '@/Support/managementReviews.mjs'
import { formatDate } from '@/Utils/presentation.mjs'

const props = defineProps({
  review: { type: Object, required: true }, revision: { type: String, required: true },
  item: { type: Object, default: null }, team: { type: Array, required: true },
  categories: { type: Object, required: true }, today: { type: String, required: true },
  operation: { type: String, required: true }, topics: { type: Array, required: true },
  topic: { type: Object, default: null }, entry: { type: Object, default: null },
  seed: { type: String, default: '' },
})
const emit = defineEmits(['closed', 'saved'])
const actions = {
  propose: ['Propor decisão', '', 'Guardar proposta'], edit: ['Editar proposta', '', 'Guardar'],
  discard: ['Retirar proposta', 'Motivo da retirada', 'Retirar proposta'],
  note: ['Registar evolução', 'Ponto de situação', 'Registar'],
  implement: ['Registar execução', 'O que foi feito e que evidência existe?', 'Confirmar execução'],
  verify: ['Confirmar eficácia', 'Evidência verificada e resultado', 'Confirmar eficácia'],
  rework: ['Pedir nova execução', 'O que falhou e o que deve ser revisto?', 'Devolver ao responsável'],
  reassign: ['Actualizar plano', 'Motivo da alteração', 'Guardar plano'],
  reopen: ['Reabrir decisão', 'Motivo da reabertura', 'Reabrir'],
  withdraw: ['Revogar decisão', 'Fundamento da revogação', 'Revogar'],
}
const [title, label, save] = actions[props.operation]
const authoring = ['propose', 'edit'].includes(props.operation)
const planning = authoring || props.operation === 'reassign'
const canAttach = ['note', 'implement', 'verify', 'rework'].includes(props.operation)
const linkable = ['internal_qc', 'charts', 'audits', 'non_conformities', 'corrective_actions', 'risks', 'objectives', 'complaints', 'satisfaction']
const canWait = source => ['audit_check', 'non_conformity', 'corrective_action', 'risk', 'quality_objective', 'complaint', 'rating'].includes(source?.type)
const option = source => source && ({ value: source.id, label: source.reference + ' · ' + source.title, optionDetail: source.state, source })
const linked = props.item?.source || props.entry
const form = useForm({
  decision: props.item?.decision || props.seed, criterion: props.item?.criterion || '',
  category: props.item?.category || 'system', input_key: props.item?.input_key || props.topic?.key || '',
  candidate: option(linked) || null, await_resolution: props.item?.await_resolution ?? canWait(linked),
  owner_id: props.item?.owner_id || null, due_on: props.item?.due_on || '', verify_on: props.item?.verify_on || '',
  note: '', attachment_files: [],
})
const gated = computed(() => canWait(form.candidate?.source))
const changes = computed(() => props.item?.events?.find(row => row.operation === 'implement'))
watch(() => form.input_key, () => { form.candidate = null })
watch(() => form.candidate, candidate => { form.await_resolution = canWait(candidate?.source) })
function loadSources(term, apply) {
  const key = form.input_key
  const records = props.topics.find(topic => topic.key === key)?.records || []
  if (!term.trim() && records.length) return records.map(option)
  return new Promise((resolve, reject) => {
    router.get(route('management-reviews.show', props.review.id), { origin: key, term: term.trim().slice(0, 150) }, {
      only: ['sourceChoices'], preserveScroll: true, preserveState: true, preserveUrl: true, replace: true,
      onSuccess: page => { apply(page.props.sourceChoices.map(option)); resolve() },
      onCancel: () => resolve([]), onError: () => reject(new Error()),
      onHttpException: () => { reject(new Error()); return false },
      onNetworkError: () => { reject(new Error()); return false },
    })
  })
}
function setDates(dueIn, verifyIn) {
  Object.assign(form, decisionDates(props.today, props.review.review_date, dueIn, verifyIn))
}
function submit() {
  const { operation, review, item } = props
  if (auditEvidenceError(form.attachment_files)) return
  const reviewRevision = authoring || operation === 'discard'
  form.transform(data => ({
    operation, context_lab_id: review.lab_id, revision: reviewRevision ? props.revision : item.revision,
    ...(authoring ? {
      decision: data.decision, criterion: data.criterion, category: data.category, input_key: data.input_key || null,
      source_type: data.candidate?.source.type || null, source_id: data.candidate?.value || null,
      await_resolution: gated.value && data.await_resolution,
    } : { note: data.note }),
    ...(planning ? { owner_id: data.owner_id, due_on: data.due_on, verify_on: data.verify_on } : {}),
    ...(operation === 'verify' && item.await_resolution ? { source_revision: item.source?.revision } : {}),
    ...(data.attachment_files.length ? { attachment_files: data.attachment_files } : {}),
  })).post(route('management-reviews.decisions.record', { managementReview: review.id, decision: item?.id }), {
    preserveScroll: true, onSuccess: page => emit('saved', page.props.selectedDecision), ...reviewErrors(form),
  })
}
</script>

<template>
  <FormPanel :form="form" :title="title" :save="save" :description="item ? item.reference + ' · ' + review.reference : review.reference" :size="authoring ? 'wide' : 'narrow'"
    :general="['revision','context_lab_id','history','request','operation','source_revision','await_resolution','source_type']" @submit="submit" @closed="emit('closed')">
    <section v-if="authoring" class="pl-form-section">
      <header><h3>Deliberação</h3></header>
      <div class="pl-form-grid">
        <BaseSelect v-model="form.category" label="Categoria" :error="form.errors.category">
          <option v-for="(value, key) in categories" :key="key" :value="key">{{ value }}</option>
        </BaseSelect>
        <BaseSelect v-model="form.input_key" label="Entrada da revisão" :error="form.errors.input_key">
          <option value="">Decisão geral</option>
          <option v-for="entry in topics" :key="entry.key" :value="entry.key">{{ entry.label }}</option>
        </BaseSelect>
        <Combobox v-if="linkable.includes(form.input_key)" :key="form.input_key" v-model="form.candidate" class="pl-span-2" title-label="Registo de origem" placeholder="Pesquisar por referência ou descrição" :load-options="loadSources" :has-error="form.errors.source_id || false" no-results-text="Nenhum registo encontrado." />
        <label v-if="gated" class="pl-span-2 flex items-start gap-2 text-sm leading-5">
          <CheckboxInput v-model="form.await_resolution" class="ds-checkbox mt-0.5 shrink-0" />
          <span v-if="form.candidate?.source.type === 'quality_objective'">Exigir pelo menos um resultado concluído, todas as medições em dia e a eficácia confirmada nos desvios. Uma reabertura requer nova verificação.</span>
          <span v-else-if="form.candidate?.source.type === 'rating'">Aguardar o seguimento da avaliação e o fecho da reclamação associada. Volte a verificar a decisão se o cliente pedir nova análise.</span>
          <span v-else-if="form.candidate?.source.type === 'complaint'">Aguardar o encerramento da reclamação e a eficácia das acções associadas. Se o processo for reaberto, volte a verificar esta decisão.</span>
          <span v-else-if="form.candidate?.source.type === 'risk'">Exigir eficácia confirmada ou uma decisão fundamentada de aceitação ou de não prosseguimento. A reabertura requer nova verificação.</span>
          <span v-else>Exigir a conclusão na origem antes de confirmar a eficácia desta decisão. Uma reabertura volta a pedir verificação.</span>
        </label>
        <BaseTextarea v-model="form.decision" class="pl-span-2" label="Decisão" hint="O que vai mudar?" :rows="2" required maxlength="3000" :error="form.errors.decision" />
        <BaseTextarea v-model="form.criterion" class="pl-span-2" label="Critério de eficácia" hint="Qual será a evidência de que resultou?" :rows="2" required maxlength="3000" :error="form.errors.criterion" />
      </div>
    </section>
    <div v-else class="grid min-w-0 gap-2 text-sm">
      <strong class="whitespace-pre-line wrap-anywhere">{{ item.decision }}</strong>
      <p class="whitespace-pre-line wrap-anywhere"><strong>Critério</strong> · {{ item.criterion }}</p>
      <p v-if="changes && ['verify', 'rework'].includes(operation)" class="whitespace-pre-line border-l-2 border-[var(--pl-accent)] pl-3 wrap-anywhere"><strong>Execução · {{ changes.by }} · {{ formatDate(changes.at) }}</strong><br />{{ changes.note }}</p>
      <div v-if="changes?.files.length && ['verify', 'rework'].includes(operation)" class="grid min-w-0 gap-1">
        <a v-for="file in changes.files" :key="file.url" class="ds-link justify-self-start wrap-anywhere" :href="file.url">{{ file.name }}</a>
      </div>
      <p v-if="item.source">{{ item.source.reference }} · {{ item.source.state }}</p>
    </div>
    <section v-if="planning" class="pl-form-section">
      <header><h3>Execução e verificação</h3></header>
      <div class="pl-form-grid">
        <RecordSelect v-model="form.owner_id" class="pl-span-2" label="Responsável pela execução" :records="team.filter(person => person.view)" :error="form.errors.owner_id" />
        <BaseInput v-model="form.due_on" type="date" label="Executar até" :min="authoring ? review.review_date : undefined" required :error="form.errors.due_on" />
        <BaseInput v-model="form.verify_on" type="date" label="Verificar até" required :min="form.due_on" :error="form.errors.verify_on" />
        <div class="pl-span-2 flex flex-wrap items-center gap-2 text-xs">
          <p v-if="review.review_date > today" class="w-full text-[var(--pl-muted)]">Os prazos sugeridos contam a partir da data da reunião.</p>
          <button type="button" class="ds-chip" @click="setDates(7, 14)">Executar em 7 dias e verificar em 14</button>
          <button type="button" class="ds-chip" @click="setDates(30, 60)">30 e 60 dias</button>
        </div>
      </div>
    </section>
    <BaseTextarea v-if="!authoring" v-model="form.note" :label="label" required :rows="4" maxlength="5000" :error="form.errors.note" />
    <EvidenceFiles v-if="canAttach" v-model="form.attachment_files" :form="form" :disabled="form.processing" />
  </FormPanel>
</template>
