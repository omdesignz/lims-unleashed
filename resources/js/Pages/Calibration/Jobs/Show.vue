<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { Head, Link, router, useForm } from '@inertiajs/vue3'
import { Download, ShieldCheck, SquarePen, Tag } from '@lucide/vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import ReferenceChain from '../partials/ReferenceChain.vue'
import { fetchReferences } from '@/Support/calibrationTrace.mjs'
import Combobox from '@/Components/combobox.vue'
import Journey from '@/Components/plano/Journey.vue'
import NextStepBar from '@/Components/plano/NextStepBar.vue'
import EquipmentStatusNotice from '../partials/EquipmentStatusNotice.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import SlideOver from '@/Components/slide-over.vue'
import DataTable from '@/Components/tables/DataTable.vue'
import Layout from '@/Shared/Layouts/Layout.vue'
import { evaluateRun, toNumber } from '@/Support/calibration.mjs'
import { changeSince, composePieces, conformities, decisionRules, formatMeasure, isMaterialMeasure, jobJourney, jobStages, piecesOf, sheetOf } from '@/Support/calibrationJobs.mjs'
import { counted, formatDate } from '@/Utils/presentation.mjs'
import ErrorChart from '../partials/ErrorChart.vue'
import ExtraChecks from '../partials/ExtraChecks.vue'
import JobFacts from '../partials/JobFacts.vue'
import LabelDialog from '../partials/LabelDialog.vue'
import MeasurementSheet from '../partials/MeasurementSheet.vue'
import OrderFields from '../partials/OrderFields.vue'
import StepDialog from '../partials/StepDialog.vue'
import UncertaintyBudget from '../partials/UncertaintyBudget.vue'

defineOptions({ layout: Layout })

const props = defineProps({
  today: { type: String, required: true },
  job: { type: Object, required: true },
  instrument: { type: Object, required: true },
  procedure: { type: Object, required: true },
  newerProcedure: { type: Number, default: null },
  savedReferences: { type: Array, default: () => [] },
  standards: { type: Array, default: () => [] },
  missing: { type: Array, default: () => [] },
  certificates: { type: Array, default: () => [] },
  previous: { type: Object, default: null },
  history: { type: Array, default: () => [] },
  procedures: { type: Array, default: () => [] },
  technicians: { type: Array, default: () => [] },
  permissions: { type: Object, default: () => ({}) },
})

const canMeasure = computed(() => props.permissions.edit && ['received', 'measuring'].includes(props.job.status))
const certificate = computed(() => props.certificates.find(item => item.status === 'issued') ?? null)
const isOpen = computed(() => ['received', 'measuring', 'review'].includes(props.job.status))
const material = computed(() => isMaterialMeasure(props.procedure.model))
const steps = computed(() => jobJourney(props.job, certificate.value, formatDate))
const rule = computed(() => (props.job.conformity_requested ? props.procedure.configuration.decision_rule : 'none'))

// --- The bench sheet -----------------------------------------------------------
const text = value => (value === null || value === undefined ? '' : String(value).replace('.', ','))
const fresh = () => ({
  calibrated_at: props.job.calibrated_at ?? (canMeasure.value ? props.today : null),
  adjusted: props.job.adjusted, adjustment_notes: props.job.adjustment_notes ?? '', remarks: props.job.remarks ?? '', deviation_notes: props.job.deviation_notes ?? '',
  environment: Object.fromEntries(['temperature_start', 'temperature_end', 'humidity_start', 'humidity_end', 'pressure'].map(key => [key, text(props.job.environment?.[key])])),
  measurements: {
    as_found: sheetOf(props.job.measurements?.as_found, props.procedure, props.instrument),
    as_left: props.job.adjusted ? sheetOf(props.job.measurements?.as_left, props.procedure, props.instrument) : null,
  },
})
const sheet = reactive(fresh())
const saved = ref(JSON.stringify(sheet))
const dirty = computed(() => canMeasure.value && JSON.stringify(sheet) !== saved.value)
const form = useForm({})
const run = ref(props.job.adjusted && !canMeasure.value ? 'as_left' : 'as_found')
const selected = ref(0)
const current = computed(() => sheet.measurements[run.value] ?? sheet.measurements.as_found)

function reload() {
  Object.assign(sheet, fresh())
  saved.value = JSON.stringify(sheet)
  chosen.value = usedStandards()
}

watch(() => sheet.adjusted, adjusted => {
  if (adjusted) sheet.measurements.as_left ??= sheetOf(null, props.procedure, props.instrument)
  else { sheet.measurements.as_left = null; run.value = 'as_found' }
  if (adjusted) applyStandards()
})

// --- Standards -------------------------------------------------------------------
const usedStandards = () => [...new Set(Object.values(sheet.measurements).flatMap(item => item?.points ?? []).flatMap(point => point.references.map(reference => reference.standard_id)))]
const chosen = ref(usedStandards())
const dated = ref(null)
const fetching = ref(false)
const failed = ref(false)
const refresh = ref(0)
const standards = computed(() => dated.value ?? props.standards)
watch([() => sheet.calibrated_at, refresh, () => props.standards], async ([day, retry], old, onCleanup) => {
  dated.value = null
  failed.value = false
  fetching.value = false
  if (!canMeasure.value || !day || (day === (props.job.calibrated_at ?? props.today) && retry === old[1])) return
  const request = new AbortController()
  onCleanup(() => request.abort())
  fetching.value = true
  try {
    const rows = await fetchReferences(route('calibration.standards.references'), day, request.signal)
    if (!request.signal.aborted) dated.value = rows
  } catch {
    if (!request.signal.aborted) failed.value = true
  } finally {
    if (!request.signal.aborted) fetching.value = false
  }
})
const byId = computed(() => Object.fromEntries(standards.value.map(standard => [standard.id, standard])))
const inUse = computed(() => chosen.value.map(id => byId.value[id]).filter(Boolean))
const changedRefs = computed(() => canMeasure.value ? props.savedReferences.filter(ref => chosen.value.includes(ref.id) && ref.version !== byId.value[ref.id]?.version) : [])
const available = computed(() => standards.value.filter(standard => !standard.problem && !chosen.value.includes(standard.id))
  .sort((a, b) => Number(Boolean(a.problem)) - Number(Boolean(b.problem)) || Number(b.discipline === props.procedure.discipline) - Number(a.discipline === props.procedure.discipline))
  .map(standard => ({ value: standard.id, label: `${standard.code} · ${standard.name}${standard.problem ? ` (${standard.problem.toLowerCase()})` : ''}` })))

/** Points that still have no standard take the one just chosen: the pieces that add up, or the scale. */
function applyStandards() {
  const pieces = piecesOf(inUse.value)
  const scale = inUse.value.find(standard => standard.kind === 'scale') ?? inUse.value[0]
  for (const item of Object.values(sheet.measurements)) {
    for (const point of item?.points ?? []) {
      point.references = point.references.filter(reference => chosen.value.includes(reference.standard_id))
      if (point.references.length || !inUse.value.length) continue
      const byPieces = ['indication', 'substitution'].includes(props.procedure.model) && pieces.length
      point.references = byPieces ? composePieces(pieces, point.nominal) : [{ standard_id: scale.id, nominal: toNumber(point.nominal), mark: null }]
    }
  }
}

function addStandard(option) {
  if (!option) return
  chosen.value = [...chosen.value, option.value]
  applyStandards()
}

function removeStandard(id) {
  chosen.value = chosen.value.filter(item => item !== id)
  applyStandards()
}

// --- Results while writing ---------------------------------------------------------
const appliedProcedure = computed(() => ({ ...props.procedure, configuration: { ...props.procedure.configuration, decision_rule: rule.value } }))
const live = computed(() => Object.fromEntries(Object.entries(sheet.measurements).map(([key, item]) => [key, item ? evaluateRun(appliedProcedure.value, props.instrument, item, byId.value) : null])))
// What was handed in is shown as the server worked it out and kept it.
const results = computed(() => (canMeasure.value ? live.value : props.job.results ?? live.value)[run.value] ?? { points: [], checks: {} })
const point = computed(() => results.value.points[selected.value] ?? null)
const measured = computed(() => results.value.points.filter(item => item.error !== null).length)
const comparison = computed(() => results.value.points.map(item => ({ ...item, change: changeSince(props.previous, { ...item, error: item.reported_error ?? null }) })).filter(item => item.change !== null))

const limits = computed(() => props.procedure.configuration.environment ?? {})
const limitText = (quantity, symbol) => {
  const [low, high] = [toNumber(limits.value[`${quantity}_min`]), toNumber(limits.value[`${quantity}_max`])]
  if (low === null && high === null) return ''
  return low === null ? `Até ${formatMeasure(high)} ${symbol}` : high === null ? `Desde ${formatMeasure(low)} ${symbol}` : `Entre ${formatMeasure(low)} e ${formatMeasure(high)} ${symbol}`
}
const quantities = [{ key: 'temperature', label: 'Temperatura, °C', symbol: '°C' }, { key: 'humidity', label: 'Humidade, %', symbol: '%' }]
function isOutside(quantity, moment) {
  const value = toNumber(sheet.environment[`${quantity}_${moment}`])
  const [low, high] = [toNumber(limits.value[`${quantity}_min`]), toNumber(limits.value[`${quantity}_max`])]
  return value !== null && ((low !== null && value < low) || (high !== null && value > high))
}
const outside = computed(() => quantities.some(({ key }) => isOutside(key, 'start') || isOutside(key, 'end')))
const fewReadings = computed(() => Object.values(live.value).some(item => item?.points.some(entry => entry.issues.includes('few_readings'))))
const needsReason = computed(() => outside.value || fewReadings.value || Boolean(sheet.deviation_notes))

// --- Saving and moving on ------------------------------------------------------------
function save(then) {
  if (form.processing || fetching.value || failed.value) return
  const payload = JSON.parse(JSON.stringify(sheet))
  const reference_versions = Object.fromEntries(inUse.value.map(item => [item.id, item.version]))
  form.transform(() => ({ ...payload, reference_versions, revision: props.job.revision })).put(route('calibration.jobs.measurements', props.job.id), {
    preserveScroll: true,
    onSuccess: () => { saved.value = JSON.stringify(sheet); then?.() },
  })
}

const stepForm = useForm({ revision: 0 })
const step = name => stepForm.transform(() => ({ revision: props.job.revision })).post(route('calibration.jobs.step', [props.job.id, name]), { preserveScroll: true, onSuccess: () => reload() })
const submit = () => (dirty.value || changedRefs.value.length ? save(() => step('submit')) : step('submit'))
const problems = computed(() => [...new Set(Object.values({ ...form.errors, ...stepForm.errors }).flat())])

const dialog = ref(null)
const dialogs = computed(() => ({
  return: { title: 'Devolver à bancada', label: 'O que falta corrigir', action: 'Devolver' },
  amend: {
    title: 'Corrigir o certificado', label: 'Motivo da correcção', action: 'Reabrir a ordem',
    description: certificate.value?.held
      ? 'Reabrir a ordem mantém a suspensão do certificado. Confirme os padrões e as medições antes de emitir a versão corrigida.'
      : 'O certificado actual continua válido até emitir o corrigido, que fica com a referência -R seguinte e o motivo.',
  },
  void: {
    title: 'Anular o certificado', label: 'Motivo', action: 'Anular o certificado', danger: true,
    description: isOpen.value
      ? 'A correcção em curso será encerrada sem emitir outra versão. Quem verificar o código verá o certificado anulado. Esta acção é irreversível.'
      : 'Quem verificar o código passa a ver que foi anulado. Esta acção é irreversível.',
  },
  deliver: { title: 'Entregar o instrumento', field: 'receiver', label: 'Quem recebeu', action: 'Registar a entrega' },
  cancel: { title: 'Cancelar a ordem', label: 'Motivo', action: 'Cancelar a ordem', danger: true },
}))
const labels = ref(false)
const editing = ref(false)
const orderForm = useForm(orderValues())
function orderValues() {
  return {
    calibration_procedure_id: props.job.calibration_procedure_id, received_at: props.job.received_at, due_at: props.job.due_at, site: props.job.site, site_address: props.job.site_address ?? '',
    customer_reference: props.job.customer_reference ?? '', condition_notes: props.job.condition_notes ?? '', conformity_requested: props.job.conformity_requested,
    interval_agreed: props.job.interval_agreed, technician_id: props.job.technician_id,
  }
}
function edit() {
  Object.assign(orderForm, orderValues())
  orderForm.clearErrors()
  editing.value = true
}
const saveOrder = () => orderForm.transform(data => ({ ...data, revision: props.job.revision })).put(route('calibration.jobs.update', props.job.id), { preserveScroll: true, onSuccess: () => { editing.value = false } })
const suitable = computed(() => props.procedures.filter(item => item.id === props.job.calibration_procedure_id || item.unit === props.instrument.unit || item.discipline === props.procedure.discipline))

// Changing the date changes which certificate of each standard counts; the page asks the server again on saving.
const leave = event => { if (dirty.value) event.preventDefault() }
let stopGuard = null
onMounted(() => {
  window.addEventListener('beforeunload', leave)
  stopGuard = router.on('before', event => {
    if (event.detail.visit.method === 'get' && dirty.value && !event.detail.visit.only?.length) return window.confirm('Há leituras por guardar. Sair mesmo assim?')
  })
})
onBeforeUnmount(() => { window.removeEventListener('beforeunload', leave); stopGuard?.() })

const certificateTone = { issued: 'ok', replaced: 'neutral', voided: 'bad' }
const certificateName = { issued: 'Válido', replaced: 'Substituído', voided: 'Anulado' }
const eventTone = { issued: 'ok', returned: 'wait', amending: 'wait', cancelled: 'bad', voided: 'bad' }
</script>

<template>
  <div class="pl-page space-y-6" data-template="dossier">
    <Head :title="job.number" />
    <PageHeader :trail="[{ title: 'Calibrações', url: route('calibration.jobs.index') }, { title: job.number }]" :title="instrument.name" :lede="`${procedure.code}, revisão ${procedure.revision} · ${procedure.title}`">
      <template #badges>
        <StatusChip :tone="jobStages[job.status].tone">{{ jobStages[job.status].label }}</StatusChip>
        <StatusChip v-if="job.is_overdue" tone="bad">Fora do prazo</StatusChip>
      </template>
      <template #actions>
        <template v-if="certificate && !certificate.held">
          <button type="button" class="ds-button ds-button-secondary" @click="labels = true"><Tag aria-hidden="true" /> Etiqueta</button>
          <a :href="route('calibration.certificates.pdf', certificate.id)" class="ds-button ds-button-secondary"><Download aria-hidden="true" /> Certificado</a>
        </template>
        <button v-if="isOpen && permissions.edit" type="button" class="ds-button ds-button-secondary" @click="edit"><SquarePen aria-hidden="true" /> Ordem</button>
        <button v-if="isOpen && permissions.edit && !certificates.length" type="button" class="ds-button ds-button-ghost" @click="dialog = 'cancel'">Cancelar ordem</button>
      </template>
    </PageHeader>

    <EquipmentStatusNotice v-if="instrument.own_equipment" :equipment="instrument.own_equipment" />
    <Journey v-if="job.status !== 'cancelled'" :steps="steps" label="Percurso da calibração" />
    <div v-if="certificate?.held" role="status" class="pl-banner pl-banner-bad flex-wrap text-sm">
      <span><strong>Rastreabilidade em avaliação.</strong> A entrega e a impressão estão suspensas.</span>
      <Link v-for="hold in certificate.holds" :key="hold.url" :href="hold.url" class="ds-link">Ver {{ hold.code }} · {{ hold.number }}</Link>
    </div>
    <p v-if="job.cancel_reason" role="status" class="pl-banner pl-banner-bad text-sm"><span><strong>{{ certificates.length ? 'Certificado anulado' : 'Ordem cancelada' }}.</strong> {{ job.cancel_reason }}</span></p>
    <p v-if="job.amendment_reason" role="status" class="pl-banner pl-banner-warn text-sm"><span><strong>A corrigir o certificado.</strong> {{ job.amendment_reason }}</span></p>
    <p v-if="job.review_notes && isOpen" role="status" class="pl-banner pl-banner-warn text-sm"><span><strong>Devolvida pela revisão.</strong> {{ job.review_notes }}</span></p>
    <p v-if="newerProcedure" role="status" class="pl-banner text-sm"><span>O procedimento já vai na revisão {{ newerProcedure }}. Esta ordem continua com a revisão {{ procedure.revision }}, com que começou.</span></p>
    <div v-if="problems.length" role="alert" class="ds-alert ds-alert-danger">
      <ul class="grid gap-1"><li v-for="problem in problems" :key="problem">{{ problem }}</li></ul>
    </div>

    <div class="pl-dossier-grid">
      <div class="min-w-0 space-y-6">
        <section class="pl-panel" aria-labelledby="job-conditions">
          <div class="pl-panel-head"><h2 id="job-conditions" class="font-semibold">Condições</h2></div>
          <div v-if="canMeasure" class="cal-conditions">
            <BaseInput v-model="sheet.calibrated_at" type="date" label="Data" :min="job.received_at" :max="today" />
            <fieldset v-for="item in quantities" :key="item.key">
              <legend class="ds-field-label">{{ item.label }}</legend>
              <div class="cal-pair">
                <BaseInput v-model="sheet.environment[`${item.key}_start`]" class="pl-num" inputmode="decimal" :aria-label="`${item.label}, no início`" placeholder="início" :aria-invalid="isOutside(item.key, 'start')" />
                <BaseInput v-model="sheet.environment[`${item.key}_end`]" class="pl-num" inputmode="decimal" :aria-label="`${item.label}, no fim`" placeholder="fim" :aria-invalid="isOutside(item.key, 'end')" />
              </div>
              <p v-if="limitText(item.key, item.symbol)" class="ds-field-hint">{{ limitText(item.key, item.symbol) }}</p>
            </fieldset>
            <BaseInput v-model="sheet.environment.pressure" class="pl-num" label="Pressão, hPa" inputmode="decimal" />
            <BaseInput v-if="procedure.model !== 'indication' && (isMaterialMeasure(procedure.model) || procedure.configuration.conversion_factor)" v-model="current.conversion_factor" class="pl-num" label="Factor de conversão" inputmode="decimal" :hint="procedure.discipline === 'volume' ? 'Factor Z para a água e o ar de hoje' : 'Do padrão para o instrumento'" />
          </div>
          <dl v-else class="pl-facts pl-facts-2">
            <div class="pl-fact"><dt>Data</dt><dd>{{ job.calibrated_at ? formatDate(job.calibrated_at) : '—' }}</dd></div>
            <div class="pl-fact"><dt>Temperatura</dt><dd class="pl-num">{{ [sheet.environment.temperature_start, sheet.environment.temperature_end].filter(Boolean).join(' a ') || '—' }} °C</dd></div>
            <div class="pl-fact"><dt>Humidade</dt><dd class="pl-num">{{ [sheet.environment.humidity_start, sheet.environment.humidity_end].filter(Boolean).join(' a ') || '—' }} %</dd></div>
            <div class="pl-fact"><dt>Pressão</dt><dd class="pl-num">{{ sheet.environment.pressure || '—' }} hPa</dd></div>
          </dl>
        </section>

        <section class="pl-panel" aria-labelledby="job-standards">
          <div class="pl-panel-head"><h2 id="job-standards" class="font-semibold">Padrões</h2></div>
          <p v-if="fetching" role="status" class="p-4 text-sm pl-muted">A confirmar certificados para a data indicada…</p>
          <div v-else-if="failed || form.errors.reference_versions" role="alert" class="pl-banner pl-banner-warn m-4 text-sm">
            <span>Confirme a validade dos padrões para esta data.</span>
            <button type="button" class="ds-link" @click="form.clearErrors('reference_versions'); refresh++">Actualizar padrões</button>
          </div>
          <div v-else-if="changedRefs.length" class="pl-banner pl-banner-warn m-4 text-sm" role="status">
            <div class="grid gap-1"><strong>Referências alteradas desde a medição</strong>
              <p v-for="prior in changedRefs" :key="prior.id">{{ prior.code }} · {{ prior.certificate?.number ?? 'Sem certificado' }} → {{ byId[prior.id]?.certificate?.number ?? 'Indisponível' }}</p>
              <p>Confirme os valores recalculados e guarde a folha para adoptar as referências actuais.</p>
            </div>
          </div>
          <ul class="divide-y divide-[var(--pl-line)]">
            <li v-for="standard in inUse" :key="standard.id" class="flex flex-wrap items-center justify-between gap-3 px-4 py-3 text-sm">
              <span class="min-w-0"><Link :href="route('calibration.standards.show', { standard: standard.id, certificate: standard.certificate?.id })" class="font-medium hover:text-[var(--pl-accent-text)]">{{ standard.code }}</Link> · {{ standard.name }}<span class="block text-xs text-[var(--pl-muted)]">{{ standard.certificate ? `Certificado ${standard.certificate.number}, válido até ${formatDate(standard.certificate.due_at)}` : 'Sem certificado' }}</span></span>
              <span class="flex items-center gap-3">
                <StatusChip v-if="standard.problem" tone="bad">{{ standard.problem }}</StatusChip>
                <button v-if="canMeasure" type="button" class="ds-button ds-button-ghost" @click="removeStandard(standard.id)">Retirar</button>
              </span>
              <details v-if="standard.chain?.length" class="w-full min-w-0">
                <summary class="cursor-pointer text-[var(--pl-accent-text)]">Cadeia de rastreabilidade</summary>
                <ReferenceChain :nodes="standard.chain" compact class="mt-4" />
                <p v-if="standard.drift_source" class="mt-3 text-xs pl-muted">Deriva estimada com
                  <Link class="ds-link" :href="route('calibration.standards.show', { standard: standard.id, certificate: standard.drift_source.id })">{{ standard.drift_source.number }}</Link>
                </p>
              </details>
            </li>
            <li v-if="!inUse.length" class="px-4 py-3 text-sm text-[var(--pl-muted)]">{{ standards.length ? 'Escolha o padrão. Os pontos que faltam ficam logo com ele.' : 'Ainda não há padrões registados neste laboratório.' }}</li>
          </ul>
          <div v-if="canMeasure" class="border-t border-[var(--pl-line)] p-4">
            <Combobox v-if="standards.length" :model-value="null" title-label="Juntar um padrão" :disable-input="fetching || failed" no-results-label="Sem padrões disponíveis nesta data." :options="available" placeholder="Código ou nome" @update:model-value="addStandard" />
            <Link v-else :href="route('calibration.standards.index')" class="ds-button ds-button-secondary">Registar um padrão</Link>
          </div>
        </section>

        <JobFacts v-if="!canMeasure && certificates.length" wide :job="job" :instrument="instrument" :procedure="procedure" />
      </div>
      <aside class="min-w-0 space-y-6">
        <section v-if="certificates.length" class="pl-panel" aria-labelledby="job-certificates">
          <div class="pl-panel-head"><h2 id="job-certificates" class="font-semibold">Certificados</h2></div>
          <ul class="divide-y divide-[var(--pl-line)]">
            <li v-for="item in certificates" :key="item.id" class="grid gap-2 px-4 py-3 text-sm">
              <div class="flex items-center justify-between gap-3"><span v-if="item.held && item.status === 'issued'">{{ item.number }}</span><a v-else :href="route('calibration.certificates.pdf', item.id)" class="pl-num font-medium hover:text-[var(--pl-accent-text)]">{{ item.number }}</a><StatusChip v-if="item.held && item.status === 'issued'" tone="bad">Em análise</StatusChip><StatusChip v-else :tone="certificateTone[item.status]">{{ certificateName[item.status] }}</StatusChip></div>
              <p class="text-xs text-[var(--pl-muted)]">{{ formatDate(item.issued_at) }} · {{ item.issued_by || 'Sistema' }}<span v-if="item.amendment_reason"> · {{ item.amendment_reason }}</span></p>
              <p v-if="!item.intact" class="text-xs font-medium text-[var(--pl-bad)]">O conteúdo guardado não corresponde ao que foi emitido.</p>
              <a :href="item.verify_url" target="_blank" rel="noopener" class="inline-flex items-center gap-2 text-xs text-[var(--pl-accent-text)]"><ShieldCheck class="h-4 w-4" aria-hidden="true" /> Página de verificação</a>
            </li>
          </ul>
          <div v-if="certificate && permissions.approve" class="flex flex-wrap gap-2 border-t border-[var(--pl-line)] p-3">
            <button v-if="!isOpen" type="button" class="ds-button ds-button-ghost" @click="dialog = 'amend'">Corrigir</button>
            <button type="button" class="ds-button ds-button-ghost" @click="dialog = 'void'">Anular</button>
          </div>
        </section>

        <JobFacts v-if="canMeasure || !certificates.length" :job="job" :instrument="instrument" :procedure="procedure" />
      </aside>
    </div>

    <section class="pl-panel" aria-labelledby="job-readings">
      <div class="pl-panel-head flex-wrap">
        <h2 id="job-readings" class="font-semibold">Leituras</h2>
        <div v-if="sheet.adjusted" class="pl-segmented" role="group" aria-label="Série de leituras">
          <button type="button" :aria-pressed="run === 'as_found'" @click="run = 'as_found'">Antes do ajuste</button>
          <button type="button" :aria-pressed="run === 'as_left'" @click="run = 'as_left'">Depois do ajuste</button>
        </div>
        <p v-else class="text-sm text-[var(--pl-muted)]">{{ measured }} de {{ counted(current.points.length, 'ponto') }}</p>
      </div>
      <MeasurementSheet
        :key="run" :run="current" :results="results" :model="procedure.model" :repetitions="Number(procedure.configuration.repetitions)" :standards="inUse" :unit="instrument.unit"
        :up-down="procedure.configuration.directions === 'up_down'" :readonly="!canMeasure" :selected="selected" :errors="form.errors" :path="`measurements.${run}`" @select="selected = $event"
      />
    </section>

    <div class="pl-dossier-grid">
      <div class="min-w-0 space-y-6">
        <section class="pl-panel" aria-labelledby="job-chart">
          <div class="pl-panel-head"><h2 id="job-chart" class="font-semibold">{{ material ? 'Desvio' : 'Erro' }} e incerteza, {{ instrument.unit }}</h2><StatusChip v-if="results.conformity" :tone="conformities[results.conformity].tone">{{ conformities[results.conformity].label }}</StatusChip></div>
          <ErrorChart :points="results.points" :selected="selected" :unit="instrument.unit" @select="selected = $event" />
          <p class="border-t border-[var(--pl-line)] px-4 py-3 text-sm text-[var(--pl-muted)]">{{ decisionRules[rule]?.note }}</p>
        </section>

        <section v-if="Object.keys(current.checks).length" class="pl-panel" aria-label="Ensaios da balança">
          <ExtraChecks :key="run" :run="current" :results="results.checks" :unit="instrument.unit" :readonly="!canMeasure" />
        </section>

        <section v-if="canMeasure || sheet.remarks || sheet.adjusted || sheet.deviation_notes" class="pl-panel" aria-labelledby="job-notes">
          <div class="pl-panel-head"><h2 id="job-notes" class="font-semibold">Ajuste e observações</h2></div>
          <div v-if="canMeasure" class="grid gap-5 p-4 sm:p-6">
            <label class="flex items-start gap-3 text-sm">
              <CheckboxInput v-model="sheet.adjusted" class="mt-1" />
              <span><strong class="block font-semibold">Foi preciso ajustar o instrumento</strong><span class="text-[var(--pl-muted)]">O certificado passa a mostrar os resultados antes e depois do ajuste.</span></span>
            </label>
            <BaseTextarea v-if="sheet.adjusted" v-model="sheet.adjustment_notes" label="Que ajuste foi feito" :rows="2" maxlength="2000" />
            <BaseTextarea v-if="needsReason" v-model="sheet.deviation_notes" label="Desvio ao procedimento" :hint="outside ? 'As condições saíram dos limites. Diga porque é que o resultado continua válido.' : 'Diga porque é que houve menos leituras.'" :rows="2" maxlength="2000" />
            <BaseTextarea v-model="sheet.remarks" label="Observações para o certificado" :rows="3" maxlength="2000" />
          </div>
          <dl v-else>
            <div v-if="sheet.adjusted" class="pl-prose-row"><dt>Ajuste</dt><dd>{{ sheet.adjustment_notes }}</dd></div>
            <div v-if="sheet.deviation_notes" class="pl-prose-row"><dt>Desvio ao procedimento</dt><dd>{{ sheet.deviation_notes }}</dd></div>
            <div v-if="sheet.remarks" class="pl-prose-row"><dt>Observações</dt><dd>{{ sheet.remarks }}</dd></div>
          </dl>
        </section>

        <section class="pl-panel" aria-labelledby="job-history">
          <div class="pl-panel-head"><h2 id="job-history" class="font-semibold">Movimentos</h2></div>
          <ol v-if="history.length" class="pl-history">
            <li v-for="entry in history" :key="entry.id" :data-tone="eventTone[entry.event] ?? 'run'">
              <h3>{{ entry.title }}</h3>
              <p v-if="entry.note" class="text-sm">{{ entry.note }}</p>
              <p class="text-xs text-[var(--pl-muted)]">{{ entry.actor || 'Sistema' }} · <time class="pl-num" :datetime="entry.at">{{ formatDate(entry.at, true) }}</time></p>
            </li>
          </ol>
          <p v-else class="p-4 text-sm text-[var(--pl-muted)]">Sem movimentos registados.</p>
        </section>
      </div>
      <aside class="min-w-0 space-y-6">
        <section class="pl-panel" aria-labelledby="job-budget">
          <div class="pl-panel-head"><h2 id="job-budget" class="font-semibold">Incerteza {{ point?.nominal !== null && point?.nominal !== undefined ? `em ${formatMeasure(point.nominal)} ${instrument.unit}` : '' }}</h2></div>
          <UncertaintyBudget :point="point" :unit="instrument.unit" />
        </section>

        <section v-if="previous" class="pl-panel" aria-labelledby="job-previous">
          <div class="pl-panel-head"><h2 id="job-previous" class="font-semibold">Desde {{ formatDate(previous.calibrated_at) }}</h2><Link :href="route('calibration.jobs.show', previous.job_id)" class="pl-num text-sm text-[var(--pl-accent-text)]">{{ previous.number }}</Link></div>
          <DataTable v-if="comparison.length" :stack="false">
            <thead><tr><th scope="col">Ponto</th><th scope="col" class="text-right">Mudou</th></tr></thead>
            <tbody><tr v-for="item in comparison" :key="`${item.nominal}${item.direction}`"><td class="pl-num">{{ formatMeasure(item.nominal) }}{{ item.direction === 'down' ? ' ↓' : '' }}</td><td class="pl-num text-right">{{ item.change > 0 ? '+' : '' }}{{ formatMeasure(item.change, item.decimals) }}</td></tr></tbody>
          </DataTable>
          <p v-else class="p-4 text-sm text-[var(--pl-muted)]">A comparação aparece quando medir os mesmos pontos.</p>
        </section>
      </aside>
    </div>

    <NextStepBar v-if="canMeasure" :label="dirty ? 'Por guardar' : 'Medição'">
      <template v-if="dirty">Há leituras por guardar.</template>
      <template v-else-if="missing.length">{{ missing[0] }}<span v-if="missing.length > 1" :title="missing.slice(1).join('\n')"> E mais {{ missing.length - 1 }}.</span></template>
      <template v-else-if="job.status === 'measuring'">Está tudo. Entregue para outra pessoa rever.</template>
      <template v-else>Escolha o padrão e escreva as leituras.</template>
      <template #actions>
        <button type="button" class="ds-button ds-button-secondary" :disabled="(!dirty && !changedRefs.length) || form.processing || fetching || failed" @click="save()">{{ form.processing ? 'A guardar…' : 'Guardar' }}</button>
        <button type="button" class="ds-button ds-button-primary" :disabled="fetching || failed || changedRefs.length > 0 || form.processing || stepForm.processing || (!dirty && (job.status !== 'measuring' || missing.length > 0))" @click="submit">Entregar para revisão</button>
      </template>
    </NextStepBar>
    <NextStepBar v-else-if="job.status === 'review' && permissions.approve" label="Revisão">
      {{ permissions.ownWork ? 'Foi você que mediu. A emissão cabe a outra pessoa autorizada.' : missing[0] ?? 'Confirme leituras, padrões e incerteza antes de emitir.' }}
      <template #actions>
        <button type="button" class="ds-button ds-button-secondary" @click="dialog = 'return'">Devolver</button>
        <button type="button" class="ds-button ds-button-primary" :disabled="stepForm.processing || permissions.ownWork || missing.length > 0" @click="step('issue')">Emitir certificado</button>
      </template>
    </NextStepBar>
    <NextStepBar v-else-if="job.status === 'issued' && permissions.edit && !certificate?.held" label="Entrega">
      O certificado está emitido. Registe quem levanta o instrumento.
      <template #actions><button type="button" class="ds-button ds-button-primary" @click="dialog = 'deliver'">Registar entrega</button></template>
    </NextStepBar>

    <StepDialog v-if="dialog" v-bind="dialogs[dialog]" :url="route('calibration.jobs.step', [job.id, dialog])" :revision="job.revision" @close="dialog = null; reload()" />
    <LabelDialog v-if="labels" :jobs="[job.id]" @close="labels = false" />
    <SlideOver v-if="editing" title="Ordem" :description="job.number" :disabled="orderForm.processing" @closed="editing = false">
      <template #content>
        <form id="calibration-order" class="grid gap-6 px-6 py-5" @submit.prevent="saveOrder">
          <p v-if="orderForm.errors.revision || orderForm.errors.status" role="alert" class="ds-alert ds-alert-danger">{{ orderForm.errors.revision || orderForm.errors.status }}</p>
          <BaseSelect v-if="!job.started" v-model="orderForm.calibration_procedure_id" label="Procedimento" :error="orderForm.errors.calibration_procedure_id" required>
            <option v-for="item in suitable" :key="item.id" :value="item.id">{{ item.code }} · {{ item.title }}</option>
          </BaseSelect>
          <OrderFields :form="orderForm" :today="today" :internal="!job.customer" :technicians="technicians" condition />
        </form>
      </template>
      <template #action_buttons>
        <div class="flex justify-end gap-2">
          <button type="button" class="ds-button ds-button-secondary" @click="editing = false">Voltar</button>
          <button type="submit" form="calibration-order" class="ds-button ds-button-primary" :disabled="orderForm.processing">Guardar</button>
        </div>
      </template>
    </SlideOver>
  </div>
</template>

<style scoped>
.cal-conditions { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 160px), 1fr)); gap: 20px 16px; align-items: start; padding: 16px; }
.cal-pair { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 6px; margin-top: 8px; }
</style>
