<script setup>
import { computed, ref } from 'vue'
import { useForm } from '@inertiajs/vue3'
import { FileDown, ListPlus, Pencil, Plus } from '@lucide/vue'
import Layout from '@/Shared/Layouts/Layout.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import NextStepBar from '@/Components/plano/NextStepBar.vue'
import FormPanel from '@/Components/plano/FormPanel.vue'
import ConfirmDialog from '@/Components/confirm-dialog.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import AuditForm from './partials/AuditForm.vue'
import AuditQuestion from './partials/AuditQuestion.vue'
import CheckForm from './partials/CheckForm.vue'
import ClausePicker from './partials/ClausePicker.vue'
import { answers, auditState, auditStep, byClause } from '@/Support/audits.mjs'
import { formatDate, laboratoryDate } from '@/Utils/presentation.mjs'

defineOptions({ layout: Layout })

const props = defineProps({
  audit: { type: Object, required: true },
  checks: { type: Array, required: true },
  history: { type: Array, default: () => [] },
  kinds: { type: Object, required: true },
  clauses: { type: Array, required: true },
  people: { type: Array, default: () => [] },
  departments: { type: Array, default: () => [] },
  nonConformities: { type: Array, default: () => [] },
  canManage: Boolean,
  canOpenNonConformity: Boolean,
  canOpenRisk: Boolean,
})
const open = computed(() => ['planned', 'in_progress'].includes(props.audit.status))
const editable = computed(() => props.canManage && open.value)
const only = ref(null)
const groups = computed(() => byClause(props.checks.filter(check => !only.value || (only.value === 'open' ? !check.verdict : check.verdict === only.value)), props.clauses))
const answered = computed(() => props.checks.filter(check => check.verdict).length)
const tally = computed(() => Object.entries(answers).map(([key, answer]) => ({ key, ...answer, count: props.checks.filter(check => check.verdict === key).length })).filter(item => item.count))
const step = computed(() => auditStep(props.audit, props.checks, laboratoryDate()))

const editing = ref(false)
const asking = ref(null)
const starter = useForm({ clauses: [] })
const choosing = ref(false)
const addStarter = () => starter.transform(data => ({ ...data, context_lab_id: props.audit.lab_id })).post(route('internal-audits.checks.starter', props.audit.id), { preserveScroll: true, onSuccess: () => { choosing.value = false; starter.reset() } })

const closing = ref(false)
const closure = useForm({ conclusion: props.audit.conclusion ?? '', strengths: props.audit.strengths ?? '' })
const context = data => ({ ...data, context_lab_id: props.audit.lab_id, revision: props.audit.revision })
const conclude = () => closure.transform(context).post(route('internal-audits.close', props.audit.id), { preserveScroll: true, onSuccess: () => { closing.value = false } })

const action = useForm({ reason: '' })
const leaving = ref(null)
const send = name => action.transform(context).post(route(`internal-audits.${name}`, props.audit.id), { preserveScroll: true, onSuccess: () => { leaving.value = null } })
const leave = () => (leaving.value === 'cancel' ? send('cancel') : action.transform(context).delete(route('internal-audits.destroy', props.audit.id)))
const run = { start: () => send('start'), reopen: () => send('reopen'), close: () => { closing.value = true }, starter: () => { choosing.value = true }, edit: () => { editing.value = true } }
const labels = { start: 'Iniciar', reopen: 'Reabrir', close: 'Encerrar', starter: 'Preparar a lista', edit: 'Escolher auditor' }
const facts = computed(() => [
  ['Tipo', props.kinds[props.audit.kind]], ['Critérios', props.audit.criteria], ['Datas previstas', props.audit.planned_from === props.audit.planned_until ? formatDate(props.audit.planned_from) : `${formatDate(props.audit.planned_from)} a ${formatDate(props.audit.planned_until)}`],
  ['Coordenação', props.audit.lead], ...(props.audit.auditors.length ? [['Outros auditores', props.audit.auditors.join(', ')]] : []), ['Área', props.audit.department], ['Responde pela área', props.audit.auditee],
  ...(props.audit.started_at ? [['Iniciada', formatDate(props.audit.started_at)]] : []), ...(props.audit.closed_at ? [['Encerrada', `${formatDate(props.audit.closed_at)}, ${props.audit.closed_by || 'pessoa removida'}`]] : []),
])
</script>

<template>
  <div class="pl-page space-y-6" data-template="dossier">
    <PageHeader :title="audit.title" :trail="[{ title: 'Auditorias internas', url: route('internal-audits.index') }, { title: audit.reference }]" :lede="audit.scope || ''">
      <template #badges><StatusChip :tone="auditState(audit).tone">{{ auditState(audit).label }}</StatusChip></template>
      <template #actions>
        <a :href="route('internal-audits.pdf', audit.id)" class="ds-button ds-button-secondary"><FileDown aria-hidden="true" class="size-4" /> {{ audit.status === 'closed' ? 'Relatório' : 'Plano' }}</a>
        <button v-if="editable" type="button" class="ds-button ds-button-secondary" @click="editing = true"><Pencil aria-hidden="true" class="size-4" /> Editar</button>
      </template>
    </PageHeader>
    <NextStepBar v-if="step" label="A seguir">{{ step.text }}<template v-if="canManage && step.actions.length" #actions><button v-for="name in step.actions" :key="name" type="button" class="ds-button ds-button-primary" :disabled="action.processing" @click="run[name]()">{{ labels[name] }}</button></template></NextStepBar>
    <p v-if="action.hasErrors && !leaving" role="alert" class="pl-banner pl-banner-bad text-sm">{{ Object.values(action.errors).join(' ') }}</p>

    <div class="pl-dossier-grid">
      <div class="grid min-w-0 content-start gap-8">
        <section v-if="audit.conclusion || audit.strengths" class="pl-panel" aria-labelledby="conclusion-title"><header class="pl-panel-head"><h2 id="conclusion-title" class="pl-k">Conclusão</h2></header><div class="grid gap-4 p-5 text-sm whitespace-pre-line"><p>{{ audit.conclusion }}</p><p v-if="audit.strengths"><strong class="block">Pontos fortes</strong>{{ audit.strengths }}</p></div></section>
        <section class="pl-panel" aria-labelledby="checks-title">
          <header class="pl-panel-head"><h2 id="checks-title" class="pl-k">Lista de verificação</h2><span v-if="editable" class="flex gap-1"><button type="button" class="ds-table-action" @click="choosing = true"><ListPlus aria-hidden="true" /> Por cláusula</button><button type="button" class="ds-table-action" @click="asking = {}"><Plus aria-hidden="true" /> Questão</button></span></header>
          <div v-if="checks.length" class="au-progress">
            <p class="text-sm"><strong>{{ answered }} de {{ checks.length }}</strong> questões respondidas</p>
            <div class="au-bar" aria-hidden="true"><i v-for="item in tally" :key="item.key" :data-tone="item.tone" :style="{ flexGrow: item.count }" /><i v-if="checks.length > answered" :style="{ flexGrow: checks.length - answered }" /></div>
            <div class="flex flex-wrap gap-x-4 gap-y-1" role="group" aria-label="Mostrar só"><button v-if="checks.length > answered" type="button" class="au-filter" :aria-pressed="only === 'open'" @click="only = only === 'open' ? null : 'open'">{{ checks.length - answered }} por responder</button><button v-for="item in tally" :key="item.key" type="button" class="au-filter" :aria-pressed="only === item.key" @click="only = only === item.key ? null : item.key">{{ item.count }} {{ item.label.toLowerCase() }}</button></div>
          </div>
          <section v-for="group in groups" :key="group.clause" :aria-label="`${group.clause} ${group.subject}`"><h3 class="au-clause"><span class="pl-num">{{ group.clause }}</span> {{ group.subject }}</h3><ul><AuditQuestion v-for="check in group.checks" :key="check.id" :check="check" :audit="audit" :editable="editable" :can-open-non-conformity="canOpenNonConformity" :can-open-risk="canOpenRisk" @edit="asking = $event" /></ul></section>
          <div v-if="!checks.length" class="grid justify-items-start gap-2 p-5 text-sm"><p class="font-semibold">Ainda sem questões.</p><p class="text-[var(--pl-muted)]">Comece pelas cláusulas que esta auditoria cobre.</p></div>
        </section>
      </div>
      <aside class="grid min-w-0 content-start gap-6">
        <dl class="pl-facts"><div v-for="[label, value] in facts" :key="label" class="pl-fact"><dt>{{ label }}</dt><dd>{{ value || 'Não registado' }}</dd></div></dl>
        <section v-if="history.length" class="pl-panel" aria-labelledby="history-title"><header class="pl-panel-head"><h2 id="history-title" class="pl-k">Histórico</h2></header><ol class="pl-history"><li v-for="entry in history" :key="entry.id"><h3>{{ entry.description }}</h3><p class="text-xs text-[var(--pl-muted)]">{{ entry.by || 'Sistema' }} · <time class="pl-num" :datetime="entry.at">{{ formatDate(entry.at, true) }}</time></p></li></ol></section>
        <button v-if="editable" type="button" class="ds-button ds-button-ghost justify-self-start" @click="action.clearErrors(); leaving = audit.status === 'planned' && !answered ? 'destroy' : 'cancel'">{{ audit.status === 'planned' && !answered ? 'Retirar do programa' : 'Cancelar auditoria' }}</button>
        <button v-if="canManage && audit.status === 'closed'" type="button" class="ds-button ds-button-ghost justify-self-start" :disabled="action.processing" @click="send('reopen')">Reabrir auditoria</button>
      </aside>
    </div>

    <AuditForm v-if="editing" :audit="audit" :lab-id="audit.lab_id" :kinds="kinds" :people="people" :departments="departments" @closed="editing = false" />
    <CheckForm v-if="asking" :key="asking.id ?? 'new'" :check="asking" :audit="audit" :non-conformities="nonConformities" @closed="asking = null" />
    <FormPanel v-if="choosing" :form="starter" title="Questões por cláusula" save="Acrescentar" :general="['context_lab_id', 'audit']" @submit="addStarter" @closed="choosing = false"><ClausePicker v-model="starter.clauses" :clauses="clauses" :error="starter.errors.clauses" /></FormPanel>
    <FormPanel v-if="closing" :form="closure" title="Encerrar auditoria" save="Encerrar" :general="['revision', 'context_lab_id', 'history', 'audit']" @submit="conclude" @closed="closing = false"><BaseTextarea v-model="closure.conclusion" label="Conclusão" :rows="5" maxlength="10000" required placeholder="O sistema cumpre? Está a ser aplicado e mantido?" :error="closure.errors.conclusion" /><BaseTextarea v-model="closure.strengths" label="Pontos fortes" :rows="3" maxlength="10000" :error="closure.errors.strengths" /></FormPanel>
    <ConfirmDialog v-if="leaving" :title="leaving === 'cancel' ? 'Cancelar a auditoria?' : 'Retirar do programa?'" :description="leaving === 'cancel' ? 'Fica no programa como cancelada, com o motivo.' : 'A auditoria ainda não começou e deixa de aparecer no programa.'" :confirm="action.processing ? 'Um momento…' : leaving === 'cancel' ? 'Cancelar auditoria' : 'Retirar'" :disabled="action.processing || (leaving === 'cancel' && !action.reason.trim())" keep-open-on-confirm @confirmed="leave" @canceled="leaving = null"><BaseTextarea v-if="leaving === 'cancel'" v-model="action.reason" label="Motivo" :rows="2" maxlength="1000" :error="action.errors.reason" /><p v-if="action.errors.audit || action.errors.revision" class="ds-field-error" role="alert">{{ action.errors.audit || action.errors.revision }}</p></ConfirmDialog>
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
</style>
