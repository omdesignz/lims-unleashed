<script setup>
import { computed, onMounted, ref } from 'vue'
import { Head, Link, router, usePage } from '@inertiajs/vue3'
import { Check, Download, FileText, PauseCircle, Plus, SquarePen } from '@lucide/vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import Sparkline from '@/Components/plano/Sparkline.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import Layout from '@/Shared/Layouts/Layout.vue'
import { awaitingAction, bySupplier, decisions, independent, isEditable, isPreparation, measures, operationalLabel, phases, risks, scopeNames, scoreFields, suggestedRecord } from '@/Support/supplierAssessments.mjs'
import { formatDate } from '@/Utils/presentation.mjs'
import SupplierActivity from './SupplierActivity.vue'
import SupplierAssessmentForm from './SupplierAssessmentForm.vue'
import SupplierPerformance from './SupplierPerformance.vue'
import SupplierReview from './SupplierReview.vue'

defineOptions({ layout: Layout })

const props = defineProps({
  supplier: Object, assessments: Array, selected: Number, decisionIssue: String, awaitingCases: Array, performance: Object, activity: Object, can: Object,
  departments: Array, people: Array, today: String, contextLabId: Number, revision: String,
})

const page = usePage()
const activityPanel = ref(null)
const entry = computed(() => bySupplier(props.assessments, [props.supplier], props.today, props.performance)[0])
const current = computed(() => entry.value.current)
const card = computed(() => props.supplier.qualification)
const featured = computed(() => suggestedRecord(entry.value))
const address = () => new URL(page.url, 'https://localhost')
onMounted(() => {
  if (props.can.cases && address().searchParams.get('activity') === 'unresolved') activityPanel.value?.inspect('unresolved')
})
const selectedId = computed(() => Number(address().searchParams.get('assessment')) || props.selected || featured.value?.id)
const selected = computed(() => props.assessments.find(item => item.id === selectedId.value) ?? featured.value)
const isCurrent = computed(() => Boolean(current.value && selected.value?.id === current.value.id))
const enabled = computed(() => !entry.value.archived)
const prepare = computed(() => enabled.value && props.can.add && !entry.value.work)
const editable = computed(() => enabled.value && isEditable(selected.value, props.can))
const canHold = computed(() => enabled.value && props.can.edit && !current.value?.held_at && ['approved', 'conditional'].includes(current.value?.status))
const waiting = computed(() => selected.value?.phase === 'pending')
const verify = computed(() => selected.value?.action_state === 'verification')
const reviewable = computed(() => independent(selected.value, props.can))
const decisionIssue = computed(() => waiting.value ? props.decisionIssue : null)
const waitingForCases = computed(() => verify.value && props.awaitingCases.includes(selected.value.id))
const previous = computed(() => props.assessments.find(item => item.id === selected.value?.previous_id))
const drawer = ref(address().searchParams.has('prepare') && prepare.value ? 'new' : '')
const fileLink = file => route('supplier-assessments.evidence', [selected.value.id, file.id])
const recordText = { strengths: 'Pontos fortes', gaps: 'Lacunas e riscos', notes: 'Justificação', corrective_actions: 'Acções pedidas ao fornecedor', review_note: 'Parecer', hold_reason: 'Suspensão' }
function choose(id) {
  const url = address()
  url.searchParams.delete('prepare')
  if (id) url.searchParams.set('assessment', String(id))
  router.replace({ url: url.pathname + url.search, preserveState: true, preserveScroll: true })
}
function close() {
  drawer.value = ''
  if (address().searchParams.has('prepare')) choose(selected.value?.id)
}
</script>

<template>
  <div class="pl-page space-y-6">
    <Head :title="supplier.name" />
    <PageHeader :crumbs="[{ title: 'Qualidade' }, { title: 'Fornecedores', url: route('supplier-assessments.index') }, { title: 'Ficha' }]" :title="supplier.name">
      <template #badges><StatusChip :tone="operationalLabel(entry).tone">{{ operationalLabel(entry).label }}</StatusChip></template>
      <template #lede>
        <span v-if="current">{{ current.reference }} · {{ scopeNames(current.supply_scopes) || 'Âmbito anterior não discriminado' }}<span v-if="current.next_review_at"> · Rever até {{ formatDate(current.next_review_at) }}</span></span>
        <span v-else>Sem decisão registada neste laboratório.</span>
      </template>
      <template #actions>
        <Link v-if="can.edit && enabled" :href="route('isuppliers.edit', supplier.id)" class="ds-button ds-button-ghost"><SquarePen aria-hidden="true" /> Dados</Link>
        <button v-if="canHold" type="button" class="ds-button ds-button-secondary" @click="drawer = 'hold'"><PauseCircle aria-hidden="true" /> Suspender</button>
        <button v-if="prepare" type="button" class="ds-button ds-button-primary" @click="drawer = 'new'"><Plus aria-hidden="true" /> {{ current ? 'Reavaliar' : 'Qualificar fornecedor' }}</button>
        <button v-else-if="entry.work && entry.work.id !== selectedId" type="button" class="ds-button ds-button-primary" @click="choose(entry.work.id)">Abrir {{ entry.work.reference }}</button>
      </template>
    </PageHeader>
    <div v-if="card.reason || card.warning || current?.scope_notes" class="pl-banner flex-wrap text-sm" :class="card.reason ? 'pl-banner-bad' : card.warning ? 'pl-banner-warn' : ''">
      <strong v-if="card.reason || card.warning">{{ card.reason || card.warning }}</strong>
      <span v-if="current?.scope_notes" class="whitespace-pre-line">{{ current.scope_notes }}</span>
    </div>

    <SupplierPerformance :can="can" @inspect="activityPanel?.inspect($event)" :metrics="entry.metrics" :snapshot="selected?.snapshot" :reference="selected?.reference" />

    <div v-if="selected" class="grid min-w-0 items-start gap-5 xl:grid-cols-[minmax(0,1.9fr)_minmax(18rem,1fr)]">
      <div class="min-w-0 space-y-5">
        <section class="pl-panel" aria-label="Avaliação seleccionada">
          <div class="pl-panel-head flex-wrap">
            <div class="flex flex-wrap items-center gap-3">
              <h2 class="font-semibold">{{ selected.reference }} · {{ formatDate(selected.assessment_date) }}</h2>
              <StatusChip :tone="isCurrent ? 'run' : isPreparation(selected) ? 'wait' : 'neutral'">{{ isCurrent ? 'Decisão actual' : phases[selected.phase] }}</StatusChip>
            </div>
            <a class="ds-table-action" :href="route('supplier-assessments.pdf', selected.id)"><Download class="size-4" aria-hidden="true" /> Ficha PDF</a>
          </div>
          <div class="space-y-5 p-4 sm:p-5">
            <p v-if="!isCurrent && !isPreparation(selected)" class="pl-banner text-sm">Versão histórica. Consulte a situação actual no início da ficha.</p>
            <p v-if="selected.snapshot?.name && selected.snapshot.name !== supplier.name" class="pl-banner pl-banner-warn text-sm">Nome na avaliação · {{ selected.snapshot.name }}</p>
            <div class="flex flex-wrap items-start justify-between gap-4">
              <div>
                <span class="pl-muted text-xs">{{ isPreparation(selected) ? 'Proposta' : 'Resultado registado' }}</span>
                <h3 class="pl-d3 mt-1">{{ decisions[selected.status]?.label }} · Risco {{ risks[selected.risk_level]?.label.toLowerCase() }}</h3>
                <p class="pl-muted mt-1 text-sm">{{ scopeNames(selected.supply_scopes) || 'Sem âmbito discriminado' }}</p>
              </div>
              <div class="text-right">
                <strong class="pl-d2 pl-num">{{ selected.total_score }}<span class="pl-muted text-sm">/100</span></strong>
                <button v-if="previous" type="button" class="ds-link mt-1 block text-xs" @click="choose(previous.id)">{{ previous.reference }} · {{ previous.total_score }}/100</button>
              </div>
            </div>
            <dl class="grid grid-cols-2 gap-4 border-y border-[var(--pl-line)] py-4 sm:grid-cols-4">
              <div v-for="field in scoreFields" :key="field.key">
                <dt class="pl-muted text-xs">{{ field.label }}</dt>
                <dd class="pl-num mt-1 font-semibold">
                  {{ selected[field.key] || '—' }}<span class="pl-muted font-normal">/5</span>
                  <span class="mt-2 flex gap-1" aria-hidden="true">
                    <span v-for="i in 5" :key="i" class="h-1 w-5" :class="i <= selected[field.key] ? 'bg-[var(--pl-fg)]' : 'bg-[var(--pl-line)]'" />
                  </span>
                </dd>
              </div>
            </dl>
            <dl class="grid gap-3 text-sm sm:grid-cols-2">
              <div><dt class="pl-muted text-xs">Avaliado por</dt><dd>{{ selected.assessed_by?.name || 'Sem registo' }}</dd></div>
              <div><dt class="pl-muted text-xs">Responsável</dt><dd>{{ selected.owner?.name || 'Sem atribuição' }}</dd></div>
              <div v-if="selected.department"><dt class="pl-muted text-xs">Departamento</dt><dd>{{ selected.department.name }}</dd></div>
              <div v-if="selected.reviewer"><dt class="pl-muted text-xs">Decisão</dt><dd>{{ selected.reviewer.name }} · {{ formatDate(selected.reviewed_at) }}</dd></div>
              <div v-if="selected.next_review_at"><dt class="pl-muted text-xs">Próxima revisão</dt><dd>{{ formatDate(selected.next_review_at) }}</dd></div>
              <div v-if="!isCurrent && selected.scope_notes" class="sm:col-span-2"><dt class="pl-muted text-xs">Condições</dt><dd class="whitespace-pre-line">{{ selected.scope_notes }}</dd></div>
              <template v-for="(label, key) in recordText" :key="key">
                <div v-if="selected[key]" class="sm:col-span-2">
                  <dt class="pl-muted text-xs">{{ label }}</dt>
                  <dd class="break-words whitespace-pre-line">{{ selected[key] }}</dd>
                </div>
              </template>
            </dl>
            <div v-if="selected.evidence_reference || selected.snapshot?.files?.length" class="space-y-2 text-sm">
              <h3 class="font-semibold">Evidências</h3>
              <p v-if="selected.evidence_reference">{{ selected.evidence_reference }}</p>
              <a v-for="file in selected.snapshot?.files" :key="file.id" :href="fileLink(file)" class="ds-link flex items-center gap-2">
                <FileText class="size-4 shrink-0" aria-hidden="true" /><span class="break-all">{{ file.name }}</span>
              </a>
            </div>

            <div v-if="selected.follow_up_actions" class="space-y-2 border-l-2 border-[var(--pl-line)] pl-4 text-sm">
              <div class="flex flex-wrap items-baseline gap-2">
                <strong>{{ measures[selected.action_state] || 'Medidas propostas' }}</strong>
                <span v-if="selected.follow_up_due_at" :class="{ 'text-[var(--pl-bad)]': awaitingAction(selected) && selected.follow_up_due_at < today }">até {{ formatDate(selected.follow_up_due_at) }}</span>
              </div>
              <p class="break-words whitespace-pre-line">{{ selected.follow_up_actions }}</p>
            </div>
            <p v-if="(waiting || verify) && !reviewable" class="pl-banner text-sm">{{ can.edit ? 'Uma outra pessoa autorizada deve verificar este trabalho.' : 'A aguardar revisão por uma pessoa autorizada.' }}</p>
            <p v-if="waitingForCases" class="pl-banner pl-banner-warn text-sm">Verifique primeiro a eficácia das não conformidades desta avaliação.</p>
            <p v-if="decisionIssue" class="pl-banner pl-banner-warn text-sm">
              {{ decisionIssue }}
              <button v-if="entry.action" type="button" class="ds-link" @click="choose(entry.action.id)">{{ entry.action.reference }}</button>
            </p>
            <div v-if="isPreparation(selected) || awaitingAction(selected)" class="flex flex-wrap items-center justify-end gap-2">
              <button v-if="can.cancel && ['draft', 'returned'].includes(selected.phase)" type="button" class="ds-button ds-button-ghost" @click="drawer = 'cancel'">Cancelar preparação</button>
              <button v-if="editable" type="button" class="ds-button ds-button-primary" @click="drawer = 'edit'">{{ selected.phase === 'returned' ? 'Corrigir avaliação' : 'Continuar avaliação' }}</button>
              <template v-if="waiting && reviewable">
                <button type="button" class="ds-button ds-button-secondary" @click="drawer = 'return'">Devolver</button>
                <button type="button" class="ds-button ds-button-primary" :disabled="Boolean(decisionIssue)" @click="drawer = 'decide'"><Check aria-hidden="true" /> Confirmar decisão</button>
              </template>
              <button v-if="selected.action_state === 'open' && can.edit" type="button" class="ds-button ds-button-primary" @click="drawer = 'implement'">Registar execução</button>
              <template v-if="verify && reviewable">
                <button type="button" class="ds-button ds-button-secondary" @click="drawer = 'revise'">Pedir novas medidas</button>
                <button type="button" class="ds-button ds-button-primary" :disabled="waitingForCases" @click="drawer = 'verify'">Verificar eficácia</button>
              </template>
            </div>
          </div>
        </section>

        <section v-if="selected.history.length" class="pl-panel" aria-label="Histórico desta avaliação">
          <div class="pl-panel-head"><h2 class="font-semibold">Histórico · {{ selected.reference }}</h2></div>
          <ol class="divide-y divide-[var(--pl-line)]">
            <li v-for="(event, index) in [...selected.history].reverse()" :key="index" class="space-y-1 px-5 py-3 text-sm">
              <div class="flex flex-wrap items-baseline justify-between gap-1">
                <strong>{{ event.title }}</strong>
                <span class="pl-muted text-xs">{{ event.by }} · {{ formatDate(event.at, true) }}</span>
              </div>
              <p v-if="event.note" class="break-words whitespace-pre-line">{{ event.note }}</p>
              <a v-for="file in event.files" :key="file.id" :href="fileLink(file)" class="ds-link block break-all">{{ file.name }}</a>
            </li>
          </ol>
        </section>
      </div>
      <aside class="min-w-0 space-y-5">
        <section class="pl-panel" aria-label="Histórico de avaliações">
          <div class="pl-panel-head"><h2 class="font-semibold">Avaliações</h2><span class="pl-num pl-muted text-sm">{{ assessments.length }}</span></div>
          <div v-if="entry.scores.length > 1" class="flex items-center justify-between gap-3 border-b border-[var(--pl-line)] px-4 py-3 text-xs">
            <span class="pl-muted">Evolução da nota</span>
            <Sparkline class="w-32" :values="entry.scores" :label="'Pontuações · ' + entry.scores.join(', ')" />
          </div>
          <ol class="max-h-[34rem] divide-y divide-[var(--pl-line)] overflow-y-auto">
            <li v-for="row in assessments" :key="row.id">
              <button type="button" class="w-full border-l-2 border-transparent px-4 py-3 text-left text-sm hover:bg-[var(--pl-layer)] aria-pressed:border-[var(--pl-fg)] aria-pressed:bg-[var(--pl-layer)]" :aria-pressed="selected.id === row.id" @click="choose(row.id)">
                <span class="flex flex-wrap items-baseline justify-between gap-1"><strong>{{ row.reference }}</strong><span class="pl-muted text-xs">{{ formatDate(row.assessment_date) }}</span></span>
                <span class="mt-1 flex flex-wrap items-center gap-2">
                  <span>{{ isPreparation(row) || row.phase === 'cancelled' ? phases[row.phase] : decisions[row.status]?.label + ' · ' + row.total_score + '/100' }}</span>
                  <StatusChip v-if="row.id === current?.id" tone="run">Actual</StatusChip>
                </span>
                <span v-if="awaitingAction(row)" class="pl-muted mt-1 block text-xs">{{ measures[row.action_state] }} · {{ formatDate(row.follow_up_due_at) }}</span>
              </button>
            </li>
          </ol>
        </section>
        <p v-if="supplier.address" class="pl-muted break-words text-sm">{{ supplier.address }}</p>
      </aside>
    </div>
    <div v-else class="pl-panel space-y-2 p-5 text-sm">
      <h2 class="font-semibold">Primeira qualificação</h2>
      <p class="pl-muted">Defina os fornecimentos abrangidos, avalie os quatro critérios e junte evidências para revisão.</p>
    </div>

    <SupplierActivity ref="activityPanel" :context-lab-id="contextLabId" :activity="activity" :can="can" :supplier="supplier" @link="drawer = 'link'" />
    <SupplierAssessmentForm v-if="['new', 'edit'].includes(drawer)" :entry="entry" :assessment="drawer === 'edit' ? selected : null"
      :people="people" :departments="departments" :context-lab-id="contextLabId" :actor="can.actor" :today="today" @closed="close" />
    <SupplierReview v-else-if="drawer" :operation="drawer" :entry="entry" :assessment="drawer === 'hold' ? current : selected"
      :context-lab-id="contextLabId" :revision="revision" :decision-issue="decisionIssue" @closed="close" />
  </div>
</template>
