<script setup>
import { computed, watch } from 'vue'
import { router, useForm } from '@inertiajs/vue3'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import Combobox from '@/Components/combobox.vue'
import FormPanel from '@/Components/plano/FormPanel.vue'
import RecordSelect from '@/Components/plano/RecordSelect.vue'
import EvidenceFiles from './AuditEvidenceFiles.vue'
import { auditEvidenceError } from '@/Support/audits.mjs'
import { reviewErrors } from '@/Support/managementReviews.mjs'
import { riskSourceOptions } from '@/Support/risks.mjs'
import { aim, amount, closingStatus, comparison, figure, objectiveReviewers, periodName, plain, verificationChoices } from '@/Support/objectives.mjs'
import { formatDate, shiftCalendarDay } from '@/Utils/presentation.mjs'

const props = defineProps({
  objective: { type: Object, required: true }, operation: { type: String, required: true },
  quickTotal: { type: Number, default: 0 }, canSkip: Boolean,
  period: { type: Object, default: null }, source: { type: Object, default: null },
  people: { type: Array, required: true }, track: { type: Array, required: true }, today: { type: String, required: true },
})
const emit = defineEmits(['closed', 'saved', 'skip'])
const quick = props.quickTotal > 0
const { objective, operation, period, source, today, track } = props
const manual = objective.source === 'manual'
const plan = period?.follow_up
const verification = ['verify', 'rework'].includes(operation)
const options = verification ? verificationChoices(objective, period, track) : []
const closure = operation === 'close' ? closingStatus(objective, track, today) : null
const attachment = !['link', 'unlink', 'reopen'].includes(operation)
const titles = {
  reassign: ['Reatribuir verificação', 'Guardar atribuição'],
  document_gap: ['Justificar falta de medição', 'Guardar justificação'],
  measure: [!manual ? 'Anotar período' : period?.value == null ? 'Registar valor' : 'Rever medição', 'Guardar medição'],
  plan: [plan ? 'Rever plano' : 'Analisar desvio', 'Guardar plano'],
  implement: ['Registar execução', 'Confirmar execução'],
  verify: ['Verificar eficácia', 'Confirmar eficácia'],
  rework: ['Verificar eficácia', 'Devolver para revisão'],
  link: ['Associar registo', 'Associar registo'],
  unlink: ['Retirar ligação', 'Retirar ligação'],
  close: ['Encerrar objectivo', 'Encerrar objectivo'],
  reopen: ['Reabrir objectivo', 'Reabrir objectivo'],
}
const form = useForm({
  operation, value: plain(period?.value), note: operation === 'measure' ? period.note || '' : '', reason: '', conclusion: '', acknowledge_absence: false, attachment_files: [],
  analysis: plan?.analysis ?? period?.note ?? '', action_plan: plan?.action_plan || '', criterion: plan?.criterion || '',
  owner_id: plan?.owner_id || objective.owner_id, reviewer_id: operation === 'reassign' ? null : plan?.reviewer_id || null,
  due_on: plan?.due_on >= today ? plan.due_on : shiftCalendarDay(today, 7),
  verify_on: plan?.verify_on >= today ? plan.verify_on : shiftCalendarDay(today, 30),
  source_type: 'corrective_action', candidate: null, confirmation_start: '',
})
const action = computed(() => titles[form.operation])
const reviewers = computed(() => objectiveReviewers(props.people, period, form.owner_id, operation === 'reassign'))
if (operation === 'plan' && !reviewers.value.some(item => item.id === form.reviewer_id)) form.reviewer_id = null
const correction = computed(() => manual && period?.value != null && figure(form.value) !== period.value)
const general = ['revision', 'context_lab_id', 'operation', 'history', 'period_start', 'period_revision', 'progress_revision', 'request',
  'source_stamp', 'source_type', 'source_id', 'confirmation_revision']
const name = row => periodName(row.start, objective.frequency)
watch(() => form.owner_id, value => {
  if (value === form.reviewer_id) form.reviewer_id = null
})
watch(() => form.source_type, () => {
  form.candidate = null
  form.clearErrors('source_id', 'source_stamp')
})
watch(() => form.operation, () => form.clearErrors('source_id', 'confirmation_start', 'note'))
function loadSources(term, apply) {
  const origin = form.source_type
  return new Promise((resolve, reject) => {
    router.get(objective.url, { origin, term: term.trim().slice(0, 150) }, {
      only: ['sourceChoices'], preserveScroll: true, preserveState: true, preserveUrl: true, replace: true,
      onSuccess: page => {
        if (form.source_type === origin) apply(riskSourceOptions(page.props.sourceChoices, period.sources))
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
  if (op === 'plan' && (!form.owner_id || !form.reviewer_id)) return form.setError(!form.owner_id ? 'owner_id' : 'reviewer_id', 'Escolha uma pessoa da equipa.')
  if (op === 'reassign' && !form.reviewer_id) return form.setError('reviewer_id', 'Escolha o novo responsável pela verificação.')
  if (op === 'close' && closure.error) return form.setError('conclusion', closure.error)
  const target = ['measure', 'close', 'reopen'].includes(op) ? op : 'follow-up'
  const proof = options.find(row => row.start === form.confirmation_start)
  form.transform(data => ({
    context_lab_id: objective.lab_id, revision: objective.revision,
    ...(period && { period_start: period.start, period_revision: period.period_revision }),
    ...(target === 'follow-up' && { operation: op }),
    ...(['measure', 'document_gap', 'implement', 'verify', 'rework', 'unlink'].includes(op) && { note: data.note }),
    ...(op === 'measure' && manual && { value: data.value, reason: correction.value ? data.reason : null }),
    ...(op === 'reassign' && { reviewer_id: data.reviewer_id, verify_on: data.verify_on, note: data.note }),
    ...(op === 'plan' && { analysis: data.analysis, action_plan: data.action_plan, criterion: data.criterion,
      owner_id: data.owner_id, reviewer_id: data.reviewer_id, due_on: data.due_on, verify_on: data.verify_on }),
    ...(op === 'link' && { source_type: data.source_type, source_id: data.candidate.value, source_stamp: data.candidate.source.stamp }),
    ...(op === 'unlink' && { source_type: source.type, source_id: source.id }),
    ...(op === 'verify' && proof && { confirmation_start: proof.start, confirmation_revision: proof.period_revision }),
    ...(op === 'close' && { conclusion: data.conclusion, acknowledge_absence: data.acknowledge_absence, progress_revision: objective.progress_revision }),
    ...(op === 'reopen' && { reason: data.reason }),
    ...(data.attachment_files.length && { attachment_files: data.attachment_files }),
  })).post(route('quality-objectives.' + target, objective.id), {
    preserveScroll: true, ...reviewErrors(form),
    onSuccess: page => quick ? emit('saved', page.props, figure(form.value)) : emit('closed'),
  })
}
</script>

<template>
  <FormPanel :form="form" :title="action[0]" :save="quickTotal > 1 ? 'Guardar e continuar' : action[1]" :description="objective.reference + ' · ' + objective.title"
    :general="general" :size="operation === 'plan' ? 'wide' : 'narrow'" @submit="submit" @closed="emit('closed')">
    <template v-if="quick && canSkip" #extra>
      <button type="button" class="ds-link text-sm disabled:opacity-50" :disabled="form.processing || form.isDirty" @click="emit('skip')">Saltar objectivo</button>
    </template>
    <p v-if="quick" class="pl-k">{{ quickTotal === 1 ? '1 medição por registar' : quickTotal + ' medições por registar' }}</p>
    <div v-if="period" class="grid gap-1 border-l-2 border-[var(--pl-accent)] pl-3 text-sm wrap-anywhere">
      <strong>{{ name(period) }} · {{ aim(objective) }}</strong>
      <p class="text-[var(--pl-muted)]">{{ formatDate(period.from) }} a {{ formatDate(period.end) }}{{ !period.closed ? ' · A decorrer' : '' }}</p>
      <p v-if="period.value != null">{{ amount(period.value, objective.unit) }} · {{ comparison(objective, period.value) }}</p>
      <p v-if="period.detail">{{ period.detail }}</p>
    </div>
    <template v-if="operation === 'measure'">
      <p v-if="manual && objective.definition" class="text-sm whitespace-pre-line wrap-anywhere">{{ objective.definition }}</p>
      <BaseInput v-if="manual" v-model="form.value" :label="objective.unit ? 'Valor (' + objective.unit + ')' : 'Valor'" inputmode="decimal" required
        :hint="comparison(objective, figure(form.value))" :error="form.errors.value" />
      <BaseTextarea v-if="correction" v-model="form.reason" label="Motivo da correcção" required :rows="2" maxlength="2000" :error="form.errors.reason" />
      <BaseTextarea v-model="form.note" label="Nota" :required="!manual" :rows="3" maxlength="2000" placeholder="Indique a origem dos dados e explique variações relevantes." :error="form.errors.note" />
    </template>
    <template v-else-if="operation === 'document_gap'">
      <p class="pl-banner text-sm">Este período fica assinalado como falta justificada. Não conta como zero nem como cumprimento da meta. Se recuperar o valor, registe-o neste período.</p>
      <BaseTextarea v-model="form.note" label="Porque não é possível medir este período?" :rows="4" maxlength="5000" required :error="form.errors.note" />
    </template>
    <template v-else-if="operation === 'plan'">
      <div v-if="plan?.verification" class="pl-banner text-sm"><div class="grid min-w-0 gap-1"><strong>Última verificação</strong><p class="whitespace-pre-line wrap-anywhere">{{ plan.verification }}</p></div></div>
      <div class="pl-form-grid">
        <BaseTextarea v-model="form.analysis" label="Causa e impacto do desvio" placeholder="O que aconteceu e que trabalho foi afectado?" :rows="3" maxlength="3000" required :error="form.errors.analysis" />
        <BaseTextarea v-model="form.action_plan" label="Plano de recuperação" placeholder="O que vai mudar para recuperar o desempenho?" :rows="3" maxlength="3000" required :error="form.errors.action_plan" />
        <RecordSelect v-model="form.owner_id" :records="people" label="Responsável pela execução" :error="form.errors.owner_id" />
        <BaseInput v-model="form.due_on" label="Executar até" type="date" :min="today" required :error="form.errors.due_on" />
      </div>
      <section class="pl-form-section">
        <header><h3>Verificação de eficácia</h3></header>
        <div class="pl-form-grid">
          <BaseTextarea v-model="form.criterion" class="pl-span-2" label="Critério de eficácia" placeholder="Indique o resultado esperado e como será confirmado." :rows="2" maxlength="2000" required :error="form.errors.criterion" />
          <RecordSelect v-model="form.reviewer_id" :records="reviewers" label="Quem verifica" placeholder="Escolher outro gestor" :error="form.errors.reviewer_id" />
          <BaseInput v-model="form.verify_on" label="Verificar até" type="date" :min="form.due_on" required :error="form.errors.verify_on" />
          <p v-if="!reviewers.length" class="pl-span-2 text-sm text-[var(--pl-muted)]">Escolha outro responsável pela execução para que um gestor independente possa verificar a eficácia.{{ period.sources.length ? ' O gestor precisa de acesso às não conformidades.' : '' }}</p>
        </div>
      </section>
    </template>
    <template v-else-if="operation === 'reassign'">
      <p class="pl-banner text-sm">O plano, o critério e a execução ficam registados. A verificação passa para outro gestor.</p>
      <RecordSelect v-model="form.reviewer_id" :records="reviewers" label="Novo responsável pela verificação" placeholder="Escolher outro gestor" :error="form.errors.reviewer_id" />
      <p v-if="!reviewers.length" class="text-sm text-[var(--pl-muted)]">Não há outro gestor elegível. A verificação exige independência da execução e acesso aos registos associados.</p>
      <BaseInput v-model="form.verify_on" label="Verificar até" type="date" :min="today" required :error="form.errors.verify_on" />
      <BaseTextarea v-model="form.note" label="Motivo da reatribuição" required :rows="3" maxlength="5000" :error="form.errors.note" />
    </template>
    <template v-else-if="operation === 'implement'">
      <div class="grid gap-1 text-sm whitespace-pre-line wrap-anywhere"><strong>Plano de recuperação</strong><p>{{ plan.action_plan }}</p><p class="text-[var(--pl-muted)]">Até {{ formatDate(plan.due_on) }} · {{ plan.owner }}</p></div>
      <BaseTextarea v-model="form.note" label="O que foi feito e que evidências existem?" :rows="4" maxlength="5000" required :error="form.errors.note" />
    </template>
    <template v-else-if="verification">
      <div class="grid gap-1 text-sm whitespace-pre-line wrap-anywhere">
        <strong>Critério de eficácia</strong><p>{{ plan.criterion }}</p>
        <strong class="mt-2">Execução · {{ formatDate(plan.implemented_at) }}</strong><p>{{ plan.implementation }}</p>
      </div>
      <div class="pl-segmented" role="group" aria-label="Resultado da verificação">
        <button type="button" :disabled="period.blocked" :aria-pressed="form.operation === 'verify'" @click="form.operation = 'verify'">Eficaz</button>
        <button type="button" :aria-pressed="form.operation === 'rework'" @click="form.operation = 'rework'">Sem eficácia</button>
      </div>
      <template v-if="form.operation === 'verify'">
        <BaseSelect v-if="options.length" v-model="form.confirmation_start" label="Resultado posterior" :error="form.errors.confirmation_start">
          <option value="">Usar documentação ou registos associados</option>
          <option v-for="row in options" :key="row.start" :value="row.start">{{ name(row) }} · {{ amount(row.value, objective.unit) }}</option>
        </BaseSelect>
        <p v-else-if="form.errors.confirmation_start" role="alert" class="ds-field-error">{{ form.errors.confirmation_start }}</p>
        <p v-if="period.sources.length" class="pl-banner text-sm">A verificação inclui {{ period.sources.map(item => item.reference).join(', ') }}.</p>
        <p v-else-if="!form.confirmation_start" class="text-sm text-[var(--pl-muted)]">{{ options.length ? 'Escolha uma medição posterior ou anexe evidência da verificação.' : 'Ainda não há uma medição concluída que confirme a melhoria após a execução. Junte evidência da verificação.' }}</p>
      </template>
      <BaseTextarea v-model="form.note" :label="form.operation === 'verify' ? 'Evidência verificada e resultado observado' : 'O que falhou e o que deve ser revisto?'" :rows="3" maxlength="5000" required :error="form.errors.note" />
    </template>
    <template v-else-if="operation === 'link'">
      <BaseSelect v-model="form.source_type" label="Tipo de registo">
        <option value="corrective_action">Acção correctiva</option>
        <option value="non_conformity">Não conformidade</option>
      </BaseSelect>
      <Combobox :key="form.source_type" v-model="form.candidate" title-label="Registo de origem" placeholder="Pesquisar por referência ou descrição"
        :load-options="loadSources" :has-error="!!form.errors.source_id" no-results-text="Nenhum registo disponível." />
      <p v-if="form.candidate" class="text-sm wrap-anywhere"><strong>{{ form.candidate.source.reference }}</strong> · {{ form.candidate.source.state }}<br />{{ form.candidate.source.title }}</p>
      <p class="text-sm text-[var(--pl-muted)]">A confirmação da eficácia aguarda a conclusão do dossier ou a verificação da acção associada. Se o registo for reaberto, o desvio volta à verificação.</p>
    </template>
    <template v-else-if="operation === 'unlink'">
      <p class="text-sm wrap-anywhere">{{ source.reference || 'Origem indisponível' }} · {{ source.title }}</p>
      <BaseTextarea v-model="form.note" label="Motivo da retirada" :rows="3" maxlength="5000" required :error="form.errors.note" />
    </template>
    <template v-else-if="operation === 'close'">
      <p v-if="closure.measured" class="pl-banner text-sm">Até {{ formatDate(closure.end) }}, {{ closure.met }} de {{ closure.measured }} medições cumpriram a meta. Os resultados ficam guardados tal como foram avaliados.</p>
      <p v-else class="pl-banner text-sm">O objectivo ficará encerrado sem avaliação do cumprimento da meta.</p>
      <label v-if="closure.acknowledge" class="flex items-start gap-2 text-sm"><CheckboxInput v-model="form.acknowledge_absence" class="ds-checkbox mt-0.5 shrink-0" /> Confirmo os períodos sem medição e a sua inclusão na conclusão.</label>
      <p v-if="form.errors.acknowledge_absence" role="alert" class="ds-field-error">{{ form.errors.acknowledge_absence }}</p>
      <BaseTextarea v-model="form.conclusion" label="Conclusão" placeholder="Que resultados se conseguiram e o que deve continuar?" :rows="4" maxlength="5000" required :error="form.errors.conclusion" />
    </template>
    <template v-else-if="operation === 'reopen'">
      <p class="pl-banner text-sm">A conclusão anterior fica no histórico. O acompanhamento volta a usar os dados actuais até à data de fim registada.</p>
      <BaseTextarea v-model="form.reason" label="Motivo da reabertura" :rows="3" maxlength="2000" required :error="form.errors.reason" />
    </template>
    <EvidenceFiles v-if="attachment" v-model="form.attachment_files" :form="form" />
  </FormPanel>
</template>
