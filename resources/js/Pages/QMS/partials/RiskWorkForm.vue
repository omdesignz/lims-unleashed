<script setup>
import { computed, watch } from 'vue'
import { router, useForm } from '@inertiajs/vue3'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import Combobox from '@/Components/combobox.vue'
import FormPanel from '@/Components/plano/FormPanel.vue'
import RecordSelect from '@/Components/plano/RecordSelect.vue'
import EvidenceFiles from './AuditEvidenceFiles.vue'
import ScalePicker from './ScalePicker.vue'
import { auditEvidenceError } from '@/Support/audits.mjs'
import { reviewErrors } from '@/Support/managementReviews.mjs'
import { riskSourceOptions, targetMet } from '@/Support/risks.mjs'
import { formatDate, shiftCalendarDay } from '@/Utils/presentation.mjs'

const props = defineProps({
  risk: { type: Object, required: true }, operation: { type: String, required: true },
  item: { type: Object, default: null }, people: { type: Array, required: true },
  sourceTypes: { type: Object, required: true }, today: { type: String, required: true },
})
const emit = defineEmits(['closed'])
const { risk, operation, item, today } = props
const verifying = ['verify', 'rework'].includes(operation)
const planning = ['add', 'edit'].includes(operation)
const attach = ['note', 'complete', 'implement', 'verify', 'rework', 'decide', 'close'].includes(operation)
const accepting = risk.treatment === 'accept'
const actions = {
  add: ['Adicionar medida', '', 'Atribuir medida'],
  edit: ['Editar medida', 'Motivo da alteração', 'Guardar medida'],
  remove: ['Retirar medida', 'Motivo da retirada', 'Retirar medida'],
  complete: ['Concluir medida', 'O que foi feito e que evidência existe?', 'Concluir medida'],
  undo: ['Reabrir medida', 'O que falta concluir?', 'Reabrir medida'],
  note: ['Registar evolução', 'Ponto de situação', 'Registar'],
  link: ['Associar registo', '', 'Associar registo'],
  condition: [item?.await_resolution ? 'Manter como referência' : 'Exigir conclusão na origem', 'Motivo da alteração', 'Alterar condição'],
  unlink: ['Retirar ligação', 'Motivo da retirada', 'Retirar ligação'],
  rate: [risk.score ? 'Avaliar de novo' : 'Avaliação inicial', 'Fundamento da avaliação', 'Guardar avaliação'],
  implement: ['Registar execução', 'O que foi feito e como foi comprovado?', 'Confirmar execução'],
  verify: ['Verificar eficácia', 'Evidência verificada e resultado observado', 'Confirmar eficácia'],
  rework: ['Verificar eficácia', 'O que falhou e o que deve ser revisto?', 'Devolver ao responsável'],
  decide: [accepting ? 'Aceitar o risco' : 'Não prosseguir', 'Fundamento da decisão e condições de seguimento', 'Registar decisão'],
  revise: ['Rever plano', 'Motivo da revisão', 'Rever plano'],
  close: ['Encerrar acompanhamento', 'Porque pode terminar o acompanhamento?', 'Encerrar registo'],
  reopen: ['Reabrir registo', 'Motivo da reabertura', 'Reabrir'],
}
const form = useForm({
  operation, note: '', attachment_files: [],
  description: item?.description || '', owner_id: item?.owner_id || risk.owner_id, due_on: item?.due_on || risk.due_at || '',
  source_type: Object.keys(props.sourceTypes)[0] || '', candidate: null, await_resolution: false,
  likelihood: operation === 'rate' ? risk.likelihood : null, impact: operation === 'rate' ? risk.impact : null,
  close: false, next_review_at: '', due_at: shiftCalendarDay(today, 7), verify_on: shiftCalendarDay(today, 14),
})
const action = computed(() => actions[form.operation])
const positive = computed(() => ['decide', 'verify'].includes(form.operation))
const canWait = computed(() => ['audit_check', 'non_conformity', 'corrective_action'].includes(form.source_type))
const result = computed(() => targetMet(risk, form.likelihood, form.impact))
const reschedule = computed(() => form.operation === 'rework' || (operation === 'rate' && risk.verified_at && result.value === false))
const execution = risk.events.find(entry => entry.operation === 'implement')
const confirmation = risk.events.find(entry => ['verify','decide'].includes(entry.operation))
const general = ['revision', 'context_lab_id', 'history', 'request', 'operation', 'source_revision', 'source_stamp',
  'await_resolution', 'source_type', 'source_id', 'measure_id', 'reviewer_id', ...(planning ? [] : ['owner_id'])]
watch(() => form.source_type, type => {
  form.candidate = null
  form.await_resolution = ['non_conformity', 'corrective_action'].includes(type)
  form.clearErrors('source_id', 'source_stamp')
}, { immediate: true })
watch(result, met => {
  if (verifying && met === false) form.operation = 'rework'
})
watch(() => form.operation, () => form.clearErrors('operation', 'next_review_at', 'due_at', 'verify_on'))
function loadSources(term, apply) {
  const origin = form.source_type
  return new Promise((resolve, reject) => {
    router.get(route('risks.show', risk.id), { origin, term: term.trim().slice(0, 150) }, {
      only: ['sourceChoices'], preserveScroll: true, preserveState: true, preserveUrl: true, replace: true,
      onSuccess: page => {
        if (form.source_type === origin) apply(riskSourceOptions(page.props.sourceChoices, risk.connections))
        resolve()
      },
      onCancel: () => resolve([]), onError: () => reject(new Error()),
      onHttpException: () => { reject(new Error()); return false },
      onNetworkError: () => { reject(new Error()); return false },
    })
  })
}
function submit() {
  if (auditEvidenceError(form.attachment_files)) return
  const op = form.operation
  if (op === 'link' && !form.candidate) return form.setError('source_id', 'Escolha o registo a associar.')
  if (op === 'verify' && result.value === false) return form.setError('operation', 'A meta não foi atingida. Registe a falta de eficácia e os novos prazos.')
  const target = ['rate', 'reopen'].includes(op) ? op : 'treatment'
  form.transform(data => ({
    context_lab_id: risk.lab_id, revision: risk.revision, note: data.note,
    ...(target === 'treatment' ? { operation: op } : {}),
    ...(planning ? { description: data.description, owner_id: data.owner_id, due_on: data.due_on } : {}),
    ...(['edit', 'complete', 'undo', 'remove'].includes(op) ? { measure_id: item.id } : {}),
    ...(op === 'link' ? { source_type: data.source_type, source_id: data.candidate.value, source_stamp: data.candidate.source.stamp, await_resolution: canWait.value && data.await_resolution } : {}),
    ...(['unlink', 'condition'].includes(op) ? { source_type: item.type, source_id: item.id } : {}),
    ...(op === 'condition' ? { await_resolution: !item.await_resolution } : {}),
    ...(verifying || op === 'rate' ? { likelihood: data.likelihood, impact: data.impact } : {}),
    ...(reschedule.value ? { due_at: data.due_at, verify_on: data.verify_on } : {}),
    ...(positive.value || op === 'close' ? { source_revision: risk.source_revision } : {}),
    ...(positive.value ? { close: data.close } : {}),
    ...(op === 'rate' || (positive.value && !data.close) ? { next_review_at: data.next_review_at || null } : {}),
    ...(data.attachment_files.length ? { attachment_files: data.attachment_files } : {}),
  })).post(route('risks.' + target, risk.id), { preserveScroll: true, onSuccess: () => emit('closed'), ...reviewErrors(form) })
}
</script>

<template>
  <FormPanel :form="form" :title="action[0]" :save="action[2]" :description="risk.reference + ' · ' + risk.title" :size="verifying || operation === 'rate' ? 'wide' : 'narrow'"
    :general="general" @submit="submit" @closed="emit('closed')">
    <template v-if="operation === 'link'">
      <BaseSelect v-model="form.source_type" label="Origem">
        <option v-for="(label, key) in sourceTypes" :key="key" :value="key">{{ label }}</option>
      </BaseSelect>
      <Combobox :key="form.source_type" v-model="form.candidate" title-label="Registo de origem" placeholder="Pesquisar por referência ou descrição" :load-options="loadSources" :has-error="!!form.errors.source_id" no-results-text="Nenhum registo disponível." />
      <p v-if="form.candidate" class="text-sm wrap-anywhere"><strong>{{ form.candidate.source.reference }}</strong> · {{ form.candidate.source.state }}<br />{{ form.candidate.source.title }}</p>
      <label v-if="canWait" class="pl-choice">
        <CheckboxInput v-model="form.await_resolution" class="ds-checkbox" />
        <span><strong>Exigir a conclusão na origem</strong><small>Uma reabertura ou alteração da conclusão obriga a nova verificação.</small></span>
      </label>
      <p v-else class="ds-field-hint">O registo dá contexto à avaliação. O seguimento da gestão é feito na própria revisão.</p>
    </template>
    <div v-else-if="operation === 'unlink' || operation === 'condition'" class="grid gap-2 text-sm wrap-anywhere">
      <strong>{{ item.label }} · {{ item.reference || 'Indisponível' }}</strong><p>{{ item.title }}</p>
      <p v-if="operation === 'condition'">{{ item.await_resolution ? 'A ligação mantém-se. A conclusão na origem deixa de ser obrigatória para confirmar a eficácia ou a decisão.' : 'Só poderá confirmar a eficácia ou a decisão quando o seguimento na origem estiver concluído.' }}</p>
      <p v-if="(item.await_resolution || operation === 'condition') && (risk.outcome || risk.outdated)">Será necessária uma nova verificação ou decisão.</p>
    </div>
    <div v-else-if="operation === 'close'" class="grid min-w-0 gap-3 text-sm wrap-anywhere">
      <strong>{{ risk.label }} · {{ risk.score }} / 25</strong>
      <p v-if="risk.criterion" class="whitespace-pre-line">{{ risk.criterion }}</p>
      <div v-if="confirmation" class="border-l-2 border-[var(--pl-accent)] pl-3">
        <p class="font-semibold">{{ confirmation.by }} · {{ formatDate(confirmation.at) }}</p>
        <p class="whitespace-pre-line">{{ confirmation.note }}</p>
      </div>
      <p class="pl-banner">O registo sai do acompanhamento periódico. A conclusão e a evidência mantêm-se no histórico.</p>
    </div>
    <template v-else-if="planning">
      <BaseTextarea v-model="form.description" label="Medida" :rows="3" maxlength="2000" required :error="form.errors.description" placeholder="Descreva uma tarefa concreta e o resultado esperado" />
      <RecordSelect v-model="form.owner_id" :records="people" label="Quem executa" required :error="form.errors.owner_id" />
      <BaseInput v-model="form.due_on" label="Concluir até" type="date" required :max="risk.due_at || undefined" :hint="risk.due_at ? 'Prazo do plano · ' + formatDate(risk.due_at) : ''" :error="form.errors.due_on" />
    </template>
    <div v-else-if="item" class="grid gap-1 text-sm wrap-anywhere">
      <strong>{{ item.description }}</strong><p>{{ item.owner }} · {{ formatDate(item.due_on) }}</p>
    </div>
    <div v-else-if="verifying || ['implement','decide','revise'].includes(operation)" class="grid min-w-0 gap-3 text-sm whitespace-pre-line wrap-anywhere">
      <p><strong>{{ operation === 'decide' ? 'Proposta' : 'Plano' }}</strong> · {{ risk.plan }}</p>
      <p v-if="risk.criterion"><strong>Critério de eficácia</strong> · {{ risk.criterion }}</p>
      <div v-if="verifying && execution" class="grid gap-1 border-l-2 border-[var(--pl-accent)] pl-3">
        <strong>Execução · {{ execution.by }} · {{ formatDate(execution.at) }}</strong>
        <p>{{ execution.note }}</p>
        <a v-for="file in execution.files" :key="file.url" class="ds-link justify-self-start" :href="file.url">{{ file.name }}</a>
      </div>
      <p v-if="operation === 'revise'" class="pl-banner">O plano volta à equipa. O histórico mantém a execução e as decisões anteriores.</p>
      <p v-if="operation === 'decide'" class="pl-banner">Esta decisão regista {{ accepting ? 'a aceitação do risco' : 'a opção de não prosseguir' }}. A eficácia fica por demonstrar.</p>
    </div>
    <section v-if="operation === 'rate' || verifying" class="pl-form-section">
      <header class="flex flex-wrap justify-between gap-2 text-sm">
        <h3>{{ verifying ? (risk.kind === 'risk' ? 'Risco residual' : 'Benefício observado') : 'Avaliação' }}</h3>
        <p v-if="risk.score || risk.target" class="pl-num"><span v-if="risk.score">Actual {{ risk.score }} / 25</span><span v-if="risk.target"> · Meta {{ risk.kind === 'risk' ? '≤' : '≥' }} {{ risk.target }}</span></p>
      </header>
      <ScalePicker v-model:likelihood="form.likelihood" v-model:impact="form.impact" :kind="risk.kind" :errors="form.errors" />
      <p v-if="verifying && result !== null" role="status" class="text-sm font-medium" :class="result ? 'text-[var(--pl-ok)]' : 'text-[var(--pl-bad)]'">
        {{ result ? 'Meta atingida. Confirme se a evidência também cumpre o critério.' : 'Meta por atingir. Registe a falta de eficácia e os novos prazos.' }}
      </p>
      <p v-if="operation === 'rate' && risk.verified_at && result === false" class="pl-banner pl-banner-warn text-sm" role="status">O resultado saiu da meta. O plano voltará à execução.</p>
      <div v-if="verifying && risk.stage !== 'monitor'" class="pl-segmented flex-wrap" role="group" aria-label="Conclusão">
        <button type="button" :disabled="risk.blocked || result === false" :aria-pressed="form.operation === 'verify'" @click="form.operation = 'verify'">Eficaz</button>
        <button type="button" :aria-pressed="form.operation === 'rework'" @click="form.operation = 'rework'">Sem eficácia</button>
      </div>
    </section>
    <BaseTextarea v-if="action[1]" v-model="form.note" :label="action[1]" :rows="3" :maxlength="operation === 'rate' ? 2000 : operation === 'reopen' ? 3000 : 5000" required :error="form.errors.note" />
    <EvidenceFiles v-if="attach" v-model="form.attachment_files" :form="form" />
    <div v-if="reschedule" class="pl-form-grid">
      <BaseInput v-model="form.due_at" label="Executar de novo até" type="date" :min="today" required :error="form.errors.due_at" />
      <BaseInput v-model="form.verify_on" label="Voltar a verificar até" type="date" :min="form.due_at || today" required :error="form.errors.verify_on" />
    </div>
    <label v-if="positive" class="pl-choice">
      <CheckboxInput v-model="form.close" class="ds-checkbox" />
      <span><strong>Encerrar o registo</strong><small>Assinale se já não for necessário acompanhar este registo.</small></span>
    </label>
    <BaseInput v-if="(positive && !form.close) || operation === 'rate'" v-model="form.next_review_at" label="Próxima avaliação" type="date"
      :min="shiftCalendarDay(today, 1)" :required="!risk.review_interval_months && !reschedule && (positive || risk.stage === 'monitor')"
      :hint="risk.review_interval_months ? 'Em branco, volta a avaliar daqui a ' + risk.review_interval_months + (risk.review_interval_months === 1 ? ' mês.' : ' meses.') : ''" :error="form.errors.next_review_at" />
  </FormPanel>
</template>
