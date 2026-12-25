<script setup>
import { useForm } from '@inertiajs/vue3'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import RecordSelect from '@/Components/plano/RecordSelect.vue'
import FormPanel from '@/Components/plano/FormPanel.vue'
import { counted, formatQuantity } from '@/Utils/presentation.mjs'
import { listed, reviewErrors } from '@/Support/managementReviews.mjs'

const props = defineProps({
  operation: { type: String, required: true }, review: { type: Object, required: true },
  revision: { type: String, required: true }, briefing: { type: Object, required: true },
  team: { type: Array, required: true }, assessments: { type: Object, required: true },
  topic: { type: Object, default: null }, canApprove: Boolean,
  changedSources: { type: Array, required: true },
  savedTopic: { type: String, default: '' },
  nextTopic: { type: Object, default: null }, unlinked: { type: Array, required: true },
  proposals: { type: Number, required: true }, unassessed: { type: Number, required: true },
})
const emit = defineEmits(['closed', 'saved'])
const { review, topic, operation } = props
const signing = operation === 'approve' || (operation === 'submit' && props.canApprove)
const [title, description, save] = {
  draft: ['Redigir acta', review.reference, 'Guardar rascunho'],
  assess: ['Analisar entrada', topic?.label, 'Guardar análise'],
  return: ['Devolver acta', 'A revisão regressa à preparação. As propostas ficam por aprovar.', 'Devolver'],
  reopen: ['Reabrir revisão', 'A versão aprovada fica no histórico. As decisões anteriores mantêm o seguimento.', 'Reabrir revisão'],
  submit: signing ? ['Aprovar acta', 'A sua aprovação confirma os dados e activa as propostas.', 'Confirmar aprovação']
    : ['Submeter para aprovação', 'Os dados da reunião ficam registados e a acta segue para ' + review.approved_by + '.', 'Submeter acta'],
  approve: ['Aprovar acta', 'A aprovação confirma os dados submetidos e activa as propostas.', 'Confirmar aprovação'],
}[operation]
const form = useForm(operation === 'draft' ? {
  summary: review.summary || '', decisions: review.decisions || '',
  improvements: review.improvements || '', risks_and_opportunities: review.risks_and_opportunities || '',
  approved_by_id: review.approved_by_id || null,
} : topic ? {
  assessment: topic.assessment?.assessment || 'reviewed', note: topic.assessment?.note || '',
} : ['return', 'reopen'].includes(operation) ? { reason: '' } : {})
const general = ['revision', 'context_lab_id', 'status', 'request', 'history', 'operation', 'input_revision', 'input_key', 'review_date', 'owner_id', 'participant_ids', 'conducted_by_id']
if (operation !== 'draft') general.push('summary', 'decisions', 'approved_by_id')
function submit(advance = false) {
  form.clearErrors()
  form.transform(data => ({
    ...data, context_lab_id: review.lab_id, revision: props.revision,
    ...(operation === 'draft' ? { status: 'in_progress' } : { operation }),
    ...(topic ? { input_key: topic.key, input_revision: topic.version } : {}),
    ...(operation === 'submit' ? { input_revision: props.briefing.fingerprint } : {}),
  }))
  const options = { preserveScroll: true, onSuccess: () => emit('saved', operation, advance), ...reviewErrors(form) }
  if (operation === 'draft') form.put(route('management-reviews.update', review.id), options)
  else form.post(route('management-reviews.minutes', review.id), options)
}
</script>

<template>
  <FormPanel :form="form" :title="title" :description="description" :save="save" :size="operation === 'draft' ? 'wide' : 'narrow'" :general="general" @submit="submit()" @closed="emit('closed')">
    <template v-if="operation === 'draft'">
      <BaseTextarea v-model="form.summary" label="Conclusão" hint="O sistema continua adequado e eficaz? O que mudou desde a última reunião?" :rows="4" :error="form.errors.summary" maxlength="20000" />
      <BaseTextarea v-model="form.decisions" label="Deliberações" hint="Registe as decisões sem tarefa associada. As propostas com seguimento já constam da acta." :rows="3" :error="form.errors.decisions" maxlength="20000" />
      <div class="pl-form-grid">
        <BaseTextarea v-model="form.risks_and_opportunities" label="Riscos e oportunidades" :rows="4" :error="form.errors.risks_and_opportunities" maxlength="20000" />
        <BaseTextarea v-model="form.improvements" label="Melhorias e recursos necessários" :rows="4" :error="form.errors.improvements" maxlength="20000" />
      </div>
      <div class="grid gap-1">
        <RecordSelect v-model="form.approved_by_id" label="Quem aprova" :records="team.filter(person => person.approve)" :error="form.errors.approved_by_id" />
        <p class="text-xs leading-5 text-[var(--pl-muted)]">A lista inclui apenas quem pode aprovar a acta e consultar todas as entradas apresentadas.</p>
      </div>
    </template>
    <template v-else-if="topic">
      <div class="grid gap-1 text-sm">
        <p v-if="savedTopic" role="status" class="mb-1 text-xs text-[var(--pl-accent-text)] wrap-anywhere">{{ savedTopic }} · Análise guardada</p>
        <strong class="pl-d2 pl-num">{{ formatQuantity(topic.value) }}</strong>
        <p>{{ topic.period_detail ?? topic.detail }}</p><p v-if="topic.work">{{ topic.work }}</p>
        <p v-if="topic.previous_value != null" class="text-xs text-[var(--pl-muted)]">Na revisão anterior · {{ formatQuantity(topic.previous_value) }}</p>
        <p v-if="topic.changed" class="pl-banner pl-banner-warn mt-2">Os registos mudaram após a última análise. Confirme os novos dados.</p>
        <ul v-if="topic.records.length" class="mt-2 grid gap-2 border-t border-[var(--pl-line)] pt-3">
          <li v-for="entry in topic.records" :key="entry.url" class="text-xs leading-5 wrap-anywhere">
            <strong>{{ entry.reference }}</strong> · {{ entry.state }}<span class="line-clamp-2 text-[var(--pl-muted)]">{{ entry.title }}</span>
          </li>
        </ul>
      </div>
      <fieldset class="grid gap-3">
        <legend class="ds-field-label mb-2">Avaliação</legend>
        <label v-for="(label, key) in assessments" :key="key" class="flex items-center gap-2 text-sm"><RadioInput v-model="form.assessment" name="assessment" :value="key" /> {{ label }}</label>
        <p v-if="form.errors.assessment" role="alert" class="ds-field-error">{{ form.errors.assessment }}</p>
      </fieldset>
      <BaseTextarea v-model="form.note" label="Análise da direcção" :required="form.assessment !== 'reviewed'" :rows="4" maxlength="4000" :error="form.errors.note" />
    </template>
    <BaseTextarea v-else-if="['return', 'reopen'].includes(operation)" v-model="form.reason" label="Motivo" :rows="4" required maxlength="2000" :error="form.errors.reason" />
    <div v-else class="grid gap-4 text-sm">
      <p class="whitespace-pre-line wrap-anywhere">{{ review.summary }}</p>
      <p v-if="review.decisions" class="whitespace-pre-line wrap-anywhere">{{ review.decisions }}</p>
      <p><strong>{{ counted(proposals, 'proposta', 'propostas') }}</strong> · Aprovação por {{ review.approved_by }}</p>
      <p v-if="changedSources.length" class="pl-banner pl-banner-warn wrap-anywhere">A origem mudou após a submissão em {{ listed(changedSources.map(item => item.reference)) }}. Confirme se as propostas continuam adequadas ou devolva a acta.</p>
      <p v-if="unlinked.length" class="pl-banner pl-banner-warn">Há entradas marcadas para intervenção sem decisão associada. Confirme as deliberações sobre {{ listed(unlinked.map(entry => entry.label)) }}.</p>
      <p v-if="unassessed" class="pl-banner pl-banner-warn">{{ counted(unassessed, 'entrada sem análise registada', 'entradas sem análise registada') }}. Pode voltar às entradas antes de confirmar.</p>
    </div>
    <template v-if="topic && nextTopic" #extra>
      <button type="button" class="ds-button ds-button-secondary max-sm:w-full" :disabled="form.processing" :title="'Seguinte · ' + nextTopic.label" @click="submit(true)">Guardar e avançar</button>
    </template>
  </FormPanel>
</template>
