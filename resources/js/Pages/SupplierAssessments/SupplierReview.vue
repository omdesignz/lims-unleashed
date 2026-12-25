<script setup>
import { onUnmounted, ref } from 'vue'
import { useForm, useHttp } from '@inertiajs/vue3'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import Combobox from '@/Components/combobox.vue'
import SlideOver from '@/Components/slide-over.vue'
import { decisions, risks, scopeNames } from '@/Support/supplierAssessments.mjs'
import { formatDate } from '@/Utils/presentation.mjs'
import SupplierEvidence from './SupplierEvidence.vue'

const props = defineProps({
  entry: Object, assessment: Object, contextLabId: Number, revision: String, operation: String, decisionIssue: String,
})
const emit = defineEmits(['closed'])
const record = props.assessment
const link = props.operation === 'link'
const cancel = props.operation === 'cancel'
const headings = {
  decide: ['Decidir qualificação', 'Parecer e fundamento da decisão', 'Confirmar decisão'],
  return: ['Devolver avaliação', 'O que falta esclarecer ou corrigir?', 'Devolver para correcção'],
  hold: ['Suspender qualificação', 'Motivo da suspensão e fornecimentos a conferir', 'Suspender qualificação'],
  implement: ['Registar execução', 'O que foi feito e onde ficou a evidência?', 'Enviar para verificação'],
  verify: ['Verificar eficácia', 'Resultado observado e evidência da eficácia', 'Confirmar eficácia'],
  revise: ['Pedir novas medidas', 'Porque foram insuficientes e o que deve mudar?', 'Devolver para execução'],
  link: ['Associar não conformidade', 'Como se confirmou a responsabilidade do fornecedor?', 'Associar dossier'],
  cancel: ['Cancelar preparação', '', 'Cancelar preparação'],
}
const [title, label, action] = headings[props.operation]
const acknowledgment = {
  decide: 'Conferi o âmbito, os prazos, o desempenho e a evidência. Confirmo a proposta apresentada.',
  hold: 'Confirmo o bloqueio de novas compras e intervenções até nova decisão.',
  verify: 'Confirmei o cumprimento do critério de eficácia.',
}[props.operation]
const request = useHttp({})
const selected = ref(null)
async function candidates(q) {
  const { data } = await request.get(route('supplier-assessments.cases', { q, context_lab_id: props.contextLabId }))
  return data.map(row => ({ value: row.id, label: row.nc_number + ' · ' + row.title, revision: row.workflow_revision }))
}
onUnmounted(() => request.cancel())

const form = useForm({
  context_lab_id: props.contextLabId, revision: link ? props.revision : record.revision,
  operation: props.operation, reason: props.operation === 'return' ? props.decisionIssue ?? '' : '', confirmed: false, attachments: [],
})
function submit() {
  if (form.processing) return
  form.clearErrors()
  const options = {
    preserveScroll: true,
    onSuccess: () => emit('closed'),
    onHttpException: response => {
      form.setError('request', response.status === 409 ? 'Não foi possível confirmar a versão ou a integridade dos documentos. Verifique a evidência.' : 'Actualize a ficha e confirme o seu acesso.')
      return false
    },
    onNetworkError: () => { form.setError('request', 'Falha de ligação. Tente novamente.'); return false },
  }
  if (link) {
    form.transform(data => ({ context_lab_id: data.context_lab_id, revision: data.revision, reason: data.reason,
      non_conformity_id: selected.value?.value, case_revision: selected.value?.revision }))
      .post(route('supplier-assessments.link', props.entry.id), options)
  } else if (cancel) {
    form.transform(({ context_lab_id, revision }) => ({ context_lab_id, revision }))
      .delete(route('supplier-assessments.destroy', record.id), options)
  } else {
    form.post(route('supplier-assessments.review', record.id), options)
  }
}
</script>

<template>
  <SlideOver :title="title" :description="entry.name" :disabled="form.processing" @closed="$emit('closed')">
    <template #content>
      <form id="supplier-review" class="space-y-5 p-5 sm:p-6" :aria-busy="form.processing" @submit.prevent="submit">
        <p v-if="form.hasErrors" role="alert" class="pl-banner pl-banner-bad text-sm">{{ Object.values(form.errors)[0] }}</p>
        <template v-if="link">
          <Combobox v-model="selected" title-label="Não conformidade" placeholder="Número ou título" :load-options="candidates" :has-error="Boolean(form.errors.non_conformity_id)" no-results-label="Sem dossiers disponíveis" />
          <p class="pl-muted text-sm">Pode associar um dossier aberto ou em investigação, sem fornecedor. A ligação fica no histórico. Um desvio crítico impede novas contratações até verificar a eficácia das medidas.</p>
        </template>
        <template v-else>
          <div class="space-y-2 text-sm">
            <h3 class="pl-d3">{{ record.reference }} · {{ decisions[record.status]?.label }}</h3>
            <p>{{ record.total_score }}/100 · Risco {{ risks[record.risk_level]?.label.toLowerCase() }} · {{ formatDate(record.assessment_date) }}</p>
            <p v-if="record.supply_scopes?.length">{{ scopeNames(record.supply_scopes) }}</p>
            <p v-if="record.scope_notes" class="pl-muted whitespace-pre-line">{{ record.scope_notes }}</p>
            <p v-if="record.next_review_at">Próxima revisão · {{ formatDate(record.next_review_at) }}</p>
          </div>
          <p v-if="cancel" class="pl-banner pl-banner-warn text-sm">Esta preparação ficará encerrada no histórico. A decisão anterior mantém-se.</p>
          <p v-else-if="operation === 'hold'" class="pl-banner pl-banner-warn text-sm">A suspensão é imediata. Confirme o impacto nos pedidos e serviços já contratados.</p>
          <p v-else-if="operation === 'decide'" class="pl-banner text-sm">{{ decisions[record.status]?.guidance }} Esta decisão substitui a anterior e fica no histórico.</p>
          <div v-if="record.follow_up_actions && !cancel" class="border-l-2 border-[var(--pl-line)] pl-4 text-sm">
            <strong>Medidas até {{ formatDate(record.follow_up_due_at) }}</strong>
            <p class="mt-1 whitespace-pre-line">{{ record.follow_up_actions }}</p>
          </div>
        </template>
        <BaseTextarea v-if="!cancel" v-model="form.reason" :label="label" :rows="4" :maxlength="link ? 1000 : 4000" required :error="form.errors.reason" />
        <SupplierEvidence v-if="['hold', 'implement', 'verify'].includes(operation)" v-model="form.attachments" :errors="form.errors" />
        <label v-if="acknowledgment" class="flex items-start gap-3 text-sm">
          <CheckboxInput v-model="form.confirmed" class="ds-checkbox mt-1 shrink-0" required />
          {{ acknowledgment }}
        </label>
      </form>
    </template>
    <template #action_buttons>
      <div class="flex flex-wrap justify-end gap-2">
        <button type="button" class="ds-button ds-button-ghost" :disabled="form.processing" @click="$emit('closed')">Voltar</button>
        <button type="submit" form="supplier-review" class="ds-button ds-button-primary" :disabled="form.processing || (link && !selected) || (acknowledgment && !form.confirmed)">{{ form.processing ? 'A guardar…' : action }}</button>
      </div>
    </template>
  </SlideOver>
</template>
