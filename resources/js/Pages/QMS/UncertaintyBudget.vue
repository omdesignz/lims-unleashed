<script setup>
import MethodStudyLinks from '@/Components/MethodStudyLinks.vue'
import { computed, ref } from 'vue'
import { Link, useForm } from '@inertiajs/vue3'
import { Archive, Copy, FileDown, Pencil, Plus } from '@lucide/vue'
import Layout from '@/Shared/Layouts/Layout.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import Journey from '@/Components/plano/Journey.vue'
import NextStepBar from '@/Components/plano/NextStepBar.vue'
import ConfirmDialog from '@/Components/confirm-dialog.vue'
import BudgetForm from './partials/BudgetForm.vue'
import SourceForm from './partials/SourceForm.vue'
import BudgetDecision from './partials/BudgetDecision.vue'
import BudgetSourcePlan from './partials/BudgetSourcePlan.vue'
import BudgetVersions from './partials/BudgetVersions.vue'
import BudgetControlSeries from './partials/BudgetControlSeries.vue'
import { budgetState, figure, plain, sameUnit, statement, varianceShare } from '@/Support/uncertainty.mjs'
import { counted, formatDate } from '@/Utils/presentation.mjs'

defineOptions({ layout: Layout })

const props = defineProps({
  originStudy: Object,
  methods: { type: Array, default: () => [] },
  budget: { type: Object, required: true },
  components: { type: Array, required: true },
  sources: { type: Array, required: true },
  evidence: { type: Object, default: () => ({ sources: [], comparisons: [] }) },
  loose: { type: Array, default: () => [] },
  history: { type: Array, default: () => [] },
  sourcePrompts: { type: [Object, Array], default: () => ({}) },
  sourceTypes: { type: Object, required: true },
  distributions: { type: Object, required: true },
  expressions: { type: Object, required: true },
  parameters: { type: Array, default: () => [] },
  inventoryItems: { type: Array, default: () => [] },
  departments: { type: Array, default: () => [] },
  canManage: Boolean, canInspect: Boolean, independent: Boolean, submittedByMe: Boolean, canControls: Boolean,
  earliestReview: String, resultCount: Number, resultsByVersion: [Object, Array], versions: { type: Array, default: () => [] },
})

const result = computed(() => props.budget.result)
const approved = computed(() => props.budget.status === 'approved')
const basis = computed(() => (result.value.basis === 'relative' ? '%' : props.budget.unit || ''))
const rows = computed(() => props.sources.map(source => ({ ...source, ...(props.components.find(component => component.id === source.id) ?? { share: null, contribution: null, issue: null }), id: source.id }))
  .sort((a, b) => Number(b.is_active) - Number(a.is_active) || (b.share ?? 2) - (a.share ?? 2)))
const heaviest = computed(() => rows.value.find(row => row.share !== null)?.id)
const short = { standard: 'k = 1', normal: 'Normal', rectangular: 'Rectangular', triangular: 'Triangular', ushaped: 'Em U' }
const facts = computed(() => [
  ['Parâmetro', props.budget.parameter ? [props.budget.parameter.code, props.budget.parameter.name].filter(Boolean).join(' · ') : null],
  ['Método', props.budget.method], ['Matriz', props.budget.matrix],
  ['Nível do cálculo', props.budget.level === null ? null : `${plain(props.budget.level)} ${props.budget.unit ?? ''}`],
  ['Aplica-se a', props.budget.range_min === null && props.budget.range_max === null ? null : `${props.budget.range_min === null ? 'até' : `${plain(props.budget.range_min)} a`} ${props.budget.range_max === null ? '…' : plain(props.budget.range_max)} ${props.budget.unit ?? ''}`],
  ['Unidade', props.budget.unit], ['Rever até', props.budget.review_due_at ? formatDate(props.budget.review_due_at) : null],
])
const approvedStatement = computed(() => statement(props.budget.approved_result, props.budget.approved_result?.unit, props.budget.approved_result?.expression))

// What was measured elsewhere, in the unit this budget reports, next to what the budget reaches.
const comparisons = computed(() => {
  const level = Math.abs(props.budget.level ?? 0)
  const relative = props.budget.expression === 'relative'
  const own = relative ? result.value.relative : result.value.absolute
  const found = props.evidence.comparisons.filter(item => !item.issue).map(item => ({
    ...item, value: relative ? item.relative : item.absolute !== null && sameUnit(item.unit, props.budget.unit) ? item.absolute : item.relative !== null && level ? (item.relative / 100) * level : null,
  })).filter(item => item.value !== null)
  const all = [own === null ? null : { key: 'own', label: 'Este orçamento', value: own, own: true }, ...found, props.budget.target_uncertainty ? { key: 'target', label: 'Máximo admitido', value: props.budget.target_uncertainty, target: true } : null].filter(Boolean)
  const top = Math.max(Number.EPSILON, ...all.map(item => item.value))
  return all.length > 1 ? all.map(item => ({ ...item, width: `${(item.value / top) * 100}%` })) : []
})
const measured = computed(() => comparisons.value.find(item => !item.own && !item.target))
const low = computed(() => {
  const own = comparisons.value.find(item => item.own)
  return own && measured.value && own.value < measured.value.value * 0.67
})

const used = computed(() => new Set(props.sources.filter(source => source.is_active).map(source =>
  source.method_study_id ? 'study-' + source.method_study_id : source.control_key || source.evidence)))
const offers = computed(() => props.evidence.sources
  .filter(source => !used.value.has(source.chart_id || source.method_study_id ? source.key : source.evidence))
  .map(source => ({
    ...source, figure: source.value != null ? { value: source.value, is_relative: false } : { value: source.relative, is_relative: true },
  })))
const editing = ref(null)
const settings = ref(false)
const series = ref(false)
const planning = ref(false)
const canPlan = computed(() => writable.value && Object.keys(props.sourcePrompts).length > 0)
const decision = ref('')
function adopt(offer) {
  if (offer.issue) return
  editing.value = {
    title: offer.title, source_type: offer.source_type, is_relative: offer.figure.is_relative, distribution: offer.distribution,
    value: Number(offer.figure.value.toFixed(12)), degrees_of_freedom: offer.degrees_of_freedom, evidence: offer.evidence,
    ...(offer.method_study_id && { method_study_id: offer.method_study_id, study_revision: offer.study_revision }),
    ...(offer.chart_id && { chart_id: offer.chart_id, chart_component: offer.chart_component, chart_revision: offer.chart_revision }),
  }
}
const attach = source => { editing.value = { ...source, budget_id: props.budget.id } }
const duplicateForm = useForm({})
const duplicate = () => duplicateForm.transform(() => ({ context_lab_id: props.budget.lab_id, revision: props.budget.revision }))
  .post(route('uncertainty-budgets.duplicate', props.budget.id))
const archiving = ref(null)
const archive = useForm({})
function confirmArchive() {
  if (archive.processing) return
  const { record, name } = archiving.value
  archive.transform(() => ({
    context_lab_id: props.budget.lab_id, revision: record.revision,
    ...(name === 'uncertainty-sources.destroy' && { budget_revision: props.budget.revision }),
  })).delete(route(name, record.id), {
    preserveScroll: true, onSuccess: () => { archiving.value = null; editing.value = null },
  })
}
const state = computed(() => budgetState(props.budget))
const submitted = computed(() => props.budget.status === 'submitted')
const writable = computed(() => props.canManage && !submitted.value)
const canImport = computed(() => props.canControls && writable.value && props.budget.parameter_id && props.budget.unit)
const valid = computed(() => props.budget.problems.length === 0)
const active = computed(() => rows.value.filter(row => row.is_active))
const evidenceIssue = row => props.budget.method_issues.includes(row.method_study_id) || props.budget.control_issues.includes(row.id)
const problemSource = computed(() => active.value.find(evidenceIssue) || active.value.find(row =>
  ['no_value', 'unit_changed'].includes(row.issue) || (row.distribution === 'normal' && !row.coverage_factor) || (row.replicates?.length && !row.readings_per_result)
  || (row.parameter_id && row.parameter_id !== props.budget.parameter_id)))
const complete = computed(() => active.value.length - result.value.missing)
const titleOfResult = computed(() => statement(result.value, props.budget.unit, props.budget.expression))
const journey = computed(() => {
  const budget = props.budget
  const calculated = result.value.reported !== null && !result.value.missing
  const phase = submitted.value ? 3 : approved.value && budget.released ? 4 : !active.value.length || result.value.missing ? 0 : !valid.value ? 1 : 2
  return [
    { label: 'Fontes', title: active.value.length ? complete.value + ' de ' + active.value.length : 'Sem fontes', note: active.value.length ? 'Quantificadas' : 'Por identificar' },
    { label: 'Cálculo', title: calculated ? titleOfResult.value : 'Incompleto', note: calculated ? 'k = ' + plain(result.value.coverage_factor) : 'Conferir valores' },
    { label: 'Submissão', title: submitted.value || approved.value ? budget.submitted_by || 'Registada' : budget.status === 'returned' ? 'Devolvida' : 'Por submeter',
      note: (submitted.value || approved.value) && budget.submission ? formatDate(budget.submission.at) : 'Versão ' + (budget.approval_version + 1) },
    { label: 'Aprovação', title: approved.value ? (budget.released ? budget.approved_by : 'Suspensa') : 'Por decidir',
      note: approved.value ? formatDate(budget.approved_at) : submitted.value ? 'Em revisão' : 'Após revisão' },
  ].map((item, index) => ({ ...item, state: index < phase ? 'done' : index === phase ? 'current' : 'todo' }))
})
const step = computed(() => {
  if (submitted.value && !valid.value) return 'A evidência mudou. Devolva o orçamento para correcção.'
  if (submitted.value && props.independent) return 'Aguarda a decisão de outro responsável autorizado.'
  if (!props.canInspect) return 'É necessário acesso às evidências de origem para submeter ou aprovar.'
  if (submitted.value) return 'Confira as contribuições, o cálculo e as condições de utilização.'
  if (!active.value.length) return 'Identifique as fontes de incerteza ou reutilize evidências do laboratório.'
  if (problemSource.value) return 'Reveja a contribuição de «' + problemSource.value.title + '».'
  if (!valid.value) return 'Resolva os pontos assinalados antes de submeter.'
  if (approved.value && props.budget.released) return 'Para renovar a aprovação, confirme o âmbito e as evidências.'
  if (result.value.meets_target === false) return 'Acima do máximo. Reveja as fontes ou documente a utilização limitada.'
  return 'Confirme as estimativas e a independência das contribuições.'
})
</script>

<template>
  <div class="pl-page space-y-6" data-template="dossier">
    <PageHeader :title="budget.title" :trail="[{ title: 'Incerteza de medição', url: route('uncertainty-sources.index') }, { title: budget.reference }]" :lede="[budget.method, budget.matrix].filter(Boolean).join(' · ')">
      <template #badges>
        <StatusChip :tone="state.tone">{{ state.label }}</StatusChip>
        <StatusChip v-if="result.meets_target === false && !result.missing" tone="wait">Acima do máximo</StatusChip>
      </template>
      <template #actions>
        <a :href="route('uncertainty-budgets.pdf', budget.id)" class="ds-button ds-button-secondary"><FileDown aria-hidden="true" class="size-4" /> PDF</a>
        <template v-if="canManage">
          <button v-if="canInspect" type="button" class="ds-button ds-button-secondary" :disabled="duplicateForm.processing" @click="duplicate"><Copy aria-hidden="true" class="size-4" /> Copiar</button>
          <button v-if="writable" type="button" class="ds-button ds-button-secondary" @click="settings = true"><Pencil aria-hidden="true" class="size-4" /> Editar</button>
        </template>
      </template>
      <Journey :steps="journey" label="Percurso do orçamento" />
    </PageHeader>

    <div v-if="originStudy" class="flex flex-wrap items-baseline gap-x-3 gap-y-1 text-sm wrap-anywhere">
      <Link :href="originStudy.url" class="ds-link">{{ originStudy.running ? 'Retomar' : 'Ver estudo' }} {{ originStudy.reference }} · {{ originStudy.title }}</Link>
      <span v-if="originStudy.running" class="text-[var(--pl-muted)]">{{ budget.released ? 'Confira o orçamento na ficha do estudo antes de o associar.' : 'Conclua a aprovação para associar este orçamento ao estudo.' }}</span>
    </div>
    <p v-if="duplicateForm.hasErrors" role="alert" class="pl-banner pl-banner-bad text-sm">{{ Object.values(duplicateForm.errors).join(' ') }}</p>
    <div v-if="budget.approved_result && !budget.released" role="alert" class="pl-banner pl-banner-bad grid gap-1 text-sm wrap-anywhere">
      <strong>Suspenso para novos resultados · {{ budget.release_issue }}</strong>
      <p v-if="budget.withdrawal">{{ budget.withdrawal.by }} · {{ formatDate(budget.withdrawal.at) }} · {{ budget.withdrawal.reason }}</p>
    </div>
    <div v-if="budget.status === 'returned' && budget.feedback" class="pl-banner pl-banner-warn grid gap-1 text-sm wrap-anywhere">
      <strong>Devolvido por {{ budget.feedback.by }} · {{ formatDate(budget.feedback.at) }}</strong>
      <p class="whitespace-pre-line">{{ budget.feedback.reason }}</p>
    </div>
    <div v-if="!valid && active.length" class="pl-banner grid gap-1 text-sm" :class="submitted ? 'pl-banner-bad' : 'pl-banner-warn'">
      <strong>{{ submitted ? 'Evidência a rever' : 'Antes de submeter' }}</strong>
      <p v-for="problem in budget.problems" :key="problem">{{ problem }}</p>
    </div>
    <section v-if="submitted" class="pl-panel" aria-labelledby="submitted-title">
      <header class="pl-panel-head flex-wrap"><h2 id="submitted-title" class="pl-k">Proposta de {{ budget.submitted_by }}</h2><span class="text-sm">{{ formatDate(budget.submission.at, true) }}</span></header>
      <div class="grid gap-2 p-5 text-sm whitespace-pre-line wrap-anywhere">
        <p>{{ budget.submission.conclusion }}</p>
        <p v-if="budget.submission.basis">Estimativas · {{ budget.submission.basis }}</p>
        <p v-if="budget.submission.exception_reason" class="text-[var(--pl-warn)]">Utilização limitada · {{ budget.submission.exception_reason }}</p>
        <p class="text-[var(--pl-muted)]">O âmbito e as fontes estão bloqueados durante a revisão.</p>
      </div>
    </section>

    <div class="pl-dossier-grid">
      <div class="grid min-w-0 content-start gap-6">
        <section class="pl-panel" aria-labelledby="sources-title">
          <header class="pl-panel-head flex-wrap gap-2">
            <h2 id="sources-title" class="pl-k">Fontes de incerteza</h2>
            <div v-if="writable" class="flex flex-wrap items-center gap-x-4">
              <button v-if="canPlan && active.length" type="button" class="ds-table-action" @click="planning = true">Identificar fontes</button>
              <button type="button" class="ds-table-action" @click="editing = {}"><Plus aria-hidden="true" /> Acrescentar fonte</button>
            </div>
          </header>
          <ol v-if="rows.length" class="bs">
            <li v-for="row in rows" :key="row.id" :data-off="!row.is_active || undefined" :data-top="row.id === heaviest || undefined">
              <div class="bs-name min-w-0 wrap-anywhere">
                <component :is="writable ? 'button' : 'span'" :type="writable ? 'button' : undefined" class="text-left font-semibold wrap-anywhere" :class="{ 'hover:underline': writable }" @click="writable && (editing = row)">{{ row.title }}</component>
                <p>{{ [sourceTypes[row.source_type], row.inventory_item?.name, row.evidence].filter(Boolean).join(' · ') }}</p>
                <Link v-if="row.method_url" :href="row.method_url" class="ds-link text-sm">Abrir estudo</Link>
                <Link v-if="row.control?.chart_url" :href="row.control.chart_url" class="ds-link text-sm">Abrir carta de controlo</Link>
                <p v-if="row.is_active && evidenceIssue(row)"><strong class="text-[var(--pl-bad)]">Rever a origem e substituir a contribuição</strong></p>
                <details v-if="row.value != null || row.description || row.control" class="mt-1 text-xs">
                  <summary class="w-fit cursor-pointer font-medium text-[var(--pl-muted)]">Ver estimativa</summary>
                  <div class="mt-2 grid gap-1 wrap-anywhere">
                    <p v-if="row.replicates">{{ counted(row.replicates.length, 'leitura') }} · {{ row.readings_per_result || '?' }} por resultado<br>{{ row.replicates.map(plain).join(' · ') }}</p>
                    <p v-if="row.input_standard != null">u = {{ plain(row.value) }} ÷ {{ plain(Number(row.divisor.toPrecision(6))) }} = {{ figure(row.input_standard) }} {{ row.is_relative ? '%' : row.input_unit || budget.unit }}</p>
                    <p v-if="row.coefficient != null">Sensibilidade · {{ plain(row.coefficient) }}<template v-if="row.output_unit && row.input_unit && !sameUnit(row.input_unit, row.output_unit)"> {{ row.output_unit }}/{{ row.input_unit }}</template></p>
                    <p v-if="row.control">{{ row.control.count }} {{ row.control.kind === 'chart' ? 'pontos' : 'fichas' }}<template v-if="row.control.first && row.control.last"> · {{ formatDate(row.control.first) }} a {{ formatDate(row.control.last) }}</template></p>
                    <div v-if="row.control?.entries?.length" class="flex flex-wrap gap-2">
                      <Link v-for="entry in row.control.entries" :key="entry.id" :href="entry.url" class="ds-link">CQ #{{ entry.id }}</Link>
                    </div>
                    <p v-if="row.estimation_method">{{ row.estimation_method }}</p>
                    <p v-if="row.description">{{ row.description }}</p>
                    <p v-if="row.control_strategy">{{ row.control_strategy }}</p>
                  </div>
                </details>
              </div>
              <p class="bs-figure pl-num">
                <template v-if="row.value !== null">{{ plain(Number(row.value.toPrecision(6))) }} {{ row.is_relative ? '%' : row.input_unit || budget.unit }}<small>{{ short[row.distribution] }}{{ row.distribution === 'normal' ? `, k = ${plain(row.coverage_factor) || '?'}` : '' }}{{ row.sensitivity !== null && Number(row.sensitivity) !== 1 ? `, c = ${plain(row.sensitivity)}` : '' }}{{ row.degrees_of_freedom ? `, ν = ${plain(row.degrees_of_freedom)}` : '' }}</small></template>
                <button v-else-if="writable" type="button" class="ds-link" @click="editing = row">Dar um valor</button>
                <span v-else class="text-[var(--pl-faint)]">Sem valor</span>
              </p>
              <div class="bs-weight">
                <template v-if="!row.is_active"><span class="text-[var(--pl-muted)]">Não conta</span></template>
                <template v-else-if="row.share !== null"><i :style="{ width: `${Math.max(row.share * 100, 0.5)}%` }" aria-hidden="true" /><span class="pl-num"><b>{{ varianceShare(row.share) }}</b> u = {{ figure(row.contribution) }} {{ basis }}</span></template>
                <span v-else-if="row.issue === 'unit_changed'" class="text-[var(--pl-bad)]">Rever a unidade e a sensibilidade</span>
                <span v-else-if="row.issue === 'needs_level'" class="text-[var(--pl-bad)]">Precisa do nível do orçamento</span>
              </div>
            </li>
          </ol>
          <div v-else class="grid justify-items-start gap-2 p-5 text-sm"><p class="font-semibold">Ainda sem fontes.</p><p class="text-[var(--pl-muted)]">{{ offers.length ? 'Consulte as evidências disponíveis para este parâmetro.' : 'Comece pela repetibilidade do método e pelo certificado do equipamento principal.' }}</p></div>
          <dl v-if="result.combined !== null" class="bs-total">
            <div><dt>Incerteza-padrão combinada</dt><dd class="pl-num">{{ figure(result.combined) }} {{ basis }}</dd></div>
            <div><dt>Graus de liberdade efectivos</dt><dd class="pl-num">{{ result.degrees_of_freedom === null ? '∞' : plain(Number(result.degrees_of_freedom.toFixed(2))) }}</dd></div>
            <div><dt>Factor k</dt><dd class="pl-num">{{ plain(result.coverage_factor) }}</dd></div>
            <div data-main><dt>{{ result.missing ? 'Estimativa parcial' : 'Incerteza expandida' }}</dt><dd class="pl-num">{{ statement(result, budget.unit, budget.expression) ?? 'Falta o nível' }}</dd></div>
          </dl>
          <div v-if="result.combined != null" class="grid gap-1 border-t border-[var(--pl-line)] px-5 py-3 text-xs leading-relaxed text-[var(--pl-muted)]">
            <p>As barras mostram a percentagem da variância. A incerteza combinada é a raiz da soma dos quadrados das contribuições independentes.</p>
            <p v-if="budget.fixed_factor">k = {{ plain(budget.fixed_factor) }} · {{ budget.factor_reason }}</p>
            <p v-else>U = k × u combinada · k calculado para 95,45 % de abrangência.</p>
          </div>
        </section>

        <section v-if="comparisons.length" class="pl-panel" aria-labelledby="comparison-title">
          <header class="pl-panel-head"><h2 id="comparison-title" class="pl-k">{{ measured ? 'Comparação com o controlo interno' : 'Comparação com o máximo admitido' }}</h2></header>
          <ul class="cmp">
            <li v-for="item in comparisons" :key="item.key" :data-own="item.own || undefined" :data-target="item.target || undefined">
              <span class="min-w-0"><strong>{{ item.label }}</strong><small v-if="item.detail">{{ item.detail }}</small></span>
              <span class="cmp-bar" aria-hidden="true"><i :style="{ width: item.width }" /></span>
              <span class="pl-num">{{ item.target ? plain(item.value) : figure(item.value) }} {{ budget.expression === 'relative' ? '%' : budget.unit }}</span>
            </li>
          </ul>
          <p v-if="low" class="border-t border-[var(--pl-line)] px-5 py-4 text-sm"><strong>O orçamento fica bem abaixo do que o controlo mostra.</strong> Confira se o âmbito é comparável e se as fontes explicam a diferença.</p>
        </section>
        <BudgetVersions :budget-id="budget.id" :versions="versions" :counts="resultsByVersion" />
        <section v-if="budget.notes" class="pl-panel" aria-labelledby="notes-title"><header class="pl-panel-head"><h2 id="notes-title" class="pl-k">Notas</h2></header><p class="p-5 text-sm whitespace-pre-line">{{ budget.notes }}</p></section>
      </div>

      <aside class="grid min-w-0 content-start gap-6">
        <section class="pl-panel min-w-0" aria-labelledby="use-title">
          <header class="pl-panel-head flex-wrap gap-2">
            <h2 id="use-title" class="pl-k">Utilização nos resultados</h2>
            <StatusChip v-if="budget.approved_result" :tone="!budget.released ? 'bad' : budget.released_scope?.parameter_id ? 'ok' : 'neutral'">
              {{ !budget.released ? 'Suspenso' : budget.released_scope?.parameter_id ? 'Em vigor' : 'Sem parâmetro' }}
            </StatusChip>
          </header>
          <div class="grid gap-2 p-5 text-sm wrap-anywhere">
            <template v-if="approvedStatement">
              <strong class="pl-num text-[length:var(--type-section)] font-medium">{{ approvedStatement }}</strong>
              <p class="pl-num">{{ budget.approval_version ? 'Versão ' + budget.approval_version : 'Aprovação anterior' }} · k = {{ plain(budget.approved_result.coverage_factor) }}</p>
              <p v-if="!approved && budget.released" class="text-[var(--pl-warn)]">A revisão em curso não altera a versão em vigor.</p>
              <p v-if="!approved">{{ [budget.released_scope.title, budget.released_scope.method, budget.released_scope.matrix].filter(Boolean).join(' · ') }}</p>
              <p v-if="budget.released_scope.range_min != null || budget.released_scope.range_max != null">{{ plain(budget.released_scope.range_min) || '−∞' }} a {{ plain(budget.released_scope.range_max) || '+∞' }} {{ budget.released_scope.unit }}</p>
              <p class="text-[var(--pl-muted)]">{{ budget.approved_by || 'Responsável anterior' }} · {{ formatDate(budget.approved_at) }}</p>
              <p v-if="budget.released_until" :class="budget.review_state === 'soon' ? 'text-[var(--pl-warn)]' : 'text-[var(--pl-muted)]'">Rever até {{ formatDate(budget.released_until) }}</p>
              <p v-if="versions[0]?.submission.exception_reason" class="text-[var(--pl-warn)]">{{ versions[0].submission.exception_reason }}</p>
              <Link v-if="resultCount" class="ds-link w-fit" :href="route('analysis.data-exports.index', { view: 'audit', budget_id: budget.id })">{{ counted(resultCount, 'resultado associado', 'resultados associados') }}</Link>
              <p v-else-if="resultCount === 0" class="text-[var(--pl-muted)]">Sem resultados associados.</p>
              <button v-if="canManage && !budget.withdrawn" type="button" class="ds-link mt-2 w-fit" @click="decision = 'withdraw'">Suspender utilização</button>
            </template>
            <p v-else class="text-[var(--pl-muted)]">{{ budget.parameter_id ? 'Após aprovação, o orçamento estará disponível nos resultados com âmbito e unidade compatíveis.' : 'Associe um parâmetro e a unidade para usar o orçamento nos resultados.' }}</p>
          </div>
        </section>
        <MethodStudyLinks :methods="methods" />
        <section v-if="writable && (canImport || offers.length || loose.length)" class="pl-panel min-w-0" aria-labelledby="known-title">
          <header class="pl-panel-head"><h2 id="known-title" class="pl-k">Evidências disponíveis</h2></header>
          <ul class="known">
            <li v-if="canImport">
              <div><button type="button" class="ds-link text-left" @click="series = true">Associar série de controlo interno</button>
                <p>Calcular a precisão com fichas já decididas.</p>
              </div>
            </li>
            <li v-for="offer in offers" :key="offer.key">
              <div class="min-w-0 wrap-anywhere">
                <strong>{{ offer.title }}</strong>
                <p><Link v-if="offer.url" :href="offer.url" class="ds-link">{{ offer.reference }}</Link><template v-else>{{ offer.reference }}</template></p>
                <p v-if="offer.issue">{{ offer.issue }}</p>
                <p v-else class="pl-num">u = {{ figure(offer.figure.value) }} {{ offer.figure.is_relative ? '%' : budget.unit || offer.unit }}</p>
              </div>
              <button v-if="!offer.issue" type="button" class="ds-icon-button shrink-0" :aria-label="'Acrescentar ' + offer.title + ', ' + offer.reference" @click="adopt(offer)"><Plus aria-hidden="true" class="size-4" /></button>
            </li>
            <li v-for="source in loose" :key="source.id"><div class="min-w-0 wrap-anywhere"><strong>{{ source.title }}</strong><p>{{ sourceTypes[source.source_type] }} · Sem orçamento</p></div><button type="button" class="ds-icon-button shrink-0" :aria-label="'Associar ' + source.title" @click="attach(source)"><Plus aria-hidden="true" class="size-4" /></button></li>
          </ul>
        </section>
        <dl class="pl-facts"><div v-for="[label, value] in facts" :key="label" class="pl-fact"><dt>{{ label }}</dt><dd>{{ value || 'Não registado' }}</dd></div></dl>
        <section v-if="history.length" class="pl-panel" aria-labelledby="history-title">
          <header class="pl-panel-head"><h2 id="history-title" class="pl-k">Histórico</h2></header>
          <ol class="pl-history"><li v-for="entry in history" :key="entry.id"><h3>{{ entry.description }}</h3><p class="text-xs text-[var(--pl-muted)]">{{ entry.by || 'Sistema' }} · <time class="pl-num" :datetime="entry.at">{{ formatDate(entry.at, true) }}</time></p></li></ol>
        </section>
        <button v-if="writable" type="button" class="ds-button ds-button-ghost justify-self-start" @click="archive.clearErrors(); archiving = { record: budget, name: 'uncertainty-budgets.destroy' }"><Archive aria-hidden="true" class="size-4" /> Arquivar orçamento</button>
      </aside>
    </div>

    <NextStepBar v-if="canManage" label="A seguir">
      {{ step }}
      <template #actions>
        <template v-if="submitted">
          <button type="button" class="ds-button ds-button-secondary" @click="decision = 'return'">{{ submittedByMe ? 'Retomar para correcção' : 'Devolver' }}</button>
          <button v-if="!independent && canInspect && valid" type="button" class="ds-button ds-button-primary" @click="decision = 'approve'">Rever e aprovar</button>
        </template>
        <template v-else>
          <button v-if="!active.length && canPlan" type="button" class="ds-button ds-button-primary" @click="planning = true">Identificar fontes</button>
          <button v-else-if="!active.length" type="button" class="ds-button ds-button-primary" @click="editing = {}"><Plus aria-hidden="true" class="size-4" /> Nova fonte</button>
          <button v-else-if="!valid && problemSource" type="button" class="ds-button ds-button-primary" @click="editing = problemSource">{{ problemSource.issue === 'no_value' ? 'Quantificar fonte' : 'Rever fonte' }}</button>
          <button v-else-if="!valid" type="button" class="ds-button ds-button-secondary" @click="settings = true">Conferir âmbito</button>
          <button v-else-if="canInspect" type="button" class="ds-button ds-button-primary" @click="decision = 'submit'">{{ approved ? 'Submeter nova versão' : 'Submeter para revisão' }}</button>
        </template>
      </template>
    </NextStepBar>
    <BudgetSourcePlan v-if="planning && canPlan" :budget="budget" :prompts="sourcePrompts" :types="sourceTypes" :has-evidence="offers.some(item => !item.issue)" @closed="planning = false" />
    <BudgetDecision v-if="decision" :event="decision" :budget="budget" :sources="rows" :methods="methods" :earliest-review="earliestReview" :submitted-by-me="submittedByMe" @closed="decision = ''" />
    <BudgetControlSeries v-if="series" :budget="budget" @closed="series = false" />
    <BudgetForm v-if="settings" :budget="budget" :lab-id="budget.lab_id" :parameters="parameters" :expressions="expressions" @closed="settings = false" />
    <SourceForm v-if="editing" :key="editing.id ?? 'new'" :source="editing" :budget="budget" :siblings="sources" :lab-id="budget.lab_id" :types="sourceTypes" :distributions="distributions" :items="inventoryItems" :departments="departments" @closed="editing = null">
      <template #archive><button v-if="editing.id" type="button" class="ds-button ds-button-ghost" @click="archive.clearErrors(); archiving = { record: editing, name: 'uncertainty-sources.destroy' }"><Archive aria-hidden="true" class="size-4" /> Arquivar</button></template>
    </SourceForm>
    <ConfirmDialog v-if="archiving" :title="archiving.record === budget ? 'Arquivar orçamento?' : 'Arquivar fonte?'" :description="archiving.record === budget ? 'Este orçamento deixa de estar disponível para novos resultados. As fontes e o histórico são conservados.' : `«${archiving.record.title}» deixa de contar. O histórico é conservado.`" :confirm="archive.processing ? 'A arquivar…' : 'Arquivar'" :disabled="archive.processing" keep-open-on-confirm @confirmed="confirmArchive" @canceled="archiving = null">
      <p v-if="archive.hasErrors" class="ds-field-error" role="alert">{{ Object.values(archive.errors).join(' ') }}</p>
    </ConfirmDialog>
  </div>
</template>

<style scoped>
.bs > li { display: grid; grid-template-columns: minmax(0, 1.2fr) minmax(130px, 0.7fr) minmax(160px, 0.9fr); align-items: center; gap: 8px 24px; border-bottom: 1px solid var(--pl-line); padding: 14px 20px; font-size: var(--type-body); }
.bs > li[data-off] { opacity: 0.6; }
.bs-name > p, .bs-figure small { margin-top: 2px; color: var(--pl-muted); font-size: var(--type-caption); }
.bs-figure { min-width: 0; overflow-wrap: anywhere; }
.bs-figure small { display: block; font-family: var(--pl-sans, inherit); }
.bs-weight { display: grid; gap: 6px; font-size: var(--type-caption); }
.bs-weight > i { height: 10px; background: var(--pl-accent); }
.bs > li:not([data-top]) .bs-weight > i { background: color-mix(in srgb, var(--pl-accent) 55%, var(--pl-layer)); }
.bs-weight span { color: var(--pl-muted); }
.bs-weight b { color: var(--pl-fg); font-weight: 600; }
.bs-total { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)) minmax(0, 1.4fr); }
.bs-total > div { display: grid; align-content: space-between; gap: 6px; padding: 14px 20px; }
.bs-total > div + div { border-left: 1px solid var(--pl-line); }
.bs-total dt { color: var(--pl-muted); font-size: var(--type-caption); }
.bs-total > [data-main] { background: var(--pl-accent); color: var(--pl-accent-ink); }
.bs-total > [data-main] dt { color: inherit; }
.bs-total > [data-main] dd { font-size: var(--type-section); overflow-wrap: anywhere; }
.cmp { display: grid; gap: 14px; padding: 18px 20px; }
.cmp > li { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1.2fr) 110px; align-items: center; gap: 4px 20px; font-size: var(--type-body); }
.cmp strong { font-weight: 500; }
.cmp small { display: block; color: var(--pl-muted); font-size: var(--type-caption); }
.cmp-bar { height: 10px; background: var(--pl-layer); }
.cmp-bar > i { display: block; height: 100%; background: color-mix(in srgb, var(--pl-fg) 35%, var(--pl-layer)); }
.cmp [data-own] i { background: var(--pl-accent); }
.cmp [data-target] .cmp-bar { background: none; }
.cmp [data-target] i { border-right: 2px solid var(--pl-fg); background: none; }
.cmp > li > .pl-num { text-align: right; }
.known > li { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 12px 20px; font-size: var(--type-body); }
.known > li + li { border-top: 1px solid var(--pl-line); }
.known strong { font-weight: 600; }
.known p { color: var(--pl-muted); font-size: var(--type-caption); }
@media (max-width: 767px) {
  .bs > li { grid-template-columns: minmax(0, 1fr); }
  .bs-total { grid-template-columns: repeat(2, minmax(0, 1fr)); }
  .bs-total > div { border-top: 1px solid var(--pl-line); }
  .bs-total > div:nth-child(odd) { border-left: 0; }
  .cmp > li { grid-template-columns: minmax(0, 1fr) auto; }
  .cmp-bar { grid-column: 1 / -1; grid-row: 2; }
}
</style>
