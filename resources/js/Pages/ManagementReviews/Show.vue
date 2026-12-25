<script setup>
import LinkedRisks from '@/Components/LinkedRisks.vue'
import { computed, nextTick, onMounted, ref } from 'vue'
import { Head, Link, router, useForm } from '@inertiajs/vue3'
import { CalendarClock, CalendarPlus, FileDown, Plus } from '@lucide/vue'
import Journey from '@/Components/plano/Journey.vue'
import NextStepBar from '@/Components/plano/NextStepBar.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import { usePermission } from '@/Composables/usePermissions'
import Layout from '@/Shared/Layouts/Layout.vue'
import { changedDecisionSources, decisionLines, inputsWithoutDecision, listed, missingForApproval, remainingInputs, reviewErrors, reviewStages, reviewTopics } from '@/Support/managementReviews.mjs'
import { counted, formatDate } from '@/Utils/presentation.mjs'
import DecisionCard from './DecisionCard.vue'
import DecisionForm from './DecisionForm.vue'
import ReviewAction from './ReviewAction.vue'
import ReviewInputs from './ReviewInputs.vue'
import ReviewMinutes from './ReviewMinutes.vue'
import ScheduleReview from './ScheduleReview.vue'

defineOptions({ layout: Layout })

const props = defineProps({
  linkedRisks: { type: Array, default: () => [] },
  review: { type: Object, required: true }, revision: { type: String, required: true },
  inputs: { type: Array, required: true }, period: { type: Object, required: true },
  previous: { type: Object, default: null }, team: { type: Array, default: () => [] },
  correctiveActions: { type: Object, default: null }, previousDecisions: { type: Object, default: null },
  commitments: { type: Array, required: true }, categories: { type: Object, required: true },
  briefing: { type: Object, required: true }, assessments: { type: Object, required: true },
  proposedSource: { type: Object, default: null },
  selectedDecision: { type: Number, default: null }, tab: { type: String, default: null },
  history: { type: Array, required: true }, today: { type: String, required: true },
  canEdit: Boolean, canApprove: Boolean, canReturn: Boolean, canWork: Boolean,
})
const { hasPermission } = usePermission()
const completed = computed(() => props.review.stage === 'completed')
const waiting = computed(() => props.review.stage === 'approval')
const changedSources = computed(() => waiting.value ? changedDecisionSources(props.briefing.commitments, props.commitments) : [])
const writable = computed(() => props.canEdit && !completed.value && !waiting.value)
const topics = computed(() => reviewTopics(props.inputs, props.correctiveActions, props.previousDecisions))
const unassessed = computed(() => remainingInputs(topics.value))
const unlinked = computed(() => inputsWithoutDecision(topics.value, props.commitments))
const pending = computed(() => props.commitments.filter(item => item.pending))
const proposed = computed(() => props.commitments.filter(item => item.state === 'proposed').length)
const missing = computed(() => missingForApproval(props.review, props.commitments, topics.value, props.today))
const approverMissing = computed(() => writable.value && props.review.approved_by_id && !props.team.some(person => person.id === props.review.approved_by_id && person.approve))
const invalidProposal = computed(() => props.commitments.find(item => item.state === 'proposed' && (item.needs_owner || item.missing_source || item.restricted || item.due_on < props.review.review_date)))
const participants = computed(() => props.briefing.participants || props.team.filter(person => props.review.participant_ids?.includes(person.id)).map(person => person.name))
const lastDecisions = computed(() => decisionLines(props.previous?.decisions))
const decisionId = ref(props.selectedDecision)
const tab = ref(props.selectedDecision ? 'decisions' : props.tab || (completed.value || waiting.value ? 'minutes' : 'inputs'))
const refreshing = ref(false)
const agenda = ref(false)
const action = ref(null)
const work = ref(null)
const begin = useForm({})
const decisionList = computed(() => [...props.commitments].sort((a, b) => Number(b.late) - Number(a.late) || Number(b.pending) - Number(a.pending) || a.id - b.id))
const progress = computed(() => {
  const phase = ['planned', 'in_progress', 'approval', 'completed'].indexOf(props.review.stage)
  return [
    { label: 'Reunião', title: formatDate(props.review.review_date), note: props.review.conducted_by || 'Sem responsável' },
    { label: 'Análise', title: counted(topics.value.filter(item => item.assessment && !item.changed).length, 'entrada analisada', 'entradas analisadas'), note: counted(topics.value.length, 'entrada', 'entradas') },
    { label: 'Aprovação', title: props.review.approved_by || 'Por indicar', note: props.review.approved_at ? formatDate(props.review.approved_at, true) : waiting.value ? 'Acta submetida' : 'Por submeter' },
    { label: 'Seguimento', title: counted(completed.value ? pending.value.length : props.commitments.length, 'decisão', 'decisões'), note: completed.value ? 'Em aberto' : 'Na revisão' },
  ].map((step, index) => ({ ...step, state: index < phase || (completed.value && !pending.value.length) ? 'done' : index === phase ? 'current' : 'todo' }))
})
const returned = computed(() => props.history.find(entry => ['return', 'reopen', 'approve', 'submit'].includes(entry.event)))
const nextText = computed(() => {
  if (waiting.value) return props.canApprove ? 'Reveja os dados e as decisões antes de aprovar a acta.' : 'A acta aguarda aprovação de ' + props.review.approved_by + '.'
  if (props.review.stage === 'planned') return 'Confirme o período e prepare os assuntos a discutir na reunião.'
  if (completed.value) return counted(pending.value.length, 'decisão por acompanhar', 'decisões por acompanhar')
  if (approverMissing.value) return 'Escolha uma pessoa com autorização para aprovar todas as entradas da acta.'
  if (invalidProposal.value) return 'Reveja a proposta ' + invalidProposal.value.reference + ' antes de submeter a acta.'
  if (missing.value.length) return 'Para concluir, falta ' + listed(missing.value) + '.'
  return props.canApprove ? 'Confirme a acta para iniciar o seguimento.' : 'Envie a acta para aprovação de ' + props.review.approved_by + '.'
})
function start() {
  begin.transform(() => ({ status: 'in_progress', revision: props.revision, context_lab_id: props.review.lab_id }))
    .put(route('management-reviews.update', props.review.id), { preserveScroll: true, ...reviewErrors(begin) })
}
function refresh() {
  refreshing.value = true
  router.reload({ onFinish: () => { refreshing.value = false } })
}
function openDecision(id) {
  work.value = null
  tab.value = 'decisions'
  decisionId.value = id
  if (id) nextTick(() => document.getElementById('decision-' + id)?.scrollIntoView({ block: 'nearest' }))
}
onMounted(() => {
  if (props.selectedDecision) openDecision(props.selectedDecision)
  else if (props.proposedSource && writable.value) {
    propose(topics.value.find(topic => topic.key === props.proposedSource.input_key), props.proposedSource)
    router.replace({ url: route('management-reviews.show', props.review.id), preserveState: true, preserveScroll: true })
  }
})
function propose(topic = null, entry = null, seed = '') {
  work.value = { operation: 'propose', topic, entry, seed }
}
function afterMinutes(operation, advance) {
  const next = advance && remainingInputs(topics.value, action.value?.topic?.key)[0]
  action.value = next ? { operation: 'assess', topic: next, savedTopic: action.value.topic.label } : null
  if (operation === 'assess') tab.value = 'inputs'
  else tab.value = completed.value && pending.value.length ? 'decisions' : 'minutes'
}
</script>

<template>
  <div class="pl-page space-y-6" data-template="dossier">
    <Head :title="review.reference" />
    <PageHeader :trail="[{ title: 'Revisões pela gestão', url: route('management-reviews.index') }, { title: review.reference }]" :title="review.scope || 'Revisão pela gestão'">
      <template #badges><StatusChip :tone="reviewStages[review.stage]?.tone">{{ reviewStages[review.stage]?.label }}</StatusChip></template>
      <template #actions>
        <a :href="route('management-reviews.pdf', review.id)" class="ds-button ds-button-secondary"><FileDown aria-hidden="true" /> {{ completed ? 'Acta PDF' : 'Preparação PDF' }}</a>
        <button v-if="writable" type="button" class="ds-button ds-button-secondary" @click="agenda = true"><CalendarClock aria-hidden="true" /> Alterar agenda</button>
        <button v-if="completed && canWork && hasPermission('add_occurrences')" type="button" class="ds-button ds-button-secondary" @click="agenda = true"><CalendarPlus aria-hidden="true" /> Agendar próxima</button>
      </template>
    </PageHeader>
    <div class="hidden sm:block"><Journey :steps="progress" label="Percurso da revisão" /></div>
    <div class="flex flex-wrap gap-2 text-sm sm:hidden">
      <time :datetime="review.review_date" class="pl-num">{{ formatDate(review.review_date) }}</time>
      <span class="text-[var(--pl-muted)]">· {{ review.conducted_by || 'Sem responsável' }}</span>
    </div>
    <p v-if="writable && returned?.reason" class="pl-banner pl-banner-warn text-sm wrap-anywhere">{{ returned.event === 'return' ? 'Acta devolvida' : 'Revisão reaberta' }} · {{ returned.by }} · {{ returned.reason }}</p>
    <p v-if="briefing.restricted" class="pl-banner text-sm">Algumas entradas desta acta estão reservadas a utilizadores com acesso aos respectivos registos.</p>
    <div v-if="changedSources.length" class="pl-banner pl-banner-warn flex flex-wrap items-center justify-between gap-2 text-sm">
      <p>Há registos de origem alterados após a submissão. A acta conserva os dados apresentados.</p>
      <button type="button" class="ds-link" @click="openDecision(changedSources[0].id)">Rever {{ changedSources[0].reference }}</button>
    </div>
    <p v-if="completed && !briefing.frozen" class="pl-banner text-sm">A aprovação foi registada sem uma cópia das entradas. Os indicadores abaixo mostram a situação actual.</p>
    <p v-if="begin.hasErrors" role="alert" class="pl-banner pl-banner-bad text-sm">{{ Object.values(begin.errors).join(' ') }}</p>
    <NextStepBar v-if="canEdit && (!completed || (pending.length && tab !== 'decisions'))">
      {{ nextText }}
      <template #actions>
        <button v-if="review.stage === 'planned'" type="button" class="ds-button ds-button-primary" :disabled="begin.processing" @click="start">Começar revisão</button>
        <template v-else-if="waiting">
          <button v-if="canReturn" type="button" class="ds-button ds-button-secondary" @click="action = { operation: 'return' }">{{ canApprove ? 'Devolver' : 'Retirar da aprovação' }}</button>
          <button v-if="canApprove && !briefing.restricted" type="button" class="ds-button ds-button-primary" @click="action = { operation: 'approve' }">Aprovar acta</button>
        </template>
        <button v-else-if="completed" type="button" class="ds-button ds-button-primary" @click="openDecision(decisionList[0]?.id)">Acompanhar decisões</button>
        <button v-else-if="!review.conducted_by_id" type="button" class="ds-button ds-button-primary" @click="agenda = true">Definir responsável</button>
        <button v-else-if="topics.some(topic => topic.changed)" type="button" class="ds-button ds-button-primary" @click="action = { operation: 'assess', topic: topics.find(topic => topic.changed) }">Rever entradas</button>
        <button v-else-if="invalidProposal && !approverMissing" type="button" class="ds-button ds-button-primary" @click="openDecision(invalidProposal.id)">Rever proposta</button>
        <button v-else-if="approverMissing || !review.summary || !review.approved_by_id || (!review.decisions && !commitments.some(item => item.state !== 'withdrawn'))" type="button" class="ds-button ds-button-primary" @click="action = { operation: 'draft' }">{{ review.summary ? 'Completar acta' : 'Redigir acta' }}</button>
        <button v-else-if="missing.length" type="button" class="ds-button ds-button-primary" @click="agenda = true">Rever agenda</button>
        <button v-else type="button" class="ds-button ds-button-primary" @click="action = { operation: 'submit' }">{{ canApprove ? 'Aprovar acta' : 'Submeter para aprovação' }}</button>
      </template>
    </NextStepBar>

    <div class="pl-dossier-grid">
      <div class="grid min-w-0 content-start gap-5">
        <div class="pl-tabs flex-wrap" role="group" aria-label="Secções da revisão">
          <button type="button" class="pl-tab" :aria-pressed="tab === 'inputs'" @click="tab = 'inputs'">Entradas <span v-if="topics.some(item => item.changed)" class="pl-num text-[var(--pl-bad)]"> · {{ topics.filter(item => item.changed).length }}</span></button>
          <button type="button" class="pl-tab" :aria-pressed="tab === 'minutes'" @click="tab = 'minutes'">Acta</button>
          <button type="button" class="pl-tab" :aria-pressed="tab === 'decisions'" @click="tab = 'decisions'">Decisões · {{ commitments.length }}</button>
        </div>
        <ReviewInputs v-if="tab === 'inputs'" :topics="topics" :period="period" :briefing="briefing" :commitments="commitments" :writable="writable" :refreshing="refreshing"
          @assess="action = { operation: 'assess', topic: $event }" @refresh="refresh" @decide="propose" @open="openDecision" />
        <ReviewMinutes v-else-if="tab === 'minutes'" :review="review" :briefing="briefing" :commitments="commitments" :writable="writable" :categories="categories"
          @edit="action = { operation: 'draft' }" @decide="propose()" @open="openDecision" />
        <section v-else class="grid min-w-0 content-start gap-4" aria-label="Decisões e seguimento">
          <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 class="font-semibold">{{ completed ? counted(pending.length, 'decisão em aberto', 'decisões em aberto') : counted(proposed, 'proposta', 'propostas') }}</h2>
            <button v-if="writable" type="button" class="ds-button ds-button-primary" @click="propose()"><Plus aria-hidden="true" /> Propor decisão</button>
          </div>
          <p v-if="!commitments.length" class="pl-panel p-5 text-sm text-[var(--pl-muted)]">{{ writable ? 'Proponha uma decisão aqui ou a partir de uma entrada. Defina quem executa, os prazos e como verificar a eficácia.' : 'Não há decisões com seguimento nesta revisão.' }}</p>
          <DecisionCard v-for="item in decisionList" :key="item.id" :item="item" :linked-risks="linkedRisks.filter(row => row.source_type === 'review_decision' && row.source_id === item.id)" :meeting-date="review.review_date" :categories="categories" :topic="topics.find(topic => topic.key === item.input_key)" :expanded="decisionId === item.id"
            :can-edit="canEdit" :can-work="canWork" :writable="writable" @toggle="decisionId = decisionId === item.id ? null : item.id" @work="work = { operation: $event, item }" />
          <Link class="ds-link justify-self-start text-sm" :href="route('management-reviews.index', { queue: 'all' })">Decisões em aberto de todas as revisões</Link>
        </section>
      </div>
      <aside class="grid min-w-0 content-start gap-5">
        <section class="pl-panel min-w-0" aria-label="Agenda da revisão">
          <h2 class="pl-panel-head font-semibold">Reunião</h2>
          <div class="grid min-w-0 gap-4 p-4 text-sm">
            <div v-if="review.agenda"><h3 class="pl-k mb-1">Ordem de trabalhos</h3><p class="whitespace-pre-line wrap-anywhere">{{ review.agenda }}</p></div>
            <p v-else class="text-[var(--pl-muted)]">Sem ordem de trabalhos registada.</p>
            <p><strong>Condução</strong> · {{ review.conducted_by || 'Por indicar' }}</p>
            <p v-if="participants.length" class="wrap-anywhere"><strong>Participantes</strong> · {{ participants.join(', ') }}</p>
            <p v-if="review.approved_by"><strong>Aprovação</strong> · {{ review.approved_by }}<template v-if="review.approved_at"> · {{ formatDate(review.approved_at, true) }}</template></p>
            <button v-if="canEdit && completed" type="button" class="ds-link justify-self-start" @click="action = { operation: 'reopen' }">Reabrir revisão</button>
          </div>
        </section>
        <LinkedRisks :items="linkedRisks.filter(row => row.source_type === 'management_review')" source-type="management_review" :source-id="review.id" />
        <section class="pl-panel min-w-0" aria-label="Revisão anterior">
          <h2 class="pl-panel-head font-semibold">Revisão anterior</h2>
          <div v-if="previous" class="grid min-w-0 gap-3 p-4 text-sm">
            <Link :href="route('management-reviews.show', previous.id)" class="ds-link wrap-anywhere">{{ previous.reference }} · {{ formatDate(previous.review_date) }}</Link>
            <ol v-if="lastDecisions.length" class="list-decimal space-y-3 pl-4">
              <li v-for="(line, index) in lastDecisions" :key="index" class="wrap-anywhere">
                <p>{{ line }}</p>
                <button v-if="writable" type="button" class="ds-link text-xs" @click="propose(previousDecisions, null, line)">Propor seguimento</button>
              </li>
            </ol>
            <Link v-if="previousDecisions?.value" class="ds-link" :href="route('management-reviews.index', { queue: 'all' })">{{ counted(previousDecisions.value, 'decisão em aberto', 'decisões em aberto') }} de outros ciclos{{ briefing.frozen ? ' à data da revisão' : '' }}</Link>
          </div>
          <p v-else class="p-4 text-sm text-[var(--pl-muted)]">Não há revisões concluídas antes desta data.</p>
        </section>
        <details v-if="history.length" class="pl-panel min-w-0 p-4 text-sm">
          <summary class="cursor-pointer font-semibold">Histórico · {{ history.length }}</summary>
          <ol class="mt-4 grid min-w-0 gap-4">
            <li v-for="(event, index) in history" :key="index" class="grid min-w-0 gap-1 border-l-2 border-[var(--pl-line)] pl-3 wrap-anywhere">
              <p class="font-medium">{{ event.description }}</p>
              <p v-if="event.reason">{{ event.reason }}</p>
              <p class="text-xs text-[var(--pl-muted)]">{{ event.by }} · {{ formatDate(event.at, true) }}</p>
              <details v-if="event.prior">
                <summary class="cursor-pointer text-xs font-medium">Acta anterior · {{ formatDate(event.prior.approved_at) }}</summary>
                <a v-if="event.prior.issue" class="ds-link mt-2 inline-flex items-center gap-1" :href="route('management-reviews.pdf', [review.id, { issue: event.prior.issue }])"><FileDown aria-hidden="true" class="size-4" /> Acta aprovada · Rev. {{ event.prior.issue - 1 }} (PDF)</a>
                <p v-for="field in ['summary','decisions','improvements','risks_and_opportunities']" :key="field" class="mt-2 whitespace-pre-line">{{ event.prior[field] }}</p>
              </details>
            </li>
          </ol>
        </details>
      </aside>
    </div>

    <ScheduleReview v-if="agenda" :review="completed ? null : review" :next-from="completed ? review : null" :lab-id="review.lab_id" :revision="revision" :team="team" @closed="agenda = false" />
    <ReviewAction v-if="action" :key="action.topic?.key ?? action.operation" v-bind="action" :review="review" :revision="revision" :briefing="briefing" :team="team" :assessments="assessments" :can-approve="canApprove"
      :changed-sources="changedSources" :proposals="proposed" :unassessed="unassessed.length" :next-topic="remainingInputs(topics, action.topic?.key)[0]" :unlinked="unlinked" @saved="afterMinutes" @closed="action = null" />
    <DecisionForm v-if="work" v-bind="work" :review="review" :revision="revision" :today="today" :team="team" :categories="categories" :topics="topics" @saved="openDecision" @closed="work = null" />
  </div>
</template>
