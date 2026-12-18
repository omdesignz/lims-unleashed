<script setup>
import { computed, reactive, ref, watch } from 'vue'
import { Head, Link, router } from '@inertiajs/vue3'
import { ChartColumn, ChevronRight, FlaskConical } from '@lucide/vue'
import DateRangePicker from '@/Components/base/DateRangePicker.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import { usePermission } from '@/Composables/usePermissions'
import Layout from '@/Shared/Layouts/Layout.vue'
import { formatCurrency, formatDate, formatQuantity, laboratoryDate, laboratoryTimeZone, shiftCalendarDay } from '@/Utils/presentation.mjs'

defineOptions({ layout: Layout })

const props = defineProps({
  total_records: Number,
  total_finalized_records: Number,
  total_to_be_finalized_records: Number,
  average_response_time: String,
  measured_records: Number,
  total_invoice_amount: { type: String, default: null },
  query: Object,
  months: Array,
})
const { hasPermission } = usePermission()
const query = reactive({ date: props.query.date })
const loading = ref(false)
const error = ref('')
const today = laboratoryDate(new Date())
const presets = [
  { label: 'Histórico', date: null },
  { label: 'Este mês', date: { start: today.slice(0, 8) + '01', end: today } },
  { label: '30 dias', accessible: 'Últimos 30 dias', date: { start: shiftCalendarDay(today, -29), end: today } },
]
const monthName = new Intl.DateTimeFormat('pt-AO', { timeZone: laboratoryTimeZone, month: 'long', year: 'numeric' })
const peak = computed(() => Math.max(1, ...props.months.map(item => item.total)))
const total = computed(() => props.total_records)
const finalized = computed(() => props.total_finalized_records)
const pending = computed(() => props.total_to_be_finalized_records)
const cancelled = computed(() => Math.max(0, total.value - finalized.value - pending.value))
const completionRate = computed(() => total.value ? Math.round(finalized.value / total.value * 100) + '%' : '—')
const period = computed(() => {
  const { start, end } = props.query.date || {}
  if (start && end) return `${formatDate(start)} a ${formatDate(end)}`
  if (start) return `Desde ${formatDate(start)}`
  return end ? `Até ${formatDate(end)}` : 'Todo o histórico'
})

function sameRange(first, second) {
  return (first?.start ?? null) === (second?.start ?? null) && (first?.end ?? null) === (second?.end ?? null)
}

function monthRange(month) {
  const last = shiftCalendarDay(month, -1, 1)
  const { start, end } = props.query.date || {}
  return { start: start > month ? start : month, end: end < last ? end : last }
}

watch(() => props.query.date, value => { query.date = value })
watch(() => query.date, (date, previous, onCleanup) => {
  if (sameRange(date, props.query.date)) return
  error.value = ''
  loading.value = true
  router.get(route('metrics.index'), date ? { date } : {}, {
    replace: true, preserveState: true, preserveScroll: true,
    onCancelToken: token => onCleanup(() => token.cancel()),
    onError: errors => { error.value = Object.values(errors)[0] },
    onFinish: () => { loading.value = false },
  })
})
</script>

<template>
  <div class="pl-page space-y-6">
    <Head title="Indicadores laboratoriais" />
    <PageHeader title="Indicadores laboratoriais" lede="Acompanhe as amostras pela data de recepção e pelo estado actual.">
      <template #actions>
        <Link :href="route('analytics.board')" class="ds-button ds-button-secondary">
          <ChartColumn aria-hidden="true" /> Os meus gráficos
        </Link>
        <Link v-if="hasPermission('view_analysis')" :href="route('analysis.index')" class="ds-button ds-button-primary">
          <FlaskConical aria-hidden="true" /> Fila analítica
        </Link>
      </template>
    </PageHeader>

    <div class="flex flex-wrap items-end justify-between gap-4">
      <div class="flex grow flex-wrap gap-2 sm:grow-0" role="group" aria-label="Intervalos rápidos">
        <button v-for="item in presets" :key="item.label" type="button" class="ds-button grow" :aria-label="item.accessible"
          :aria-pressed="sameRange(item.date, query.date)"
          :class="sameRange(item.date, query.date) ? 'ds-button-primary' : 'ds-button-secondary'"
          @click="query.date = item.date">{{ item.label }}</button>
      </div>
      <div class="w-full sm:max-w-sm">
        <DateRangePicker v-model="query.date" />
      </div>
    </div>
    <p v-if="error" role="alert" class="text-sm text-[var(--pl-bad)]">{{ error }}</p>
    <p class="sr-only" role="status">{{ loading ? 'A actualizar…' : period + ' · ' + total + ' amostras' }}</p>

    <section class="ds-panel overflow-hidden" :aria-busy="loading" aria-labelledby="sample-summary">
      <div class="flex flex-wrap items-center justify-between gap-2 p-4 sm:px-6">
        <h2 id="sample-summary" class="font-semibold">Amostras recebidas</h2>
        <span class="text-sm text-[var(--pl-muted)]">{{ loading ? 'A actualizar…' : period }}</span>
      </div>
      <dl class="grid grid-cols-2 gap-px border-y border-[var(--pl-line)] bg-[var(--pl-line)] tabular-nums md:grid-cols-4">
        <div v-for="item in [
          { label: 'Total', count: total, color: 'var(--pl-fg)' },
          { label: 'Concluídas', count: finalized, color: 'var(--pl-ok)' },
          { label: 'Em curso', count: pending, color: 'var(--pl-accent-text)' },
          { label: 'Canceladas', count: cancelled, color: 'var(--pl-muted)' },
        ]" :key="item.label" class="min-w-0 bg-[var(--pl-bg)] p-4 sm:px-6">
          <dt class="text-sm text-[var(--pl-muted)]">{{ item.label }}</dt>
          <dd class="pl-d1 mt-1 break-words" :style="{ color: item.color }">{{ formatQuantity(item.count) }}</dd>
        </div>
      </dl>
      <div v-if="total" aria-hidden="true" class="flex h-2 bg-[var(--pl-line)]">
        <span class="bg-[var(--pl-ok)]" :style="{ width: finalized / total * 100 + '%' }"></span>
        <span class="bg-[var(--pl-accent)]" :style="{ width: pending / total * 100 + '%' }"></span>
      </div>
      <dl class="grid gap-5 p-4 sm:p-6 md:grid-cols-2" :class="{ 'lg:grid-cols-3': total_invoice_amount != null }">
        <div>
          <dt class="text-sm text-[var(--pl-muted)]">Taxa de conclusão</dt>
          <dd class="my-1 text-xl font-semibold">{{ completionRate }}</dd>
          <dd class="text-sm text-[var(--pl-muted)]">Face ao total recebido, incluindo cancelamentos.</dd>
        </div>
        <div>
          <dt class="text-sm text-[var(--pl-muted)]">Duração média da análise</dt>
          <dd class="my-1 text-xl font-semibold">{{ average_response_time ?? '—' }}</dd>
          <dd class="text-sm text-[var(--pl-muted)]">{{ formatQuantity(measured_records) }} de {{ formatQuantity(finalized) }} concluídas com início e fim válidos.</dd>
        </div>
        <div v-if="total_invoice_amount != null">
          <dt class="text-sm text-[var(--pl-muted)]">Facturas liquidadas</dt>
          <dd class="my-1 break-words text-xl font-semibold">{{ formatCurrency(total_invoice_amount) }}</dd>
          <dd class="text-sm text-[var(--pl-muted)]">Pela data de emissão da factura.</dd>
        </div>
      </dl>
    </section>

    <section aria-labelledby="receipts-by-month">
      <h2 id="receipts-by-month" class="font-semibold">Recepção por mês</h2>
      <p class="mt-1 text-sm text-[var(--pl-muted)]" v-if="!months.length">Não há recepções com data neste período.</p>
      <template v-else>
        <p class="mt-1 text-sm text-[var(--pl-muted)]">Até 12 meses com registos. <template v-if="months.length > 1 || !sameRange(monthRange(months[0].month), query.date)">Seleccione um mês para restringir o período.</template></p>
        <div class="mt-4 divide-y divide-[var(--pl-line)] border-y border-[var(--pl-line)]">
          <button v-for="item in months" :key="item.month" type="button"
            class="grid w-full grid-cols-[1fr_auto_auto] items-center gap-x-3 gap-y-2 py-3 text-left text-sm tabular-nums enabled:hover:bg-[var(--pl-layer)] sm:grid-cols-[10rem_1fr_6rem_12rem_auto] sm:px-4"
            :disabled="sameRange(monthRange(item.month), query.date)"
            @click="query.date = monthRange(item.month)">
            <span class="font-medium first-letter:uppercase">{{ monthName.format(new Date(item.month)) }}</span>
            <span aria-hidden="true" class="col-span-3 row-start-2 flex h-2 sm:col-span-1 sm:row-auto">
              <span class="bg-[var(--pl-accent)]" :style="{ width: item.total / peak * 100 + '%' }"></span>
            </span>
            <strong class="text-right">{{ formatQuantity(item.total) }}<span class="sr-only"> recebidas</span></strong>
            <span class="col-span-3 row-start-3 text-[var(--pl-muted)] sm:col-span-1 sm:row-auto sm:text-right">{{ formatQuantity(item.completed) }} concluídas</span>
            <ChevronRight class="size-4" :class="{ invisible: sameRange(monthRange(item.month), query.date) }" aria-hidden="true" />
          </button>
        </div>
      </template>
    </section>
  </div>
</template>
