<script setup>
import LinkedDocuments from '@/Components/LinkedDocuments.vue'
import { computed, nextTick, onMounted, ref } from 'vue'
import { useForm } from '@inertiajs/vue3'
import { CopyPlus, FileDown, ListPlus, Pencil, Plus } from '@lucide/vue'
import Layout from '@/Shared/Layouts/Layout.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import NextStepBar from '@/Components/plano/NextStepBar.vue'
import FormPanel from '@/Components/plano/FormPanel.vue'
import ConfirmDialog from '@/Components/confirm-dialog.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import AuditForm from './partials/AuditForm.vue'
import AuditQuestion from './partials/AuditQuestion.vue'
import AuditAnswer from './partials/AuditAnswer.vue'
import AuditFinding from './partials/AuditFinding.vue'
import AuditFollowUpForm from './partials/AuditFollowUpForm.vue'
import CheckForm from './partials/CheckForm.vue'
import ClausePicker from './partials/ClausePicker.vue'
import { answers, auditState, auditStep, byClause, matchesQuestion, nextUnanswered, repeatPlan } from '@/Support/audits.mjs'
import { counted, formatDate, laboratoryDate } from '@/Utils/presentation.mjs'

defineOptions({ layout: Layout })

const props = defineProps({
  qualityDocuments: { type: Object, default: null },
  findingEquipment: { type: [Object, Array], default: () => ({}) },
  findingTraining: { type: [Object, Array], default: () => ({}) },
  findingDocuments: { type: [Object, Array], default: () => ({}) },
  linkedImprovements: { type: Array, default: () => [] },
  linkedRisks: { type: Array, default: () => [] },
  reviewDecisions: { type: Array, default: () => [] },
  audit: { type: Object, required: true }, checks: { type: Array, required: true },
  previousReports: { type: Array, default: () => [] },
  history: { type: Array, default: () => [] }, kinds: { type: Object, required: true },
  clauses: { type: Array, required: true }, people: { type: Array, default: () => [] },
  reviewers: { type: Array, default: () => [] }, schedule: { type: Array, default: () => [] },
  departments: { type: Array, default: () => [] }, nonConformities: { type: Array, default: () => [] },
  selectedFinding: { type: Number, default: null },
  representsArea: Boolean, canManage: Boolean, canLink: Boolean, canOpenNonConformity: Boolean, canOpenRisk: Boolean,
})
const canPlan = computed(() => props.canManage && ['planned', 'in_progress'].includes(props.audit.status))
const editable = computed(() => canPlan.value && !props.representsArea)
const only = ref(null)
const search = ref('')
const groups = computed(() => byClause(props.checks.filter(check => matchesQuestion(check, only.value, search.value)), props.clauses))
const ordered = computed(() => byClause(props.checks, props.clauses).flatMap(group => group.checks))
const answered = computed(() => props.checks.filter(check => check.verdict).length)
const answerSummary = computed(() => answered.value + ' de ' + counted(props.checks.length, 'questão respondida', 'questões respondidas'))
const tally = computed(() => Object.entries(answers).map(([key, answer]) => ({ key, ...answer, count: props.checks.filter(check => check.verdict === key).length })).filter(item => item.count))
const findings = computed(() => ordered.value.filter(check => check.follow_up))
const pending = computed(() => findings.value.filter(check => !check.follow_up.done))
const loose = computed(() => findings.value.filter(check => check.follow_up.stage === 'link'))
const step = computed(() => auditStep(props.audit, props.checks, laboratoryDate()))
const current = ref(props.selectedFinding ?? pending.value[0]?.id ?? findings.value[0]?.id)
const tab = ref(props.selectedFinding || (props.audit.status === 'closed' && pending.value.length) ? 'findings' : props.audit.status === 'closed' ? 'report' : 'checks')
const editPlan = ref(null)
const asking = ref(null)
const answering = ref(null)
const task = ref(null)
const next = computed(() => nextUnanswered(ordered.value, answering.value?.check.id))
const starter = useForm({ clauses: [] })
const choosing = ref(false)
const addStarter = () => starter.transform(data => ({ ...data, context_lab_id: props.audit.lab_id })).post(route('internal-audits.checks.starter', props.audit.id), {
  preserveScroll: true, onSuccess: () => { choosing.value = false; starter.reset(); clearFilters() },
})
function clearFilters() {
  only.value = null
  search.value = ''
}
function follow(id) {
  tab.value = 'findings'
  current.value = id ?? loose.value[0]?.id ?? pending.value[0]?.id ?? findings.value[0]?.id
  nextTick(() => document.getElementById('finding-' + current.value)?.scrollIntoView({ block: 'nearest' }))
}
onMounted(() => { if (props.selectedFinding) follow(props.selectedFinding) })
function answer(check, initial = null, previous = null) {
  if (check) answering.value = { check, initial, previous }
}
function saved(id, advance) {
  const following = nextUnanswered(ordered.value, id)
  const updated = props.checks.find(check => check.id === id)
  answering.value = null
  if (only.value && !groups.value.length) only.value = null
  if (advance && following) nextTick(() => answer(following, null, updated?.reference))
  else if (updated?.follow_up) follow(id)
  else if (!following && pending.value.length) follow()
}
function savedReview(id) {
  task.value = null
  follow(id)
}
const closing = ref(false)
const closure = useForm({ conclusion: props.audit.conclusion ?? '', strengths: props.audit.strengths ?? '' })
const context = data => ({ ...data, context_lab_id: props.audit.lab_id, revision: props.audit.revision })
const conclude = () => closure.transform(context).post(route('internal-audits.close', props.audit.id), {
  preserveScroll: true, onSuccess: () => { closing.value = false; tab.value = 'report' },
})
const action = useForm({ reason: '' })
const leaving = ref(null)
const needsReason = computed(() => leaving.value === 'cancel' || (leaving.value === 'reopen' && props.audit.status === 'closed'))
const send = name => action.transform(context).post(route('internal-audits.' + name, props.audit.id), {
  preserveScroll: true, onSuccess: () => { leaving.value = null; action.reset(); tab.value = 'checks' },
})
function leave() {
  if (needsReason.value && !action.reason.trim()) return action.setError('reason', 'Indique o motivo antes de confirmar.')
  if (leaving.value === 'destroy') action.transform(context).delete(route('internal-audits.destroy', props.audit.id))
  else send(leaving.value)
}
const run = {
  start: () => send('start'), reopen: () => { action.resetAndClearErrors(); leaving.value = 'reopen' }, close: () => { closing.value = true },
  starter: () => { choosing.value = true }, edit: () => { editPlan.value = props.audit },
  answer: () => answer(nextUnanswered(ordered.value)), follow: () => follow(),
}
const labels = { start: 'Iniciar', reopen: 'Reabrir', close: 'Encerrar relatório', starter: 'Preparar lista', edit: 'Escolher auditor', answer: 'Continuar', follow: 'Ver constatações' }
const confirm = {
  cancel: ['Cancelar a auditoria?', 'Fica no programa como cancelada, com o motivo.', 'Cancelar auditoria'],
  destroy: ['Retirar do programa?', 'A auditoria ainda não começou e deixa de aparecer no programa.', 'Retirar'],
  reopen: ['Reabrir a auditoria?', 'A conclusão anterior ficará no histórico. O seguimento continua disponível mesmo com o relatório encerrado.', 'Reabrir auditoria'],
}
const facts = computed(() => [
  ['Tipo', props.kinds[props.audit.kind]], ['Critérios', props.audit.criteria],
  ['Datas previstas', props.audit.planned_from === props.audit.planned_until ? formatDate(props.audit.planned_from) : formatDate(props.audit.planned_from) + ' a ' + formatDate(props.audit.planned_until)],
  ['Coordenação', props.audit.lead], ...(props.audit.auditors.length ? [['Outros auditores', props.audit.auditors.join(', ')]] : []), ['Área', props.audit.department], ['Responde pela área', props.audit.auditee],
  ...(props.audit.started_at ? [['Iniciada', formatDate(props.audit.started_at, true)]] : []),
  ...(props.audit.closed_at ? [['Encerrada', formatDate(props.audit.closed_at, true) + ' · ' + (props.audit.closed_by || 'Pessoa removida')]] : []),
])
</script>

<template>
  <div class="pl-page space-y-6" data-template="dossier">
    <PageHeader :title="audit.title" :trail="[{ title: 'Auditorias internas', url: route('internal-audits.index', { year: audit.planned_from.slice(0, 4) }) }, { title: audit.reference }]" :lede="audit.objectives || audit.scope || ''">
      <template #badges><StatusChip :tone="auditState(audit).tone">{{ auditState(audit).label }}</StatusChip></template>
      <template #actions>
        <a :href="route('internal-audits.pdf', audit.id)" class="ds-button ds-button-secondary"><FileDown aria-hidden="true" /> {{ audit.status === 'closed' ? 'Relatório PDF' : 'Plano PDF' }}</a>
        <button v-if="canManage && audit.status !== 'cancelled'" type="button" class="ds-button ds-button-secondary" @click="editPlan = repeatPlan(audit, people)"><CopyPlus aria-hidden="true" /> Repetir plano</button>
        <button v-if="canPlan" type="button" class="ds-button ds-button-secondary" @click="editPlan = audit"><Pencil aria-hidden="true" /> Editar plano</button>
      </template>
    </PageHeader>
    <p v-if="representsArea" class="pl-banner text-sm">Responde pela área auditada. A avaliação e a conclusão do seguimento cabem a outro auditor.</p>
    <NextStepBar v-if="step && !representsArea && !(tab === 'findings' && step.actions.includes('follow') && current)" label="A seguir">
      {{ step.text }}
      <template v-if="canManage || step.actions.includes('follow')" #actions>
        <button v-for="name in step.actions" :key="name" type="button" class="ds-button ds-button-primary" :disabled="action.processing" @click="run[name]()">{{ labels[name] }}</button>
      </template>
    </NextStepBar>
    <p v-if="action.hasErrors && !leaving" role="alert" class="pl-banner pl-banner-bad text-sm">{{ Object.values(action.errors).join(' ') }}</p>
    <div class="pl-dossier-grid">
      <div class="grid min-w-0 content-start gap-5">
        <div class="pl-tabs au-tabs flex-wrap" role="group" aria-label="Secções da auditoria">
          <button type="button" class="pl-tab" :aria-pressed="tab === 'checks'" @click="tab = 'checks'">Lista<span class="max-sm:sr-only"> de verificação</span> <span class="pl-num max-sm:sr-only">{{ answered }}/{{ checks.length }}</span></button>
          <button type="button" class="pl-tab" :aria-pressed="tab === 'findings'" @click="follow(current)">Constatações <span class="pl-num max-sm:sr-only">{{ findings.length }}</span></button>
          <button type="button" class="pl-tab" :aria-pressed="tab === 'report'" @click="tab = 'report'">Relatório</button>
        </div>

        <section v-if="tab === 'checks'" class="pl-panel" aria-labelledby="checks-title">
          <header class="pl-panel-head flex-wrap">
            <h2 id="checks-title" class="pl-k">{{ checks.length ? 'Questões' : 'Lista de verificação' }}</h2>
            <div v-if="editable" class="flex flex-wrap gap-1">
              <button type="button" class="ds-table-action" @click="choosing = true"><ListPlus aria-hidden="true" /> Por cláusula</button>
              <button type="button" class="ds-table-action" @click="asking = {}"><Plus aria-hidden="true" /> Questão</button>
            </div>
          </header>
          <div v-if="checks.length" class="au-progress">
            <p class="text-sm" role="status"><strong>{{ answerSummary }}</strong></p>
            <div class="au-bar" aria-hidden="true"><i v-for="item in tally" :key="item.key" :data-tone="item.tone" :style="{ flexGrow: item.count }" /><i v-if="checks.length > answered" :style="{ flexGrow: checks.length - answered }" /></div>
            <div class="flex flex-wrap gap-x-4 gap-y-1" role="group" aria-label="Filtrar por resposta">
              <button type="button" class="au-filter" :aria-pressed="!only" @click="only = null">Todas</button>
              <button v-if="checks.length > answered" type="button" class="au-filter" :aria-pressed="only === 'open'" @click="only = only === 'open' ? null : 'open'">{{ checks.length - answered }} por responder</button>
              <button v-for="item in tally" :key="item.key" type="button" class="au-filter" :aria-pressed="only === item.key" @click="only = only === item.key ? null : item.key">{{ item.count }} {{ item.label.toLowerCase() }}</button>
            </div>
            <BaseInput v-model="search" type="search" aria-label="Procurar na lista de verificação" placeholder="Procurar cláusula, questão ou evidência" />
          </div>
          <section v-for="group in groups" :key="group.clause" :aria-label="group.clause + ' ' + group.subject">
            <h3 class="au-clause"><span v-if="group.clause" class="pl-num">{{ group.clause }}</span> {{ group.subject }}</h3>
            <ul class="divide-y divide-[var(--pl-line)]"><AuditQuestion v-for="check in group.checks" :key="check.id" :check="check" :editable="editable" @edit="asking = $event" @answer="answer" @follow="follow" /></ul>
          </section>
          <div v-if="!groups.length" class="grid justify-items-start gap-2 p-5 text-sm">
            <template v-if="checks.length"><p>Nenhuma questão corresponde à pesquisa.</p><button type="button" class="ds-link" @click="clearFilters">Limpar filtros</button></template>
            <template v-else><p class="font-semibold">Ainda sem questões.</p><p v-if="editable" class="text-[var(--pl-muted)]">Comece pelas cláusulas que esta auditoria cobre ou escreva uma questão.</p></template>
          </div>
        </section>

        <section v-else-if="tab === 'findings'" class="grid min-w-0 gap-4" aria-label="Seguimento das constatações">
          <p v-if="findings.length" class="text-sm" role="status"><strong>{{ findings.length - pending.length }} de {{ findings.length }}</strong> com seguimento concluído</p>
          <p v-else class="pl-panel p-5 text-sm">As observações, oportunidades de melhoria e não conformidades aparecem aqui assim que guardar a resposta.</p>
          <AuditFinding v-for="check in findings" :key="check.id" :audit="audit" :check="check" :quality-documents="findingDocuments[check.id]" :competence="findingTraining[check.id]" :equipment="findingEquipment[check.id]" :expanded="current === check.id" :decisions="reviewDecisions.filter(row => row.source_id === check.id)" :linked-improvements="linkedImprovements" :linked-risks="linkedRisks.filter(row => row.source_id === check.id)"
            :can-manage="canManage" :represents-area="representsArea" :can-link="canLink" :can-open-risk="canOpenRisk" :can-open-non-conformity="canOpenNonConformity"
            @toggle="current = current === check.id ? null : check.id" @work="task = { check, operation: $event }" />
        </section>

        <section v-else class="pl-panel" aria-labelledby="report-title">
          <header class="pl-panel-head"><h2 id="report-title" class="pl-k">Relatório de auditoria</h2><span class="pl-num text-xs">{{ audit.reference }}</span></header>
          <div class="grid gap-5 p-5 text-sm">
            <dl class="grid gap-2"><div v-for="item in tally" :key="item.key" class="flex items-center justify-between gap-2"><dt>{{ item.label }}</dt><dd class="pl-num">{{ item.count }}</dd></div></dl>
            <p v-if="audit.closed_at">Rev. {{ previousReports.length }} · Encerrado por {{ audit.closed_by }} · {{ formatDate(audit.closed_at, true) }}</p>
            <p v-if="audit.conclusion" class="whitespace-pre-line wrap-anywhere"><strong class="mb-1 block">{{ audit.closed_at ? 'Conclusão' : 'Conclusão em revisão' }}</strong>{{ audit.conclusion }}</p>
            <p v-if="audit.strengths" class="whitespace-pre-line wrap-anywhere"><strong class="mb-1 block">Pontos fortes</strong>{{ audit.strengths }}</p>
            <details v-if="previousReports.length" class="grid gap-3 border-t border-[var(--pl-line)] pt-3">
              <summary class="cursor-pointer font-semibold">Conclusões anteriores · {{ previousReports.length }}</summary>
              <article v-for="report in [...previousReports].reverse()" :key="report.revision" class="mt-3 grid gap-2 border-l-2 border-[var(--pl-line-strong)] pl-3 wrap-anywhere">
                <strong>Rev. {{ report.revision }} · {{ formatDate(report.closed_at, true) }}</strong>
                <p class="whitespace-pre-line">{{ report.conclusion }}</p>
                <p v-if="report.strengths" class="whitespace-pre-line">Pontos fortes · {{ report.strengths }}</p>
                <p class="text-xs text-[var(--pl-muted)]">{{ report.decision }} · {{ report.reopened_by }} · {{ formatDate(report.reopened_at, true) }}</p>
              </article>
            </details>
            <template v-if="editable">
              <p v-if="step?.actions.includes('close')">A lista está completa e as respostas não conformes têm um dossier associado.</p>
              <p v-else>{{ step?.text }}</p>
            </template>
            <button v-if="pending.length" type="button" class="ds-link justify-self-start text-left" @click="follow()">{{ pending.length }} por acompanhar mesmo após o encerramento do relatório</button>
            <p v-else-if="findings.length" class="font-medium">Todas as constatações têm seguimento concluído.</p>
          </div>
        </section>
      </div>

      <aside class="grid min-w-0 content-start gap-6">
        <section class="grid gap-3 text-sm">
          <h2 class="pl-k">Plano de auditoria</h2>
          <dl class="pl-facts"><div v-for="[label, value] in facts" :key="label" class="pl-fact"><dt>{{ label }}</dt><dd class="wrap-anywhere">{{ value || 'Não registado' }}</dd></div></dl>
          <p v-if="audit.scope && audit.objectives" class="whitespace-pre-line wrap-anywhere"><strong class="mb-1 block">Âmbito</strong>{{ audit.scope }}</p>
          <p v-if="audit.agenda" class="whitespace-pre-line wrap-anywhere"><strong class="mb-1 block">Programa de trabalho</strong>{{ audit.agenda }}</p>
        </section>
        <LinkedDocuments :panel="qualityDocuments" />
        <section v-if="history.length" class="pl-panel" aria-labelledby="history-title">
          <header class="pl-panel-head"><h2 id="history-title" class="pl-k">Histórico da auditoria</h2></header>
          <ol class="pl-history"><li v-for="entry in history" :key="entry.id"><h3>{{ entry.description }}</h3><p class="text-xs text-[var(--pl-muted)]">{{ entry.by || 'Sistema' }} · <time class="pl-num" :datetime="entry.at">{{ formatDate(entry.at, true) }}</time></p></li></ol>
        </section>
        <button v-if="editable && !findings.length" type="button" class="ds-button ds-button-ghost justify-self-start" @click="action.clearErrors(); leaving = audit.status === 'planned' && !answered && !qualityDocuments?.entries.some(row => !row.outcome) ? 'destroy' : 'cancel'">{{ audit.status === 'planned' && !answered && !qualityDocuments?.entries.some(row => !row.outcome) ? 'Retirar do programa' : 'Cancelar auditoria' }}</button>
        <button v-if="canManage && !representsArea && audit.status === 'closed'" type="button" class="ds-button ds-button-ghost justify-self-start" :disabled="action.processing" @click="run.reopen">Reabrir auditoria</button>
      </aside>
    </div>

    <AuditForm v-if="editPlan" :audit="editPlan" :lab-id="audit.lab_id" :kinds="kinds" :people="people" :departments="departments" :schedule="schedule" :clauses="clauses" @closed="editPlan = null" />
    <CheckForm v-if="asking" :key="asking.id ?? 'new'" :check="asking" :audit="audit" @closed="asking = null" @saved="clearFilters" />
    <AuditAnswer v-if="answering" :key="answering.check.id" :audit="audit" :check="answering.check" :initial="answering.initial" :previous="answering.previous" :next="next" @closed="answering = null" @saved="saved" />
    <AuditFollowUpForm v-if="task" :audit="audit" :operation="task.operation" :check="task.check" :reviewers="reviewers" :cases="nonConformities" @closed="task = null" @saved="savedReview" />
    <FormPanel v-if="choosing" :form="starter" title="Questões por cláusula" save="Acrescentar" :general="['context_lab_id', 'audit', 'history']" @submit="addStarter" @closed="choosing = false">
      <ClausePicker v-model="starter.clauses" :clauses="clauses" :error="starter.errors.clauses" />
    </FormPanel>
    <FormPanel v-if="closing" :form="closure" title="Encerrar relatório" save="Encerrar relatório" :general="['revision', 'context_lab_id', 'history', 'audit']" @submit="conclude" @closed="closing = false">
      <p class="text-sm">{{ answerSummary }} · {{ counted(findings.length, 'constatação', 'constatações') }}</p>
      <p v-if="pending.length" class="pl-banner text-sm">O seguimento continua para {{ pending.length }} {{ pending.length === 1 ? 'constatação' : 'constatações' }}. A lista e a conclusão ficam fechadas.</p>
      <BaseTextarea v-model="closure.conclusion" label="Conclusão" :rows="5" maxlength="10000" required placeholder="Em que medida os critérios e os objectivos foram cumpridos?" :error="closure.errors.conclusion" />
      <BaseTextarea v-model="closure.strengths" label="Pontos fortes" :rows="3" maxlength="10000" :error="closure.errors.strengths" />
    </FormPanel>
    <ConfirmDialog v-if="leaving" :title="confirm[leaving][0]" :description="confirm[leaving][1]" :confirm="action.processing ? 'Um momento…' : confirm[leaving][2]"
      :variant="leaving === 'destroy' ? 'danger' : 'warning'" :disabled="action.processing" keep-open-on-confirm @confirmed="leave" @canceled="leaving = null; action.resetAndClearErrors()">
      <BaseTextarea v-if="needsReason" v-model="action.reason" @update:model-value="action.clearErrors('reason')" :label="leaving === 'cancel' ? 'Motivo' : 'Motivo da revisão'" :rows="2" maxlength="1000" required :error="action.errors.reason" />
      <p v-if="action.hasErrors && !action.errors.reason" class="ds-field-error" role="alert">{{ Object.values(action.errors).join(' ') }}</p>
    </ConfirmDialog>
  </div>
</template>

<style scoped>
.au-progress { display: grid; gap: 10px; border-bottom: 1px solid var(--pl-line); padding: 16px 20px; }
.au-bar { display: flex; height: 10px; gap: 1px; background: var(--pl-bg); }
.au-bar > i { background: var(--pl-layer); }
.au-bar > [data-tone='ok'] { background: var(--pl-ok); }
.au-bar > [data-tone='bad'] { background: var(--pl-bad); }
.au-bar > [data-tone='wait'] { background: color-mix(in srgb, var(--pl-bad) 45%, var(--pl-bg)); }
.au-bar > [data-tone='run'] { background: var(--pl-accent); }
.au-bar > [data-tone='neutral'] { background: var(--pl-faint); }
.au-filter { min-height: 28px; color: var(--pl-muted); font-size: var(--type-caption); }
.au-filter:hover { color: var(--pl-fg); }
.au-filter[aria-pressed='true'] { color: var(--pl-accent-text); text-decoration: underline; text-underline-offset: 4px; }
.au-clause { display: flex; gap: 12px; background: var(--pl-layer); padding: 10px 20px; font-size: var(--type-body); font-weight: 600; }
.au-clause > .pl-num { min-width: 34px; color: var(--pl-muted); font-weight: 500; }
@media (max-width: 639px) {
  .au-tabs { justify-content: space-between; gap: 0; }
  .au-tabs .pl-tab { padding-inline: 5px; font-size: var(--type-caption); }
}
</style>
