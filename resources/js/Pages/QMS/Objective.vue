<script setup>
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import { Head, Link, useForm } from '@inertiajs/vue3'
import { Archive, ChevronDown, FileDown, Pencil, Plus } from '@lucide/vue'
import Layout from '@/Shared/Layouts/Layout.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import PlanoChart from '@/Components/plano/PlanoChart.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import NextStepBar from '@/Components/plano/NextStepBar.vue'
import ConfirmDialog from '@/Components/confirm-dialog.vue'
import LinkedRisks from '@/Components/LinkedRisks.vue'
import ReviewDecisions from '@/Components/ReviewDecisions.vue'
import ObjectiveForm from './partials/ObjectiveForm.vue'
import ObjectiveWorkForm from './partials/ObjectiveWorkForm.vue'
import ObjectivePeriod from './partials/ObjectivePeriod.vue'
import { aim, amount, changeSince, closingStatus, comparison, frequencies, objectiveCycle, objectiveStep, objectiveTone, periodName } from '@/Support/objectives.mjs'
import { reviewErrors } from '@/Support/managementReviews.mjs'
import { formatDate } from '@/Utils/presentation.mjs'

defineOptions({ layout: Layout })

const props = defineProps({
  linkedImprovements: { type: Array, default: () => [] },
  objective: { type: Object, required: true }, track: { type: Array, required: true }, indicators: { type: Array, required: true },
  history: { type: Array, default: () => [] }, people: { type: Array, default: () => [] },
  linkedRisks: { type: Array, default: () => [] }, reviewDecisions: { type: Array, default: () => [] },
  today: { type: String, required: true }, period: { type: String, default: null },
  canManage: Boolean, canWork: Boolean, canLink: Boolean, canOpenCase: Boolean,
})
const active = computed(() => props.objective.status === 'active')
const indicator = computed(() => props.indicators.find(item => item.key === props.objective.source))
const step = computed(() => objectiveStep(props.objective, props.track, props.canManage, props.canWork))
const close = computed(() => closingStatus(props.objective, props.track, props.today))
const name = row => periodName(row.start, props.objective.frequency)
const last = computed(() => props.objective.last)
const current = computed(() => props.track.find(row => !row.closed))
const provisional = computed(() => !last.value && current.value?.value != null)
const recent = computed(() => last.value ?? (provisional.value ? current.value : null))
const selected = ref(props.period || props.objective.focus || props.track.at(-1)?.start)
const view = ref('all')
const filter = row => row.pending || row.stage === 'missing' || row.drift
const outstanding = computed(() => props.track.filter(filter))
const listed = computed(() => [...(view.value === 'all' ? props.track : outstanding.value)].reverse())
const plot = computed(() => props.track.slice(-12))
const points = computed(() => plot.value.flatMap((row, index) => row.value == null ? [] : [{ index, tone: !row.closed ? 'neutral' : row.met ? 'ok' : 'bad' }]))
const references = computed(() => [{ value: props.objective.target, label: 'Meta', tone: 'ok' },
  ...(props.objective.baseline != null && props.objective.baseline !== props.objective.target
    ? [{ value: props.objective.baseline, label: 'Inicial', tone: 'neutral' }] : [])])
const archiveForm = useForm({})
const archiving = ref(false)
const formFor = ref(null)
const work = ref(null)
const fullHistory = ref(false)
const allEvents = computed(() => {
  const events = props.objective.events
  const earlier = props.history.slice(events.length).map(item => ({ ...item, label: item.description, files: [] }))
  return [...events, ...earlier]
})
const displayedEvents = computed(() => fullHistory.value ? allEvents.value : allEvents.value.slice(0, 5))
const canArchive = computed(() => props.canManage && !props.objective.reopen && !props.objective.previous_cycle && !props.objective.next_cycle && (!active.value || !props.objective.locked)
  && !props.linkedImprovements.length && !props.linkedRisks.length && !props.reviewDecisions.length && !props.track.some(row => row.sources.length))
onMounted(revealRequestedPeriod)
watch(() => props.period, revealRequestedPeriod)
function revealRequestedPeriod() {
  const match = props.track.find(row => row.start === props.period)
  if (match) reveal(match)
}
watch(outstanding, rows => { if (!rows.length) view.value = 'all' })
function open(operation, period = null, source = null) {
  if (period) selected.value = period.start
  if (operation === 'edit') formFor.value = props.objective
  else work.value = { operation, period, source }
}
function reveal(row) {
  const found = row || props.track.find(item => item.drift) || outstanding.value[0]
  if (!found) return
  if (!filter(found)) view.value = 'all'
  selected.value = found.start
  nextTick(() => {
    const button = document.getElementById('objective-period-' + found.start)
    button?.focus({ preventScroll: true })
    button?.scrollIntoView({ block: 'center' })
  })
}
function archive() {
  archiveForm.transform(() => ({ context_lab_id: props.objective.lab_id, revision: props.objective.revision }))
    .delete(route('quality-objectives.destroy', props.objective.id), reviewErrors(archiveForm))
}
</script>

<template>
  <div class="pl-page space-y-5 sm:space-y-6" data-template="dossier">
    <Head :title="objective.reference + ' · ' + objective.title" />
    <PageHeader :title="objective.title" :trail="[{ title: 'Objectivos da qualidade', url: route('quality-objectives.index') }, { title: objective.reference }]"
      :lede="[aim(objective), frequencies[objective.frequency].label, objective.owner || 'Por atribuir'].join(' · ')">
      <template #badges><StatusChip :tone="objectiveTone(objective.stage)">{{ objective.label }}</StatusChip></template>
      <template #actions>
        <a :href="route('quality-objectives.report', objective.id)" class="ds-button ds-button-secondary"><FileDown aria-hidden="true" /> Ficha PDF</a>
        <template v-if="canManage">
          <button v-if="active" type="button" class="ds-button ds-button-secondary" @click="open('edit')"><Pencil aria-hidden="true" /> Editar</button>
          <button v-if="active && !close.error && step?.action?.[0] !== 'close'" type="button" class="ds-button ds-button-secondary" @click="open('close')">Encerrar</button>
          <template v-if="!active && !objective.reopen">
            <button type="button" class="ds-button ds-button-secondary" @click="open('reopen')">Reabrir</button>
            <button v-if="!objective.next_cycle" type="button" class="ds-button ds-button-primary" @click="formFor = objectiveCycle(objective, today)"><Plus aria-hidden="true" /> Novo ciclo</button>
          </template>
        </template>
      </template>
    </PageHeader>
    <NextStepBar v-if="step" label="A seguir">
      {{ step.text }}
      <template #actions>
        <button v-if="step.row || objective.reopen" type="button" class="ds-button ds-button-secondary" @click="reveal(step.row)">Ver período</button>
        <button v-if="step.action" type="button" class="ds-button ds-button-primary" @click="open(step.action[0], step.row)">{{ step.action[1] }}</button>
      </template>
    </NextStepBar>
    <div class="pl-dossier-grid">
      <div class="grid min-w-0 content-start gap-6">
        <section v-if="objective.conclusion" class="pl-panel" aria-labelledby="conclusion-title">
          <header class="pl-panel-head"><h2 id="conclusion-title" class="pl-k">Conclusão</h2></header>
          <p class="p-5 text-sm whitespace-pre-line wrap-anywhere">{{ objective.conclusion }}</p>
        </section>
        <section v-if="track.length" class="pl-panel min-w-0" aria-label="Evolução do indicador">
          <div class="ob-metrics">
            <div>
              <p class="pl-k">{{ provisional ? 'Resultado provisório' : recent ? 'Último resultado' : 'Meta por período' }}</p>
              <strong class="pl-num" :class="{ 'text-[var(--pl-bad)]': last?.met === false }">{{ recent ? amount(recent.value, objective.unit) : amount(objective.target, objective.unit) }}</strong>
              <span>{{ recent ? name(recent) + ' · ' + comparison(objective, recent.value) : 'Sem resultado final' }}</span>
            </div>
            <div>
              <p class="pl-k">Cumprimento</p>
              <strong class="pl-num">{{ objective.measured ? objective.met + ' / ' + objective.measured : '—' }}</strong>
              <span>{{ objective.measured ? 'Períodos medidos na meta' : 'Sem medições concluídas' }}</span>
            </div>
            <div v-if="objective.baseline != null">
              <p class="pl-k">{{ recent ? 'Variação' : 'Referência inicial' }}</p>
              <strong class="pl-num">{{ recent ? changeSince(objective, recent.value) : amount(objective.baseline, objective.unit) }}</strong>
              <span v-if="recent">Desde {{ amount(objective.baseline, objective.unit) }}</span>
            </div>
            <div v-else>
              <p class="pl-k">Por medir</p><strong class="pl-num">{{ objective.missing }}</strong><span>Períodos em falta</span>
            </div>
          </div>
          <div v-if="plot.filter(row => row.value != null).length > 1" class="min-w-0 px-3 pt-3 sm:px-5">
            <PlanoChart :kind="plot.length > 2 ? 'line' : 'column'" :label="'Evolução de ' + objective.title" :height="222" :categories="plot.map(name)"
              :series="[{ name: 'Resultado', data: plot.map(row => row.value) }]" :format="value => amount(value, objective.unit)" :reference="references" :points="plot.length > 2 ? points : null" hide-table />
          </div>
          <div v-if="current || track.length > 12" class="flex flex-wrap items-center justify-between gap-2 px-4 py-3 text-xs text-[var(--pl-muted)]">
            <p v-if="track.length > 12">Últimos 12 períodos</p>
            <p v-if="current">{{ name(current) }} · {{ current.value != null ? 'Provisório · ' + amount(current.value, objective.unit) : 'Em curso até ' + formatDate(current.end) }}</p>
            <button v-if="current && canWork && objective.can_measure" type="button" class="ds-link py-1 text-sm" @click="open('measure', current)">
              {{ indicator ? 'Anotar período actual' : current.value == null ? 'Registar período actual' : 'Rever período actual' }}
            </button>
          </div>
        </section>
        <section class="pl-panel min-w-0" aria-labelledby="periods-title">
          <header class="pl-panel-head flex-wrap">
            <h2 id="periods-title" class="pl-k">Períodos · {{ track.length }}</h2>
            <div v-if="outstanding.length" class="pl-segmented" role="group" aria-label="Filtrar períodos">
              <button type="button" :aria-pressed="view === 'all'" @click="view = 'all'">Todos</button>
              <button type="button" :aria-pressed="view === 'pending'" @click="view = 'pending'">Pendentes · {{ outstanding.length }}</button>
            </div>
          </header>
          <ul v-if="track.length" class="divide-y divide-[var(--pl-line)]">
            <li v-for="row in listed" :key="row.start">
              <h3>
                <button :id="'objective-period-' + row.start" type="button" class="ob-period" :aria-expanded="selected === row.start"
                  :aria-controls="selected === row.start ? 'objective-detail-' + row.start : undefined" @click="selected = selected === row.start ? null : row.start">
                  <span class="min-w-0 font-semibold">{{ name(row) }}
                    <span v-if="row.late && (row.pending || row.stage === 'missing')" class="mt-1 block text-xs font-normal text-[var(--pl-bad)]">Em atraso</span>
                  </span>
                  <span class="pl-num min-w-0 text-right wrap-anywhere">{{ amount(row.value, objective.unit) }}</span>
                  <span v-if="row.closed && row.met != null" class="ob-judgment text-xs" :class="row.met ? 'text-[var(--pl-ok)]' : 'text-[var(--pl-bad)]'">{{ row.met ? 'Cumpre' : 'Não cumpre' }}</span>
                  <span v-else class="ob-judgment"></span>
                  <span class="ob-state"><StatusChip v-if="row.stage !== 'met' || row.drift" :tone="row.drift ? 'bad' : objectiveTone(row.stage)">{{ row.drift ? 'Dados alterados' : row.label }}</StatusChip>
                    <span v-else-if="row.note" class="text-xs text-[var(--pl-muted)]">Com nota</span>
                  </span>
                  <ChevronDown aria-hidden="true" class="ob-caret size-4" :class="{ 'rotate-180': selected === row.start }" />
                </button>
              </h3>
              <ObjectivePeriod v-if="selected === row.start" :linked-improvements="linkedImprovements" :id="'objective-detail-' + row.start" :objective="objective" :period="row"
                :can-manage="canManage" :can-work="canWork" :can-link="canLink" :can-open-case="canOpenCase" @open="open" />
            </li>
          </ul>
          <p v-else class="p-5 text-sm text-[var(--pl-muted)]">A primeira medição começa a {{ formatDate(objective.starts_on) }}.</p>
        </section>
      </div>
      <aside class="grid min-w-0 content-start gap-5">
        <section class="pl-panel min-w-0" aria-labelledby="indicator-title">
          <header class="pl-panel-head"><h2 id="indicator-title" class="pl-k">Indicador</h2></header>
          <div class="grid gap-3 p-4 text-sm wrap-anywhere">
            <p class="font-semibold">{{ indicator?.label || 'Registo manual' }} · {{ frequencies[objective.frequency].label }}</p>
            <p v-if="indicator || objective.definition" class="whitespace-pre-line text-[var(--pl-muted)]">{{ indicator?.detail || objective.definition }}</p>
            <p>{{ formatDate(objective.starts_on) }} {{ objective.ends_on ? 'a ' + formatDate(objective.ends_on) : '· Sem data de fim' }}</p>
            <template v-if="objective.plan"><h3 class="pl-k mt-1">Plano</h3><p class="whitespace-pre-line">{{ objective.plan }}</p></template>
            <p v-if="objective.absent" class="text-sm">{{ objective.absent }} {{ objective.absent === 1 ? 'falta de medição justificada' : 'faltas de medição justificadas' }}</p>
            <Link v-if="objective.previous_cycle" :href="objective.previous_cycle.url" class="ds-link">Ciclo anterior · {{ objective.previous_cycle.reference }}</Link>
            <Link v-if="objective.next_cycle" :href="objective.next_cycle.url" class="ds-link">Ciclo seguinte · {{ objective.next_cycle.reference }}</Link>
            <p v-if="active && canManage && close.error" class="border-t border-[var(--pl-line)] pt-3 text-xs text-[var(--pl-muted)]">Para encerrar · {{ close.error }}</p>
          </div>
        </section>
        <LinkedRisks :items="linkedRisks" source-type="quality_objective" :source-id="objective.id" />
        <ReviewDecisions :decisions="reviewDecisions" source-type="quality_objective" :source-id="objective.id" />
        <section v-if="displayedEvents.length" class="pl-panel min-w-0" aria-labelledby="history-title">
          <header class="pl-panel-head"><h2 id="history-title" class="pl-k">Histórico · {{ allEvents.length }}</h2></header>
          <ol class="pl-history">
            <li v-for="event in displayedEvents" :key="event.revision || 'old-' + event.id" class="grid min-w-0 gap-1 text-sm wrap-anywhere"
              :data-tone="event.operation === 'rework' ? 'bad' : event.operation === 'verify' ? 'ok' : ''">
              <h3>{{ event.label }}</h3>
              <p v-if="event.period_start">{{ periodName(event.period_start, objective.frequency) }}
                <template v-if="event.corrected"> · {{ amount(event.previous, objective.unit) }} → {{ amount(event.value, objective.unit) }}</template>
                <template v-else-if="event.value != null"> · {{ amount(event.value, objective.unit) }}</template>
              </p>
              <p v-if="event.source_reference">{{ event.source_reference }}</p>
              <p v-if="event.action_plan" class="whitespace-pre-line">{{ event.action_plan }} · {{ event.owner }} · {{ formatDate(event.due_on) }}</p>
              <p v-if="event.operation === 'reassign'">{{ event.reviewer }} · Até {{ formatDate(event.verify_on) }}</p>
              <p v-if="event.reason" class="whitespace-pre-line">{{ event.reason }}</p>
              <p v-if="event.note" class="whitespace-pre-line">{{ event.note }}</p>
              <a v-for="file in event.files" :key="file.url" :href="file.url" class="ds-link">{{ file.name }}</a>
              <p class="text-xs text-[var(--pl-muted)]">{{ event.by || 'Sistema' }} · <time :datetime="event.at">{{ formatDate(event.at, true) }}</time></p>
            </li>
          </ol>
          <button v-if="allEvents.length > 5" type="button" class="ds-link mx-4 mb-4 text-sm" @click="fullHistory = !fullHistory">{{ fullHistory ? 'Mostrar menos' : 'Ver histórico completo' }}</button>
        </section>
        <button v-if="canArchive" type="button" class="ds-button ds-button-ghost justify-self-start" @click="archiving = true"><Archive aria-hidden="true" /> Arquivar</button>
      </aside>
    </div>
    <ObjectiveForm v-if="formFor" :objective="formFor" :lab-id="objective.lab_id" :indicators="indicators" :today="today" :people="people" @closed="formFor = null" />
    <ObjectiveWorkForm v-if="work" v-bind="work" :objective="objective" :track="track" :people="people" :today="today" @closed="work = null" />
    <ConfirmDialog v-if="archiving" title="Arquivar este objectivo?" description="Deixa de aparecer no registo. Os resultados e o histórico ficam guardados."
      :confirm="archiveForm.processing ? 'A arquivar…' : 'Arquivar'" :disabled="archiveForm.processing" keep-open-on-confirm @confirmed="archive" @canceled="archiving = false">
      <p v-if="archiveForm.hasErrors" class="ds-field-error" role="alert">{{ Object.values(archiveForm.errors).join(' ') }}</p>
    </ConfirmDialog>
  </div>
</template>

<style scoped>
.ob-metrics { display: grid; grid-template-columns: 1.25fr 1fr 1fr; border-bottom: 1px solid var(--pl-line); }
.ob-metrics > div { display: grid; min-width: 0; align-content: start; gap: 5px; padding: 18px; overflow-wrap: anywhere; }
.ob-metrics > div + div { border-left: 1px solid var(--pl-line); }
.ob-metrics strong { font-size: var(--type-section); font-weight: 500; line-height: 1.25; }
.ob-metrics span { color: var(--pl-muted); font-size: var(--type-caption); }
.ob-period { display: grid; width: 100%; grid-template-columns: minmax(88px, 1fr) minmax(80px, 1fr) minmax(65px, .75fr) minmax(120px, 1.35fr) 16px; gap: 14px; align-items: center; padding: 14px 18px; font-size: var(--type-body); text-align: left; }
.ob-period[aria-expanded=true], .ob-period:hover { background: var(--pl-layer); }
.ob-period[aria-expanded=true] { box-shadow: inset 3px 0 var(--pl-accent); }
.ob-state { text-align: right; }
@media (max-width: 699px) {
  .ob-metrics { grid-template-columns: 1fr 1fr; }
  .ob-metrics > div:first-child { grid-column: 1 / -1; border-bottom: 1px solid var(--pl-line); }
  .ob-metrics > div:nth-child(2) { border-left: 0; }
  .ob-metrics > div { padding: 14px; }
  .ob-period { grid-template-columns: minmax(0, .85fr) minmax(0, 1.25fr) 16px; gap: 4px 8px; padding: 12px; }
  .ob-caret { grid-column: 3; grid-row: 1 / span 2; }
  .ob-judgment { grid-column: 1; grid-row: 2; }
  .ob-state { grid-column: 2; grid-row: 2; }
}
</style>
