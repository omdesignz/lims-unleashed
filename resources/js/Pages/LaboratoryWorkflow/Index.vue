<script setup>
import { computed, ref } from 'vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import { Head, Link, router } from '@inertiajs/vue3'
import {
  ArrowRight as ArrowRightIcon,
  FlaskConical as BeakerIcon,
  CircleCheck as CheckCircleIcon,
  ClipboardCheck as ClipboardDocumentCheckIcon,
  Clock as ClockIcon,
  FileCheck as DocumentCheckIcon,
  Search as MagnifyingGlassIcon,
  X as XMarkIcon,
} from '@lucide/vue'
import Layout from '@/Shared/Layouts/Layout.vue'
import BaseInput from '@/Components/base/BaseInput.vue'
import BaseSelect from '@/Components/base/BaseSelect.vue'
import CheckboxInput from '@/Components/base/CheckboxInput.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import { counted, laboratoryTime, laboratoryTimeZone } from '@/Utils/presentation.mjs'

defineOptions({
  layout: Layout,
})

const props = defineProps({
  dossiers: {
    type: Array,
    default: () => [],
  },
  workSamples: { type: Object, default: () => ({ data: [], total: 0, links: [] }) },
  workload: { type: Object, default: () => ({ origins: {} }) },
  stats: {
    type: Object,
    default: () => ({}),
  },
  filters: {
    type: Object,
    default: () => ({}),
  },
  stageOptions: {
    type: Array,
    default: () => [],
  },
})

const search = ref(props.filters.search || '')
const stage = ref(props.filters.stage || '')
const assignment = ref(props.filters.assignment || '')
const overdue = ref(Boolean(props.filters.overdue))
const hasFilters = computed(() => Boolean(search.value || stage.value || assignment.value || overdue.value))

const metrics = computed(() => [
  { label: 'Propostas aceites', value: props.stats.total || 0, note: 'dossiers comerciais', icon: ClipboardDocumentCheckIcon },
  { label: 'Aguardar amostra', value: props.stats.awaiting_samples || 0, note: 'sem recepção associada', icon: ClockIcon },
  { label: 'Em execução', value: props.stats.in_execution || 0, note: 'recepção a aprovação', icon: BeakerIcon },
  { label: 'Emitidos', value: props.stats.issued || 0, note: `${props.stats.awaiting_release || 0} por libertar`, icon: DocumentCheckIcon },
])

const workloadMetrics = computed(() => {
  const workload = props.workload

  return [
    { label: 'Amostras', value: workload.total || 0, note: `${workload.issued || 0} com boletim emitido` },
    { label: 'Por concluir', value: workload.open || 0, note: 'Sem boletim emitido' },
    { label: 'Prazo ultrapassado', value: workload.overdue || 0, note: `${workload.without_due_date || 0} sem prazo registado`, tone: workload.overdue ? 'bad' : null },
    { label: 'Sem responsável', value: workload.unassigned || 0, note: 'Trabalho por concluir' },
    { label: 'A meu cargo', value: workload.assigned_to_me || 0, note: 'Trabalho por concluir' },
    { label: 'Tempo médio até 1.ª emissão', value: workload.average_turnaround_days == null ? '—' : `${workload.average_turnaround_days} d`, note: `${counted(workload.turnaround_count || 0, 'amostra emitida', 'amostras emitidas')} nos últimos 30 dias · dias corridos` },
  ]
})

function applyFilters() {
  router.get(route('laboratory-workflow.index'), {
    search: search.value || undefined,
    stage: stage.value || undefined,
    assignment: assignment.value || undefined,
    overdue: overdue.value ? 1 : undefined,
  }, {
    preserveState: true,
    preserveScroll: true,
    replace: true,
  })
}

function clearFilters() {
  search.value = ''
  stage.value = ''
  assignment.value = ''
  overdue.value = false
  applyFilters()
}

/**
 * Stage tones from the dossier service, read as the shared status chip tones:
 * waiting is amber, work under way is the accent, closed work is green.
 */
function stageChipTone(tone) {
  return {
    hold: 'wait',
    instrument: 'neutral',
    review: 'run',
    release: 'run',
    complete: 'ok',
  }[tone] || 'neutral'
}

function formatDate(value) {
  if (!value) return 'Sem data'

  return new Intl.DateTimeFormat('pt-AO', {
    timeZone: laboratoryTimeZone,
    day: '2-digit',
    month: 'short',
    year: 'numeric',
  }).format(laboratoryTime(value))
}
</script>

<template>
  <div class="pl-page space-y-6">
    <Head title="Fluxo laboratorial" />
    <PageHeader title="Fluxo laboratorial" lede="Acompanhe propostas aceites, recepções directas e controlo interno até à emissão do boletim." />

    <section aria-labelledby="workload-heading" class="space-y-3">
      <h2 id="workload-heading" class="font-semibold">Carga de trabalho do laboratório</h2>
      <p class="text-sm text-[var(--ds-text-muted)]">Todas as origens, independentemente dos filtros: {{ workload.origins?.proposal || 0 }} com proposta · {{ workload.origins?.direct || 0 }} directas · {{ workload.origins?.internal || 0 }} internas. Amostras canceladas excluídas.</p>
      <dl class="pl-cells">
        <div v-for="metric in workloadMetrics" :key="metric.label" class="pl-cell" :class="{ 'pl-cell-bad': metric.tone === 'bad' }">
          <dt class="pl-k pl-muted">{{ metric.label }}</dt>
          <dd class="pl-cell-value">{{ metric.value }}</dd>
          <dd class="text-xs text-[var(--pl-muted)]">{{ metric.note }}</dd>
        </div>
      </dl>
    </section>

    <!-- The search reaches both lists below; each list carries its own filters in its header. -->
    <div>
      <form class="pl-filter" role="search" aria-label="Procurar trabalho" @submit.prevent="applyFilters">
        <label for="workflow-search" class="pl-filter-prompt"><MagnifyingGlassIcon aria-hidden="true" /><span class="sr-only">Amostra, proposta, código ou cliente</span></label>
        <BaseInput id="workflow-search" v-model="search" type="search" data-bare class="pl-filter-input" maxlength="100" placeholder="Amostra, proposta, código ou cliente" />
        <button type="submit" class="ds-button ds-button-quiet">Procurar</button>
        <button v-if="hasFilters" type="button" class="ds-chip" @click="clearFilters">Limpar filtros <XMarkIcon class="h-3.5 w-3.5" aria-hidden="true" /></button>
      </form>
    </div>

    <section class="ds-panel overflow-hidden" aria-labelledby="direct-work-heading">
      <div class="flex flex-wrap items-center justify-between gap-3 border-b border-[var(--ds-border)] px-5 py-4">
        <div>
          <h2 id="direct-work-heading" class="text-base font-semibold text-[var(--ds-text)]">Fila de amostras · {{ workSamples.total }}</h2>
          <p class="mt-1 text-sm text-[var(--ds-text-muted)]">Propostas, recepções directas e controlo interno. Cada amostra aparece uma única vez.</p>
        </div>
        <Link :href="route('vap_samples.queue')" class="ds-button ds-button-secondary">Todas as amostras</Link>
      </div>
      <div class="flex flex-wrap items-end gap-x-6 gap-y-3 border-b border-[var(--ds-border)] px-5 py-3" role="group" aria-label="Filtrar a fila de amostras">
        <div class="w-full sm:w-72">
          <BaseSelect v-model="assignment" label="Responsável" @update:model-value="applyFilters">
            <option value="">Todas as amostras</option><option value="mine">A meu cargo · por concluir</option><option value="unassigned">Sem responsável · por concluir</option>
          </BaseSelect>
        </div>
        <label class="flex min-h-10 items-center gap-2 text-sm"><CheckboxInput v-model="overdue" @update:model-value="applyFilters" />Só prazos ultrapassados</label>
      </div>
      <div v-if="workSamples.data.length" class="divide-y divide-[var(--ds-border)]">
        <article v-for="sample in workSamples.data" :key="sample.id" class="flex flex-col gap-4 p-5 lg:flex-row lg:items-center lg:justify-between">
          <div class="min-w-0">
            <div class="flex flex-wrap items-center gap-2">
              <Link :href="sample.show_url" class="font-mono text-sm font-semibold text-primary-800 hover:underline dark:text-primary-200">{{ sample.code }}</Link>
              <StatusChip :tone="stageChipTone(sample.needs_scope_review ? 'hold' : sample.stage.tone)">{{ sample.needs_scope_review ? 'Âmbito por rever' : sample.stage.label }}</StatusChip>
            </div>
            <h3 class="mt-2 break-words font-semibold text-[var(--ds-text)]">{{ sample.name }}</h3>
            <p class="mt-1 text-sm text-[var(--ds-text-muted)]">{{ sample.origin }} · {{ sample.customer || 'Cliente não registado' }} · {{ counted(sample.analyses_count, 'análise') }}</p>
            <p class="mt-1 text-xs text-[var(--ds-text-soft)]">Recebida em {{ formatDate(sample.received_at) }} · {{ sample.received_by || 'Responsável de recepção não registado' }}</p>
            <p class="mt-1 text-xs text-[var(--ds-text-muted)]">Responsável pelo trabalho: {{ sample.owner || 'Por atribuir no dossier' }}</p>
            <p v-if="sample.report_due_on" class="mt-1 text-xs" :class="sample.overdue ? 'font-semibold text-amber-800 dark:text-amber-200' : 'text-[var(--ds-text-muted)]'">Entrega acordada: {{ sample.report_due_on }}{{ sample.overdue ? ' · Prazo ultrapassado' : '' }}</p>
            <p v-if="sample.needs_scope_review" class="mt-2 text-xs text-amber-800 dark:text-amber-200">O âmbito emitido está ausente. É necessária revisão técnica antes de registar resultados.</p>
          </div>
          <Link :href="sample.next_action.url" class="ds-button ds-button-primary shrink-0">{{ sample.next_action.label }}<ArrowRightIcon class="h-4 w-4" /></Link>
        </article>
      </div>
      <p v-else class="px-5 py-8 text-sm text-[var(--ds-text-muted)]">Nenhuma amostra corresponde aos filtros.</p>
      <nav v-if="workSamples.last_page > 1" class="flex items-center justify-between gap-3 border-t border-[var(--ds-border)] p-4" aria-label="Páginas da fila de amostras">
        <Link v-if="workSamples.prev_page_url" :href="workSamples.prev_page_url" class="ds-button ds-button-secondary" preserve-scroll>Anterior</Link><span v-else />
        <span class="text-sm text-[var(--ds-text-muted)]">{{ workSamples.current_page }} / {{ workSamples.last_page }}</span>
        <Link v-if="workSamples.next_page_url" :href="workSamples.next_page_url" class="ds-button ds-button-secondary" preserve-scroll>Seguinte</Link><span v-else />
      </nav>
    </section>

    <h2 class="text-base font-semibold text-[var(--ds-text)]">Dossiers de propostas aceites</h2>

    <dl class="pl-cells">
      <div v-for="metric in metrics" :key="metric.label" class="pl-cell">
        <dt class="pl-k pl-muted"><component :is="metric.icon" class="h-4 w-4" aria-hidden="true" />{{ metric.label }}</dt>
        <dd class="pl-cell-value">{{ metric.value }}</dd>
        <dd class="text-xs text-[var(--pl-muted)]">{{ metric.note }}</dd>
      </div>
    </dl>

    <section class="ds-panel overflow-hidden" aria-label="Dossiers de propostas aceites">
      <div class="flex flex-wrap items-end gap-4 border-b border-[var(--ds-border)] px-5 py-3" role="group" aria-label="Filtrar os dossiers">
        <div class="w-full sm:w-72">
          <BaseSelect id="workflow-stage" v-model="stage" label="Etapa da proposta" @update:model-value="applyFilters">
            <option value="">Todas as etapas</option>
            <option v-for="option in stageOptions" :key="option.value" :value="option.value">{{ option.label }}</option>
          </BaseSelect>
        </div>
      </div>

      <div v-if="dossiers.length" class="divide-y divide-[var(--ds-border)]">
        <article v-for="dossier in dossiers" :key="dossier.id" class="p-5 lg:p-6">
          <div class="grid gap-5 xl:grid-cols-[minmax(15rem,0.8fr)_minmax(28rem,1.6fr)_18rem] xl:items-start">
            <div class="min-w-0">
              <div class="flex flex-wrap items-center gap-2">
                <Link :href="dossier.links.proposal_url" class="font-mono text-sm font-bold text-primary-800 hover:underline dark:text-primary-200">
                  {{ dossier.proposal_number }}
                </Link>
                <StatusChip :tone="stageChipTone(dossier.stage.tone)">{{ dossier.stage.label }}</StatusChip>
              </div>
              <h2 class="mt-3 truncate text-base font-bold text-[var(--ds-text)]" :title="dossier.customer">{{ dossier.customer }}</h2>
              <p class="mt-1 truncate text-xs font-semibold text-[var(--ds-text-muted)]" :title="dossier.service_location">
                {{ dossier.department || 'Sem departamento' }} · {{ dossier.service_location || 'Sem local' }}
              </p>
              <p class="mt-3 text-xs leading-5 text-[var(--ds-text-soft)]">Aceite em {{ formatDate(dossier.accepted_at) }}</p>
            </div>

            <div class="min-w-0">
              <ol class="grid grid-cols-6 gap-1" :aria-label="`Etapas de ${dossier.proposal_number}`">
                <li v-for="(step, index) in dossier.steps" :key="step.key" class="min-w-0 text-center">
                  <div class="flex items-center">
                    <span v-if="index > 0" :class="['h-px flex-1', step.status === 'pending' ? 'bg-[var(--ds-border)]' : 'bg-emerald-500']" />
                    <span
                      :class="[
                        'flex h-7 w-7 shrink-0 items-center justify-center border text-xs font-bold',
                        step.status === 'complete'
                          ? 'border-emerald-600 bg-emerald-600 text-white'
                          : step.status === 'current'
                            ? 'border-primary-600 bg-primary-50 text-primary-800 ring-2 ring-primary-200 dark:bg-primary-500/10 dark:text-primary-100 dark:ring-primary-500/20'
                            : 'border-[var(--ds-border-strong)] bg-[var(--ds-panel)] text-[var(--ds-text-soft)]'
                      ]"
                    >
                      <CheckCircleIcon v-if="step.status === 'complete'" class="h-4 w-4" />
                      <span v-else>{{ index + 1 }}</span>
                    </span>
                    <span v-if="index < dossier.steps.length - 1" :class="['h-px flex-1', step.status === 'complete' ? 'bg-emerald-500' : 'bg-[var(--ds-border)]']" />
                  </div>
                  <span class="mt-2 block truncate text-xs font-bold text-[var(--ds-text-soft)]" :title="step.label">{{ step.label }}</span>
                </li>
              </ol>

              <dl class="mt-5 grid grid-cols-4 divide-x divide-[var(--ds-border)] border-y border-[var(--ds-border)] py-3">
                <div class="px-3 first:pl-0">
                  <dt class="text-xs font-bold uppercase text-[var(--ds-text-soft)]">Amostras</dt>
                  <dd class="mt-1 text-sm font-bold text-[var(--ds-text)]">{{ dossier.counts.samples }}</dd>
                </div>
                <div class="px-3">
                  <dt class="text-xs font-bold uppercase text-[var(--ds-text-soft)]">Análises</dt>
                  <dd class="mt-1 text-sm font-bold text-[var(--ds-text)]">{{ dossier.counts.analyses }}</dd>
                </div>
                <div class="px-3">
                  <dt class="text-xs font-bold uppercase text-[var(--ds-text-soft)]">Aprovados</dt>
                  <dd class="mt-1 text-sm font-bold text-[var(--ds-text)]">{{ dossier.counts.approved_results }}/{{ dossier.counts.results }}</dd>
                </div>
                <div class="px-3">
                  <dt class="text-xs font-bold uppercase text-[var(--ds-text-soft)]">Boletins</dt>
                  <dd class="mt-1 text-sm font-bold text-[var(--ds-text)]">{{ dossier.counts.validated_reports }}/{{ dossier.counts.reports }}</dd>
                </div>
              </dl>
            </div>

            <aside class="border-l-4 border-primary-500 bg-[var(--ds-panel-subtle)] p-4">
              <p class="text-xs font-bold text-[var(--ds-text)]">{{ dossier.primary_action.label }}</p>
              <p class="mt-1 text-xs leading-5 text-[var(--ds-text-muted)]">{{ dossier.primary_action.description }}</p>
              <p v-if="dossier.blockers.length" class="mt-3 text-xs font-semibold leading-5 text-amber-800 dark:text-amber-200">
                {{ dossier.blockers[0] }}
              </p>

              <button v-if="dossier.primary_action.disabled" type="button" class="ds-button ds-button-secondary mt-4 w-full" disabled>
                {{ dossier.primary_action.label }}
              </button>
              <Link
                v-else-if="dossier.primary_action.method === 'post'"
                :href="dossier.primary_action.url"
                method="post"
                as="button"
                class="ds-button ds-button-primary mt-4 w-full"
              >
                {{ dossier.primary_action.label }}
                <ArrowRightIcon class="h-4 w-4" />
              </Link>
              <Link v-else :href="dossier.primary_action.url" class="ds-button ds-button-primary mt-4 w-full">
                {{ dossier.primary_action.label }}
                <ArrowRightIcon class="h-4 w-4" />
              </Link>
            </aside>
          </div>
        </article>
      </div>

      <div v-else class="px-5 py-16 text-center">
        <ClipboardDocumentCheckIcon class="mx-auto h-9 w-9 text-[var(--ds-text-soft)]" />
        <h2 class="ds-heading mt-4 text-base">Nenhum dossier nesta fila</h2>
        <p class="ds-copy mx-auto mt-2 max-w-lg text-sm">Ajuste os filtros ou aguarde a aceitação de uma proposta comercial.</p>
      </div>
    </section>
  </div>
</template>
