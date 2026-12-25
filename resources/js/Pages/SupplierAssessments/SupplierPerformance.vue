<script setup>
import { computed } from 'vue'
import { ArrowDownRight } from '@lucide/vue'
import { evidenceAvailable } from '@/Support/supplierAssessments.mjs'
import { formatDate } from '@/Utils/presentation.mjs'

const props = defineProps({ metrics: Object, snapshot: Object, reference: String, can: Object })
defineEmits(['inspect'])
const rate = value => value == null ? '—' : value + '%'
const percent = row => row.scheduled ? Math.round(row.punctual / row.scheduled * 100) : null
const measures = computed(() => {
  const data = props.metrics
  const old = props.snapshot?.metrics
  return [
    { key: 'deliveries', label: 'Linhas recebidas', value: data.deliveries, then: old?.deliveries,
      note: data.overdue_lines ? data.overdue_lines + ' em atraso' : 'Sem atrasos em aberto', late: data.overdue_lines },
    { key: 'punctuality', label: 'Entregas no prazo', value: rate(data.on_time_rate), then: rate(old?.on_time_rate),
      note: data.on_time_rate == null ? 'Sem data prevista' : 'Com data prevista', problem: data.on_time_rate != null && data.on_time_rate < 85 },
    { key: 'deviations', label: 'Desvios na recepção', value: data.deviations, then: old?.deviations,
      note: 'Não conformidades', problem: data.deviations },
    { key: 'rejected_lots', label: 'Lotes rejeitados', value: data.rejected_lots ?? 0, then: old?.rejected_lots ?? 0,
      note: 'Controlo interno, sem NC associada', problem: data.rejected_lots },
    { key: 'services', label: 'Serviços executados', value: data.services, then: old?.services,
      note: data.scheduled ? rate(percent(data)) + ' no prazo' : 'Sem prazos registados' },
    { key: 'failed_calibrations', label: 'Calibrações rejeitadas', value: data.failed_calibrations, then: old?.failed_calibrations,
      note: 'Serviços externos', problem: data.failed_calibrations },
    { key: 'reported', label: 'NC registadas', value: data.cases, then: old?.cases, note: 'Todas as origens' },
  ]
})
</script>

<template>
  <section class="space-y-3" aria-labelledby="supplier-performance">
    <div class="flex flex-wrap items-baseline justify-between gap-2">
      <h2 id="supplier-performance" class="font-semibold">Desempenho · Últimos 12 meses</h2>
      <p v-if="snapshot?.metrics" class="pl-muted text-xs">Comparação com {{ reference }} · {{ formatDate(snapshot.on) }}</p>
    </div>
    <dl class="pl-cells">
      <div v-for="measure in measures" :key="measure.label" class="pl-cell">
        <dt class="pl-k">
          <button v-if="evidenceAvailable(measure.key, can) && measure.value && measure.value !== '—'" type="button"
            class="inline-flex items-center gap-1 text-left hover:underline" :aria-label="'Consultar ' + measure.label.toLowerCase()"
            aria-controls="supplier-activity" @click="$emit('inspect', measure.key)">
            {{ measure.label }} <ArrowDownRight class="size-3.5 shrink-0" aria-hidden="true" />
          </button>
          <template v-else>{{ measure.label }}</template>
        </dt>
        <dd>
          <div class="flex flex-wrap items-baseline gap-2">
            <strong class="pl-cell-value pl-num" :class="{ 'text-[var(--pl-bad)]': measure.problem }">{{ measure.value }}</strong>
            <span v-if="snapshot?.metrics && measure.then !== measure.value" class="pl-muted text-xs">antes {{ measure.then }}</span>
          </div>
          <button v-if="measure.late && can.orders" type="button" class="ds-link mt-1 text-xs !text-[var(--pl-bad)]" aria-controls="supplier-activity" @click="$emit('inspect', 'overdue_lines')">{{ measure.note }}</button>
          <p v-else class="mt-1 text-xs" :class="measure.late ? 'text-[var(--pl-bad)]' : 'pl-muted'">{{ measure.note }}</p>
        </dd>
      </div>
    </dl>
    <p v-if="metrics.unresolved" class="pl-banner flex-wrap text-sm" :class="metrics.critical ? 'pl-banner-bad' : 'pl-banner-warn'">
      <strong>NC por verificar · {{ metrics.unresolved }}</strong>
      <span>{{ metrics.critical ? 'Há desvios críticos que impedem novas contratações.' : metrics.serious ? 'Resolva os desvios graves antes de aprovar sem restrições.' : 'Inclui casos de períodos anteriores.' }}</span>
      <button v-if="can.cases" type="button" class="ds-link" aria-controls="supplier-activity" @click="$emit('inspect', 'unresolved')">Ver pendências</button>
    </p>
  </section>
</template>
