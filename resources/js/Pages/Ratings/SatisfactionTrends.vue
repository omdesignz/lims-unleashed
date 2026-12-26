<script setup>
import { computed } from 'vue'
import { Link } from '@inertiajs/vue3'
import { ArrowUpRight, FileDown, Target } from '@lucide/vue'
import { comparison, displayScore, percentage, subjects } from '@/Support/satisfaction.mjs'
import { aim, frequencies } from '@/Support/objectives.mjs'
import { counted, formatDate } from '@/Utils/presentation.mjs'

const props = defineProps({
  report: { type: Object, required: true }, type: { type: String, default: '' },
  objectives: { type: Array, required: true }, canSetTarget: Boolean,
})
const period = computed(() => ({ start_date: props.report.from, end_date: props.report.to, type: props.type || undefined }))
const records = (scope, extra = {}) => route('ratings.index', { ...period.value, scope, ...extra })
const delta = computed(() => comparison(props.report.satisfaction, props.report.previous.satisfaction))
const targets = { customer_satisfaction: 'Definir meta de satisfação', low_ratings: 'Limitar pontuações baixas' }
const available = computed(() => Object.keys(targets).filter(key => !props.objectives.some(item => item.source === key)))
</script>

<template>
  <div class="grid min-w-0 gap-5">
    <div class="flex flex-wrap items-baseline justify-between gap-2 text-sm">
      <strong>Portal · {{ formatDate(report.from) }} a {{ formatDate(report.to) }}</strong>
      <span class="pl-muted">Comparação com {{ formatDate(report.previous.from) }} a {{ formatDate(report.previous.to) }}</span>
      <a :href="route('ratings.report', period)" class="ds-button ds-button-secondary"><FileDown aria-hidden="true" />Relatório PDF</a>
    </div>
    <div class="pl-cells" aria-label="Indicadores dos clientes">
      <Link :href="records('all')" class="pl-cell">
        <span class="pl-cell-label">Satisfação</span>
        <strong class="pl-cell-value">{{ report.total ? percentage(report.satisfaction) : '—' }}</strong>
        <span class="pl-muted text-xs">{{ report.satisfied }} de {{ report.total }}{{ delta ? ' · ' + delta : '' }}</span>
      </Link>
      <Link :href="records('all')" class="pl-cell">
        <span class="pl-cell-label">Média por avaliação</span>
        <strong class="pl-cell-value">{{ displayScore(report.average) }}</strong>
        <span class="pl-muted text-xs">{{ counted(report.total, 'resposta') }} · Escala de 1 a 5</span>
      </Link>
      <Link :href="records('low')" class="pl-cell" :class="{ 'pl-cell-bad': report.low }">
        <span class="pl-cell-label">Pontuação baixa</span>
        <strong class="pl-cell-value">{{ report.low }}</strong>
        <span class="pl-muted text-xs">{{ percentage(report.low_rate) }} · Ver respostas</span>
      </Link>
      <Link :href="route('ratings.index', { tab: 'invitations', ...period })" class="pl-cell">
        <span class="pl-cell-label">Taxa de resposta</span>
        <strong class="pl-cell-value">{{ report.issued ? percentage(report.response_rate) : '—' }}</strong>
        <span class="pl-muted text-xs">{{ report.answered }} de {{ counted(report.issued, 'convite') }}</span>
      </Link>
    </div>
    <p class="pl-muted max-w-5xl text-sm leading-6">
      A satisfação conta avaliações com média de pelo menos 4 e nenhuma nota de 1 ou 2. Cada resposta conta uma vez.
      A taxa de resposta inclui convites emitidos neste período e respondidos até ao fim do período. Exclui os revogados.
    </p>
    <section v-if="report.low" class="flex flex-wrap items-center justify-between gap-3 border-l-2 border-[var(--pl-bad)] bg-[var(--pl-layer)] px-4 py-3 text-sm" aria-labelledby="low-follow-up">
      <div>
        <h2 id="low-follow-up" class="font-semibold">Seguimento das pontuações baixas</h2>
        <p class="pl-muted mt-1 text-xs">Estado actual das respostas recebidas neste período</p>
      </div>
      <div class="flex flex-wrap items-center gap-x-5 gap-y-2">
        <Link :href="records('low_pending')" class="ds-link py-2">{{ report.low_follow_up.pending }} por acompanhar</Link>
        <Link v-if="report.low_follow_up.overdue" :href="records('low_overdue')" class="ds-link py-2 text-[var(--pl-bad)]">{{ report.low_follow_up.overdue }} em atraso</Link>
        <Link :href="records('low_closed')" class="ds-link py-2">{{ counted(report.low_follow_up.closed, 'encerrada') }}</Link>
      </div>
    </section>
    <div v-if="report.total" class="grid min-w-0 items-start gap-5 xl:grid-cols-[minmax(0,1.3fr)_minmax(0,1fr)]">
      <section class="pl-panel min-w-0" aria-labelledby="by-month">
        <header class="pl-panel-head"><h2 id="by-month" class="font-semibold">Evolução das respostas</h2><span class="pl-k">{{ report.total }} no período</span></header>
        <div class="min-w-0 px-4 py-2"><slot /></div>
        <div class="divide-y divide-[var(--pl-line)] border-t border-[var(--pl-line)]">
          <div class="period-row pl-k pl-muted"><span>Período</span><span>Respostas</span><span>Satisfação</span><span>Baixas</span></div>
          <Link v-for="row in report.trend" :key="row.bucket" :href="records('all', { start_date: row.from, end_date: row.to })" class="period-row pl-num text-sm hover:bg-[var(--pl-layer)]">
            <span class="ds-link">{{ row.bucket }}</span><span>{{ row.total }}</span>
            <strong>{{ row.total ? percentage(row.satisfaction) : '—' }}</strong><span :class="{ 'text-[var(--pl-bad)]': row.low }">{{ row.low }}</span>
          </Link>
        </div>
      </section>
      <section class="pl-panel min-w-0" aria-labelledby="by-criterion">
        <header class="pl-panel-head"><h2 id="by-criterion" class="font-semibold">Resultados por critério</h2></header>
        <p class="pl-muted px-5 pt-4 text-sm">Primeiro os critérios com maior proporção de notas 1 e 2.</p>
        <ol class="divide-y divide-[var(--pl-line)] px-5">
          <li v-for="row in report.criteria" :key="row.type + row.id + row.name" class="grid min-w-0 gap-2 py-4 text-sm">
            <div class="flex items-start justify-between gap-2"><strong class="wrap-anywhere">{{ row.name }}</strong><strong class="pl-num shrink-0">{{ displayScore(row.average) }} / 5</strong></div>
            <div class="h-1.5 bg-[var(--pl-line)]" aria-hidden="true"><div class="h-full bg-[var(--pl-accent)]" :style="{ width: row.average * 20 + '%' }" /></div>
            <div class="pl-muted flex flex-wrap justify-between gap-x-3 gap-y-1 text-xs">
              <span>{{ subjects[row.type] }} · {{ counted(row.total, 'resposta') }}</span>
              <span v-if="row.previous != null">{{ comparison(row.average, row.previous, 'pts') }}</span>
            </div>
            <Link v-if="row.low" :href="records('low', { type: row.type, criterion: row.id, criterion_label: row.name })" class="ds-link flex items-center gap-1 justify-self-start py-1 text-sm">
              {{ row.low }} com nota baixa · {{ percentage(row.low_rate) }} <ArrowUpRight aria-hidden="true" class="size-4" />
            </Link>
          </li>
        </ol>
      </section>
    </div>
    <div v-else class="pl-panel grid gap-2 p-6 text-sm" role="status">
      <strong>Sem avaliações de clientes neste período</strong>
      <p class="pl-muted">Altere o período ou consulte os convites que ainda aguardam resposta.</p>
    </div>
    <div class="grid min-w-0 items-start gap-5 lg:grid-cols-2">
      <section v-if="report.total" class="pl-panel min-w-0">
        <header class="pl-panel-head"><h2 class="font-semibold">Serviços avaliados</h2></header>
        <div class="divide-y divide-[var(--pl-line)] text-sm">
          <Link v-for="item in report.subjects" :key="item.type" :href="records('all', { type: item.type })" class="flex flex-wrap items-center justify-between gap-2 p-4 hover:bg-[var(--pl-layer)]">
            <span class="grid gap-1"><strong>{{ subjects[item.type] }}</strong><span class="pl-muted">{{ counted(item.total, 'resposta') }} · {{ item.low }} com nota baixa</span></span>
            <span class="ds-link">{{ percentage(item.satisfaction) }} <ArrowUpRight class="inline size-4" aria-hidden="true" /></span>
          </Link>
          <div class="flex flex-wrap gap-3 p-4">
            <Link :href="records('requested')" class="ds-link">{{ counted(report.requested, 'pedido de resposta', 'pedidos de resposta') }}</Link>
            <Link :href="records('linked')" class="ds-link">{{ report.complaints }} com reclamação</Link>
          </div>
        </div>
      </section>
      <section v-if="objectives.length || canSetTarget" class="pl-panel min-w-0">
        <header class="pl-panel-head"><h2 class="font-semibold">Objectivos da qualidade</h2><Target class="size-4" aria-hidden="true" /></header>
        <div class="grid gap-4 p-5 text-sm">
          <p class="pl-muted">As metas abrangem todos os serviços do portal. Abra o objectivo para verificar o resultado no período em que se aplica.</p>
          <Link v-for="item in objectives" :key="item.id" :href="item.url" class="grid gap-1">
            <span class="ds-link">{{ item.reference }} · {{ item.title }} <ArrowUpRight class="inline size-4" aria-hidden="true" /></span>
            <span>{{ aim(item) }} · {{ frequencies[item.frequency].label }}</span>
          </Link>
          <div v-if="canSetTarget && available.length" class="flex flex-wrap gap-3">
            <Link v-for="key in available" :key="key" class="ds-link" :href="route('quality-objectives.index', { indicator: key })">{{ targets[key] }}</Link>
          </div>
        </div>
      </section>
    </div>
  </div>
</template>

<style scoped>
.period-row { display: grid; align-items: baseline; grid-template-columns: repeat(3, minmax(0, 1fr)) minmax(0, .7fr); gap: .35rem; padding: .8rem 1.15rem; text-align: right; }
.period-row > :first-child { text-align: left; }
@media (max-width: 430px) {
  .period-row { padding-inline: .65rem; font-size: .75rem; }
  .period-row.pl-k { font-size: .625rem; letter-spacing: 0; }
}
</style>
