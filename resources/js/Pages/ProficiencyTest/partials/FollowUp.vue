<script setup>
import { computed, ref, watch } from 'vue'
import { Link } from '@inertiajs/vue3'
import { ArrowUpRight, FileDown, TriangleAlert } from '@lucide/vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import { decisionNames, decisionTones } from '@/Support/internalQualityControl.mjs'
import { counted, formatDate } from '@/Utils/presentation.mjs'
import { controlReading, followUpTones, nextFollowUp, outcomeTones, roundLabels, scoring, showFigure, showScore } from '@/Utils/proficiencyRound.mjs'
import FollowUpForm from './FollowUpForm.vue'

/**
 * Every result of the round that did not go well, from the first look at what it may have affected
 * to the proof that the correction worked, next to what the internal control said meanwhile.
 */
const props = defineProps({
  round: { type: Object, required: true },
  followUp: { type: Object, required: true },
  // Results on screen that are not saved yet would change what is being followed up.
  held: Boolean,
})
const open = ref(null)
const close = () => { open.value = null }
watch(() => props.followUp.revision, close)

const can = computed(() => props.followUp.can)
const rows = computed(() => props.followUp.rows.map(row => ({ ...row, next: nextFollowUp(row) })))
const report = computed(() => route('vap_non_conformities.create', { proficiency_test: props.round.id }))
const reportable = computed(() => props.followUp.uncased > 0 && can.value.report)
const urgent = computed(() => rows.value.some(row => !row.settled && !row.has_case && row.must_escalate))
const others = { link: 'Associar dossier', impact: 'Sinalizar lotes', assign: 'Responsável e prazo', return: 'Nova correcção', reopen: 'Reabrir' }
const extras = row => Object.keys(others).filter(step => row.steps.includes(step) && step !== row.next?.operation && allowed(step))
const allowed = step => can.value.manage && (step === 'link' ? can.value.link : step === 'impact' ? can.value.lots : true)
const account = row => [['Impacto', row.impact], ['Causa', row.cause], ['Correcção', row.correction, row.corrected_on], ['Sem não conformidade porque', row.rationale], ['Eficácia', row.verification, row.verified_at]].filter(([, text]) => text)
const figures = row => (row.value === null || row.value === undefined ? '' : `${showFigure(row.value)}${row.assigned_value === null ? '' : ` para ${showFigure(row.assigned_value)}`}${row.unit ? ` ${row.unit}` : ''}`)
const start = (operation, row, lot = null) => { open.value = { operation, row, lot } }
</script>

<template>
  <section id="seguimento" class="pl-panel scroll-mt-24" aria-labelledby="follow-up-title">
    <header class="pl-panel-head flex-wrap gap-3">
      <h2 id="follow-up-title" class="pl-k">Seguimento</h2>
      <Link v-if="reportable && !held" :href="report" class="ds-button" :class="urgent ? 'ds-button-primary' : 'ds-button-secondary'"><TriangleAlert aria-hidden="true" /> Abrir não conformidade</Link>
      <span v-else-if="!followUp.pending" class="text-sm text-[var(--pl-muted)]">Concluído</span>
    </header>
    <p v-if="followUp.uncased > 1 && reportable" class="border-b border-[var(--pl-line)] px-5 py-3 text-sm text-[var(--pl-muted)]">Uma não conformidade aberta aqui fica com os {{ counted(followUp.uncased, 'resultado') }} ainda sem dossier.</p>
    <ol>
      <li v-for="row in rows" :key="row.key" class="pt-case" :aria-label="row.name">
        <div class="pt-case-head">
          <h3>{{ row.name }}</h3>
          <span v-if="row.score !== null && row.score !== undefined" class="pl-num" :class="{ 'text-[var(--pl-bad)]': outcomeTones[row.outcome] === 'bad' }">{{ scoring[round.scoring_method]?.symbol }} {{ showScore(row.score) }}</span>
          <span v-if="figures(row)" class="pl-num text-[var(--pl-muted)]">{{ figures(row) }}</span>
          <span class="ml-auto flex flex-wrap gap-2">
            <StatusChip v-if="row.overdue" tone="bad">Prazo vencido</StatusChip>
            <StatusChip v-if="row.repeated && !row.settled" tone="bad">Segundo aviso seguido</StatusChip>
            <StatusChip :tone="followUpTones[row.state]">{{ row.label }}</StatusChip>
          </span>
        </div>

        <div v-if="row.next" class="pt-next">
          <p>{{ row.next.text }}</p>
          <div v-if="!held" class="flex flex-wrap items-center gap-2">
            <button v-if="row.next.label && can.manage" type="button" class="ds-button" :class="urgent ? 'ds-button-secondary' : 'ds-button-primary'" @click="start(row.next.operation, row)">{{ row.next.label }}</button>
            <button v-for="step in extras(row)" :key="step" type="button" class="ds-table-action" @click="start(step, row)">{{ others[step] }}</button>
          </div>
        </div>
        <button v-else-if="row.steps.includes('reopen') && can.manage && !held" type="button" class="ds-table-action justify-self-start" @click="start('reopen', row)">Reabrir</button>

        <p v-if="row.owner || row.due_on" class="text-sm text-[var(--pl-muted)]">{{ row.owner || 'Sem responsável activo' }}<template v-if="row.due_on">, até {{ formatDate(row.due_on) }}</template></p>

        <dl v-if="account(row).length" class="pt-account">
          <div v-for="[label, text, date] in account(row)" :key="label"><dt>{{ label }}<span v-if="date" class="pl-num block font-normal text-[var(--pl-muted)]">{{ formatDate(date) }}</span></dt><dd>{{ text }}</dd></div>
        </dl>

        <div class="pt-links">
          <div v-if="row.has_case">
            <h4>Não conformidade</h4>
            <template v-if="row.case">
              <component :is="row.case.archived ? 'span' : Link" :href="row.case.archived ? undefined : row.case.url" :class="{ 'ds-link': !row.case.archived }">{{ row.case.number }} · {{ row.case.title }}</component>
              <p>{{ row.case.verified ? 'Eficácia confirmada' : row.case.archived ? 'Arquivada' : 'Acções correctivas em curso' }}</p>
            </template>
            <p v-else>Tratado num dossier de não conformidade.</p>
          </div>
          <div v-if="row.charts.length">
            <h4>CQ interno durante a ronda</h4>
            <p v-for="chart in row.charts" :key="chart.id">
              <Link :href="chart.url" class="ds-link">{{ chart.name }}</Link>
              <span class="block" :class="{ 'text-[var(--pl-bad)]': chart.during.signals }">{{ controlReading(chart.during) }}</span>
              <span v-if="chart.since" class="block">Desde a correcção: {{ controlReading(chart.since).toLowerCase() }}</span>
            </p>
          </div>
          <div v-if="row.exposure?.results != null && !row.settled">
            <h4>Resultados em causa</h4>
            <p>{{ counted(row.exposure.results, 'resultado aprovado', 'resultados aprovados') }} {{ row.exposure.since ? `desde ${formatDate(row.exposure.since)} (${row.exposure.reference})` : 'sem uma ronda satisfatória anterior' }}</p>
          </div>
        </div>

        <ul v-if="row.lots.length" class="pt-lots" aria-label="Lotes de CQ sinalizados">
          <li v-for="lot in row.lots" :key="lot.id">
            <component :is="lot.url ? Link : 'span'" :href="lot.url || undefined" class="min-w-0 wrap-anywhere" :class="{ 'ds-link': lot.url }">{{ lot.code }} · {{ lot.name }}{{ lot.lot ? ` · Lote ${lot.lot}` : '' }} <ArrowUpRight v-if="lot.url" aria-hidden="true" class="inline size-3.5" /></component>
            <StatusChip v-if="lot.excluded_at">Impacto excluído</StatusChip>
            <StatusChip v-else :tone="decisionTones[lot.decision] || 'neutral'">{{ decisionNames[lot.decision] || 'Por decidir' }}</StatusChip>
            <button v-if="!lot.excluded_at && row.steps.includes('exclude') && allowed('impact') && !held" type="button" class="ds-table-action" @click="start('exclude', row, lot)">Excluir impacto</button>
            <p v-if="lot.exclusion" class="w-full text-[var(--pl-muted)]">{{ lot.exclusion }}</p>
          </li>
        </ul>

        <details v-if="row.events.length">
          <summary>{{ counted(row.events.length, 'registo', 'registos') }}</summary>
          <ol class="mt-3 grid gap-3">
            <li v-for="(event, index) in row.events" :key="row.events.length - index" class="grid gap-1 border-l-2 border-[var(--pl-line)] pl-3 wrap-anywhere">
              <strong>{{ event.title }}</strong>
              <span class="text-[var(--pl-muted)]">{{ event.by }} · {{ formatDate(event.at, true) }}</span>
              <span v-if="event.details.number" class="pl-num">{{ event.details.number }}</span>
              <span v-if="event.details.owner">{{ event.details.owner }}, até {{ formatDate(event.details.due_on) }}</span>
              <p v-if="event.details.cause">{{ event.details.cause }} {{ event.details.correction }}</p>
              <p v-if="event.details.label">{{ event.details.label }}</p>
              <p v-if="event.details.reason || event.details.impact">{{ event.details.reason || event.details.impact }}</p>
              <a v-for="file in event.files" :key="file.id" :href="route('proficiency_tests.follow_up.evidence', [round.id, row.id, file.id])" class="ds-link inline-flex min-w-0 items-center gap-1"><FileDown aria-hidden="true" class="size-4 shrink-0" /> {{ file.name }}</a>
            </li>
          </ol>
        </details>
      </li>
    </ol>
    <FollowUpForm v-if="open" :operation="open.operation" :row="open.row" :lot="open.lot" :round="round" :follow-up="followUp" @closed="close" />
  </section>
</template>

<style scoped>
.pt-case { display: grid; gap: 14px; border-bottom: 1px solid var(--pl-line); padding: 20px; font-size: var(--type-body); }
.pt-case:last-child { border-bottom: 0; }
.pt-case-head { display: flex; flex-wrap: wrap; align-items: baseline; gap: 6px 14px; }
h3 { font-size: 1.0625rem; font-weight: 600; overflow-wrap: anywhere; }
h4 { font-weight: 600; }
.pt-next { display: grid; gap: 12px; border-left: 3px solid var(--pl-accent); padding-left: 14px; }
.pt-next p { max-width: 68ch; }
.pt-account { display: grid; gap: 10px; }
.pt-account > div { display: grid; grid-template-columns: 150px minmax(0, 1fr); gap: 16px; }
.pt-account dt { font-weight: 600; }
.pt-account dd { max-width: 68ch; white-space: pre-line; overflow-wrap: anywhere; }
.pt-links { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 14px 28px; }
.pt-links:empty { display: none; }
.pt-links p { color: var(--pl-muted); }
.pt-lots { border-top: 1px solid var(--pl-line); }
.pt-lots li { display: flex; flex-wrap: wrap; align-items: center; gap: 6px 12px; border-bottom: 1px solid var(--pl-line); padding: 10px 0; }
summary { cursor: pointer; color: var(--pl-muted); }
@media (max-width: 640px) { .pt-account > div { grid-template-columns: minmax(0, 1fr); gap: 2px; } }
</style>
