<script setup>
import { router, useForm } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import NonConformityPanel from './NonConformityPanel.vue'
import QualityControlSource from './QualityControlSource.vue'
import { assessmentSummary, dismissStepMessage, remainingAssessments } from '@/Support/nonConformity.mjs'
import { formatDate } from '@/Utils/presentation.mjs'

/**
 * The signed stages of the dossier. Each one asks for its evidence and leaves who,
 * when and why in the history. The page's next-step bar opens a stage through `choose`.
 */
const props = defineProps({
  record: { type: Object, required: true },
  plan: { type: Object, required: true },
  qualitySource: { type: Object, default: null },
  can: { type: Object, default: () => ({}) },
  // With two steps, the effectiveness verification also closes the dossier.
  closureSteps: { type: Number, default: 3 },
})
const verificationCloses = computed(() => props.closureSteps === 2)
const selected = ref('')
const loading = ref(false)
const reviewing = computed(() => selected.value === 'verify' && props.plan.tracked)
const actions = computed(() => props.record.actions.filter(item => !item.deleted_at))
const form = useForm({
  request_id: '', workflow_revision: props.record.workflow_revision, evidence: '', attachment_files: [],
  checks: [], source_revision: null, closure_steps: null,
})
const stale = computed(() => form.workflow_revision !== props.record.workflow_revision || Boolean(form.errors.workflow_revision))
const changed = computed(() => reviewing.value && (form.errors.source_revision || form.closure_steps !== props.closureSteps
  || form.source_revision !== (props.qualitySource?.revision ?? null)))
const summary = computed(() => assessmentSummary(form.checks))
const pending = computed(() => remainingAssessments(form.checks))

function focusNextAssessment() {
  const check = pending.value[0]
  if (!check) return
  const block = document.getElementById('nc-assess-' + check.action_id)
  const field = block?.querySelector(check.outcome ? 'textarea' : 'input[type="radio"]')
  field?.focus({ preventScroll: true })
  field?.scrollIntoView({ block: 'center' })
}

const executionFiles = computed(() => {
  const files = new Map()
  for (const entry of props.record.workflow_history ?? []) {
    if (entry.action === 'implement') files.set(entry.action_id, linkedFiles(entry))
  }
  return files
})
const labels = computed(() => ({
  resolve: 'Registar resolução',
  verify: verificationCloses.value ? 'Verificar e encerrar' : 'Verificar resolução',
  close: 'Encerrar dossier',
  reopen: 'Reabrir dossier',
  edited: 'Edição registada',
  link: 'Ligação ao CQ interno',
  investigate: 'Investigação documentada',
  plan: 'Plano registado',
  implement: 'Execução comprovada',
  withdraw: 'Acção retirada',
  triage: 'Atribuição actualizada',
  verification_invalidated: 'Verificação invalidada',
}))
/** The history names what happened then: a verification that closed the dossier says so. */
function historyLabel(entry) {
  if (entry.outcome === 'ineffective') return 'Eficácia insuficiente · regresso a tratamento'
  if (entry.action === 'verify') return entry.to === 'closed' ? 'Verificar e encerrar' : 'Verificar resolução'
  return labels.value[entry.action] ?? entry.action
}
const flowTitle = computed(() => verificationCloses.value ? 'Resolução → Verificação e encerramento' : 'Resolução → Verificação → Encerramento')
const questions = computed(() => ({
  resolve: { label: 'O que foi feito e com que resultado', hint: 'Descreva a solução aplicada e a evidência de que o desvio foi corrigido.' },
  verify: {
    label: 'Como foi confirmada a eficácia',
    hint: verificationCloses.value
      ? 'Confirme a eficácia da resolução. Este laboratório encerra o dossier com esta verificação.'
      : 'Confirme que a causa foi eliminada e que o desvio não voltou a acontecer. Depois desta etapa o dossier pode ser encerrado.',
  },
  close: { label: 'Observação de encerramento (opcional)', hint: 'Depois de encerrado, o dossier só aceita observações.' },
  reopen: { label: 'Motivo da reabertura', hint: 'O ciclo anterior fica guardado no histórico e o dossier volta a tratamento.' },
}))
const choices = computed(() => {
  if (props.record.deleted_at) return []
  const status = props.record.status
  return [
    ...(['opened', 'in_progress'].includes(status) && (!props.plan.tracked || props.plan.ready) ? ['resolve'] : []),
    ...(status === 'resolved' && props.record.resolution_evidence && !props.record.verified_at && props.qualitySource?.can_review !== false ? ['verify'] : []),
    ...(status === 'resolved' && props.record.verified_at && props.record.verification_evidence ? ['close'] : []),
    ...(['resolved', 'closed'].includes(status) ? ['reopen'] : []),
  ].filter(action => props.can[action])
})
const history = computed(() => [...(props.record.workflow_history ?? [])].reverse())

function choose(action) {
  if (selected.value || !choices.value.includes(action)) return
  dismissStepMessage(props.record.id)
  const verify = action === 'verify' && props.plan.tracked
  form.defaults({
    request_id: crypto.randomUUID(), workflow_revision: props.record.workflow_revision,
    evidence: '', attachment_files: [], source_revision: props.qualitySource?.revision ?? null,
    closure_steps: props.closureSteps,
    checks: verify ? actions.value.map(item => ({ action_id: item.id, outcome: '', evidence: '' })) : [],
  })
  form.reset()
  form.clearErrors()
  selected.value = action
}
const submitLabel = computed(() => {
  if (reviewing.value) {
    if (summary.value.failed) return 'Devolver a tratamento'
    if (!summary.value.ready) return 'Guardar avaliação'
    return verificationCloses.value ? 'Confirmar eficácia e encerrar' : 'Confirmar eficácia'
  }
  return { resolve: 'Confirmar resolução', reopen: 'Confirmar reabertura', close: 'Confirmar encerramento' }[selected.value] || labels.value[selected.value]
})

function refreshEvidence() {
  if (loading.value || form.processing) return
  loading.value = true
  router.reload({
    only: ['nonConformity', 'qualitySource', 'closureSteps', 'plan', 'can'],
    onSuccess: page => {
      if (form.workflow_revision !== page.props.nonConformity.workflow_revision) return
      form.source_revision = page.props.qualitySource?.revision ?? null
      form.closure_steps = page.props.closureSteps
      form.clearErrors('source_revision', 'request', 'transition')
    },
    onHttpException: () => { form.setError('request', 'Não foi possível rever a evidência.'); return false },
    onNetworkError: () => { form.setError('request', 'Falha de ligação. Tente actualizar novamente.'); return false },
    onFinish: () => { loading.value = false },
  })
}
function submit() {
  if (form.processing || !selected.value) return
  if (loading.value || stale.value || changed.value || (reviewing.value && !summary.value.ready)) return
  form.transform(({ checks, source_revision, closure_steps, ...data }) => reviewing.value
    ? { ...data, checks, source_revision, closure_steps } : data)
    .post(route('vap_non_conformities.transition', [props.record.id, selected.value]), {
      preserveScroll: true,
      onSuccess: () => { selected.value = ''; form.reset() },
      onHttpException: response => {
        form.setError('request', response.status === 409 ? 'O dossier mudou. Reveja o registo antes de continuar. Copie a evidência se necessário.' : 'Não foi possível registar a etapa. Evidência preservada.')
        return false
      },
      onNetworkError: () => { form.setError('request', 'Ligação interrompida. Pode repetir sem duplicar o registo.'); return false },
      onCancel: () => form.setError('request', 'Pedido cancelado. Evidência preservada.'),
    })
}
function linkedFiles(entry) {
  return props.record.media_attachments.filter(file => entry.attachment_ids?.includes(file.id))
}

defineExpose({ choose, choices, labels })
</script>

<template>
  <section class="pl-panel" aria-labelledby="lifecycle-heading">
    <div class="pl-panel-head h-auto min-h-[56px] flex-wrap py-2">
      <h2 id="lifecycle-heading" class="font-semibold">{{ flowTitle }}</h2>
      <div v-if="choices.length" class="flex flex-wrap gap-2">
        <button v-for="action in choices" :key="action" type="button" class="ds-button" :class="action === 'reopen' ? 'ds-button-ghost' : 'ds-button-secondary'" :disabled="form.processing" :aria-pressed="selected === action" @click="choose(action)">{{ action === 'verify' && plan.tracked ? 'Avaliar eficácia' : labels[action] }}</button>
      </div>
    </div>

    <NonConformityPanel v-if="selected" v-model:files="form.attachment_files"
      :title="reviewing ? 'Avaliar eficácia' : labels[selected]" :description="record.nc_number + ' · ' + record.title"
      :processing="form.processing" :busy="loading" :errors="form.errors" :dirty="form.isDirty" :wide="reviewing"
      :submit-label="submitLabel" :disabled="stale || !!changed || (reviewing && !summary.ready)" :danger="reviewing && !!summary.failed"
      @close="selected = ''" @submit="submit">
      <p v-if="stale" class="pl-banner pl-banner-bad" role="alert">O dossier mudou. Copie as suas notas e consulte o plano actualizado antes de confirmar.</p>
      <template v-if="reviewing">
        <p class="text-sm">Confronte a evidência com o critério definido para cada acção. Registe o que observou, a data e a referência utilizada.</p>
        <div v-if="changed && !stale" class="pl-banner pl-banner-warn text-sm" role="alert">
          <div class="space-y-2">
            <p>Há alterações a rever. As suas notas e ficheiros ficam preservados.</p>
            <button type="button" class="ds-button ds-button-secondary" @click="refreshEvidence">Actualizar evidência de CQ</button>
          </div>
        </div>
        <QualityControlSource v-if="qualitySource" :source="qualitySource" verifying />
        <p v-if="record.resolution_evidence" class="text-sm whitespace-pre-line wrap-anywhere"><strong>Resolução · </strong>{{ record.resolution_evidence }}</p>
        <article v-for="(check, index) in form.checks" :id="'nc-assess-' + check.action_id" :key="check.action_id" class="space-y-4 border-t border-[var(--pl-line)] pt-4 text-sm wrap-anywhere">
          <template v-if="!stale && actions[index]">
            <h3 class="font-semibold whitespace-pre-line">#{{ check.action_id }} · {{ actions[index].corrective_action }}</h3>
            <div class="space-y-1">
              <p class="whitespace-pre-line"><strong>Execução · </strong>{{ actions[index].implementation_evidence }}</p>
              <p class="text-xs text-[var(--pl-muted)]">{{ actions[index].implemented_by?.name || 'Execução registada' }} · {{ formatDate(actions[index].implemented_at, true) }}</p>
              <a v-for="file in executionFiles.get(check.action_id)" :key="file.id" :href="file.url" target="_blank" rel="noopener" class="ds-link block w-fit py-1">{{ file.file_name }}<span class="sr-only"> (abre noutra janela)</span></a>
              <p v-if="actions[index].checked_at" class="text-sm whitespace-pre-line"><strong>Avaliação anterior · </strong>{{ actions[index].evidence }}</p>
            </div>
            <div class="border-l-2 border-[var(--pl-accent-text)] pl-3">
              <p class="font-medium">Critério de eficácia · até {{ formatDate(actions[index].verification_due_on) }}</p>
              <p class="whitespace-pre-line">{{ actions[index].effectiveness_criterion }}</p>
            </div>
          </template>
          <fieldset class="min-w-0" :disabled="stale">
            <legend class="ds-field-label">Resultado da acção #{{ check.action_id }}</legend>
            <div class="pl-choices mt-2">
              <label class="pl-choice">
                <RadioInput v-model="check.outcome" :name="'outcome-' + check.action_id" value="effective" />
                <span><strong>Eficaz</strong><small>Critério cumprido</small></span>
              </label>
              <label class="pl-choice">
                <RadioInput v-model="check.outcome" :name="'outcome-' + check.action_id" value="ineffective" />
                <span><strong>Ineficaz</strong><small>Exige nova intervenção</small></span>
              </label>
            </div>
          </fieldset>
          <BaseTextarea v-model="check.evidence" :label="'Evidência da avaliação #' + check.action_id" :rows="3" maxlength="5000" required
            :error="form.errors['checks.' + index + '.evidence']" />
        </article>
      </template>
      <BaseTextarea id="transition-evidence" v-model="form.evidence" :label="reviewing ? 'Conclusão geral (opcional)' : questions[selected].label"
        :hint="reviewing ? undefined : questions[selected].hint" :rows="reviewing ? 2 : 4" maxlength="20000"
        :required="!reviewing && selected !== 'close'" :disabled="form.processing" :aria-invalid="!!form.errors.evidence" aria-describedby="transition-errors" />
      <template v-if="reviewing && !stale && form.checks.length > 1" #progress>
        <button v-if="pending.length" type="button" class="ds-button ds-button-ghost mr-auto" :disabled="loading || form.processing" @click="focusNextAssessment">
          <span class="pl-num">{{ summary.complete }}/{{ form.checks.length }}</span> Ir à pendente #{{ pending[0].action_id }}
        </button>
        <span v-else class="mr-auto self-center text-sm font-medium" role="status">{{ summary.complete }} avaliações completas</span>
      </template>
      <template v-if="reviewing" #result>
        <div class="pl-banner text-sm" :class="summary.failed ? 'pl-banner-bad' : summary.ready ? 'pl-banner-ok' : ''" role="status">
          <div>
            <p class="font-semibold">{{ summary.complete }} de {{ form.checks.length }} avaliações documentadas</p>
            <p v-if="summary.failed">O dossier volta a tratamento. A verificação fica no histórico e será necessária uma nova execução.</p>
            <p v-else-if="verificationCloses">Com todas as acções eficazes, a confirmação encerra o dossier.</p>
            <p v-else>Com todas as acções eficazes, o dossier segue para encerramento.</p>
          </div>
        </div>
      </template>
    </NonConformityPanel>

    <p v-if="record.status === 'resolved' && !record.verified_at && can.verify && qualitySource?.can_review === false" class="pl-banner pl-banner-warn text-sm">A verificação requer acesso à origem no CQ interno.</p>
    <p v-if="record.status === 'resolved' && !record.resolution_evidence" class="border-b border-[var(--pl-line)] p-4 text-sm">Este registo não tem evidência de resolução no novo fluxo. Reabra para iniciar um ciclo documentado.</p>

    <dl v-if="record.resolution_evidence || record.verification_evidence">
      <div v-if="record.resolution_evidence" class="pl-prose-row"><dt>Resolução<span class="block text-xs font-normal text-[var(--pl-muted)]">{{ formatDate(record.resolved_at, true) }}</span></dt><dd>{{ record.resolution_evidence }}</dd></div>
      <div v-if="record.verification_evidence" class="pl-prose-row"><dt>Verificação da eficácia<span class="block text-xs font-normal text-[var(--pl-muted)]">{{ formatDate(record.verified_at, true) }}</span></dt><dd>{{ record.verification_evidence }}</dd></div>
    </dl>
    <p v-else-if="!selected && !history.length" class="p-4 text-sm text-[var(--pl-muted)]">Cada etapa regista responsável, data e evidência. Alterações ao dossier resolvido exigem nova verificação.</p>

    <details v-if="history.length" class="border-t border-[var(--pl-line)] px-4" :open="history.length <= 4 || undefined">
      <summary class="flex min-h-12 cursor-pointer items-center text-sm font-semibold">Histórico do fluxo · {{ history.length }}</summary>
      <ol class="space-y-4 pb-5">
        <li v-for="entry in history" :key="entry.revision" class="border-l-2 border-[var(--pl-line-strong)] pl-4">
          <p class="text-sm font-semibold" :class="{ 'text-[var(--pl-bad)]': entry.outcome === 'ineffective' }">{{ historyLabel(entry) }}<span v-if="entry.action_id"> · #{{ entry.action_id }}</span></p>
          <p class="text-xs text-[var(--pl-muted)]">{{ entry.actor_name }} · {{ formatDate(entry.at, true) }} · revisão {{ entry.revision }}</p>
          <p v-if="entry.evidence" class="mt-1 max-w-[72ch] whitespace-pre-line text-sm wrap-anywhere">{{ entry.evidence }}</p>
          <p v-for="check in entry.checks" :key="check.action_id" class="mt-1 text-xs text-[var(--pl-muted)] wrap-anywhere">Critério #{{ check.action_id }} · {{ check.criterion }}</p>
          <p v-if="entry.review_context" class="mt-2 border-l-2 border-[var(--pl-line-strong)] pl-3 text-sm whitespace-pre-line wrap-anywhere">{{ entry.review_context }}</p>
          <a v-for="file in linkedFiles(entry)" :key="file.id" :href="file.url" target="_blank" rel="noopener" class="ds-link mt-1 block text-sm wrap-anywhere">{{ file.file_name }}</a>
        </li>
      </ol>
    </details>
  </section>
</template>
