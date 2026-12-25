<script setup>
import LinkedEquipment from '@/Components/LinkedEquipment.vue'
import LinkedDocuments from '@/Components/LinkedDocuments.vue'
import LinkedTraining from '@/Components/LinkedTraining.vue'
import LinkedImprovements from '@/Components/LinkedImprovements.vue'
import LinkedRisks from '@/Components/LinkedRisks.vue'
import ReviewDecisions from '@/Components/ReviewDecisions.vue'
import { computed } from 'vue'
import { Link } from '@inertiajs/vue3'
import { ArrowUpRight, ChevronDown, Link2, NotebookPen, UserRoundCheck } from '@lucide/vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import { answers, findingTone } from '@/Support/audits.mjs'
import { stages, stageOf } from '@/Support/nonConformity.mjs'
import { formatDate } from '@/Utils/presentation.mjs'

const props = defineProps({
  qualityDocuments: { type: Object, default: null },
  equipment: { type: Object, default: null },
  competence: { type: Object, default: null },
  linkedImprovements: { type: Array, default: () => [] },
  linkedRisks: { type: Array, default: () => [] },
  decisions: { type: Array, default: () => [] },
  check: { type: Object, required: true },
  audit: { type: Object, required: true },
  expanded: Boolean, representsArea: Boolean, canManage: Boolean, canLink: Boolean, canOpenRisk: Boolean, canOpenNonConformity: Boolean,
})
defineEmits(['toggle', 'work'])
const review = computed(() => props.check.follow_up)
const lastEntry = computed(() => review.value.history[0])
const summary = computed(() => {
  const follow = review.value
  const parts = follow.done ? [follow.completed_by, formatDate(follow.completed_at)]
    : [follow.next_label, follow.next_owner || follow.owner || 'Por atribuir', follow.next_due && formatDate(follow.next_due)]
  return [record.value?.nc_number, ...parts].filter(Boolean).join(' · ')
})
const record = computed(() => props.check.non_conformity)
const active = computed(() => props.audit.status !== 'cancelled')
const managing = computed(() => props.canManage && active.value)
const stagesOfAction = {
  draft: ['Por planear', 'neutral'], planned: ['Planeada', 'wait'], implemented: ['Executada', 'run'],
  ineffective: ['Sem eficácia', 'bad'], effective: ['Eficaz', 'ok'],
}
</script>

<template>
  <article :id="'finding-' + check.id" class="pl-panel scroll-mt-24 text-sm">
    <h3>
      <button type="button" class="flex w-full items-center gap-3 p-4 text-left hover:bg-[var(--pl-layer)]"
        :aria-expanded="expanded" :aria-controls="expanded ? 'finding-content-' + check.id : undefined" @click="$emit('toggle')">
        <span class="grid min-w-0 flex-1 gap-2">
          <span class="flex flex-wrap items-center gap-2">
            <span class="pl-num text-xs">{{ check.reference }}</span>
            <StatusChip :tone="answers[check.verdict].tone">{{ answers[check.verdict].label }}</StatusChip>
            <span v-if="check.clause" class="text-xs text-[var(--pl-muted)]">Cl. {{ check.clause }}</span>
            <StatusChip :tone="findingTone(review)">{{ review.label }}</StatusChip>
            <StatusChip v-if="review.late" tone="bad">Em atraso</StatusChip>
          </span>
          <strong class="wrap-anywhere">{{ check.question }}</strong>
          <span v-if="!expanded" class="text-xs text-[var(--pl-muted)]">{{ summary }}</span>
        </span>
        <ChevronDown class="size-4 shrink-0" :class="{ 'rotate-180': expanded }" aria-hidden="true" />
      </button>
    </h3>
    <div v-if="expanded" :id="'finding-content-' + check.id" class="grid min-w-0 gap-5 border-t border-[var(--pl-line)] p-4">
      <div class="grid gap-1">
        <p class="pl-k">Evidência da auditoria</p>
        <p class="whitespace-pre-line wrap-anywhere">{{ check.evidence }}</p>
        <a v-for="file in check.files" :key="file.id" :href="file.url" class="ds-link justify-self-start wrap-anywhere">{{ file.name }}</a>
        <p v-if="check.answered_at" class="text-xs text-[var(--pl-muted)]">{{ check.answered_by }} · {{ formatDate(check.answered_at, true) }}</p>
      </div>
      <p v-if="review.review_outdated" class="pl-banner pl-banner-bad">O dossier mudou após a conclusão do seguimento. Reveja as novas evidências.</p>
      <div v-if="record" class="grid gap-3 border-l-2 border-[var(--pl-accent)] pl-4">
        <p v-if="record.suggested" class="text-[var(--pl-muted)]">Este dossier antigo cita a constatação. Confirme se corresponde ao mesmo desvio.</p>
        <div class="flex flex-wrap items-center justify-between gap-2">
          <Link :href="route('vap_non_conformities.show', record.id)" class="ds-link inline-flex items-center gap-1 wrap-anywhere">
            {{ record.nc_number }} · {{ record.title }} <ArrowUpRight aria-hidden="true" class="size-4 shrink-0" />
          </Link>
          <StatusChip :tone="stages[stageOf(record)]?.tone">{{ stages[stageOf(record)]?.label }}</StatusChip>
        </div>
        <p class="text-xs text-[var(--pl-muted)]">{{ record.owner || 'Por atribuir' }} · {{ record.closed_at ? 'Encerrada em ' + formatDate(record.closed_at) : record.due_on ? 'Prazo do dossier ' + formatDate(record.due_on) : 'Sem prazo no dossier' }}</p>
        <p v-if="record.total" class="font-medium">Eficácia confirmada · {{ record.effective }}/{{ record.total }}</p>
        <div v-for="action in record.actions" :key="action.id" class="grid gap-2 border-t border-[var(--pl-line)] pt-3">
          <div class="flex flex-wrap items-center justify-between gap-2">
            <Link :href="route('vap_non_conformities.show', { nonConformity: record.id, action: action.id })" class="ds-link min-w-0 wrap-anywhere">{{ action.corrective_action || 'Completar plano de acção' }}</Link>
            <StatusChip :tone="stagesOfAction[action.stage]?.[1]">{{ stagesOfAction[action.stage]?.[0] }}</StatusChip>
          </div>
          <p class="text-xs text-[var(--pl-muted)]">{{ action.owner || 'Por atribuir' }}<template v-if="action.due_on"> · Execução até {{ formatDate(action.due_on) }}</template><template v-if="action.verification_due_on"> · Verificação até {{ formatDate(action.verification_due_on) }}</template></p>
          <p v-if="action.effectiveness_criterion" class="wrap-anywhere"><strong>Critério</strong> · {{ action.effectiveness_criterion }}</p>
          <details v-if="action.implementation_evidence || action.evidence" :open="action.stage === 'ineffective' || undefined">
            <summary class="cursor-pointer font-medium">Evidências da acção</summary>
            <p v-if="action.implementation_evidence" class="mt-2 whitespace-pre-line wrap-anywhere">{{ action.implementation_evidence }}</p>
            <p v-if="action.evidence" class="mt-2 whitespace-pre-line wrap-anywhere">{{ action.evidence }}</p>
            <p v-if="action.checked_at" class="mt-1 text-xs text-[var(--pl-muted)]">Verificação · {{ action.checked_by }} · {{ formatDate(action.checked_at, true) }}</p>
          </details>
        </div>
        <p v-if="!record.total && record.verification_evidence" class="whitespace-pre-line wrap-anywhere">{{ record.verification_evidence }}</p>
        <button v-if="canLink && !review.done && review.linked && audit.status !== 'closed'" type="button" class="ds-link justify-self-start text-xs" @click="$emit('work', 'unlink')">Corrigir ligação</button>
      </div>
      <p v-else-if="review.linked" class="text-[var(--pl-muted)]">A consulta do dossier exige acesso às não conformidades.</p>
      <div v-if="active && !review.linked && !review.done" class="flex flex-wrap items-center gap-2">
        <Link v-if="canOpenNonConformity" :href="route('vap_non_conformities.create', { audit_check: check.id })" class="ds-button" :class="check.verdict === 'nonconform' && !record ? 'ds-button-primary' : 'ds-button-secondary'">Abrir não conformidade</Link>
        <button v-if="canLink" type="button" class="ds-button ds-button-secondary" @click="$emit('work', 'link')"><Link2 aria-hidden="true" /> {{ record?.suggested ? 'Confirmar ligação' : 'Ligar dossier existente' }}</button>
      </div>
      <div class="grid gap-2 border-t border-[var(--pl-line)] pt-4">
        <h4 class="pl-k">Seguimento da constatação</h4>
        <div v-if="review.done || lastEntry?.operation === 'note'" class="grid gap-1 border-l-2 border-[var(--pl-accent)] pl-3" role="status">
          <strong>{{ review.done ? 'Conclusão' : 'Último registo' }} · {{ lastEntry?.by }} · {{ formatDate(lastEntry?.at, true) }}</strong>
          <p class="whitespace-pre-line wrap-anywhere">{{ lastEntry?.note }}</p>
          <a v-for="file in lastEntry?.files" :key="file.id" :href="file.url" class="ds-link justify-self-start wrap-anywhere">{{ file.name }}</a>
        </div>
        <p v-else-if="!review.owner" class="text-[var(--pl-muted)]">Sem responsável pelo seguimento.</p>
        <p v-if="review.owner"><strong>{{ review.owner }}</strong> · Revisão até {{ formatDate(review.due_on) }}</p>
        <p v-if="review.plan" class="whitespace-pre-line wrap-anywhere">{{ review.plan }}</p>
        <div v-if="active && (managing || (check.can_note && !review.done))" class="flex flex-wrap items-center gap-2">
          <template v-if="!review.done">
            <button v-if="managing" type="button" class="ds-button ds-button-secondary" @click="$emit('work', 'plan')"><UserRoundCheck aria-hidden="true" /> {{ review.owner ? 'Reagendar' : 'Planear seguimento' }}</button>
            <button type="button" class="ds-button ds-button-secondary" @click="$emit('work', 'note')"><NotebookPen aria-hidden="true" /> Registar evolução</button>
            <button v-if="managing && !representsArea && review.ready && !qualityDocuments?.blocked && !equipment?.blocked && !competence?.blocked" type="button" class="ds-button ds-button-primary" @click="$emit('work', 'complete')">Concluir seguimento</button>
          </template>
          <button v-else-if="managing" type="button" class="ds-button ds-button-secondary" @click="$emit('work', 'reopen')">Reabrir seguimento</button>
        </div>
        <p v-if="review.linked && !review.ready && !review.done" class="text-xs text-[var(--pl-muted)]">A conclusão exige um dossier encerrado com eficácia verificada e acesso às não conformidades.</p>
      </div>
      <LinkedDocuments :panel="qualityDocuments" />
      <LinkedEquipment :panel="equipment" />
      <LinkedTraining :panel="competence" />
      <LinkedImprovements v-if="active" :items="linkedImprovements" source-type="audit_check" :source-id="check.id" />
      <LinkedRisks :items="linkedRisks" source-type="audit_check" :source-id="active && canOpenRisk ? check.id : null" />
      <ReviewDecisions :decisions="decisions" source-type="audit_check" :source-id="active ? check.id : null" />
      <details v-if="review.history.length">
        <summary class="cursor-pointer font-semibold">Histórico de seguimento · {{ review.history.length }}</summary>
        <ol class="mt-3 grid gap-3">
          <li v-for="(event, index) in review.history" :key="index" class="grid gap-1 border-l-2 border-[var(--pl-line)] pl-3">
            <p><strong>{{ event.label }}</strong> <span v-if="event.case" class="pl-num text-xs">· {{ event.case.number }} · v{{ event.case.revision }}</span></p>
            <p v-if="event.operation === 'plan'">{{ event.owner }} · {{ formatDate(event.due_on) }}</p>
            <p class="whitespace-pre-line wrap-anywhere">{{ event.note }}</p>
            <a v-for="file in event.files" :key="file.id" :href="file.url" class="ds-link justify-self-start wrap-anywhere">{{ file.name }}</a>
            <p class="text-xs text-[var(--pl-muted)]">{{ event.by }} · {{ formatDate(event.at, true) }}</p>
          </li>
        </ol>
      </details>
    </div>
  </article>
</template>
