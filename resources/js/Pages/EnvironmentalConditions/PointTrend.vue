<script setup>
import { computed, ref, watch } from 'vue'
import { Link } from '@inertiajs/vue3'
import { Pause, Pencil, Play, Plus, X } from '@lucide/vue'
import PlanoChart from '@/Components/plano/PlanoChart.vue'
import { band, channels, configured, frequency, place, trendFor } from '@/Support/environment.mjs'
import { formatDate, formatQuantity, laboratoryTimeZone } from '@/Utils/presentation.mjs'

const props = defineProps({
  item: { type: Object, required: true },
  period: { type: Number, required: true },
  canAdd: Boolean, canManage: Boolean,
})
defineEmits(['measure', 'plan', 'close', 'period'])
const metrics = computed(() => channels.filter(field => configured(props.item.limits, field) || props.item.trend.some(row => row[field.key] != null)))
const key = ref('')
const metric = computed(() => metrics.value.find(field => field.key === key.value) || metrics.value[0] || channels[0])
watch(() => props.item.id, () => { key.value = '' })
const tick = new Intl.DateTimeFormat('pt-AO', { timeZone: laboratoryTimeZone, day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' })
const chart = computed(() => {
  const item = props.item
  const field = metric.value
  const { rows, values, points, consistent } = trendFor(item, field)
  const { min, max, label, unit } = field
  const reference = consistent ? [min, max].filter(name => item.limits[name] != null).map(name => ({
    value: Number(item.limits[name]), label: (name === max ? 'Máximo ' : 'Mínimo ') + formatQuantity(item.limits[name]) + ' ' + unit, tone: 'bad',
  })) : []
  if (reference.length === 2 && reference[0].value === reference[1].value) reference.pop()
  return {
    label, unit, points, consistent, reference,
    categories: rows.map(row => tick.format(new Date(row.at + '+01:00'))),
    series: [{ name: label, data: values }],
  }
})
const facts = computed(() => {
  const item = props.item
  const range = item.range?.[metric.value.key]
  return [
    { label: 'Limites actuais', value: band(item.limits, metric.value) },
    { label: 'Mínimo e máximo', value: range?.[0] == null ? '—' : range.map(formatQuantity).join(' a ') + ' ' + metric.value.unit },
    { label: 'Leituras', value: formatQuantity(item.readings) },
    { label: 'Fora dos limites', value: formatQuantity(item.excursions) },
    { label: 'Conformidade', value: item.compliance == null ? 'Sem avaliação' : formatQuantity(item.compliance) + ' %' },
    { label: 'Última leitura', value: item.latest ? formatDate(item.latest.recorded_at, true) : 'Por registar' },
  ]
})
const plan = computed(() => props.item.plan)
const limitsText = limits => channels.filter(field => configured(limits, field)).map(field => field.label + ' ' + band(limits, field)).join(' · ')
</script>

<template>
  <section class="pl-panel min-w-0" aria-labelledby="area-title">
    <header class="pl-panel-head h-auto flex-wrap gap-3 py-4">
      <div class="grid min-w-0 gap-1">
        <h2 id="area-title" class="pl-d3 wrap-anywhere">{{ plan ? place(item) : item.area }}</h2>
        <span v-if="plan" class="text-sm pl-muted">Versão {{ plan.version }} · {{ plan.owner || 'Sem responsável' }} · A cada {{ frequency(plan.interval_minutes).label }}</span>
        <span v-else class="text-sm pl-muted">Leituras pontuais de toda a área</span>
      </div>
      <div class="flex flex-wrap items-center gap-2">
        <button v-if="canManage && plan && (plan.active || !plan.unavailable)" type="button" class="ds-button ds-button-ghost" @click="$emit('plan', plan.active ? 'pause' : 'resume')">
          <component :is="plan.active ? Pause : Play" aria-hidden="true" /> {{ plan.active ? 'Suspender' : 'Retomar' }}
        </button>
        <button v-if="canManage" type="button" class="ds-button ds-button-secondary" @click="$emit('plan', 'configure')">
          <Pencil aria-hidden="true" /> {{ plan ? 'Rever plano' : 'Criar plano' }}
        </button>
        <button v-if="canAdd && (!plan || plan.active)" type="button" class="ds-button ds-button-primary" :disabled="plan?.unavailable" @click="$emit('measure')">
          <Plus aria-hidden="true" /> Registar leitura
        </button>
        <button type="button" class="ds-icon-button" aria-label="Fechar detalhe do ponto" @click="$emit('close')"><X aria-hidden="true" /></button>
      </div>
    </header>
    <div v-if="plan" class="space-y-2 border-b border-[var(--pl-line)] px-5 py-4 text-sm">
      <p class="font-medium wrap-anywhere">{{ limitsText(plan.limits) }}</p>
      <div class="flex flex-wrap items-center gap-x-4 gap-y-1">
        <span v-if="plan.active" :class="{ 'text-[var(--pl-warn)]': plan.due }">Próxima leitura · {{ formatDate(plan.due_at, true) }}</span>
        <span v-else>Monitorização suspensa</span>
        <Link v-if="plan.equipment" :href="plan.equipment.url" class="ds-link wrap-anywhere">{{ plan.equipment.code }} {{ plan.equipment.name }} · {{ plan.equipment.label }}</Link>
      </div>
      <p v-if="plan.instructions" class="pl-muted whitespace-pre-line wrap-anywhere">{{ plan.instructions }}</p>
      <p v-if="plan.unavailable" class="pl-banner pl-banner-warn">O equipamento do ponto está indisponível. Confirme o estado na ficha ou substitua o instrumento no plano.</p>
      <p v-else-if="plan.active && plan.equipment_required && !plan.equipment" class="pl-muted">Para medir neste ponto é necessário acesso ao instrumento do plano.</p>
    </div>
    <p v-if="!item.latest" class="px-5 py-4 text-sm pl-muted">A tendência ficará disponível depois da primeira medição neste ponto.</p>
    <div v-else class="flex flex-wrap items-center justify-between gap-2 px-4 pt-4">
      <div class="flex flex-wrap gap-1" role="group" aria-label="Medição">
        <button v-for="field in metrics" :key="field.key" type="button" :aria-pressed="field.key === metric.key"
          class="ds-button" :class="field.key === metric.key ? 'ds-button-secondary' : 'ds-button-ghost'" @click="key = field.key">{{ field.label }}</button>
      </div>
      <div class="pl-segmented" role="group" aria-label="Período da tendência">
        <button v-for="days in [7, 30, 90]" :key="days" type="button" :aria-pressed="period === days" @click="$emit('period', days)">{{ days }} dias</button>
      </div>
    </div>
    <div v-if="item.latest" class="grid min-w-0 lg:grid-cols-[minmax(0,1fr)_18rem]">
      <div class="min-w-0 p-4">
        <PlanoChart kind="line" :label="chart.label + ' em ' + place(item)" :categories="chart.categories" :series="chart.series"
          format="decimal" :unit="chart.unit" :reference="chart.reference" :points="chart.points" :height="234"
          empty-text="Sem medições neste período. Alargue o período ou registe uma leitura." />
        <p class="pl-muted text-xs">Últimas 60 leituras do período. A conformidade inclui apenas as leituras avaliadas.
          <span v-if="!chart.consistent">Os limites mudaram. Cada desvio está marcado com base nos limites da respectiva leitura.</span>
        </p>
      </div>
      <dl class="pl-facts content-start border-t border-[var(--pl-line)] lg:border-l lg:border-t-0">
        <div v-for="fact in facts" :key="fact.label" class="pl-fact"><dt>{{ fact.label }}</dt><dd class="tabular-nums">{{ fact.value }}</dd></div>
      </dl>
    </div>
    <details v-if="plan?.history?.length" class="border-t border-[var(--pl-line)] px-5 py-3 text-sm">
      <summary class="cursor-pointer font-medium">Histórico do plano · {{ plan.history.length }}</summary>
      <ol class="mt-4 grid gap-3">
        <li v-for="entry in plan.history" :key="entry.version" class="grid gap-1 border-l-2 border-[var(--pl-line)] pl-3 wrap-anywhere">
          <strong>V{{ entry.version }} · {{ entry.description }}</strong>
          <span>{{ entry.by }} · {{ formatDate(entry.at, true) }}</span>
          <span class="pl-muted">{{ limitsText(entry.limits) }} · A cada {{ frequency(entry.interval_minutes).label }}</span>
          <p v-if="entry.reason">{{ entry.reason }}</p>
        </li>
      </ol>
    </details>
  </section>
</template>
