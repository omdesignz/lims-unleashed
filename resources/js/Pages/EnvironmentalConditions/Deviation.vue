<script setup>
import { computed, ref, watch } from 'vue'
import { Head, Link } from '@inertiajs/vue3'
import { ArrowUpRight, FileDown, Link2, Pencil, Plus, RotateCcw, TriangleAlert } from '@lucide/vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import Journey from '@/Components/plano/Journey.vue'
import NextStepBar from '@/Components/plano/NextStepBar.vue'
import LinkedEquipment from '@/Components/LinkedEquipment.vue'
import Layout from '@/Shared/Layouts/Layout.vue'
import { assessReading, canMeasureAt, followUpStates, nextEnvironmentalAction, place, recoveryHandoff } from '@/Support/environment.mjs'
import { decisionNames, decisionTones } from '@/Support/internalQualityControl.mjs'
import { daysUntil, formatDate, formatQuantity } from '@/Utils/presentation.mjs'
import DeviationForm from './DeviationForm.vue'
import ReadingForm from './ReadingForm.vue'
import ReadingValues from './ReadingValues.vue'

defineOptions({ layout: Layout })
const props = defineProps({
  reading: { type: Object, required: true },
  deviation: { type: Object, required: true },
  recovery: { type: Object, default: null },
  recoveryIssue: { type: String, default: null },
  plan: { type: Object, default: null },
  linkedCase: { type: Object, default: null },
  equipment: { type: Object, default: null },
  lots: { type: Array, required: true },
  team: { type: Array, required: true },
  contextLabId: Number, can: { type: Object, required: true },
})
const operation = ref(null)
const target = ref(null)
const reference = computed(() => 'AMB-' + props.reading.id)
const stage = computed(() => followUpStates[props.deviation.state])
const verified = computed(() => props.deviation.state === 'verified')
const current = computed(() => nextEnvironmentalAction(props))
const handoff = computed(() => recoveryHandoff(props))
const ready = computed(() => !props.recoveryIssue && props.recovery)
const report = computed(() => route('vap_non_conformities.create', { environmental_condition: props.reading.id }))
const point = computed(() => route('environmental-conditions.index', props.plan ? { plan_id: props.plan.id } : { area: props.reading.area }))
const investigation = computed(() => Object.entries({
  containment: 'Medidas imediatas', impact: 'Impacto avaliado', cause: 'Causa', correction: 'Correcção aplicada', rationale: 'Fundamento da decisão',
}).filter(([field]) => props.deviation[field]))
const events = computed(() => props.deviation.events)
const breaches = computed(() => assessReading(props.reading).breaches)
const journey = computed(() => {
  const work = props.deviation
  const by = key => events.value.find(event => event.operation === key)?.by
  const steps = [
    { label: 'Leitura', title: 'Fora dos limites', note: formatDate(props.reading.recorded_at, true) },
    { label: 'Contenção', title: work.containment ? 'Registada' : 'Avaliar impacto', note: by('contain') },
    { label: 'Investigação', title: work.correction ? 'Correcção aplicada' : 'Apurar a causa', note: work.correction ? formatDate(work.corrected_at, true) : work.owner },
    { label: 'Verificação', title: verified.value ? 'Recuperação confirmada' : ready.value ? 'Por confirmar' : 'Aguardar leitura', note: verified.value ? by('verify') : work.due_on ? 'Até ' + formatDate(work.due_on) : null },
  ]
  const index = { open: 1, investigating: 2, verification: 3, verified: 4 }[work.state]
  return steps.map((step, position) => ({ ...step, state: position < index ? 'done' : position === index ? 'current' : 'todo' }))
})
const canMeasure = computed(() => props.can.measure && !verified.value && canMeasureAt(props.plan))
const actions = computed(() => props.can.manage && !verified.value)
function open(step, lot = null) {
  target.value = lot
  operation.value = step
}
function close() {
  target.value = operation.value = null
}
watch([() => props.contextLabId, () => props.reading.id], close)
</script>

<template>
  <div class="pl-page space-y-6">
    <Head :title="'Desvio ambiental ' + reference" />
    <PageHeader :trail="[{ title: 'Condições ambientais', url: route('environmental-conditions.index') }, { title: reference }]"
      :title="place(reading)" :lede="'Desvio ambiental ' + reference + ' · ' + formatDate(reading.recorded_at, true)">
      <template #badges>
        <StatusChip :tone="stage.tone">{{ stage.label }}</StatusChip>
        <StatusChip v-if="!verified && daysUntil(deviation.due_on) < 0" tone="bad">Prazo vencido</StatusChip>
      </template>
      <template #actions>
        <a class="ds-button ds-button-ghost" :href="route('environmental-conditions.deviations.pdf', reading.id)"><FileDown aria-hidden="true" /> Ficha PDF</a>
        <Link :href="point" class="ds-button ds-button-ghost">Ver leituras <ArrowUpRight aria-hidden="true" /></Link>
        <button v-if="canMeasure && current?.operation !== 'measure'" type="button" class="ds-button ds-button-secondary" @click="open('measure')"><Plus aria-hidden="true" /> Nova leitura</button>
        <button v-if="can.reopen" type="button" class="ds-button ds-button-secondary" @click="open('reopen')"><RotateCcw aria-hidden="true" /> Reabrir</button>
      </template>
    </PageHeader>
    <div v-if="verified" class="pl-banner pl-banner-ok flex-wrap items-center justify-between gap-3 text-sm" role="status">
      <div class="min-w-0 flex-1 basis-64">
        <p class="font-semibold">Recuperação confirmada em {{ formatDate(deviation.verified_at, true) }}</p>
        <p v-if="handoff">{{ handoff.text }}</p>
      </div>
      <Link v-if="handoff?.url" class="ds-link inline-flex max-w-full items-center gap-1" :href="handoff.url">
        <span class="min-w-0 wrap-anywhere">{{ handoff.label }}</span><ArrowUpRight aria-hidden="true" class="size-4 shrink-0" />
      </Link>
    </div>
    <Journey :steps="journey" label="Seguimento do desvio ambiental" />
    <div class="pl-dossier-grid">
      <div class="grid min-w-0 content-start gap-5">
        <section class="pl-panel min-w-0" aria-labelledby="origin-title">
          <div class="pl-panel-head flex-wrap gap-2">
            <h2 id="origin-title" class="pl-d3">Leitura de origem</h2>
            <span class="text-sm pl-muted">{{ reading.recorded_by }} · {{ reading.plan_version ? 'Plano v' + reading.plan_version : 'Leitura pontual' }}</span>
          </div>
          <div class="grid min-w-0 gap-4 p-5 text-sm">
            <ReadingValues :row="reading" />
            <p v-for="breach in breaches" :key="breach.label" class="flex items-start gap-2 text-[var(--pl-bad)]">
              <TriangleAlert class="size-4 shrink-0" aria-hidden="true" />
              {{ breach.label }} · {{ formatQuantity(breach.distance) }} {{ breach.unit }} {{ breach.where === 'above' ? 'acima do máximo' : 'abaixo do mínimo' }}
            </p>
            <Link v-if="reading.follow_up_id" class="ds-link" :href="route('environmental-conditions.deviations.show', reading.follow_up_id)">Medição de seguimento do desvio AMB-{{ reading.follow_up_id }}</Link>
            <p v-if="reading.notes" class="whitespace-pre-line wrap-anywhere">{{ reading.notes }}</p>
            <Link v-if="reading.equipment_snapshot" :href="route('vap-inventory.items.show', reading.equipment_id)" class="ds-link inline-flex items-center gap-1 justify-self-start wrap-anywhere">
              {{ reading.equipment_snapshot.code }} {{ reading.equipment_snapshot.name }} <ArrowUpRight class="size-4 shrink-0" aria-hidden="true" />
            </Link>
          </div>
        </section>

        <section v-if="deviation.containment" class="pl-panel" aria-labelledby="impact-title">
          <div class="pl-panel-head flex-wrap gap-2">
            <h2 id="impact-title" class="pl-d3">Contenção e impacto</h2>
            <span class="text-sm pl-muted">Desde {{ formatDate(deviation.affected_from, true) }}</span>
          </div>
          <dl class="grid gap-4 p-5 text-sm">
            <div v-for="[name, label] in investigation" :key="name" class="grid gap-1">
              <dt class="font-medium">{{ label }}</dt>
              <dd class="whitespace-pre-line wrap-anywhere">{{ deviation[name] }}</dd>
            </div>
            <div v-if="deviation.disposition" class="grid gap-1">
              <dt class="font-medium">Seguimento</dt>
              <dd>{{ deviation.disposition === 'local' ? 'Tratamento local' : 'Não conformidade' }} · {{ formatDate(deviation.corrected_at, true) }}</dd>
            </div>
          </dl>
        </section>

        <section v-if="deviation.corrected_at" class="pl-panel" aria-labelledby="proof-title">
          <div class="pl-panel-head flex-wrap gap-2">
            <h2 id="proof-title" class="pl-d3">Verificação da recuperação</h2>
            <button v-if="actions" type="button" class="ds-table-action" @click="open('return')"><RotateCcw aria-hidden="true" /> Nova correcção</button>
          </div>
          <div class="grid gap-4 p-5 text-sm">
            <p v-if="recoveryIssue" class="pl-banner pl-banner-warn">{{ recoveryIssue }}</p>
            <template v-if="recovery">
              <p>Leitura #{{ recovery.id }} · {{ formatDate(recovery.recorded_at, true) }} · {{ recovery.recorded_by }}</p>
              <ReadingValues :row="recovery" />
              <p v-if="ready" class="font-medium text-[var(--pl-ok)]">Cumpre os limites originais e os da nova leitura.</p>
            </template>
            <p v-if="deviation.verification" class="whitespace-pre-line wrap-anywhere">{{ deviation.verification }}</p>
          </div>
        </section>

        <details v-if="deviation.repeat_readings.length" class="pl-panel min-w-0 text-sm">
          <summary class="cursor-pointer px-5 py-4 font-medium">Leituras de seguimento · {{ deviation.repeat_readings.length }}</summary>
          <div class="divide-y divide-[var(--pl-line)] border-t border-[var(--pl-line)]">
            <Link v-for="row in deviation.repeat_readings" :key="row.id" class="flex flex-wrap items-center justify-between gap-2 px-5 py-3 hover:bg-[var(--pl-layer)]"
              :href="row.status === 'critical' ? route('environmental-conditions.deviations.show', row.id) : route('environmental-conditions.index', { reading: row.id })">
              <span class="ds-link">#{{ row.id }} · {{ formatDate(row.recorded_at, true) }}</span>
              <StatusChip :tone="row.status === 'critical' ? 'bad' : 'neutral'">{{ row.status === 'critical' ? 'Desvio AMB-' + row.id : row.status === 'within_limits' ? 'Dentro dos limites' : 'Por avaliar' }}</StatusChip>
            </Link>
          </div>
        </details>

        <section v-if="lots.length || (can.lots && !verified)" class="pl-panel" aria-labelledby="lots-title">
          <div class="pl-panel-head flex-wrap gap-2">
            <h2 id="lots-title" class="pl-d3">Controlo de qualidade interno</h2>
            <button v-if="!verified && can.lots" type="button" class="ds-table-action" @click="open('impact')"><Plus aria-hidden="true" /> Sinalizar lotes</button>
          </div>
          <p v-if="!lots.length" class="p-5 text-sm pl-muted">Sem lotes sinalizados. Associe os lotes cujo trabalho possa ter sido afectado neste período.</p>
          <ul v-else class="divide-y divide-[var(--pl-line)]">
            <li v-for="row in lots" :key="row.id" class="grid gap-2 p-5 text-sm wrap-anywhere">
              <div class="flex flex-wrap items-center gap-2">
                <component :is="row.url ? Link : 'span'" :href="row.url" :class="{ 'ds-link': row.url }">{{ row.code }} · {{ row.name }}{{ row.lot ? ' · Lote ' + row.lot : '' }}</component>
                <StatusChip v-if="row.archived">Arquivado</StatusChip>
                <StatusChip v-if="row.excluded_at">Impacto excluído</StatusChip>
                <StatusChip v-else-if="!verified || linkedCase && !linkedCase.verified" tone="wait">{{ verified ? 'Eficácia por confirmar' : 'Impacto em avaliação' }}</StatusChip>
                <StatusChip :tone="decisionTones[row.decision] || 'neutral'">{{ decisionNames[row.decision] || 'Por decidir' }}</StatusChip>
              </div>
              <p>{{ row.reason }}</p>
              <p v-if="row.exclusion" class="pl-muted">{{ row.exclusion }} · {{ formatDate(row.excluded_at, true) }}</p>
              <button v-if="!row.excluded_at && !row.archived && can.lots && !verified" class="ds-table-action justify-self-start" type="button" @click="open('exclude', row)">Excluir impacto</button>
            </li>
          </ul>
        </section>
      </div>
      <aside class="grid min-w-0 content-start gap-5">
        <section v-if="deviation.owner_id" class="pl-panel" aria-labelledby="owner-title">
          <div class="pl-panel-head flex-wrap gap-2">
            <h2 id="owner-title" class="pl-k">Responsável e prazo</h2>
            <button v-if="actions" type="button" class="ds-table-action" @click="open('assign')"><Pencil aria-hidden="true" /> Alterar</button>
          </div>
          <div class="grid gap-1 px-5 py-4 text-sm">
            <strong>{{ deviation.owner || 'Sem responsável activo' }}</strong>
            <span class="pl-muted">Até {{ formatDate(deviation.due_on) }}</span>
          </div>
        </section>
        <LinkedEquipment :panel="equipment" />
        <section v-if="linkedCase || deviation.has_case || (!verified && (can.report || can.link))" class="pl-panel" aria-labelledby="case-title">
          <div class="pl-panel-head"><h2 id="case-title" class="pl-k">Não conformidade</h2></div>
          <div class="grid gap-3 p-5 text-sm wrap-anywhere">
            <template v-if="linkedCase">
              <Link v-if="!linkedCase.archived" class="ds-link" :href="linkedCase.url">{{ linkedCase.number }} · {{ linkedCase.title }}</Link>
              <span v-else>{{ linkedCase.number }} · Arquivada</span>
              <p>{{ linkedCase.verified ? 'Eficácia confirmada.' : verified ? 'Recuperação confirmada. A verificação da eficácia continua no dossier.' : 'Conclua a recuperação antes de confirmar a eficácia.' }}</p>
            </template>
            <p v-else-if="deviation.has_case">Existe um dossier associado. Consulte o responsável pela qualidade.</p>
            <template v-else>
              <p class="pl-muted">{{ deviation.disposition === 'escalate' ? 'A investigação exige uma não conformidade.' : 'Reutilize um dossier em aberto ou crie um com os dados da leitura.' }}</p>
              <Link v-if="can.report" class="ds-button ds-button-secondary justify-self-start" :href="report"><Plus aria-hidden="true" /> Abrir não conformidade</Link>
              <button v-if="can.link" class="ds-table-action justify-self-start" type="button" @click="open('link')"><Link2 aria-hidden="true" /> Associar existente</button>
            </template>
          </div>
        </section>
        <section class="pl-panel" aria-labelledby="history-title">
          <div class="pl-panel-head"><h2 id="history-title" class="pl-k">Histórico</h2></div>
          <ol class="grid gap-4 p-5 text-sm">
            <li v-for="(entry, index) in events" :key="events.length - index" class="grid gap-1 border-l-2 border-[var(--pl-line)] pl-3 wrap-anywhere">
              <strong>{{ entry.title }}</strong>
              <span class="pl-muted">{{ entry.by }} · {{ formatDate(entry.at, true) }}</span>
              <Link v-if="entry.details.recovery_id" class="ds-link" :href="route('environmental-conditions.index', { reading: entry.details.recovery_id })">
                Leitura de confirmação #{{ entry.details.recovery_id }}
              </Link>
              <p v-if="entry.details.reason">{{ entry.details.reason }}</p>
              <p v-if="entry.details.owner">{{ entry.details.owner }} · {{ formatDate(entry.details.due_on) }}</p>
              <p v-if="entry.details.cause">{{ entry.details.cause }} · {{ entry.details.correction }}</p>
              <a v-for="file in entry.files" :key="file.id" :href="route('environmental-conditions.deviations.evidence', [reading.id, file.id])" class="ds-link inline-flex items-center gap-1 min-w-0">
                <FileDown class="size-4 shrink-0" aria-hidden="true" /> {{ file.name }}
              </a>
            </li>
            <li class="grid gap-1 border-l-2 border-[var(--pl-line)] pl-3">
              <strong>Leitura fora dos limites</strong>
              <span class="pl-muted">{{ reading.recorded_by }} · {{ formatDate(reading.recorded_at, true) }}</span>
            </li>
          </ol>
        </section>
      </aside>
    </div>
    <NextStepBar v-if="current">
      {{ current.text }}
      <template v-if="current.operation" #actions>
        <Link v-if="['report','plan'].includes(current.operation)" class="ds-button ds-button-primary" :href="current.operation === 'plan' ? point : report">{{ current.label }}</Link>
        <button v-else class="ds-button ds-button-primary" type="button" @click="open(current.operation)">{{ current.label }}</button>
      </template>
    </NextStepBar>
    <ReadingForm v-if="operation === 'measure'" :context-lab-id="contextLabId" :point="plan" :source="{ ...reading, work_revision: deviation.revision, confirmation_limits: deviation.confirmation_limits }" @closed="close" @saved="close" />
    <DeviationForm v-else-if="operation" :operation="operation" :reading="reading" :deviation="deviation" :plan="plan" :recovery="recovery"
      :lots="lots" :lot="target" :can="can" :team="team" :context-lab-id="contextLabId" @closed="close" />
  </div>
</template>
