<script setup>
import LinkedDocuments from '@/Components/LinkedDocuments.vue'
import { computed, ref } from 'vue'
import { Head, Link } from '@inertiajs/vue3'
import { ArrowUpRight, CheckCircle2, Circle, FileDown, Link2, Paperclip, Pencil } from '@lucide/vue'
import Layout from '@/Shared/Layouts/Layout.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import Journey from '@/Components/plano/Journey.vue'
import NextStepBar from '@/Components/plano/NextStepBar.vue'
import ImprovementForm from './partials/ImprovementForm.vue'
import ImprovementHistory from './partials/ImprovementHistory.vue'
import ImprovementWork from './partials/ImprovementWork.vue'
import { deltaLabel, figure, improvementTone, nextStep, targetLabel } from '@/Support/improvements.mjs'
import { formatDate } from '@/Utils/presentation.mjs'

defineOptions({ layout: Layout })

const props = defineProps({
  qualityDocuments: { type: Object, default: null },
  improvement: { type: Object, required: true }, labId: { type: Number, required: true },
  sourceTypes: { type: [Object, Array], required: true }, people: { type: Array, required: true },
  areas: { type: Object, required: true }, priorities: { type: Object, required: true },
  today: { type: String, required: true }, nextWeek: { type: String, required: true },
  operatorId: { type: Number, required: true }, canManage: Boolean, canWork: Boolean,
})
const item = computed(() => props.improvement)
const editing = ref(false)
const work = ref(null)
function open(operation, subject = null) { work.value = { operation, subject } }
const planning = computed(() => ['proposed', 'rework'].includes(item.value.stage))
const managing = computed(() => props.canManage && planning.value)
const ongoing = computed(() => ['implementing', 'verifying'].includes(item.value.stage))
const step = computed(() => nextStep(item.value, props))
const actions = computed(() => item.value.actions.filter(row => row.cycle === item.value.cycle))
const earlier = computed(() => item.value.actions.filter(row => row.cycle !== item.value.cycle))
const decision = computed(() => item.value.events.find(row => ['dismiss', 'revise', 'reopen', 'verify'].includes(row.operation)))
const journey = computed(() => {
  const row = item.value
  const current = { proposed: 1, rework: 1, implementing: 2, verifying: 3, recheck: 3, effective: 4, dismissed: 2 }[row.stage]
  const steps = [
    ['Proposta', row.proposer, formatDate(row.created_at)],
    ['Plano', row.stage === 'dismissed' ? 'Não prosseguida' : planning.value ? row.label : 'Ciclo ' + row.cycle, planning.value ? 'Até ' + formatDate(row.decide_by) : row.owner],
    ['Execução', row.total ? row.done + ' de ' + row.total + (row.total === 1 ? ' acção' : ' acções') : 'Por atribuir', row.implemented_at ? formatDate(row.implemented_at) : row.stage === 'implementing' ? 'Até ' + formatDate(row.deadline) : ''],
    ['Eficácia', row.outdated ? 'Rever conclusão' : row.stage === 'effective' ? 'Confirmada' : row.reviewer || 'Por definir',
      row.verified_at ? formatDate(row.verified_at) : row.verify_on ? 'A partir de ' + formatDate(row.verify_on) : ''],
  ]
  return steps.slice(0, row.stage === 'dismissed' ? 2 : 4).map(([label, title, note], index) => ({
    label, title, note, state: index === current ? 'current' : index < current ? 'done' : 'todo',
  }))
})
const facts = computed(() => {
  const row = item.value
  return [
    ['Área', props.areas[row.area]], ['Prioridade', props.priorities[row.priority]],
    [planning.value ? 'Responsável' : 'Coordenação', row.owner || 'Por atribuir'],
    ...(planning.value ? [['Decidir até', formatDate(row.decide_by)]] : []),
    ...(row.reviewer && !planning.value ? [['Verificação', row.reviewer], ['Data prevista', formatDate(row.verify_on)]] : []),
    ['Proposta por', row.proposer], ['Registada a', formatDate(row.created_at)],
  ]
})
</script>

<template>
  <div class="pl-page space-y-5" data-template="dossier">
    <Head :title="item.reference + ' · ' + item.title" />
    <PageHeader :title="item.title" :trail="[{ title: 'Melhoria contínua', url: route('improvements.index') }, { title: item.reference }]">
      <template #badges>
        <StatusChip :tone="improvementTone(item)">{{ item.label }}</StatusChip>
        <StatusChip v-if="item.late" tone="bad">Em atraso</StatusChip>
        <StatusChip v-if="item.blocked" tone="wait">Com impedimentos</StatusChip>
      </template>
      <template #actions>
        <a :href="route('improvements.report', item.id)" class="ds-button ds-button-secondary"><FileDown aria-hidden="true" /> Ficha PDF</a>
        <button v-if="managing" type="button" class="ds-button ds-button-secondary" @click="editing = true"><Pencil aria-hidden="true" /> Editar proposta</button>
        <button v-if="canWork && item.open && !item.outdated" type="button" class="ds-button ds-button-secondary" @click="open('note')"><Paperclip aria-hidden="true" /> Acrescentar evidência</button>
      </template>
      <Journey :steps="journey" label="Percurso da melhoria" />
    </PageHeader>

    <NextStepBar v-if="item.open" label="A seguir">
      {{ step.text }}
      <template v-if="step.operation" #actions>
        <button type="button" class="ds-button ds-button-primary" @click="open(step.operation, step.action)">{{ step.label }}</button>
      </template>
    </NextStepBar>

    <p v-if="item.outdated || item.baseline_changed && ongoing" class="pl-banner pl-banner-bad" role="status">
      {{ item.baseline_changed ? 'O valor inicial do objectivo mudou. O plano precisa de ser revisto.' : 'Uma evidência usada na verificação mudou. A melhoria deixa de contar como eficaz até nova decisão.' }}
    </p>
    <p v-if="item.unavailable" class="pl-banner pl-banner-warn">Há pessoas da equipa sem acesso. Peça à gestão da qualidade que actualize as atribuições.</p>
    <div class="pl-dossier-grid">
      <div class="grid min-w-0 content-start gap-5">
        <section class="pl-panel min-w-0" aria-labelledby="mc-opportunity">
          <header class="pl-panel-head"><h2 id="mc-opportunity" class="pl-k">Oportunidade</h2></header>
          <div class="grid gap-4 p-5 text-sm wrap-anywhere">
            <p class="whitespace-pre-line">{{ item.opportunity }}</p>
            <div><h3 class="mb-1 font-semibold">Benefício esperado</h3><p class="whitespace-pre-line">{{ item.benefit }}</p></div>
          </div>
        </section>

        <section v-if="decision && ['rework', 'effective', 'dismissed', 'recheck'].includes(item.stage)" class="pl-panel min-w-0" aria-labelledby="mc-decision">
          <header class="pl-panel-head flex-wrap gap-2">
            <h2 id="mc-decision" class="pl-k">{{ item.outdated ? 'Decisão a rever' : decision.title }}</h2>
            <span class="text-xs text-[var(--pl-muted)]">{{ decision.by }} · {{ formatDate(decision.at) }}</span>
          </header>
          <div class="grid gap-3 p-5 text-sm wrap-anywhere">
            <p class="whitespace-pre-line">{{ decision.note }}</p>
            <p v-for="condition in decision.conditions?.filter(row => !row.ready) ?? []" :key="condition.reference" class="text-[var(--pl-muted)]">
              Condição pendente na verificação · {{ condition.reference }} · {{ condition.state }}
            </p>
            <div v-if="decision.next_steps">
              <h3 class="mb-1 font-semibold">{{ decision.outcome === 'effective' ? 'Como manter a melhoria' : 'A rever no próximo ciclo' }}</h3>
              <p class="whitespace-pre-line">{{ decision.next_steps }}</p>
            </div>
          </div>
        </section>

        <section v-if="item.cycle" class="pl-panel min-w-0" aria-labelledby="mc-measure">
          <header class="pl-panel-head flex-wrap gap-2">
            <h2 id="mc-measure" class="pl-k">Medição · Ciclo {{ item.cycle }}</h2>
            <span v-if="item.result != null" class="pl-num text-sm">{{ deltaLabel(item) }}</span>
          </header>
          <div class="grid min-w-0 gap-4 p-5 text-sm wrap-anywhere">
            <h3 class="font-semibold">{{ item.indicator }}</h3>
            <dl class="mc-values">
              <div><dt>Valor inicial</dt><dd>{{ figure(item.baseline, item.unit) }}</dd></div>
              <div><dt>Meta</dt><dd>{{ targetLabel(item) }}</dd></div>
              <div><dt>{{ item.outdated ? 'Resultado anterior' : 'Resultado' }}</dt><dd>{{ figure(item.result, item.unit) }}</dd></div>
            </dl>
            <p class="whitespace-pre-line">{{ item.method }}</p>
            <p v-if="item.baseline_period">
              <Link class="ds-link" :href="item.baseline_period.url">Referência · {{ item.baseline_period.reference }}</Link>
              <span v-if="item.baseline_period.metric.detail"> · {{ item.baseline_period.metric.detail }}</span>
              <span v-if="item.baseline_changed"> · Valor actual {{ figure(item.baseline_period.metric.value, item.unit) }}</span>
            </p>
            <p v-if="item.confirmation">
              <Link class="ds-link" :href="item.confirmation.url">Confirmação · {{ item.confirmation.reference }}</Link>
              <span v-if="item.confirmation.metric.detail"> · {{ item.confirmation.metric.detail }}</span>
              <span v-if="item.outdated"> · Valor actual {{ figure(item.confirmation.metric.value, item.unit) }}</span>
            </p>
            <p v-if="item.objective_id && item.stage === 'verifying' && !item.confirmations.length" class="ds-field-hint">
              Aguarda uma medição depois da execução. <Link class="ds-link" :href="route('quality-objectives.show', item.objective_id)">Consultar objectivo</Link>
            </p>
          </div>
        </section>

        <section v-if="actions.length" class="pl-panel min-w-0" aria-labelledby="mc-actions">
          <header class="pl-panel-head flex-wrap gap-2">
            <h2 id="mc-actions" class="pl-k">Acções · Ciclo {{ item.cycle }}</h2>
            <span class="pl-num text-sm">{{ item.done }} de {{ item.total }} {{ item.total === 1 ? 'concluída' : 'concluídas' }}</span>
          </header>
          <ol class="divide-y divide-[var(--pl-line)]">
            <li v-for="row in actions" :key="row.id" class="flex min-w-0 items-start gap-3 p-5 text-sm">
              <CheckCircle2 v-if="row.completed_at" aria-hidden="true" class="size-5 shrink-0 text-[var(--pl-ok)]" />
              <Circle v-else aria-hidden="true" class="size-5 shrink-0 text-[var(--pl-muted)]" />
              <div class="grid min-w-0 grow gap-2 wrap-anywhere">
                <h3 class="font-medium whitespace-pre-line">{{ row.description }}</h3>
                <p class="text-xs" :class="row.late || row.unavailable && !row.completed_at ? 'text-[var(--pl-bad)]' : 'text-[var(--pl-muted)]'">
                  {{ row.completed_by || row.owner }} · {{ row.completed_at ? 'Concluída a ' + formatDate(row.completed_at) : (row.late ? 'Em atraso · ' : 'Até ') + formatDate(row.due_on) }}
                  <span v-if="row.unavailable && !row.completed_at"> · Sem acesso</span>
                </p>
                <p v-if="row.implementation" class="whitespace-pre-line">{{ row.implementation }}</p>
                <div v-if="!row.completed_at && item.stage === 'implementing'" class="flex flex-wrap gap-x-4 gap-y-2">
                  <button v-if="canWork && row.owner_id === operatorId" type="button" class="ds-button ds-button-secondary" @click="open('complete', row)">Concluir acção</button>
                  <button v-if="canManage" type="button" class="ds-link py-1" @click="open(item.verify_on < today ? 'reschedule' : 'reassign', row)">{{ item.verify_on < today ? 'Ajustar verificação' : 'Reatribuir ou ajustar prazo' }}</button>
                </div>
              </div>
            </li>
          </ol>
          <details v-if="earlier.length" class="border-t border-[var(--pl-line)] p-5 text-sm">
            <summary class="cursor-pointer font-medium">Acções de ciclos anteriores · {{ earlier.length }}</summary>
            <div v-for="row in earlier" :key="row.id" class="mt-4 grid min-w-0 gap-1 wrap-anywhere">
              <p class="text-xs text-[var(--pl-muted)]">Ciclo {{ row.cycle }} · {{ row.owner }} · {{ row.completed_at ? formatDate(row.completed_at) : 'Interrompida' }}</p>
              <strong>{{ row.description }}</strong><p v-if="row.implementation" class="whitespace-pre-line">{{ row.implementation }}</p>
            </div>
          </details>
        </section>
        <LinkedDocuments :panel="qualityDocuments" />
        <ImprovementHistory :events="item.events" />
      </div>

      <aside class="grid min-w-0 content-start gap-5">
        <section class="pl-panel min-w-0">
          <header class="pl-panel-head"><h2 class="pl-k">Responsabilidade e prazos</h2></header>
          <dl class="grid min-w-0 gap-3 p-5 text-sm">
            <div v-for="[label, value] in facts" :key="label" class="flex justify-between gap-4 wrap-anywhere">
              <dt class="text-[var(--pl-muted)]">{{ label }}</dt><dd class="text-right font-medium">{{ value || '—' }}</dd>
            </div>
          </dl>
          <div v-if="canManage && (ongoing || item.outdated)" class="border-t border-[var(--pl-line)] px-5 py-3">
            <button type="button" class="ds-link text-sm" @click="open('reschedule')">Ajustar coordenação e verificação</button>
          </div>
        </section>
        <section v-if="item.links.length || managing && Object.keys(sourceTypes).length" class="pl-panel min-w-0" aria-labelledby="mc-links">
          <header class="pl-panel-head flex-wrap gap-2">
            <h2 id="mc-links" class="pl-k">Origens · {{ item.links.length }}</h2>
            <button v-if="managing" type="button" class="ds-link inline-flex items-center gap-1 text-sm" @click="open('link')"><Link2 class="size-4" aria-hidden="true" />Associar origem</button>
          </header>
          <ul v-if="item.links.length" class="divide-y divide-[var(--pl-line)]">
            <li v-for="row in item.links" :key="row.link_id" class="grid min-w-0 justify-items-start gap-2 p-5 text-sm wrap-anywhere">
              <p class="pl-k">{{ sourceTypes[row.type] }}</p>
              <Link v-if="!row.missing" :href="row.url" class="ds-link inline-flex items-center gap-1">
                {{ row.reference }} <ArrowUpRight aria-hidden="true" class="size-4 shrink-0" />
              </Link>
              <strong v-else>{{ row.reference }}</strong>
              <p v-if="row.title">{{ row.title }}</p>
              <p v-if="row.detail">{{ row.detail }}</p>
              <p class="text-xs text-[var(--pl-muted)]">{{ row.state }}</p>
              <StatusChip v-if="row.required && !planning" :tone="row.ready ? 'ok' : 'wait'">{{ row.ready ? 'Condição cumprida' : 'Aguarda conclusão' }}</StatusChip>
              <p v-if="row.baseline_cycle" class="text-xs">Valor inicial · Ciclo {{ row.baseline_cycle }}</p>
              <p v-if="row.confirmation_cycle" class="text-xs">Verificação · Ciclo {{ row.confirmation_cycle }}</p>
              <button v-if="managing && !row.baseline_cycle && !row.confirmation_cycle" type="button" class="ds-link text-xs" @click="open('unlink', row)">Retirar ligação</button>
            </li>
          </ul>
          <p v-else class="p-5 text-sm text-[var(--pl-muted)]">Associe avaliações de clientes, constatações ou períodos de um objectivo antes de preparar o plano.</p>
        </section>
        <div v-if="canManage" class="flex flex-wrap items-center gap-3">
          <button v-if="planning" type="button" class="ds-button ds-button-ghost" @click="open('dismiss')">Não prosseguir</button>
          <button v-else-if="ongoing" type="button" class="ds-button ds-button-ghost" @click="open('revise')">Devolver plano para revisão</button>
          <button v-else type="button" class="ds-button ds-button-secondary" @click="open('reopen')">Reabrir melhoria</button>
        </div>
      </aside>
    </div>

    <ImprovementForm v-if="editing" :item="item" :people="people" :lab-id="labId" :today="today" :next-week="nextWeek"
      :areas="areas" :priorities="priorities" :source-types="sourceTypes" @closed="editing = false" />
    <ImprovementWork v-if="work" :key="work.operation" v-bind="work" :item="item" :people="people" :source-types="sourceTypes" :today="today" @closed="work = null" />
  </div>
</template>

<style scoped>
.mc-values { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: .75rem; }
.mc-values > div { border-left: 2px solid var(--pl-line); padding-left: .85rem; }
.mc-values > div:last-child { border-color: var(--pl-accent); }
.mc-values dt { color: var(--pl-muted); font-size: .8rem; }
.mc-values dd { margin-top: .2rem; font-size: clamp(1.05rem, 2vw, 1.4rem); font-weight: 600; font-variant-numeric: tabular-nums; }
@media (max-width: 470px) {
  .mc-values { grid-template-columns: minmax(0, 1fr); }
  .mc-values > div { display: flex; align-items: baseline; justify-content: space-between; gap: .6rem; }
}
</style>
