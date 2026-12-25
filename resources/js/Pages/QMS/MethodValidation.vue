<script setup>
import { computed, ref } from 'vue'
import { Head, Link, useForm } from '@inertiajs/vue3'
import { Archive, Copy, FileDown, Pencil, Plus, RotateCcw } from '@lucide/vue'
import Layout from '@/Shared/Layouts/Layout.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import NextStepBar from '@/Components/plano/NextStepBar.vue'
import Journey from '@/Components/plano/Journey.vue'
import ConfirmDialog from '@/Components/confirm-dialog.vue'
import StudyForm from './partials/StudyForm.vue'
import StudyPlot from './partials/StudyPlot.vue'
import StudySources from './partials/StudySources.vue'
import ValidationForm from './partials/ValidationForm.vue'
import ValidationDecision from './partials/ValidationDecision.vue'
import ValidationUncertainty from './partials/ValidationUncertainty.vue'
import { details, exact, freshPlan, guides, issueWords, nextStep, phase, range, showLimits, showValue, stages } from '@/Support/methodValidation.mjs'
import { formatDate } from '@/Utils/presentation.mjs'

defineOptions({ layout: Layout })

const props = defineProps({
  validation: Object, studies: Array, characteristics: Object, kinds: Object, suggested: Array, history: Array, priorApprovals: Array,
  people: Array, parameters: Array, canManage: Boolean, actorId: Number, today: String, starters: Object, expressions: Object, access: Object,
})
const method = computed(() => props.validation)
const approved = computed(() => method.value.status === 'approved')
const planning = computed(() => method.value.status === 'draft')
const submitted = computed(() => method.value.status === 'submitted')
const executing = computed(() => ['running', 'returned'].includes(method.value.status))
const unit = computed(() => method.value.unit ?? '')
const nameOf = row => row.title || props.characteristics[row.characteristic]
const step = computed(() => nextStep(method.value, props.studies))
const passed = computed(() => method.value.progress.filter(row => row.meets === true).length)
const done = computed(() => planning.value ? props.studies.filter(row => !row.criterion_issue).length : passed.value)
const day = value => value ? formatDate(value) : ''
const journey = computed(() => {
  const item = method.value
  const active = approved.value && item.stage === 'approved' ? 4 : phase(item)
  return [
    { label: 'Plano', title: planning.value ? 'Em preparação' : item.plan_version ? 'Versão ' + item.plan_version : 'Anterior', note: planning.value ? item.responsible : day(item.plan.at) },
    { label: 'Avaliação', title: done.value + ' de ' + props.studies.length, note: planning.value ? 'Critérios definidos' : 'Critérios cumpridos' },
    { label: 'Revisão', title: item.status === 'returned' ? 'Devolvido' : item.submission.by || (approved.value ? 'Concluída' : 'Por submeter'), note: day(item.submission.at) },
    { label: 'Aprovação', title: item.stage === 'review' ? 'Por rever' : approved.value ? item.approved_by : 'Por decidir', note: day(item.approved_at) },
  ].map((row, index) => ({ ...row, state: index < active ? 'done' : index === active ? 'current' : 'todo' }))
})
const facts = computed(() => [
  ['Método', method.value.method], ['Parâmetro', method.value.parameter?.name], ['Matriz', method.value.matrix], ['Intervalo', range(method.value)],
  ['Responsável', method.value.responsible], ['Prazo do estudo', day(method.value.plan_due_at)],
  ...(!planning.value && method.value.plan.by ? [['Plano confirmado por', method.value.plan.by]] : []),
  ...(approved.value ? [['Rever até', day(method.value.review_due_at)]] : []),
])
function status(row) {
  if (planning.value) return row.criterion_issue ? ['wait', 'Definir critério'] : ['neutral', 'Planeado']
  if (row.materialChanged || row.controlsChanged) return ['bad', 'Rever fonte']
  if (!row.confirmed) return row.confirmed_version || row.performed_at ? ['wait', 'Reconfirmar'] : ['neutral', 'Por realizar']
  if (row.result.meets === false) return ['bad', 'Não cumpre']
  if (row.result.meets == null || row.problems.length) return ['wait', 'Incompleto']
  return ['ok', 'Cumpre']
}
function editLabel(row) {
  if (!props.canManage) return null
  if (row.restricted) return null
  if (planning.value) return 'Editar critério'
  if (executing.value) return row.confirmed ? 'Rever resultado' : row.performed_at ? 'Reavaliar' : 'Registar'
  if (approved.value && row.canAnnotate) return 'Anotar'
  return null
}
const editing = ref(null)
const studying = ref(null)
const decision = ref('')
const archiveRevision = ref('')
const action = useForm({})
function archive() {
  action.transform(() => ({ context_lab_id: method.value.lab_id, revision: archiveRevision.value }))
    .delete(route('method-validations.destroy', method.value.id))
}
function run(event, row) {
  if (event === 'add') studying.value = { characteristic: props.suggested[0] ?? 'repeatability' }
  else if (event === 'study') studying.value = row
  else if (event === 'edit') editing.value = method.value
  else if (event === 'budget') document.getElementById('method-uncertainty')?.focus()
  else decision.value = event
}
</script>

<template>
  <div class="pl-page space-y-6" data-template="dossier">
    <Head :title="method.reference + ' · ' + method.title" />
    <PageHeader :title="method.title" :trail="[{ title: method.archived_at ? 'Estudos arquivados' : 'Validação de métodos', url: route('method-validations.index', method.archived_at ? { archived: 1 } : {}) }, { title: method.reference }]"
      :lede="[kinds[method.kind], method.method, method.matrix, range(method)].filter(Boolean).join(' · ')">
      <template #badges>
        <StatusChip :tone="stages[method.stage].tone">{{ stages[method.stage].label }}</StatusChip>
        <StatusChip v-if="method.late" tone="bad">{{ approved ? 'Revisão em atraso' : 'Prazo ultrapassado' }}</StatusChip>
      </template>
      <template #actions>
        <a :href="route('method-validations.pdf', method.id)" class="ds-button ds-button-secondary"><FileDown aria-hidden="true" class="size-4" /> Relatório PDF</a>
        <button v-if="canManage && planning" type="button" class="ds-button ds-button-secondary" @click="editing = method"><Pencil aria-hidden="true" class="size-4" /> Editar plano</button>
        <button v-if="canManage && (executing || approved)" type="button" class="ds-button ds-button-secondary" @click="run('replan')"><RotateCcw aria-hidden="true" class="size-4" /> Reabrir plano</button>
      </template>
      <Journey v-if="!method.archived_at" :steps="journey" label="Percurso do estudo" />
    </PageHeader>

    <p v-if="method.archived_at" class="pl-banner text-sm">Estudo arquivado a {{ day(method.archived_at) }}. As decisões são históricas e já não autorizam o uso do método.</p>
    <div v-else-if="method.workflow_note && (planning || method.status === 'returned')" class="pl-banner pl-banner-warn text-sm wrap-anywhere">
      <strong>{{ planning ? 'Motivo da revisão' : 'Devolvido para correcção' }}</strong>
      <p class="whitespace-pre-line">{{ method.workflow_note }}</p>
    </div>
    <div v-if="method.stage === 'review' || (submitted && method.attention)" class="pl-banner pl-banner-bad grid gap-1 text-sm" role="alert">
      <strong>{{ approved ? 'A aprovação requer revisão antes de novo uso.' : 'A evidência mudou após a submissão.' }}</strong>
      <p v-if="method.review_late">O prazo de revisão terminou a {{ day(method.review_due_at) }}.</p>
      <p v-for="(issue, i) in method.issues" :key="i">{{ issue }}</p>
    </div>
    <div class="pl-dossier-grid">
      <div class="grid min-w-0 content-start gap-6">
        <section v-if="method.conclusion" class="pl-panel" aria-labelledby="conclusion-title">
          <header class="pl-panel-head"><h2 id="conclusion-title" class="pl-k">{{ approved ? 'Conclusão e aprovação' : submitted ? 'Conclusão para revisão' : 'Conclusão anterior' }}</h2></header>
          <div class="grid gap-3 p-5 text-sm wrap-anywhere">
            <p class="whitespace-pre-line">{{ method.conclusion }}</p>
            <p v-if="method.submission.by" class="text-[var(--pl-muted)]">Submetido por {{ method.submission.by }} · {{ formatDate(method.submission.at, true) }}</p>
            <template v-if="approved">
              <p v-if="method.approval.note" class="border-t border-[var(--pl-line)] pt-3 whitespace-pre-line">{{ method.approval.note }}</p>
              <p class="text-[var(--pl-muted)]">Aprovado por {{ method.approval.by || method.approved_by || 'pessoa removida' }} · {{ day(method.approved_at) }}</p>
              <p v-if="method.approved_by_submitter" class="text-[var(--pl-muted)]">A mesma pessoa submeteu e aprovou o estudo.</p>
            </template>
          </div>
        </section>
        <section v-if="method.requirements" class="grid gap-2" aria-labelledby="requirements-title">
          <h2 id="requirements-title" class="pl-k">Uso previsto e requisitos</h2>
          <p class="text-sm whitespace-pre-line wrap-anywhere">{{ method.requirements }}</p>
        </section>
        <section aria-labelledby="studies-title" class="grid min-w-0 gap-4">
          <header class="flex flex-wrap items-center justify-between gap-3">
            <h2 id="studies-title" class="font-semibold">{{ planning ? 'Critérios de aceitação' : 'Avaliação das características' }}</h2>
            <button v-if="canManage && planning" type="button" class="ds-button ds-button-secondary" @click="run('add')"><Plus aria-hidden="true" class="size-4" /> Característica</button>
          </header>
          <p v-if="!studies.length" class="ds-empty-state grid gap-2 p-5 text-sm">Ainda sem características neste plano.</p>
          <article v-for="row in studies" :key="row.id" class="pl-panel min-w-0 wrap-anywhere" :aria-label="nameOf(row)">
            <header class="pl-panel-head flex-wrap gap-3">
              <h3 class="min-w-0 text-sm font-semibold">{{ nameOf(row) }}<small v-if="row.title" class="block font-normal text-[var(--pl-muted)]">{{ characteristics[row.characteristic] }}</small></h3>
              <div class="flex flex-wrap items-center gap-3">
                <StatusChip :tone="status(row)[0]">{{ status(row)[1] }}</StatusChip>
                <button v-if="editLabel(row)" type="button" class="ds-link min-h-9 text-sm" :aria-label="editLabel(row) + ' · ' + nameOf(row)" @click="studying = row">{{ editLabel(row) }}</button>
              </div>
            </header>
            <div class="grid min-w-0 gap-3 p-5 text-sm">
              <div v-if="guides[row.characteristic]" class="flex flex-wrap items-end gap-x-8 gap-y-3">
                <div v-if="!planning && row.confirmed && row.result.value != null">
                  <p class="text-xs text-[var(--pl-muted)]">{{ guides[row.characteristic].measure }}</p>
                  <strong class="pl-num text-xl font-medium">{{ showValue(row, row.result, unit) }}</strong>
                </div>
                <div>
                  <p class="text-xs text-[var(--pl-muted)]">{{ !planning && row.confirmed ? 'Critério' : guides[row.characteristic].measure }}</p>
                  <strong class="pl-num font-medium">{{ showLimits(row, unit) || 'Por definir' }}</strong>
                </div>
                <div v-if="row.minimum_count">
                  <p class="text-xs text-[var(--pl-muted)]">{{ row.characteristic === 'linearity' ? 'Pontos' : 'Leituras' }}</p>
                  <span>{{ !planning && row.confirmed && !row.restricted ? (row.result.figures.count || 0) + ' de ' + row.minimum_count : 'Mín. ' + row.minimum_count }}</span>
                </div>
              </div>
              <p v-if="row.criterion" class="whitespace-pre-line">{{ row.criterion }}</p>
              <p v-if="planning && row.criterion_issue" class="text-[var(--pl-muted)]">{{ row.criterion_issue }}</p>
              <p v-if="!planning && row.confirmed && row.result.issue" class="text-[var(--pl-muted)]">{{ issueWords[row.result.issue] }}</p>
              <div v-if="!planning && row.confirmed && guides[row.characteristic] && row.result.value != null" class="study-result">
                <StudyPlot v-if="row.readings" :study="row" :result="row.result" :unit="unit" />
                <dl><div v-for="[label, value] in details(row, row.result, unit)" :key="label"><dt>{{ label }}</dt><dd class="pl-num">{{ value }}</dd></div></dl>
              </div>
              <p v-if="row.characteristic === 'trueness' && row.reference_uncertainty != null && !row.restricted" class="text-xs">Incerteza-padrão da referência · {{ exact(row.reference_uncertainty) }} {{ unit }}</p>
              <p v-if="row.performed_at && (planning || !row.confirmed)" class="pl-banner text-sm">Registo anterior preservado. Reavalie os resultados para esta versão do plano.</p>
              <p v-if="row.notes" class="whitespace-pre-line">{{ row.notes }}</p>
              <p v-if="row.performed_at || row.performed_by" class="text-xs text-[var(--pl-muted)]">{{ [row.performed_by, day(row.performed_at), row.confirmed_version && 'Plano v' + row.confirmed_version].filter(Boolean).join(' · ') }}</p>
              <StudySources v-if="row.material || row.controls.length || row.previous.length || row.readings?.length || row.restricted" :study="row" :unit="unit" />
              <ul v-if="executing && row.problems.length && (row.performed_at || row.confirmed)" class="grid gap-1 text-[var(--pl-bad)]">
                <li v-for="issue in row.problems" :key="issue">{{ issue }}</li>
              </ul>
            </div>
          </article>
          <div v-if="canManage && planning && suggested.length" class="grid gap-3">
            <h3 class="pl-k">Outras características sugeridas</h3>
            <div class="flex flex-wrap gap-2">
              <button v-for="key in suggested" :key="key" type="button" class="ds-button ds-button-secondary" @click="studying = { characteristic: key }"><Plus aria-hidden="true" class="size-4" /> {{ characteristics[key] }}</button>
            </div>
          </div>
        </section>
        <ValidationUncertainty v-if="method.has_budget || method.uncertainty_max != null || access.budgets" :validation="method" :access="access"
          :writable="canManage && executing" :expressions="expressions" :parameters="parameters" />
      </div>
      <aside class="grid min-w-0 content-start gap-6">
        <section class="pl-panel" aria-labelledby="scope-title">
          <header class="pl-panel-head"><h2 id="scope-title" class="pl-k">{{ method.reference }} · {{ kinds[method.kind] }}</h2></header>
          <dl class="pl-facts"><div v-for="[label, value] in facts" :key="label" class="pl-fact"><dt>{{ label }}</dt><dd class="wrap-anywhere">{{ value || 'Por definir' }}</dd></div></dl>
        </section>
        <section v-if="!method.archived_at && method.issues.length && (planning || executing)" class="pl-panel" aria-labelledby="missing-title">
          <header class="pl-panel-head"><h2 id="missing-title" class="pl-k">Por concluir</h2></header>
          <ul class="grid gap-3 p-5 text-sm wrap-anywhere"><li v-for="(issue, i) in method.issues" :key="i">{{ issue }}</li></ul>
        </section>
        <section v-if="priorApprovals.length" class="pl-panel" aria-labelledby="prior-title">
          <header class="pl-panel-head"><h2 id="prior-title" class="pl-k">Aprovações anteriores</h2></header>
          <details v-for="prior in priorApprovals" :key="prior.id" class="px-5 py-3 text-sm wrap-anywhere">
            <summary class="cursor-pointer font-medium">{{ [prior.version ? 'Plano v' + prior.version : 'Estudo anterior', day(prior.at), prior.by].filter(Boolean).join(' · ') }}</summary>
            <div class="grid gap-3 pt-3">
              <p>{{ [prior.scope.method, prior.scope.matrix, range(prior.scope)].filter(Boolean).join(' · ') }}</p>
              <p>{{ prior.scope.requirements }}</p>
              <ul class="divide-y divide-[var(--pl-line)]">
                <li v-for="item in prior.results" :key="item.id" class="grid gap-1 py-2">
                  <strong>{{ nameOf(item) }}</strong>
                  <span>{{ [showLimits(item, prior.scope.unit), item.criterion].filter(Boolean).join(' · ') }}</span>
                  <small v-if="item.minimum_count">Mín. {{ item.minimum_count }}</small>
                  <span v-if="item.notes" class="whitespace-pre-line">{{ item.notes }}</span>
                  <a v-for="source in item.links" :key="source.url" class="ds-link w-fit" :href="source.url" target="_blank" rel="noopener">{{ source.label }}</a>
                  <span>{{ item.restricted ? 'Consulta reservada · ' : item.result.value != null ? showValue(item, item.result, prior.scope.unit) + ' · ' : '' }}{{ item.result.meets ? 'Cumpria' : 'Não cumpria' }}</span>
                </li>
              </ul>
              <p v-if="prior.budget">
                <Link v-if="prior.budget.url" :href="prior.budget.url" class="ds-link">{{ prior.budget.reference }}</Link>
                <span v-else>{{ prior.budget.reference }}</span>
                · {{ day(prior.budget.approved) }} · U = {{ exact(prior.budget.absolute) }} {{ prior.budget.unit }}
              </p>
              <p class="whitespace-pre-line">{{ prior.conclusion }} <span v-if="prior.submitted_by" class="text-[var(--pl-muted)]">· {{ prior.submitted_by }}</span></p>
              <p v-if="prior.approved_by_submitter" class="text-[var(--pl-muted)]">A mesma pessoa submeteu e aprovou o estudo.</p>
              <p v-if="prior.note" class="whitespace-pre-line">{{ prior.note }}</p>
              <p class="text-[var(--pl-muted)]">Reabertura · {{ prior.reason }}</p>
            </div>
          </details>
        </section>
        <section v-if="history.length" class="pl-panel" aria-labelledby="history-title">
          <header class="pl-panel-head"><h2 id="history-title" class="pl-k">Histórico</h2></header>
          <ol class="pl-history">
            <li v-for="entry in history" :key="entry.id" class="wrap-anywhere">
              <h3>{{ entry.description }}</h3>
              <p v-if="entry.note" class="mt-1 text-sm whitespace-pre-line">{{ entry.note }}</p>
              <p class="mt-1 text-xs text-[var(--pl-muted)]">{{ entry.by || 'Sistema' }} · <time class="pl-num" :datetime="entry.at">{{ formatDate(entry.at, true) }}</time></p>
            </li>
          </ol>
        </section>
        <button v-if="canManage && studies.length" type="button" class="ds-button ds-button-secondary justify-self-start" @click="editing = freshPlan(method, studies)"><Copy aria-hidden="true" class="size-4" /> Usar plano como modelo</button>
        <button v-if="canManage && !submitted" type="button" class="ds-button ds-button-ghost justify-self-start" @click="archiveRevision = method.revision"><Archive aria-hidden="true" class="size-4" /> Arquivar</button>
      </aside>
    </div>
    <NextStepBar v-if="canManage && (step.action !== 'pdf' || submitted)" label="A seguir">
      {{ step.text }}
      <template v-if="step.action || submitted" #actions>
        <button v-if="submitted && step.action !== 'return'" type="button" class="ds-button ds-button-secondary" @click="run('return')">Devolver</button>
        <button v-if="step.action" type="button" class="ds-button ds-button-primary" @click="run(step.action, step.row)">{{ step.label }}</button>
      </template>
    </NextStepBar>

    <ValidationForm v-if="editing" :validation="editing" :lab-id="method.lab_id" :kinds="kinds" :people="people" :parameters="parameters"
      :actor-id="actorId" :characteristics="characteristics" :starters="starters" :expressions="expressions" :today="today" @closed="editing = null" />
    <StudyForm v-if="studying" :study="studying" :validation="method" :characteristics="characteristics" :people="people" :actor-id="actorId" :today="today" :access="access" @closed="studying = null" />
    <ValidationDecision v-if="decision" :event="decision" :validation="method" :studies="studies" :characteristics="characteristics" @closed="decision = ''" />
    <ConfirmDialog v-if="archiveRevision" title="Arquivar este estudo?" description="Deixa de aparecer na lista. As leituras e o histórico ficam guardados." :confirm="action.processing ? 'A arquivar…' : 'Arquivar'"
      :disabled="action.processing" keep-open-on-confirm @confirmed="archive" @canceled="archiveRevision = ''">
      <p v-if="method.dependentBudgets.length" class="pl-banner pl-banner-warn text-sm">Os orçamentos aprovados com este estudo ficam suspensos para novos resultados.</p>
      <p v-if="action.hasErrors" class="ds-field-error" role="alert">{{ Object.values(action.errors).join(' ') }}</p>
    </ConfirmDialog>
  </div>
</template>

<style scoped>
.study-result { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 210px), 1fr)); gap: 20px; align-items: center; }
.study-result dl { font-size: var(--type-caption); }
.study-result dl > div { display: flex; justify-content: space-between; gap: 12px; border-top: 1px solid var(--pl-line); padding: 5px 0; }
.study-result dt { color: var(--pl-muted); }
.study-result dd { text-align: right; }
</style>
