<script setup>
import CalibrationTraceLinks from '@/Components/CalibrationTraceLinks.vue'
import EnvironmentalLinks from '@/Components/EnvironmentalLinks.vue'
import ProficiencyLinks from '@/Components/ProficiencyLinks.vue'
import LinkedEquipment from '@/Components/LinkedEquipment.vue'
import LinkedDocuments from '@/Components/LinkedDocuments.vue'
import LinkedTraining from '@/Components/LinkedTraining.vue'
import LinkedComplaints from '@/Components/LinkedComplaints.vue'
import LinkedObjectives from '@/Components/LinkedObjectives.vue'
import LinkedRisks from '@/Components/LinkedRisks.vue'
import ReviewDecisions from '@/Components/ReviewDecisions.vue'
import { computed, ref } from 'vue'
import { Head, Link } from '@inertiajs/vue3'
import { Archive, Check, CopyPlus, Download, FileSpreadsheet, Paperclip, RotateCcw, SquarePen } from '@lucide/vue'
import ConfirmDialog from '@/Components/confirm-dialog.vue'
import Journey from '@/Components/plano/Journey.vue'
import NextStepBar from '@/Components/plano/NextStepBar.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import { useFileDownload } from '@/Composables/useFileDownload'
import { useRecordArchive } from '@/Composables/useRecordArchive'
import CorrectiveActionPlan from './CorrectiveActionPlan.vue'
import NonConformityWork from './NonConformityWork.vue'
import QualityControlSource from './QualityControlSource.vue'
import NonConformityLifecycle from '@/Pages/VAPNonConformities/NonConformityLifecycle.vue'
import NonConformityTriage from '@/Pages/VAPNonConformities/NonConformityTriage.vue'
import { answers, findingTone } from '@/Support/audits.mjs'
import { categories, dismissStepMessage, isOpen, journeyOf, nextIntervention, readiness, recurrenceLabels, severities, stageOf, stages } from '@/Support/nonConformity.mjs'
import { counted, formatDate, laboratoryInstant, timeFromNow } from '@/Utils/presentation.mjs'

const props = defineProps({
  qualityDocuments: { type: Object, default: null },
  inventoryLots: { type: Array, default: () => [] },
  supplierQualification: { type: Object, default: null },
  traceability: { type: Object, default: null },
  environmental: { type: Object, default: null },
  proficiency: { type: Object, default: null },
  equipment: { type: Object, default: null },
  competence: { type: Object, default: null },
  linkedComplaints: { type: Array, default: () => [] },
  linkedObjectives: { type: Array, default: () => [] },
  linkedRisks: { type: Array, default: () => [] },
  reviewDecisions: { type: Array, default: () => [] },
  can: { type: Object, default: () => ({}) },
  // The laboratory's sign-off for non-conformities: with 2, verification closes the dossier.
  closureSteps: { type: Number, default: 3 },
  nonConformity: { type: Object, required: true },
  // The agent it came from, when a person did not type it in.
  agent: { type: String, default: null },
  related: { type: Array, default: () => [] },
  plan: { type: Object, required: true },
  auditFindings: { type: Array, default: () => [] },
  qualitySource: { type: Object, default: null },
  workerIds: { type: Array, default: () => [] },
  selectedAction: Number,
  team: { type: Array, default: () => [] },
})

const downloads = useFileDownload()
const lifecycle = ref(null)
const triaging = ref(false)
const task = ref(null)
const workers = computed(() => props.team.filter(member => props.workerIds.includes(member.id)))
function startWork(operation, item = null) {
  dismissStepMessage(props.nonConformity.id)
  task.value = { operation, item }
}
const showDeleteModal = ref(false)
const archive = useRecordArchive({
  destroyUrl: ids => route('vap_non_conformities.destroy', ids[0]),
  restoreUrl: ids => route('vap_non_conformities.restore', ids[0]),
  onSuccess: () => { showDeleteModal.value = false },
})

const stage = computed(() => stages[stageOf(props.nonConformity)])
const severity = computed(() => severities[props.nonConformity.severity])
const journey = computed(() => journeyOf(props.nonConformity, props.closureSteps === 2, value => formatDate(value)))
const overdue = computed(() => isOpen(props.nonConformity) && props.nonConformity.due_date && laboratoryInstant(props.nonConformity.due_date) < new Date())
const attachments = computed(() => props.nonConformity.media_attachments ?? [])
const checklist = computed(() => props.plan.tracked ? props.plan.checks : readiness(props.nonConformity))
const missing = computed(() => checklist.value.filter(item => !item.done))
const owner = computed(() => props.nonConformity.assigned_to_user?.name ?? props.nonConformity.assigned_to)

const narratives = computed(() => [
  { label: 'O que aconteceu', value: props.nonConformity.description },
  { label: 'Contenção imediata', value: props.nonConformity.containment, empty: props.plan.tracked ? 'Por documentar.' : null },
  { label: 'Avaliação do impacto', value: props.nonConformity.impact_assessment, empty: props.plan.tracked ? 'Por avaliar.' : null },
  { label: 'Causa raiz', value: props.nonConformity.root_cause, empty: 'Por determinar.' },
  { label: 'Resumo das acções', value: props.nonConformity.corrective_actions },
  { label: 'Prevenção da repetição', value: props.nonConformity.preventive_actions },
  { label: 'Observações', value: props.nonConformity.comments },
].filter(item => item.value || item.empty))

const facts = computed(() => [
  { label: 'Responsável', value: owner.value || 'Por atribuir' },
  { label: 'Prazo', value: props.nonConformity.due_date ? `${formatDate(props.nonConformity.due_date, true)} (${timeFromNow(props.nonConformity.due_date)})` : 'Por definir', bad: overdue.value },
  { label: 'Categoria', value: categories[props.nonConformity.category] },
  { label: 'Departamento', value: props.nonConformity.department?.name },
  { label: 'Área', value: props.nonConformity.occurrence_area },
  { label: 'Equipamento', value: props.nonConformity.equipment_id },
  { label: 'Lote', value: props.nonConformity.batch_number },
  { label: 'Método', value: props.nonConformity.test_method },
  { label: 'Amostra', value: props.nonConformity.sample_id },
  { label: 'Reportada por', value: `${props.nonConformity.reported_by}${props.agent ? `, com o agente ${props.agent}` : ''}, ${formatDate(props.nonConformity.reported_at, true)}` },
  { label: 'Laboratório', value: props.nonConformity.lab?.name },
].filter(fact => fact.value))

/** The one thing to do now, in the words of the person who has to do it. */
const next = computed(() => {
  const record = props.nonConformity
  if (record.deleted_at) return null
  const action = lifecycle.value?.choices?.find(choice => choice !== 'reopen')
  if (isOpen(record)) {
    if (props.plan.tracked) {
      if (!props.plan.ready) return nextIntervention(record, props.plan, props.can.edit)
      return { text: 'A investigação e o plano estão completos. Documente o resultado para iniciar a verificação de eficácia.', action }
    }
    if (!owner.value || !record.due_date) return { text: 'Falta um responsável e um prazo para este desvio começar a ser tratado.', triage: props.can.edit }
    const gaps = missing.value.filter(item => item.key !== 'owner').map(item => item.label.toLowerCase())
    return { text: gaps.length ? `Antes de registar a resolução, complete: ${gaps.join(', ')}.` : 'O dossier está completo. Registe a resolução com a evidência do resultado.', edit: gaps.length > 0 && props.can.edit, action }
  }
  if (props.traceability?.blocked && ['resolved', 'verified'].includes(stageOf(record))) {
    return { text: 'Confirme o tratamento dos problemas de rastreabilidade antes de verificar a eficácia.', action: props.plan.tracked && action === 'verify' ? action : null }
  }
  if (props.environmental?.blocked && ['resolved', 'verified'].includes(stageOf(record))) {
    return { text: 'Confirme a recuperação dos pontos ambientais associados antes de verificar a eficácia.', action: props.plan.tracked && action === 'verify' ? action : null }
  }
  if (props.equipment?.blocked && ['resolved','verified'].includes(stageOf(record))) {
    return { text: 'Há equipamento por avaliar. Consulte as intervenções associadas antes de confirmar a eficácia.', action: props.plan.tracked && action === 'verify' ? action : null }
  }
  if (props.competence?.blocked && ['resolved', 'verified'].includes(stageOf(record))) {
    return { text: 'Há formação pendente. Consulte os planos associados antes de confirmar a eficácia.', action: props.plan.tracked && action === 'verify' ? action : null }
  }
  if (props.qualityDocuments?.blocked && ['resolved', 'verified'].includes(stageOf(record))) {
    return { text: 'Há pedidos de revisão documental por responder. Consulte os documentos associados antes de confirmar a eficácia.', action: props.plan.tracked && action === 'verify' ? action : null }
  }
  if (stageOf(record) === 'resolved' && props.plan.tracked) return { text: 'Confronte a evidência com cada critério. Uma acção ineficaz devolve o dossier a tratamento.', action }
  if (stageOf(record) === 'resolved') return { text: props.closureSteps === 2 ? 'Verifique a eficácia da resolução para encerrar o dossier.' : 'Verifique se a resolução eliminou a causa.', action }
  if (stageOf(record) === 'verified') return { text: 'A eficácia está confirmada. Falta encerrar o dossier.', action }
  return null
})

function openDeleteModal() {
  showDeleteModal.value = true
}

function closeDeleteModal() {
  if (archive.processing.value) return
  showDeleteModal.value = false
}

function deleteNc() {
  archive.submit('delete', [props.nonConformity.id])
}
</script>

<template>
  <div class="pl-page space-y-6" data-template="dossier">
    <Head :title="nonConformity.nc_number" />
    <PageHeader
      :trail="[{ title: 'Não conformidades', url: route('vap_non_conformities.index') }, { title: nonConformity.nc_number }]"
      :title="nonConformity.title"
      :lede="`${nonConformity.nc_number} · registada ${timeFromNow(nonConformity.reported_at)} por ${nonConformity.reported_by}`"
    >
      <template #badges>
        <StatusChip :tone="stage.tone">{{ stage.label }}</StatusChip>
        <StatusChip :tone="severity?.tone">Severidade {{ severity?.label.toLowerCase() }}</StatusChip>
        <StatusChip v-if="overdue" tone="bad">Prazo vencido</StatusChip>
      </template>
      <template #actions>
        <button type="button" class="ds-button ds-button-ghost" :disabled="downloads.processing.value" @click="downloads.download(route('vap_non_conformities.export.details.pdf', nonConformity.id))"><Download aria-hidden="true" /> PDF</button>
        <button type="button" class="ds-button ds-button-ghost" :disabled="downloads.processing.value" @click="downloads.download(route('vap_non_conformities.export.details.excel', nonConformity.id))"><FileSpreadsheet aria-hidden="true" /> Excel</button>
        <button v-if="can.archive && !qualityDocuments?.blocked && !equipment?.blocked && !competence?.blocked && !nonConformity.deleted_at && ((!qualitySource && !inventoryLots.length && !supplierQualification && !traceability && !environmental && !proficiency && !auditFindings.length && !linkedComplaints.length && !linkedObjectives.length) || nonConformity.status === 'closed')" type="button" class="ds-button ds-button-ghost" @click="openDeleteModal"><Archive aria-hidden="true" /> Arquivar</button>
        <button v-if="can.restore && nonConformity.deleted_at" type="button" class="ds-button ds-button-secondary" :disabled="archive.processing.value" @click="archive.submit('restore', [nonConformity.id])"><RotateCcw aria-hidden="true" /> Restaurar</button>
        <Link v-if="can.edit && !nonConformity.deleted_at && !(plan.tracked && nonConformity.status === 'resolved')" :href="route('vap_non_conformities.edit', nonConformity.id)" class="ds-button ds-button-secondary"><SquarePen aria-hidden="true" /> {{ nonConformity.status === 'closed' ? 'Observações' : 'Editar dossier' }}</Link>
      </template>
    </PageHeader>

    <p v-if="downloads.processing.value" role="status">A preparar exportação…</p>
    <p v-if="downloads.error.value" role="alert" class="ds-alert ds-alert-danger">{{ downloads.error.value }}</p>
    <p v-if="archive.failed.value && !showDeleteModal" role="alert" class="ds-alert ds-alert-danger">{{ archive.message.value }}</p>
    <p v-if="nonConformity.deleted_at" class="pl-banner text-sm">Arquivada · Histórico preservado</p>

    <Journey :steps="journey" label="Percurso da não conformidade" />

    <div class="pl-dossier-grid">
      <div class="grid min-w-0 gap-6">
        <LinkedDocuments :panel="qualityDocuments" />
        <section v-if="inventoryLots.length" class="pl-panel">
          <div class="pl-panel-head"><h2 class="pl-k">Lotes de inventário</h2></div>
          <Link v-for="lot in inventoryLots" :key="lot.id" class="pl-row flex-wrap" :href="route('vap-inventory.lots.show', lot.id)">
            <span class="min-w-0 break-words"><span class="ds-link">{{ lot.batch_number }}</span> · {{ lot.item.name }}<span class="block text-xs text-[var(--pl-muted)]">{{ lot.warehouse.name }} · {{ lot.qty_remaining }} {{ lot.item.unit }}</span></span>
            <StatusChip :tone="lot.release_state === 'held' ? 'wait' : 'neutral'">{{ { held: 'Quarentena', released: 'Libertado', withdrawn: 'Retirado' }[lot.release_state] }}</StatusChip>
          </Link>
          <p v-if="inventoryLots.some(lot => lot.release_state === 'held')" class="px-4 pb-4 text-sm text-[var(--pl-muted)]">O encerramento da investigação mantém a quarentena até à decisão sobre o lote.</p>
        </section>
        <div v-if="supplierQualification" class="pl-panel space-y-2 p-4 text-sm">
          <h3 class="font-semibold">Desempenho do fornecedor</h3>
          <div v-if="supplierQualification.url" class="flex flex-wrap gap-3">
            <Link :href="supplierQualification.url" class="ds-link">{{ [supplierQualification.name, supplierQualification.reference].filter(Boolean).join(' · ') }}</Link>
            <Link v-if="supplierQualification.origin" :href="supplierQualification.origin.url" class="ds-link">{{ supplierQualification.origin.name }}</Link>
          </div>
          <p v-if="supplierQualification.reason" class="whitespace-pre-line">{{ supplierQualification.reason }}</p>
          <p v-if="supplierQualification.critical" class="font-medium text-amber-700 dark:text-amber-300">Novas encomendas e intervenções externas estão bloqueadas até verificar a eficácia das medidas.</p>
          <p v-else>O seguimento deste desvio fica registado na ficha do fornecedor.</p>
        </div>
        <CalibrationTraceLinks v-if="traceability" v-bind="traceability" />
        <EnvironmentalLinks v-if="environmental" v-bind="environmental" />
        <ProficiencyLinks v-if="proficiency" v-bind="proficiency" />
        <LinkedEquipment :panel="equipment" />
        <LinkedTraining :panel="competence" />
        <LinkedComplaints :items="linkedComplaints.filter(row => !row.action_id)" />
        <LinkedObjectives :items="linkedObjectives.filter(row => !row.action_id)" />
        <LinkedRisks :items="linkedRisks.filter(row => row.source_type === 'non_conformity')" source-type="non_conformity" :source-id="nonConformity.deleted_at ? null : nonConformity.id" />
        <ReviewDecisions :decisions="reviewDecisions.filter(row => row.source_type === 'non_conformity')" source-type="non_conformity" :source-id="nonConformity.deleted_at ? null : nonConformity.id" />
        <section v-if="auditFindings.length" class="pl-panel" aria-labelledby="audit-origin">
          <div class="pl-panel-head"><h2 id="audit-origin" class="font-semibold">Constatações de auditoria</h2><span class="pl-num">{{ auditFindings.length }}</span></div>
          <ul class="divide-y divide-[var(--pl-line)]">
            <li v-for="finding in auditFindings" :key="finding.reference" class="grid gap-2 p-4 text-sm">
              <div class="flex flex-wrap items-center justify-between gap-2">
                <Link :href="finding.url" class="ds-link wrap-anywhere">{{ finding.reference }} · {{ finding.audit }}</Link>
                <StatusChip :tone="findingTone(finding.follow_up)">{{ finding.cancelled ? 'Cancelada' : finding.follow_up.label }}</StatusChip>
              </div>
              <p class="text-xs text-[var(--pl-muted)]">{{ answers[finding.verdict]?.label }} <template v-if="finding.clause">· Cláusula {{ finding.clause }}</template></p>
              <p class="whitespace-pre-line wrap-anywhere">{{ finding.evidence }}</p>
              <a v-for="file in finding.files" :key="file.id" :href="file.url" class="ds-link justify-self-start wrap-anywhere">{{ file.name }}</a>
              <p v-if="finding.follow_up.owner" class="text-xs text-[var(--pl-muted)]">Seguimento por {{ finding.follow_up.owner }} · {{ formatDate(finding.follow_up.due_on) }}</p>
              <Link v-if="!finding.cancelled && finding.follow_up.stage === 'review'" :href="finding.url" class="ds-button ds-button-secondary justify-self-start">Rever na auditoria</Link>
            </li>
          </ul>
        </section>
        <QualityControlSource v-if="qualitySource" :source="qualitySource" :verified="!!nonConformity.verified_at" />
        <section class="pl-panel" aria-labelledby="nc-investigation">
          <div class="pl-panel-head flex-wrap">
            <h2 id="nc-investigation" class="font-semibold">Investigação</h2>
            <button v-if="can.edit && !nonConformity.deleted_at && isOpen(nonConformity)" type="button" class="ds-button ds-button-secondary" @click="startWork('investigate')">{{ nonConformity.containment ? 'Actualizar investigação' : 'Investigar desvio' }}</button>
          </div>
          <dl>
            <div v-for="item in narratives" :key="item.label" class="pl-prose-row">
              <dt>{{ item.label }}</dt>
              <dd :class="{ 'pl-prose-none': !item.value }">{{ item.value || item.empty }}</dd>
            </div>
          </dl>
        </section>

        <CorrectiveActionPlan :record="nonConformity" :linked-complaints="linkedComplaints" :linked-objectives="linkedObjectives" :linked-risks="linkedRisks.filter(row => row.source_type === 'corrective_action')" :decisions="reviewDecisions.filter(row => row.source_type === 'corrective_action')" :plan="plan" :selected="selectedAction" :can-edit="can.edit" @work="startWork" />

        <NonConformityLifecycle ref="lifecycle" :plan="plan" :quality-source="qualitySource" :record="nonConformity" :can="can" :closure-steps="closureSteps" />
      </div>

      <aside class="grid min-w-0 gap-6">
        <section v-if="isOpen(nonConformity)" class="pl-panel" aria-labelledby="nc-readiness">
          <div class="pl-panel-head">
            <h2 id="nc-readiness" class="font-semibold">Pronto para resolver</h2>
            <span class="pl-num text-sm text-[var(--pl-muted)]">{{ checklist.length - missing.length }}/{{ checklist.length }}</span>
          </div>
          <ul class="divide-y divide-[var(--pl-line)]">
            <li v-for="item in checklist" :key="item.key" class="flex min-h-11 items-center gap-3 px-4 text-sm" :class="{ 'text-[var(--pl-muted)]': !item.done }">
              <span class="grid size-5 shrink-0 place-items-center border" :class="item.done ? 'border-[var(--pl-ok)] text-[var(--pl-ok)]' : 'border-[var(--pl-line-strong)]'"><Check v-if="item.done" class="size-3.5" aria-hidden="true" /></span>
              {{ item.label }}<span class="sr-only">{{ item.done ? ': preenchido' : ': em falta' }}</span>
            </li>
          </ul>
        </section>

        <section class="pl-panel" aria-labelledby="nc-facts">
          <div class="pl-panel-head">
            <h2 id="nc-facts" class="font-semibold">Identificação</h2>
            <button v-if="can.edit && isOpen(nonConformity) && !nonConformity.deleted_at" type="button" class="ds-link text-sm" @click="triaging = true">{{ owner ? 'Alterar atribuição' : 'Atribuir' }}</button>
          </div>
          <dl class="pl-facts">
            <div v-for="fact in facts" :key="fact.label" class="pl-fact"><dt>{{ fact.label }}</dt><dd :class="{ 'text-[var(--pl-bad)]': fact.bad }">{{ fact.value }}</dd></div>
          </dl>
        </section>

        <section class="pl-panel" aria-labelledby="nc-evidence">
          <div class="pl-panel-head"><h2 id="nc-evidence" class="font-semibold">Evidências</h2><span class="pl-num text-sm text-[var(--pl-muted)]">{{ attachments.length }}</span></div>
          <ul v-if="attachments.length" class="divide-y divide-[var(--pl-line)]">
            <li v-for="file in attachments" :key="file.id">
              <a :href="file.url" target="_blank" rel="noopener noreferrer" class="flex min-h-12 items-center gap-3 px-4 py-2 text-sm hover:bg-[var(--pl-layer)]">
                <Paperclip class="size-4 shrink-0 text-[var(--pl-muted)]" aria-hidden="true" />
                <span class="min-w-0 flex-1 break-words">{{ file.file_name || file.name }}<span class="sr-only"> (abre noutra janela)</span></span>
                <span class="pl-num shrink-0 text-xs text-[var(--pl-muted)]">{{ file.human_readable_size }}</span>
              </a>
            </li>
          </ul>
          <p v-else class="p-4 text-sm text-[var(--pl-muted)]">Sem ficheiros anexados.</p>
        </section>

        <section v-if="related.length || can.create" class="pl-panel" aria-labelledby="nc-related">
          <div class="pl-panel-head">
            <h2 id="nc-related" class="font-semibold">Repetições</h2>
            <Link v-if="can.create && !nonConformity.deleted_at" :href="route('vap_non_conformities.create', { repeats: nonConformity.id })" class="ds-link inline-flex items-center gap-1.5 text-sm"><CopyPlus class="size-4" aria-hidden="true" /> Voltou a acontecer</Link>
          </div>
          <ul v-if="related.length" class="divide-y divide-[var(--pl-line)]">
            <li v-for="item in related" :key="item.id" class="grid gap-1 px-4 py-3 text-sm">
              <Link :href="route('vap_non_conformities.show', item.id)" class="font-medium hover:text-[var(--pl-accent-text)]">{{ item.title }}</Link>
              <span class="text-xs text-[var(--pl-muted)]">{{ item.nc_number }} · {{ stages[stageOf(item)].label }} · {{ timeFromNow(item.reported_at) }}</span>
              <span class="text-xs text-[var(--pl-muted)]">Mesmo: {{ item.shared.map(key => recurrenceLabels[key].toLowerCase()).join(', ') }}</span>
            </li>
          </ul>
          <p v-else class="p-4 text-sm text-[var(--pl-muted)]">Nos últimos 12 meses, nenhum outro registo partilha o equipamento, lote, método ou área deste.</p>
        </section>
      </aside>
    </div>

    <NextStepBar v-if="next && (next.triage || next.work || next.edit || next.action)">
      {{ next.text }}
      <template #actions>
        <button v-if="next.triage" type="button" class="ds-button ds-button-primary" @click="triaging = true">Atribuir</button>
        <button v-else-if="next.work" type="button" class="ds-button ds-button-primary" @click="startWork(next.work, next.item)">{{ next.label }}</button>
        <template v-else>
          <button v-if="next.action" type="button" class="ds-button" :class="next.edit ? 'ds-button-secondary' : 'ds-button-primary'" @click="lifecycle.choose(next.action)">{{ plan.tracked && next.action === 'verify' ? 'Avaliar eficácia' : lifecycle?.labels[next.action] }}</button>
          <Link v-if="next.edit" :href="route('vap_non_conformities.edit', nonConformity.id)" class="ds-button ds-button-primary">Completar dossier</Link>
        </template>
      </template>
    </NextStepBar>

    <NonConformityWork v-if="task" :record="nonConformity" :workers="workers" :operation="task.operation"
      :chart-response="qualitySource?.kind === 'control_point' ? qualitySource.snapshot?.response : null" :action="task.item" @close="task = null" />
    <NonConformityTriage v-if="triaging" :record="nonConformity" :team="team" @closed="triaging = false" />
    <ConfirmDialog
      v-if="showDeleteModal"
      title="Arquivar não conformidade?"
      :description="`${nonConformity.nc_number} · ${nonConformity.title}. O histórico e os anexos ficam preservados no arquivo.`"
      confirm="Arquivar"
      cancel="Cancelar"
      variant="warning"
      :keep-open-on-confirm="true"
      :disabled="archive.processing.value"
      @confirmed="deleteNc"
      @canceled="closeDeleteModal"
    >
      <p v-if="archive.failed.value" role="alert" class="ds-field-error">{{ archive.message.value }}</p>
    </ConfirmDialog>
  </div>
</template>
