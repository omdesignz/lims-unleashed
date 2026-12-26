<script setup>
import UncertaintyBudgetLinks from '@/Components/UncertaintyBudgetLinks.vue'
import MethodStudyLinks from '@/Components/MethodStudyLinks.vue'
import QualityReagents from '@/Components/vap-inventory/QualityReagents.vue'
import CalibrationLotReference from '@/Components/CalibrationLotReference.vue'
import EnvironmentalLinks from '@/Components/EnvironmentalLinks.vue'
import ProficiencyLinks from '@/Components/ProficiencyLinks.vue'
import LinkedEquipment from '@/Components/LinkedEquipment.vue'
import { computed, nextTick, ref } from 'vue'
import { Link, useForm } from '@inertiajs/vue3'
import { ArrowUpRight, Check, ChevronDown, FileDown, History, LockKeyhole, ShieldCheck } from '@lucide/vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import ConfirmDialog from '@/Components/confirm-dialog.vue'
import DraftGuard from '@/Components/DraftGuard.vue'
import QualityDeviationLinks from '@/Components/QualityDeviationLinks.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import { decisionNames, decisionOptions, decisionTones, gateTones, missingByProfile, plans, progressSteps, resultTotal, stageNames } from '@/Support/internalQualityControl.mjs'
import { usePermission } from '@/Composables/usePermissions'
import { budgetLabel, plain } from '@/Support/uncertainty.mjs'
import { sampleDate } from '@/Utils/samplePresentation'
import { counted } from '@/Utils/presentation.mjs'

const { hasPermission } = usePermission()
const props = defineProps({
  sample: { type: Object, required: true },
  releaseGate: { type: Object, required: true },
  analyses: { type: Array, default: () => [] },
  canEdit: Boolean,
  canOpenAnalysis: Boolean,
  canOpenCounters: Boolean,
})
const qcDecisionForm = useForm({ decision: '', notes: '', reference: '', revision: props.releaseGate.revision })
const current = computed(() => props.releaseGate.current_decision)
const history = computed(() => [...props.releaseGate.history || []].reverse())
const missingProfiles = computed(() => missingByProfile(props.releaseGate.missing))
const steps = computed(() => progressSteps(props.releaseGate.totals))
const choices = computed(() => decisionOptions(props.releaseGate))
const reviewing = computed(() => qcDecisionForm.decision === 'review_completed')
const releaseDecisionBlocked = computed(() => !choices.value.some(choice => choice.value === qcDecisionForm.decision && !choice.disabled))
const stale = computed(() => Boolean(qcDecisionForm.errors.revision) || props.releaseGate.revision !== qcDecisionForm.revision)
const blocked = computed(() => !props.canEdit || qcDecisionForm.processing || !qcDecisionForm.decision || releaseDecisionBlocked.value
  || stale.value || !qcDecisionForm.notes.trim() || (reviewing.value && !qcDecisionForm.reference.trim()))
const confirming = ref(false)
const status = ref(null)
const evidence = ref(null)
const lot = computed(() => props.sample.lot || props.sample.client_submitted_info?.lot)
async function referenceCase(number) {
  if (stale.value || qcDecisionForm.processing || !props.releaseGate.can_review) return
  const refs = qcDecisionForm.reference.trim().split(', ').filter(Boolean)
  const updated = [...new Set([...refs, number])].join(', ')
  if (updated.length > 160) {
    qcDecisionForm.setError('reference', 'A referência excede 160 caracteres. Edite o campo antes de acrescentar outro dossier.')
  } else {
    qcDecisionForm.reference = updated
    qcDecisionForm.clearErrors('reference', 'decision')
  }
  qcDecisionForm.decision = 'review_completed'
  await nextTick()
  document.getElementById(updated.length > 160 ? 'sample-qc-reference' : 'sample-qc-notes')?.focus()
}
const reference = computed(() => [props.sample.code, props.sample.name, lot.value && 'Lote ' + lot.value].filter(Boolean).join(' · '))
const confirmation = computed(() => ({
  released: 'Libertar o lote para uso?',
  quarantined: 'Colocar o lote em quarentena?',
  investigation_required: 'Abrir uma investigação?',
  rejected: 'Rejeitar o lote?',
  trend_recorded: 'Registar para tendência?',
  review_completed: 'Concluir a revisão técnica?',
}[qcDecisionForm.decision]))

function useCurrentEvidence() {
  qcDecisionForm.clearErrors()
  qcDecisionForm.defaults('revision', props.releaseGate.revision)
  qcDecisionForm.revision = props.releaseGate.revision
  qcDecisionForm.decision = ''
  evidence.value?.focus()
}

function submitQcDecision() {
  confirming.value = false
  if (blocked.value) return
  qcDecisionForm.patch(route('vap_samples.samples.internal-quality-control-decision', { sampleEntry: props.sample.id }), {
    preserveScroll: true,
    onSuccess: () => {
      qcDecisionForm.defaults({ revision: props.releaseGate.revision })
      qcDecisionForm.resetAndClearErrors()
      nextTick(() => status.value?.focus())
    },
    onError: () => nextTick(() => document.getElementById('sample-qc-errors')?.focus()),
  })
}
</script>

<template>
  <section class="pl-panel qc-review" aria-labelledby="qc-title">
    <div ref="evidence" class="pl-panel-head flex-wrap" tabindex="-1">
      <h2 id="qc-title" class="pl-k">Evidência para decisão</h2>
      <div class="flex flex-wrap items-center gap-2">
        <StatusChip :tone="gateTones[releaseGate.status]">{{ releaseGate.label }}</StatusChip>
        <a class="ds-button ds-button-quiet" :href="route('vap_samples.internal_qc.record', sample.id)" aria-label="Descarregar registo de CQ em PDF"><FileDown aria-hidden="true" /> PDF</a>
      </div>
    </div>

    <div class="grid gap-3 p-4">
      <div v-if="steps[0].total" class="grid grid-cols-3 gap-3">
        <div v-for="step in steps" :key="step.key" class="min-w-0">
          <div class="flex flex-wrap items-baseline justify-between gap-x-1 text-sm">
            <span class="text-[var(--pl-muted)]">{{ step.label }}</span>
            <strong class="pl-num">{{ step.count }} / {{ step.total }}</strong>
          </div>
          <div class="mt-2 h-1 bg-[var(--pl-line)]" aria-hidden="true">
            <div class="h-full" :class="step.complete ? 'bg-[var(--pl-ok)]' : 'bg-[var(--pl-accent-text)]'" :style="{ width: step.percent + '%' }" />
          </div>
        </div>
      </div>
      <p class="flex items-start gap-2 text-sm leading-5">
        <ShieldCheck v-if="releaseGate.can_release" class="mt-0.5 size-4 shrink-0 text-[var(--pl-ok)]" aria-hidden="true" />
        <LockKeyhole v-else-if="releaseGate.status !== 'ready_for_release'" class="mt-0.5 size-4 shrink-0" aria-hidden="true" />
        {{ releaseGate.message }}
      </p>
      <QualityDeviationLinks origin="internal_qc" :source-id="sample.id" :records="releaseGate.deviations"
        :can-report="releaseGate.can_report && releaseGate.can_change"
        :can-reference="canEdit && releaseGate.can_review && !stale && !qcDecisionForm.processing"
        @reference="referenceCase" />
      <MethodStudyLinks :methods="releaseGate.methods" />
      <UncertaintyBudgetLinks :budgets="releaseGate.uncertainty_budgets" />
      <QualityReagents v-if="releaseGate.reagents" :key="sample.id" :gate="releaseGate" :sample="sample" @recorded="useCurrentEvidence" />
      <CalibrationLotReference :gate="releaseGate" :sample="sample" @recorded="useCurrentEvidence" />
      <EnvironmentalLinks :readings="releaseGate.environmental" :blocked="Boolean(releaseGate.pending_environmental)" />
      <ProficiencyLinks :results="releaseGate.proficiency" :blocked="Boolean(releaseGate.pending_proficiency)" />
      <LinkedEquipment :panel="releaseGate.equipment" />
      <p v-if="releaseGate.totals?.counter_analysis_requested" class="text-sm font-medium text-[var(--pl-bad)]">
        Contra-análises pendentes · {{ releaseGate.totals.counter_analysis_requested }}
        <Link v-if="canOpenCounters" :href="route('counteranalysis.index')" class="ml-1 underline underline-offset-2">Abrir fila</Link>
      </p>
      <p v-if="['restricted', 'rejected'].includes(releaseGate.conditioning_status)" class="text-sm font-medium text-[var(--pl-bad)]">
        Acondicionamento {{ releaseGate.conditioning_status === 'restricted' ? 'com restrições' : 'rejeitado' }} na recepção.
      </p>
      <p v-if="releaseGate.evidence_changed && !releaseGate.reviewed" class="text-sm font-medium text-[var(--pl-bad)]" role="alert">
        A evidência mudou desde a última decisão. Reavalie o lote antes de usar essa decisão.<span v-if="releaseGate.recheck_required_at" class="block">Alteração detectada em {{ sampleDate(releaseGate.recheck_required_at, true) }}</span>
      </p>
      <details v-if="releaseGate.changes?.length" class="qc-disclosure" :open="!releaseGate.reviewed">
        <summary class="qc-summary">
          O que mudou desde o registo anterior
          <ChevronDown class="ml-auto size-4" aria-hidden="true" />
        </summary>
        <ul class="grid list-disc gap-1 py-2 pl-5 text-sm">
          <li v-for="change in releaseGate.changes" :key="change" class="break-words">{{ change }}</li>
        </ul>
      </details>
      <p v-if="releaseGate.reviewed" class="flex items-center gap-2 text-sm text-[var(--pl-ok)]">
        <Check class="size-4 shrink-0" aria-hidden="true" />Revisão concluída · {{ history[0]?.reference }}. {{ current?.decision === 'released' ? 'Registe uma nova decisão para confirmar o uso do lote.' : 'A decisão mantém-se até novo registo.' }}
      </p>
      <details v-if="missingProfiles.length" class="qc-disclosure" :open="missingProfiles.length <= 3">
        <summary class="qc-summary">
          <span>Parâmetros sem registo · {{ releaseGate.totals.missing }}</span>
          <ChevronDown class="ml-auto size-4" aria-hidden="true" />
        </summary>
        <ul class="divide-y divide-[var(--pl-line)]">
          <li v-for="group in missingProfiles" :key="group.profile" class="grid gap-1 py-2 text-sm">
            <strong class="font-medium">{{ group.profile }}</strong>
            <span class="text-[var(--pl-muted)]">{{ group.parameters.join(', ') }}</span>
          </li>
        </ul>
      </details>
      <details v-if="analyses.length" class="qc-disclosure" :open="!releaseGate.scope_complete && analyses.length <= 3">
        <summary class="qc-summary">
          <span>Análises concluídas · {{ releaseGate.totals.completed }} / {{ analyses.length }}</span>
          <ChevronDown class="ml-auto size-4" aria-hidden="true" />
        </summary>
        <ul class="divide-y divide-[var(--pl-line)]">
          <li v-for="analysis in analyses" :key="analysis.id" class="grid gap-1 py-2 text-sm">
            <div class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1">
              <Link v-if="canOpenAnalysis" :href="analysis.analysis_url" class="inline-flex items-center gap-1 font-medium underline underline-offset-2">{{ analysis.profile || 'Análise ' + analysis.id }}<ArrowUpRight aria-hidden="true" class="size-3.5" /></Link>
              <strong v-else class="font-medium">{{ analysis.profile || 'Análise ' + analysis.id }}</strong>
              <span class="text-[var(--pl-muted)]">{{ analysis.completed ? 'Concluída' : analysis.workflow_stage === 'approved' ? 'Por concluir' : stageNames[analysis.workflow_stage] }}</span>
            </div>
            <p v-for="(label, stage) in stageNames" :key="stage" class="empty:hidden text-[var(--pl-muted)]"><template v-if="analysis.outstanding?.some(item => item.stage === stage)">{{ label }} · {{ analysis.outstanding.filter(item => item.stage === stage).map(item => item.parameter).join(', ') }}</template></p>
            <p v-if="analysis.counter_analysis_items?.length" class="text-[var(--pl-bad)]">Contra-análise · {{ analysis.counter_analysis_items.map(item => item.parameter).join(', ') }}</p>
          </li>
        </ul>
      </details>
      <details v-if="releaseGate.readings?.length" class="qc-disclosure" :open="!!releaseGate.readings[0].changed || (releaseGate.outside_limits > 0 || releaseGate.readings.length <= 5 && current?.decision !== 'released')">
        <summary class="qc-summary">
          Resultados aprovados · {{ releaseGate.readings.length }}
          <ChevronDown class="ml-auto size-4" aria-hidden="true" />
        </summary>
        <dl class="divide-y divide-[var(--pl-line)]">
          <div v-for="item in releaseGate.readings" :key="item.id" class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1 py-2 text-sm">
            <dt class="font-medium">{{ item.parameter }} <StatusChip v-if="item.conforms === false" tone="bad">Fora dos limites</StatusChip> <StatusChip v-if="item.changed" tone="wait">Alterado</StatusChip><span v-if="analyses.length > 1" class="block font-normal text-[var(--pl-muted)]">{{ item.profile }}</span></dt>
            <dd class="pl-num font-medium">{{ item.value }} {{ item.unit }}</dd>
            <dd v-if="item.minimum != null || item.maximum != null || item.uncertainty != null" class="flex w-full flex-wrap gap-x-4 text-[var(--pl-muted)]">
              <span v-if="item.minimum != null">Mín. {{ item.minimum }}</span>
              <span v-if="item.maximum != null">Máx. {{ item.maximum }}</span>
              <span v-if="item.uncertainty != null">Incerteza {{ item.uncertainty }}<template v-if="item.factor != null"> (k = {{ plain(item.factor) }})</template></span>
              <a v-if="item.budget?.version && hasPermission(['view_parameters', 'manage_uncertainty_sources'])" class="ds-link"
                :href="route('uncertainty-budgets.pdf', { budget: item.budget.id, version: item.budget.version })">{{ budgetLabel(item.budget) }} · PDF</a>
              <span v-else-if="item.budget">{{ budgetLabel(item.budget) }}</span>
            </dd>
          </div>
        </dl>
      </details>
      <p class="text-sm text-[var(--pl-muted)]">Orientação inicial · {{ plans[releaseGate.decision] || 'Sem indicação' }}</p>
    </div>

    <div v-if="current || history.length" class="grid gap-2 border-y border-[var(--pl-line)] bg-[var(--pl-layer)] p-4">
      <template v-if="current">
        <div class="flex flex-wrap items-center justify-between gap-2">
          <h3 class="pl-k">{{ releaseGate.evidence_changed || !releaseGate.can_change ? 'Última decisão registada' : 'Decisão em vigor' }}</h3>
          <StatusChip :tone="releaseGate.evidence_changed || !releaseGate.can_change ? 'neutral' : decisionTones[current.decision]">{{ decisionNames[current.decision] || current.label }}</StatusChip>
        </div>
        <p v-if="current.notes" class="whitespace-pre-line text-sm">{{ current.notes }}</p>
        <p class="text-sm text-[var(--pl-muted)]">{{ current.decided_by_name || 'Autor por identificar' }} · {{ sampleDate(current.decided_at, true) }}</p>
      </template>
      <details v-if="history.length" class="qc-disclosure">
        <summary class="qc-summary"><History class="size-4" aria-hidden="true" />Histórico · {{ history.length }}<ChevronDown class="ml-auto size-4" aria-hidden="true" /></summary>
        <ol class="divide-y divide-[var(--pl-line)]">
          <li v-for="(event, index) in history" :key="history.length - index" class="grid gap-1 py-3 text-sm">
            <p class="font-semibold"><span class="pl-num text-[var(--pl-muted)]">#{{ history.length - index }}</span> · {{ decisionNames[event.decision] || event.label || 'Registo anterior' }}</p>
            <p class="text-[var(--pl-muted)]">{{ event.decided_by_name || 'Autor por identificar' }} · {{ sampleDate(event.decided_at, true) }}</p>
            <p v-if="event.notes" class="whitespace-pre-line">{{ event.notes }}</p>
            <p v-if="event.reference">Referência · {{ event.reference }}</p>
            <p v-if="event.gate_totals_at_decision" class="text-[var(--pl-muted)]">{{ event.lot ? 'Lote ' + event.lot + ' · ' : '' }}{{ event.gate_totals_at_decision.approved }} de {{ counted(resultTotal(event.gate_totals_at_decision), 'resultado aprovado', 'resultados aprovados') }}</p>
          </li>
        </ol>
      </details>
    </div>

    <form v-if="canEdit && releaseGate.can_change" class="grid gap-3 p-4" :aria-busy="qcDecisionForm.processing" @submit.prevent="!blocked && (confirming = true)">
      <div v-if="stale || qcDecisionForm.hasErrors" id="sample-qc-errors" tabindex="-1" role="alert" class="ds-field-error">
        {{ qcDecisionForm.errors.revision || qcDecisionForm.errors.decision || Object.values(qcDecisionForm.errors)[0] || 'Os dados mudaram. Reveja a amostra antes de continuar.' }}
        <button v-if="stale" type="button" class="block py-2 font-semibold underline" @click="useCurrentEvidence">Rever a evidência actualizada</button>
      </div>
      <BaseSelect id="sample-qc-decision" v-model="qcDecisionForm.decision" label="Nova decisão" placeholder="Seleccionar decisão" required :disabled="qcDecisionForm.processing || stale" :options="choices" aria-describedby="sample-qc-decision-help" @update:model-value="qcDecisionForm.clearErrors('decision')" />
      <p id="sample-qc-decision-help" class="ds-field-hint">
        {{ reviewing ? 'A revisão fica associada a estes resultados. O lote não será libertado.' : qcDecisionForm.decision === 'released' ? 'Confirme a conformidade do lote e identifique o fundamento da libertação.' : 'Cada decisão fica no histórico com o autor e o estado dos resultados.' }}
      </p>
      <BaseInput v-if="reviewing" id="sample-qc-reference" v-model="qcDecisionForm.reference" label="Referência da investigação" placeholder="N.º de ocorrência ou registo de evidência" maxlength="160" required :error="qcDecisionForm.errors.reference" :disabled="qcDecisionForm.processing" />
      <BaseTextarea id="sample-qc-notes" v-model="qcDecisionForm.notes" :label="reviewing ? 'Conclusão da revisão' : 'Fundamento da decisão'" required :rows="2" maxlength="2000" :error="qcDecisionForm.errors.notes" :disabled="qcDecisionForm.processing" />
      <div class="flex flex-wrap items-center justify-end gap-3">
        <p v-if="qcDecisionForm.recentlySuccessful" ref="status" role="status" tabindex="-1" class="mr-auto text-sm text-[var(--pl-ok)]">Registo guardado.</p>
        <button v-if="qcDecisionForm.isDirty && !stale" class="ds-button ds-button-quiet" type="button" :disabled="qcDecisionForm.processing" @click="qcDecisionForm.resetAndClearErrors()">Limpar</button>
        <button class="ds-button ds-button-primary" type="submit" :disabled="blocked">{{ qcDecisionForm.processing ? 'A guardar…' : reviewing ? 'Concluir revisão' : 'Registar decisão' }}</button>
      </div>
    </form>
    <p v-else-if="!canEdit" class="px-4 pb-4 pt-3 text-sm text-[var(--pl-muted)]">Acesso de consulta. O registo de decisões exige permissão para editar amostras.</p>
    <DraftGuard :dirty="qcDecisionForm.isDirty && !qcDecisionForm.processing" />
    <ConfirmDialog v-if="confirming" :title="confirmation" :description="reference" :variant="['released', 'rejected'].includes(qcDecisionForm.decision) ? 'warning' : 'question'"
      :confirm="reviewing ? 'Confirmar revisão' : 'Confirmar decisão'" :disabled="blocked" @canceled="confirming = false" @confirmed="submitQcDecision">
      <p v-if="!reviewing" class="text-sm">{{ current ? decisionNames[current.decision] : 'Por decidir' }} → <strong>{{ decisionNames[qcDecisionForm.decision] }}</strong></p>
      <p v-if="reviewing" class="text-sm">A decisão mantém-se em «{{ current ? decisionNames[current.decision] : 'Por decidir' }}». Referência · {{ qcDecisionForm.reference }}</p>
      <p v-if="!reviewing && sample.stock" class="text-sm">A decisão aplica-se ao lote {{ sample.stock.number }} no inventário.</p>
      <p class="wrap-anywhere whitespace-pre-line text-sm">{{ qcDecisionForm.notes }}</p>
    </ConfirmDialog>
  </section>
</template>

<style scoped>
.qc-review { overflow-wrap: anywhere; }
.qc-disclosure { border-top: 1px solid var(--pl-line); }
.qc-summary { display: flex; align-items: center; gap: .5rem; min-height: 2.5rem; list-style: none; font-weight: 500; font-size: var(--type-body); cursor: pointer; }
.qc-summary::-webkit-details-marker { display: none; }
.qc-disclosure[open] .qc-summary svg:last-child { transform: rotate(180deg); }
</style>
