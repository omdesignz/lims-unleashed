<script setup>
import { computed, nextTick, ref, watch } from 'vue'
import { Head, Link, router, useForm } from '@inertiajs/vue3'
import { FileDown, SquarePen, TriangleAlert, Upload } from '@lucide/vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import ConfirmDialog from '@/Components/confirm-dialog.vue'
import Journey from '@/Components/plano/Journey.vue'
import NextStepBar from '@/Components/plano/NextStepBar.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import ProficiencyRoster from '@/Components/ProficiencyRoster.vue'
import SlideOver from '@/Components/slide-over.vue'
import { usePermission } from '@/Composables/usePermissions'
import Layout from '@/Shared/Layouts/Layout.vue'
import { stageOf, stages as ncStages } from '@/Support/nonConformity.mjs'
import { counted, formatDate } from '@/Utils/presentation.mjs'
import { alerts, deadlineLabel, evaluation, outcomes, outcomeTones, ownDraft, ownIndex, roundLabels, roundPayload, scoring, showScore, stageOrder, stages } from '@/Utils/proficiencyRound.mjs'
import FollowUp from './partials/FollowUp.vue'
import OwnResults from './partials/OwnResults.vue'
import ParticipantGrid from './partials/ParticipantGrid.vue'
import ProgrammeForm from './partials/ProgrammeForm.vue'
import RankedScores from './partials/RankedScores.vue'
import RoundSample from './partials/RoundSample.vue'
import ScoreTrend from './partials/ScoreTrend.vue'
import StageForm from './partials/StageForm.vue'

defineOptions({ layout: Layout })
const props = defineProps({
  test: { type: Object, required: true },
  charts: { type: Object, default: () => ({}) },
  trend: { type: Array, default: () => [] },
  laboratory: { type: String, default: '' },
  history: { type: Array, default: () => [] },
  nonConformities: { type: Array, default: () => [] },
  followUp: { type: Object, required: true },
  sample: { type: Object, default: null },
  milestones: { type: Array, default: () => [] },
  conditions: { type: Object, default: () => ({}) },
  canEdit: { type: Boolean, default: false },
})
const { hasPermission } = usePermission()

// --- Results -----------------------------------------------------------------
const form = useForm(ownDraft(props.test, props.laboratory))
const verdict = computed(() => evaluation(form, props.test.role))
// The round's own score is the farthest result; it is only typed where no result has one.
form.transform(data => roundPayload({ ...data, z_score: verdict.value.worst ? Math.max(-10, Math.min(10, verdict.value.worst.score)) : data.z_score }))
const own = computed(() => ownIndex(form.participants, props.test.role))
const organises = computed(() => props.test.role === 'organizer')
// A closed round is evidence: it is read, and changed only after being reopened.
const writable = computed(() => props.canEdit && props.test.status !== 'closed')
const importInput = ref(null)
const importForm = useForm({ file: null, revision: props.test.revision })
const moving = ref(null)
const busy = computed(() => form.processing || importForm.processing)
const error = computed(() => [importForm, form].flatMap(source => Object.values(source.errors))[0])
const notice = ref(null)
const roster = ref(false)
const editing = ref(false)

function refresh() {
  form.defaults(ownDraft(props.test, props.laboratory))
  form.resetAndClearErrors()
  importForm.clearErrors()
  importForm.revision = props.test.revision
}
// Details, stage and sample are saved on their own; either way the results start from the saved version again.
watch(() => props.test.revision, () => nextTick(refresh))

const showError = () => nextTick(() => notice.value?.focus())

function submit() {
  if (!writable.value || form.conflict || busy.value || !form.isDirty) return
  importForm.clearErrors()
  form.put(route('proficiency_tests.results.update', props.test.id), {
    preserveScroll: true,
    onSuccess: refresh,
    onError: showError,
    onNetworkError: () => form.setError('request', 'Ligação interrompida. O rascunho foi preservado.'),
    onHttpException: () => form.setError('request', 'Não foi possível guardar os resultados.'),
  })
}

function importResults() {
  if (!writable.value || form.isDirty || form.conflict || busy.value || !importForm.file) return
  importForm.post(route('proficiency_tests.results.import', props.test.id), {
    forceFormData: true,
    preserveScroll: true,
    onSuccess: refresh,
    onError: showError,
    onNetworkError: () => importForm.setError('file', 'Ligação interrompida. Verifique a ronda antes de reenviar.'),
    onHttpException: () => importForm.setError('file', 'Não foi possível importar a folha de resultados.'),
    onFinish: () => { importForm.file = null },
  })
}

const claim = index => form.participants.forEach((person, position) => { person.own = position === index })

// --- Stages ------------------------------------------------------------------
const stage = computed(() => stages[props.test.status] ?? stages.planned)
const position = computed(() => Math.max(0, stageOrder.indexOf(props.test.status)))
const days = { planned: () => props.test.enrollment_deadline_at, in_progress: () => props.test.scheduled_at ?? props.test.date, completed: () => props.test.submission_deadline_at, closed: () => props.test.closed_at }
const hints = { planned: 'Inscrição até', in_progress: 'Amostra', completed: 'Enviar até', closed: 'Fechada em' }
// What happened wins over what was planned.
const reached = key => props.milestones.find(milestone => milestone.status === key && milestone.from !== null)
const steps = computed(() => stageOrder.map((key, index) => {
  const done = index <= position.value ? reached(key) : null
  const day = done?.on ?? days[key]?.()
  return { label: stages[key].label, state: index < position.value || props.test.status === 'closed' ? 'done' : index === position.value ? 'current' : 'todo', title: stages[key].note, note: day ? (done ? `${formatDate(day)}, ${done.by}` : `${hints[key]} ${formatDate(day)}`) : '' }
}))
const evidence = computed(() => props.milestones.filter(milestone => milestone.note || milestone.condition || milestone.reason || milestone.files.length))
const failed = computed(() => ['questionable', 'unsatisfactory'].includes(form.outcome))
const blocked = computed(() => {
  if (form.isDirty) return 'Guarde os resultados antes de mudar de etapa.'
  if (stage.value.next === 'reviewed' && form.outcome === 'pending') return 'Falta o resultado global da ronda.'
  if (stage.value.next === 'closed' && props.followUp.closing) return props.followUp.closing
  return ''
})
const treating = computed(() => props.followUp.rows.length > 0)

const late = computed(() => props.test.deadline_state === 'overdue' && ['planned', 'in_progress'].includes(props.test.status))
const warned = computed(() => props.trend.filter(parameter => parameter.alert))
const facts = computed(() => [
  ['Provedor', props.test.provider_name],
  ['Tipo', roundLabels[props.test.scheme_type]],
  ['Papel', organises.value ? 'Organizamos' : 'Participamos'],
  ...(props.test.owner ? [['Responsável', props.test.owner]] : []),
  ...(props.test.organizer_name ? [['Organização', props.test.organizer_name]] : []),
  ['Pontuação', scoring[props.test.scoring_method]?.symbol],
  ['Data da ronda', formatDate(props.test.date)],
  ...(props.test.submission_deadline_at ? [['Enviar resultados até', formatDate(props.test.submission_deadline_at)]] : []),
])
</script>

<template>
  <div class="pl-page space-y-6" data-template="dossier">
    <Head :title="test.round_reference || test.name" />
    <PageHeader :trail="[{ title: 'Ensaios de proficiência', url: route('proficiency_tests.index') }, { title: test.round_reference || test.name }]"
      :title="test.name" :lede="[test.provider_name, test.scope].filter(Boolean).join(' · ')">
      <template #badges>
        <StatusChip v-if="test.outcome && test.outcome !== 'pending'" :tone="outcomeTones[test.outcome]">{{ roundLabels[test.outcome] }}</StatusChip>
        <StatusChip v-if="['planned', 'in_progress'].includes(test.status)" :tone="late ? 'bad' : 'neutral'">{{ deadlineLabel(test) }}</StatusChip>
      </template>
      <template #actions>
        <a :href="route('proficiency_tests.results.template', test.id)" class="ds-button ds-button-secondary"><FileDown aria-hidden="true" /> Folha modelo</a>
        <button v-if="writable" type="button" class="ds-button ds-button-secondary" :disabled="busy || form.isDirty || form.conflict"
          :aria-describedby="form.isDirty ? 'round-state' : undefined" @click="importInput.click()">
          <Upload aria-hidden="true" /> {{ importForm.processing ? 'A importar…' : 'Importar' }}
        </button>
        <FileInput v-if="writable" ref="importInput" accept=".xlsx,.xls,.csv,.txt" class="hidden" aria-label="Folha de resultados"
          @change="importForm.file = $event.target.files?.[0] ?? null; $event.target.value = ''" />
        <button v-if="writable" type="button" class="ds-button ds-button-secondary" :disabled="form.isDirty" @click="editing = true"><SquarePen aria-hidden="true" /> Editar</button>
      </template>
    </PageHeader>

    <Journey :steps="steps" label="Percurso da ronda" />

    <p v-if="error" ref="notice" class="ds-alert ds-alert-danger" role="alert" tabindex="-1">{{ error }}</p>
    <p v-if="form.conflict" role="alert" class="pl-banner pl-banner-bad text-sm">Há resultados repetidos para o mesmo participante e parâmetro. Peça a revisão do histórico antes de editar.</p>
    <div v-if="!organises && own < 0 && writable" class="pl-banner pl-banner-warn grid justify-items-start gap-3 p-5 text-sm">
      <p><strong>Qual destes é o nosso laboratório?</strong> Só com essa indicação a ronda entra na evolução dos parâmetros.</p>
      <div class="flex flex-wrap gap-2"><button v-for="(person, index) in form.participants" :key="index" type="button" class="ds-chip" @click="claim(index)">{{ person.name || person.code }}</button></div>
    </div>

    <div class="pl-dossier-grid">
      <div class="grid min-w-0 content-start gap-8">
        <form class="min-w-0" @submit.prevent="submit">
          <fieldset :disabled="!writable || busy" class="grid min-w-0 gap-8">
            <legend class="sr-only">Resultados e avaliação</legend>
            <OwnResults v-if="own >= 0 && !organises" :form="form" :own="own" :can-edit="writable" :submitted="['completed', 'reviewed'].includes(test.status)" />
            <ParticipantGrid v-else :form="form" :can-edit="writable" @roster="roster = true" />

            <section class="pl-panel" aria-labelledby="evaluation-title">
              <header class="pl-panel-head">
                <h2 id="evaluation-title" class="pl-k">Avaliação da ronda</h2>
                <span v-if="verdict.total" class="text-sm text-[var(--pl-muted)]">{{ verdict.waiting ? `Faltam ${verdict.waiting} de ${verdict.total}` : counted(verdict.total, 'resultado avaliado', 'resultados avaliados') }}</span>
              </header>
              <div class="grid gap-6 p-5">
                <div class="grid gap-2">
                  <span id="outcome-label" class="ds-field-label">Resultado global</span>
                  <div class="pl-segmented justify-self-start" role="group" aria-labelledby="outcome-label">
                    <button v-for="value in outcomes" :key="value" type="button" :aria-pressed="form.outcome === value" @click="form.outcome = value">{{ roundLabels[value] }}</button>
                  </div>
                  <p v-if="verdict.suggested !== 'pending' && verdict.suggested !== form.outcome" class="text-sm">
                    Os resultados apontam para <strong>{{ roundLabels[verdict.suggested].toLowerCase() }}</strong><template v-if="verdict.worst"> ({{ verdict.worst.name }}, {{ scoring[form.scoring_method].symbol }} {{ showScore(verdict.worst.score) }})</template>.
                    <button type="button" class="ds-link" @click="form.outcome = verdict.suggested">Usar</button>
                  </p>
                  <p v-if="form.errors.outcome" class="ds-field-error" role="alert">{{ form.errors.outcome }}</p>
                </div>
                <BaseInput v-if="!verdict.worst" v-model="form.z_score" class="max-w-52" label="z-score global" inputmode="decimal" :error="form.errors.z_score" />
                <BaseTextarea v-if="organises || test.corrective_actions" v-model="form.corrective_actions" :label="organises && failed ? 'O que foi feito *' : 'O que foi feito'" hint="Causa encontrada, correcção e como se confirmou que resultou." :rows="3" maxlength="2000" :error="form.errors.corrective_actions" />
                <BaseTextarea v-model="form.notes" label="Notas e evidências" :rows="2" maxlength="2000" :error="form.errors.notes" />
                <div v-if="organises && failed && !treating && hasPermission('add_occurrences')" class="flex flex-wrap items-center gap-3 text-sm">
                  <Link :href="route('vap_non_conformities.create', { proficiency_test: test.id })" class="ds-button ds-button-secondary"><TriangleAlert aria-hidden="true" /> Abrir não conformidade</Link>
                </div>
              </div>
            </section>
          </fieldset>
        </form>
        <FollowUp v-if="treating" :round="test" :follow-up="followUp" :held="form.isDirty" />
      </div>

      <aside class="grid content-start gap-8">
        <RoundSample v-if="!organises" :round="test" :sample="sample" :can="followUp.can" :held="form.isDirty" />
        <section v-if="trend.length" class="pl-panel" aria-labelledby="trend-title">
          <header class="pl-panel-head"><h2 id="trend-title" class="pl-k">Nas últimas rondas</h2></header>
          <ul>
            <li v-for="parameter in trend" :key="parameter.name" class="grid gap-2 border-b border-[var(--pl-line)] p-4 text-sm last:border-b-0">
              <div class="flex items-baseline justify-between gap-3"><strong>{{ parameter.name }}</strong><span class="text-xs text-[var(--pl-muted)]">{{ counted(parameter.participations, 'ronda', 'rondas') }}</span></div>
              <ScoreTrend :rounds="parameter.rounds" :name="parameter.name" />
              <p v-if="parameter.alert" class="text-xs" :class="alerts[parameter.alert].tone === 'bad' ? 'text-[var(--pl-bad)]' : 'text-[var(--pl-warn)]'">{{ alerts[parameter.alert].label }}</p>
            </li>
          </ul>
          <p v-if="warned.length" class="border-t border-[var(--pl-line)] p-4 text-xs text-[var(--pl-muted)]">{{ alerts[warned[0].alert].text }}</p>
        </section>

        <section class="pl-panel" aria-labelledby="facts-title">
          <header class="pl-panel-head"><h2 id="facts-title" class="pl-k">Dados</h2></header>
          <dl class="pl-facts"><div v-for="[label, value] in facts" :key="label" class="pl-fact"><dt>{{ label }}</dt><dd>{{ value || '—' }}</dd></div></dl>
        </section>

        <section v-if="evidence.length" class="pl-panel" aria-labelledby="evidence-title">
          <header class="pl-panel-head"><h2 id="evidence-title" class="pl-k">Etapas</h2></header>
          <ol class="pl-history">
            <li v-for="milestone in evidence" :key="milestone.at" class="grid gap-1 text-sm">
              <h3>{{ milestone.label }}</h3>
              <p class="text-xs text-[var(--pl-muted)]">{{ milestone.by }} · <time class="pl-num" :datetime="milestone.on">{{ formatDate(milestone.on) }}</time></p>
              <p v-if="milestone.condition">Amostra: {{ milestone.condition.toLowerCase() }}</p>
              <p v-if="milestone.reason || milestone.note" class="whitespace-pre-line wrap-anywhere">{{ milestone.reason || milestone.note }}</p>
              <a v-for="file in milestone.files" :key="file.id" :href="route('proficiency_tests.evidence', [test.id, file.id])" class="ds-link inline-flex min-w-0 items-center gap-1 wrap-anywhere"><FileDown aria-hidden="true" class="size-4 shrink-0" /> {{ file.name }}</a>
            </li>
          </ol>
        </section>

        <section v-if="nonConformities.length" class="pl-panel" aria-labelledby="nc-title">
          <header class="pl-panel-head"><h2 id="nc-title" class="pl-k">Outras não conformidades que a citam</h2></header>
          <ul>
            <li v-for="record in nonConformities" :key="record.id" class="grid gap-1 border-b border-[var(--pl-line)] px-4 py-3 text-sm last:border-b-0">
              <Link :href="route('vap_non_conformities.show', record.id)" class="font-medium hover:text-[var(--pl-accent-text)]">{{ record.title }}</Link>
              <span class="flex items-center justify-between gap-3 text-xs text-[var(--pl-muted)]"><span class="pl-num">{{ record.nc_number }}</span><StatusChip :tone="ncStages[stageOf(record)]?.tone">{{ ncStages[stageOf(record)]?.label }}</StatusChip></span>
            </li>
          </ul>
        </section>

        <section v-if="history.length" class="pl-panel" aria-labelledby="history-title">
          <header class="pl-panel-head"><h2 id="history-title" class="pl-k">Histórico</h2></header>
          <ol class="pl-history"><li v-for="entry in history" :key="entry.id"><h3>{{ entry.description }}</h3><p class="text-xs text-[var(--pl-muted)]">{{ entry.by || 'Sistema' }} · <time class="pl-num" :datetime="entry.at">{{ formatDate(entry.at, true) }}</time></p></li></ol>
        </section>
      </aside>
    </div>

    <RankedScores v-if="organises" :form="form" />

    <NextStepBar v-if="canEdit" :label="form.isDirty ? 'Por guardar' : stage.next ? 'Próximo passo' : 'Fechada'">
      <span id="round-state" role="status">{{ form.isDirty ? 'Há alterações por guardar.' : blocked || stage.text || 'A ronda está fechada e fica como evidência.' }}</span>
      <template #actions>
        <button v-if="form.isDirty" type="button" class="ds-button ds-button-primary" :disabled="busy || form.conflict" @click="submit">{{ form.processing ? 'A guardar…' : 'Guardar resultados' }}</button>
        <template v-else>
          <button v-if="position > 0" type="button" class="ds-button ds-button-secondary" :disabled="busy" @click="moving = stageOrder[position - 1]">{{ test.status === 'closed' ? 'Reabrir' : 'Voltar atrás' }}</button>
          <a v-if="stage.next === 'closed' && treating && blocked" href="#seguimento" class="ds-button ds-button-primary">Ver seguimento</a>
          <button v-else-if="stage.next" type="button" class="ds-button ds-button-primary" :disabled="busy || Boolean(blocked)" @click="moving = stage.next">{{ stage.action }}</button>
        </template>
      </template>
    </NextStepBar>

    <SlideOver v-if="roster" title="Participantes e parâmetros" description="Os resultados já escritos acompanham cada linha, mesmo que mude o código ou o nome." size="wide" @closed="roster = false">
      <template #content><div class="px-6 py-5"><ProficiencyRoster :form="form" :can-edit="writable" /></div></template>
      <template #action_buttons><div class="flex justify-end"><button type="button" class="ds-button ds-button-primary" @click="roster = false">Continuar</button></div></template>
    </SlideOver>
    <ProgrammeForm v-if="editing" :round="test" :team="followUp.team" @close="editing = false" />
    <StageForm v-if="moving" :round="test" :status="moving" :conditions="conditions" @closed="moving = null" />
    <ConfirmDialog v-if="importForm.file" variant="question" title="Importar resultados?" confirm="Importar"
      :description="`A folha ${importForm.file.name} actualiza os valores identificados pelo participante e pelo parâmetro. As restantes linhas são mantidas.`"
      @canceled="importForm.file = null" @confirmed="importResults" />
  </div>
</template>
