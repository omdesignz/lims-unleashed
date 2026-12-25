<script setup>
import { computed, ref } from 'vue'
import { Link } from '@inertiajs/vue3'
import { ArrowUpRight, ChevronDown, FilePenLine, Plus, RefreshCw } from '@lucide/vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import { inputsWithoutDecision, remainingInputs, reviewInputState } from '@/Support/managementReviews.mjs'
import { counted, formatDate, formatQuantity } from '@/Utils/presentation.mjs'

const props = defineProps({
  topics: { type: Array, required: true }, period: { type: Object, required: true },
  briefing: { type: Object, required: true }, commitments: { type: Array, required: true },
  writable: Boolean, refreshing: Boolean,
})
const emit = defineEmits(['assess', 'decide', 'refresh', 'open'])
const filter = ref('')
const expanded = ref(null)
const pending = computed(() => remainingInputs(props.topics))
const reviewed = computed(() => props.topics.length - pending.value.length)
const unlinked = computed(() => inputsWithoutDecision(props.topics, props.commitments))
const matches = {
  attention: row => row.alert || row.changed || row.assessment?.assessment === 'attention',
  pending: row => row.changed || !row.assessment,
  decisions: row => unlinked.value.includes(row),
}
const filters = computed(() => [
  ['', 'Todas', props.topics.length],
  ['attention', 'Atenção', props.topics.filter(matches.attention).length],
  ['pending', 'Por analisar', pending.value.length],
  ...(unlinked.value.length || filter.value === 'decisions' ? [['decisions', 'Intervenções sem decisão', unlinked.value.length]] : []),
])
const rows = computed(() => filter.value ? props.topics.filter(matches[filter.value]) : props.topics)
const tied = key => props.commitments.filter(item => item.input_key === key && item.state !== 'withdrawn')
</script>

<template>
  <section class="grid min-w-0 content-start gap-4" aria-labelledby="input-title">
    <div class="flex flex-wrap items-center justify-between gap-3">
      <div>
        <h2 id="input-title" class="font-semibold">{{ formatDate(period.from) }} a {{ formatDate(period.to) }}</h2>
        <p class="mt-1 text-sm text-[var(--pl-muted)]" role="status">
          {{ reviewed }} de {{ topics.length }} entradas analisadas
          <template v-if="briefing.frozen"> · Dados de {{ formatDate(briefing.captured_at, true) }}</template>
        </p>
      </div>
      <div v-if="!briefing.frozen" class="flex flex-wrap gap-2">
        <button type="button" class="ds-button ds-button-secondary" :disabled="refreshing" @click="emit('refresh')">
          <RefreshCw aria-hidden="true" :class="{ 'motion-safe:animate-spin': refreshing }" /> {{ refreshing ? 'A actualizar…' : 'Actualizar entradas' }}
        </button>
        <button v-if="writable && pending.length" type="button" class="ds-button ds-button-secondary" :disabled="refreshing" @click="emit('assess', pending[0])">
          <FilePenLine aria-hidden="true" /> {{ reviewed ? 'Continuar análise' : 'Analisar entradas' }}
        </button>
      </div>
    </div>
    <div class="flex flex-wrap gap-2" role="group" aria-label="Filtrar entradas">
      <button v-for="[key, label, count] in filters" :key="key" type="button" class="min-h-9 border px-3 text-xs font-medium" :class="filter === key ? 'border-[var(--pl-accent)] bg-[var(--pl-layer)] text-[var(--pl-accent-text)]' : 'border-[var(--pl-line)] text-[var(--pl-muted)]'" :aria-pressed="filter === key" @click="filter = key">{{ label }} · {{ count }}</button>
    </div>
    <div v-if="rows.length" class="pl-panel min-w-0 divide-y divide-[var(--pl-line)]">
      <div class="hidden grid-cols-[minmax(0,1.3fr)_minmax(0,1fr)_8.5rem] gap-4 bg-[var(--pl-layer)] px-4 py-3 text-xs font-medium text-[var(--pl-muted)] lg:grid">
        <span>Entrada e actividade</span><span>{{ briefing.frozen ? 'Situação na reunião' : 'Situação actual' }}</span><span>Análise</span>
      </div>
      <article v-for="row in rows" :key="row.key" class="min-w-0">
        <h3>
          <button type="button" class="grid w-full min-w-0 gap-2 p-4 text-left text-sm font-normal tracking-normal hover:bg-[var(--pl-layer)] lg:grid-cols-[minmax(0,1.3fr)_minmax(0,1fr)_8.5rem] lg:items-center lg:gap-4"
            :aria-expanded="expanded === row.key" :aria-controls="expanded === row.key ? 'topic-' + row.key : undefined" @click="expanded = expanded === row.key ? null : row.key">
            <span class="grid min-w-0 grid-cols-[auto_1fr] items-start gap-3">
              <strong class="pl-num min-w-8 text-xl leading-6">{{ formatQuantity(row.value) }}</strong>
              <span class="grid min-w-0 gap-1">
                <strong>{{ row.label }}</strong>
                <span class="text-xs leading-5 text-[var(--pl-muted)]">{{ row.period_detail ?? row.detail }}</span>
              </span>
            </span>
            <span class="grid gap-1 text-xs leading-5 max-lg:pl-11" :class="row.late || row.failed ? 'font-medium text-[var(--pl-bad)]' : 'text-[var(--pl-muted)]'">
              <span v-if="row.work">{{ row.work }}</span>
              <span v-if="row.delta !== null">{{ row.delta > 0 ? '+' : '' }}{{ row.delta }} face à revisão anterior</span>
              <span v-if="tied(row.key).length" class="font-medium text-[var(--pl-accent-text)]">{{ counted(tied(row.key).length, 'decisão', 'decisões') }}</span>
              <span v-if="!row.work && row.delta === null && !tied(row.key).length" class="hidden lg:block">—</span>
            </span>
            <span class="flex items-center justify-between gap-2 max-lg:pl-11">
              <StatusChip :tone="reviewInputState(row).tone">{{ reviewInputState(row).label }}</StatusChip>
              <ChevronDown class="size-4 shrink-0" :class="{ 'rotate-180': expanded === row.key }" aria-hidden="true" />
            </span>
          </button>
        </h3>
        <div v-if="expanded === row.key" :id="'topic-' + row.key" class="grid gap-4 border-t border-[var(--pl-line)] p-4 text-sm">
          <p v-if="row.changed" class="pl-banner pl-banner-warn">Os dados mudaram depois da análise. Confirme a avaliação antes de submeter a acta.</p>
          <div v-if="row.assessment" class="grid gap-1 border-l-2 border-[var(--pl-accent)] pl-3">
            <p v-if="row.assessment.note" class="whitespace-pre-line wrap-anywhere">{{ row.assessment.note }}</p>
            <p class="text-xs text-[var(--pl-muted)]">{{ row.assessment.by }} · {{ formatDate(row.assessment.at, true) }}</p>
          </div>
          <ul v-if="row.records.length" class="divide-y divide-[var(--pl-line)]">
            <li v-for="entry in row.records" :key="entry.url" class="flex flex-wrap items-center justify-between gap-3 py-3">
              <div class="grid min-w-0 flex-1 basis-52 gap-1">
                <Link :href="entry.url" class="ds-link flex items-center gap-1 wrap-anywhere">{{ entry.reference }} · {{ entry.state }} <ArrowUpRight class="size-4 shrink-0" aria-hidden="true" /></Link>
                <p class="line-clamp-2 wrap-anywhere">{{ entry.title }}</p>
                <p v-if="entry.deadline" class="text-xs wrap-anywhere" :class="entry.late ? 'font-medium text-[var(--pl-bad)]' : 'text-[var(--pl-muted)]'">{{ entry.owner || 'Por atribuir' }} · {{ entry.late ? 'Em atraso' : 'Até' }} {{ formatDate(entry.deadline) }}</p>
              </div>
              <button v-if="writable && entry.type" type="button" class="ds-table-action" :aria-label="'Propor decisão para ' + entry.reference" @click="emit('decide', row, entry)"><Plus aria-hidden="true" /> Decisão</button>
            </li>
          </ul>
          <button v-for="item in tied(row.key)" :key="item.id" class="ds-link justify-self-start text-left wrap-anywhere" type="button" @click="emit('open', item.id)">{{ item.reference }} · {{ item.decision }}</button>
          <div class="flex flex-wrap gap-x-5 gap-y-2 text-xs">
            <Link v-if="row.url" :href="row.url" class="ds-link">Consultar registos</Link>
            <Link v-for="link in row.shortcuts" :key="link.url" :href="link.url" class="ds-link">{{ link.label }}</Link>
          </div>
          <div v-if="writable" class="flex flex-wrap gap-2">
            <button type="button" class="ds-button ds-button-primary" @click="emit('assess', row)"><FilePenLine aria-hidden="true" /> {{ row.assessment ? 'Rever análise' : 'Registar análise' }}</button>
            <button type="button" class="ds-button ds-button-secondary" @click="emit('decide', row)"><Plus aria-hidden="true" /> Propor decisão</button>
          </div>
        </div>
      </article>
    </div>
    <p v-else class="pl-panel p-5 text-sm" role="status">Nenhuma entrada neste filtro.</p>
    <p class="text-xs leading-5 text-[var(--pl-muted)]">A actividade refere-se ao período indicado. As pendências incluem ciclos anteriores. {{ briefing.frozen ? 'As ligações abrem os registos actuais.' : '' }}</p>
  </section>
</template>
