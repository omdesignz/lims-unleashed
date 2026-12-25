<script setup>
import LinkedImprovements from '@/Components/LinkedImprovements.vue'
import { computed, ref } from 'vue'
import { Head, useForm } from '@inertiajs/vue3'
import { Archive, FileDown, Paperclip, Pencil } from '@lucide/vue'
import Layout from '@/Shared/Layouts/Layout.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import NextStepBar from '@/Components/plano/NextStepBar.vue'
import Journey from '@/Components/plano/Journey.vue'
import ReviewDecisions from '@/Components/ReviewDecisions.vue'
import ConfirmDialog from '@/Components/confirm-dialog.vue'
import RiskForm from './partials/RiskForm.vue'
import RiskMap from './partials/RiskMap.vue'
import RiskTreatment from './partials/RiskTreatment.vue'
import RiskConnections from './partials/RiskConnections.vue'
import RiskWorkForm from './partials/RiskWorkForm.vue'
import { canTakeRiskStep, levelFor, levelOf, riskJourney, riskStep } from '@/Support/risks.mjs'
import { reviewErrors } from '@/Support/managementReviews.mjs'
import { formatDate } from '@/Utils/presentation.mjs'

defineOptions({ layout: Layout })

const props = defineProps({
  linkedImprovements: { type: Array, default: () => [] },
  risk: { type: Object, required: true }, ratings: { type: Array, required: true },
  history: { type: Array, default: () => [] }, areas: { type: Object, required: true },
  kinds: { type: Object, required: true }, treatments: { type: Object, required: true },
  outcomes: { type: Object, required: true }, people: { type: Array, default: () => [] },
  sourceTypes: { type: Object, default: () => ({}) }, today: { type: String, required: true },
  reviewDecisions: { type: Array, default: () => [] }, canManage: Boolean, canOpenCase: Boolean, canWork: Boolean,
})
const editable = computed(() => props.canManage && !props.risk.closed_at)
const canArchive = computed(() => props.canManage && !props.risk.connections.length && !props.linkedImprovements.length && !props.reviewDecisions.length &&
  (props.risk.closed_at || !(props.risk.measure_count || props.risk.plan_done_at || props.risk.outcome || props.risk.criterion)))
const step = computed(() => riskStep(props.risk))
const allowed = computed(() => canTakeRiskStep(props.risk, step.value?.action, props.canManage, props.canWork))
const labels = computed(() => ({
  edit: 'Completar plano', rate: props.risk.score ? 'Avaliar de novo' : 'Avaliar', measures: 'Ver medidas',
  sources: 'Consultar origens', implement: 'Registar execução', verify: 'Verificar eficácia',
  decide: 'Registar decisão', reopen: 'Reabrir registo',
}))
const journey = computed(() => riskJourney(props.risk, props.ratings[0] && (props.ratings[0].likelihood * props.ratings[0].impact)))
const target = computed(() => props.risk.target ? [props.risk.target_likelihood, props.risk.target_impact] : null)
const editing = ref(false)
const work = ref(null)
const archiving = ref(false)
const showAll = ref(false)
const action = useForm({ context_lab_id: props.risk.lab_id, revision: props.risk.revision })
function archive() {
  action.transform(() => ({ context_lab_id: props.risk.lab_id, revision: props.risk.revision }))
    .delete(route('risks.destroy', props.risk.id), reviewErrors(action))
}
function start(operation, item = null) {
  work.value = { operation, item }
}
function next() {
  const operation = step.value.action
  if (operation === 'edit') editing.value = true
  else if (['sources', 'measures'].includes(operation)) document.getElementById('risk-' + operation)?.focus()
  else start(operation)
}
const opportunity = computed(() => props.risk.kind === 'opportunity')
const texts = computed(() => [
  [opportunity.value ? 'Condição favorável' : 'Causa ou condição', props.risk.cause],
  [opportunity.value ? 'Benefício esperado' : 'Consequência', props.risk.effect],
  ['Controlos existentes', props.risk.controls],
].filter(([, text]) => text))
const facts = computed(() => {
  const risk = props.risk
  return [
    ['Área', props.areas[risk.area]],
    ['Responsável', risk.owner || 'Por atribuir', 'no_owner'],
    ['Quem verifica', risk.reviewer || 'Gestor de riscos', 'no_reviewer'],
    ...(risk.verify_on && !risk.verified_at && !risk.closed_at ? [['Verificar até', formatDate(risk.verify_on), 'verify_late']] : []),
    ...(risk.verified_at ? [['Verificado a', formatDate(risk.verified_at)]] : []),
    ...(risk.closed_at ? [['Encerrado a', formatDate(risk.closed_at)]] : [['Próxima avaliação', risk.next_review_at ? formatDate(risk.next_review_at) : 'Por marcar', 'review_late']]),
    ...(risk.review_interval_months && !risk.closed_at ? [['Intervalo', risk.review_interval_months + (risk.review_interval_months === 1 ? ' mês' : ' meses')]] : []),
  ]
})
</script>

<template>
  <div class="pl-page space-y-6" data-template="dossier">
    <Head :title="risk.reference + ' · ' + risk.title" />
    <PageHeader :title="risk.title" :trail="[{ title: 'Riscos e oportunidades', url: route('risks.index') }, { title: risk.reference }]">
      <template #badges>
        <StatusChip :tone="levelFor(risk).tone">{{ kinds[risk.kind] }}<template v-if="risk.score"> · {{ levelFor(risk).label }}</template></StatusChip>
        <StatusChip :tone="risk.outdated || risk.stage === 'rework' ? 'bad' : risk.stage === 'closed' ? 'done' : risk.verified_at ? 'ok' : 'run'">{{ risk.label }}</StatusChip>
        <StatusChip v-if="risk.late" tone="bad">Em atraso</StatusChip>
      </template>
      <template #actions>
        <a :href="route('risks.report', risk.id)" class="ds-button ds-button-secondary"><FileDown aria-hidden="true" /> Ficha PDF</a>
        <button v-if="editable && step?.action !== 'edit'" type="button" class="ds-button ds-button-secondary" @click="editing = true"><Pencil aria-hidden="true" /> Editar</button>
        <button v-if="editable && risk.score && step?.action !== 'rate'" type="button" class="ds-button ds-button-secondary" @click="start('rate')">Avaliar de novo</button>
      </template>
      <Journey :steps="journey" label="Percurso do registo" />
    </PageHeader>
    <NextStepBar v-if="step" :label="risk.status === 'open' ? 'A seguir' : 'Situação'">
      {{ step.text }}
      <span v-if="['decide','verify'].includes(step.action) && !risk.can_verify && risk.reviewer" class="font-semibold"> A cargo de {{ risk.reviewer }}.</span>
      <template v-if="allowed" #actions>
        <button type="button" class="ds-button" :class="risk.status === 'open' ? 'ds-button-primary' : 'ds-button-secondary'" @click="next">{{ labels[step.action] }}</button>
      </template>
    </NextStepBar>

    <div class="pl-dossier-grid">
      <div class="grid min-w-0 content-start gap-6">
        <RiskTreatment :risk="risk" :treatments="treatments" :outcomes="outcomes" :can-manage="editable" :can-work="canWork && !risk.closed_at" @work="start" />
        <section v-if="ratings.length" class="pl-panel" aria-labelledby="map-title">
          <header class="pl-panel-head">
            <h2 id="map-title" class="pl-k">Avaliações · {{ ratings.length }}</h2>
            <span class="flex gap-4 text-xs text-[var(--pl-muted)]"><span class="ri-key"><i data-now /> Actual</span><span v-if="target" class="ri-key"><i data-target /> Meta</span></span>
          </header>
          <div class="ri-map">
            <RiskMap :kind="risk.kind" :path="ratings.map(item => [item.likelihood, item.impact])" :target="target" />
            <ol class="ri-ratings">
              <li v-for="(item, index) in [...ratings].reverse()" :key="item.id" :data-first="index === 0 || undefined">
                <strong class="pl-num">{{ item.likelihood * item.impact }}</strong>
                <div class="min-w-0 wrap-anywhere">
                  <div class="text-xs font-medium">{{ item.likelihood }} × {{ item.impact }} · {{ levelFor({ kind: risk.kind, level: item.level || levelOf(item.likelihood, item.impact) }).label }}</div>
                  <p class="whitespace-pre-line">{{ item.note }}</p>
                  <small>{{ item.by || 'Pessoa removida' }} · <time class="pl-num" :datetime="item.at">{{ formatDate(item.at, true) }}</time></small>
                </div>
              </li>
            </ol>
          </div>
        </section>
        <section v-if="texts.length" class="pl-panel" aria-labelledby="about-title">
          <header class="pl-panel-head"><h2 id="about-title" class="pl-k">Identificação</h2></header>
          <dl class="grid gap-4 p-5 text-sm wrap-anywhere"><div v-for="[label, text] in texts" :key="label"><dt class="font-semibold">{{ label }}</dt><dd class="whitespace-pre-line">{{ text }}</dd></div></dl>
        </section>
        <section v-if="risk.events.length || history.length" class="pl-panel" aria-labelledby="history-title">
          <header class="pl-panel-head"><h2 id="history-title" class="pl-k">Histórico e evidências</h2></header>
          <ol v-if="risk.events.length" class="pl-history">
            <li v-for="entry in (showAll ? risk.events : risk.events.slice(0, 5))" :key="entry.revision" class="text-sm wrap-anywhere">
              <h3>{{ entry.label }}<template v-if="entry.score"> · {{ entry.score }} / 25</template></h3>
              <p class="text-xs text-[var(--pl-muted)]">{{ entry.by }} · <time class="pl-num" :datetime="entry.at">{{ formatDate(entry.at, true) }}</time></p>
              <p v-if="entry.source" class="mt-1">{{ entry.source }}<span v-if="entry.await_resolution"> · Conclusão obrigatória</span><span v-else-if="entry.operation === 'condition'"> · Apenas referência</span></p>
              <p v-if="entry.description" class="mt-1 whitespace-pre-line">{{ entry.description }} · {{ entry.assignee }} · {{ formatDate(entry.due_on) }}</p>
              <p v-if="entry.note" class="mt-1 whitespace-pre-line">{{ entry.note }}</p>
              <details v-if="entry.plan || entry.criterion || entry.owner || entry.due_at" class="mt-1">
                <summary class="ds-link cursor-pointer text-xs">Plano nesta data</summary>
                <p class="whitespace-pre-line">{{ entry.plan }}</p>
                <p v-if="entry.owner" class="text-xs">Responsável · {{ entry.owner }}<template v-if="entry.reviewer"> · Verificação por {{ entry.reviewer }}</template></p>
                <p v-if="entry.criterion" class="whitespace-pre-line">{{ entry.criterion }}<span v-if="entry.target"> · Meta {{ entry.target }}</span></p>
                <p v-if="entry.due_at" class="text-xs">Execução até {{ formatDate(entry.due_at) }}<span v-if="entry.verify_on"> · Verificação até {{ formatDate(entry.verify_on) }}</span></p>
              </details>
              <a v-for="file in entry.files" :key="file.url" class="ds-link mt-1 flex w-fit items-center gap-1" :href="file.url"><Paperclip class="size-3.5 shrink-0" aria-hidden="true" /> {{ file.name }}</a>
            </li>
          </ol>
          <button v-if="risk.events.length > 5" type="button" class="ds-link mx-5 mb-4 text-sm" @click="showAll = !showAll">{{ showAll ? 'Mostrar menos' : 'Ver histórico completo (' + risk.events.length + ')' }}</button>
          <details v-if="history.length" :open="!risk.events.length" class="border-t border-[var(--pl-line)] p-4 text-sm">
            <summary class="cursor-pointer font-medium">Actividade do registo</summary>
            <ol class="pl-history"><li v-for="entry in history" :key="entry.id"><h3>{{ entry.description }}</h3><p class="text-xs text-[var(--pl-muted)]">{{ entry.by || 'Sistema' }} · {{ formatDate(entry.at, true) }}</p></li></ol>
          </details>
        </section>
      </div>
      <aside class="grid min-w-0 content-start gap-6">
        <dl class="pl-facts">
          <div v-for="[label, value, issue] in facts" :key="label" class="pl-fact">
            <dt>{{ label }}</dt><dd :class="{ 'text-[var(--pl-bad)]': issue && risk.issues.includes(issue) }">{{ value }}</dd>
          </div>
        </dl>
        <RiskConnections :risk="risk" :can-link="editable && !!Object.keys(sourceTypes).length" :can-open-case="canOpenCase && editable" @work="start" />
        <LinkedImprovements :items="linkedImprovements" v-if="risk.kind === 'opportunity'" source-type="risk" :source-id="risk.id" />
        <ReviewDecisions :decisions="reviewDecisions" source-type="risk" :source-id="risk.id" />
        <button v-if="canArchive" type="button" class="ds-button ds-button-ghost justify-self-start" @click="archiving = true"><Archive aria-hidden="true" /> Arquivar</button>
      </aside>
    </div>

    <RiskForm v-if="editing" :risk="risk" :lab-id="risk.lab_id" :areas="areas" :kinds="kinds" :treatments="treatments" :people="people" :today="today" @closed="editing = false" />
    <RiskWorkForm v-if="work" :key="work.operation" :operation="work.operation" :item="work.item" :risk="risk" :source-types="sourceTypes" :people="people" :today="today" @closed="work = null" />
    <ConfirmDialog v-if="archiving" title="Arquivar este registo?" :description="risk.reference + ' deixa de aparecer na lista. As avaliações e o histórico ficam guardados.'" :confirm="action.processing ? 'A arquivar…' : 'Arquivar'" :disabled="action.processing" keep-open-on-confirm @confirmed="archive" @canceled="archiving = false"><p v-if="action.hasErrors" class="ds-field-error" role="alert">{{ Object.values(action.errors).join(' ') }}</p></ConfirmDialog>
  </div>
</template>

<style scoped>
.ri-map { display: grid; grid-template-columns: minmax(0, 1.1fr) minmax(0, 1fr); align-items: start; gap: 28px; padding: 20px; }
.ri-key { display: inline-flex; align-items: center; gap: 6px; }
.ri-key > i { width: 11px; height: 11px; border: 1.5px solid var(--pl-fg); }
.ri-key > [data-now] { background: var(--pl-fg); }
.ri-key > [data-target] { border-style: dashed; }
.ri-ratings > li { display: grid; grid-template-columns: 36px minmax(0, 1fr); gap: 12px; border-top: 1px solid var(--pl-line); padding: 12px 0; font-size: var(--type-body); }
.ri-ratings > li[data-first] { border-top: 0; padding-top: 0; }
.ri-ratings strong { font-size: var(--type-lead); line-height: 1.3; }
.ri-ratings > li:not([data-first]) strong { color: var(--pl-muted); font-weight: 500; }
.ri-ratings small { color: var(--pl-muted); font-size: var(--type-caption); }
.ri-ratings { max-height: 430px; overflow-y: auto; }
@media (max-width: 1099px) { .ri-map { grid-template-columns: minmax(0, 1fr); } }
</style>
