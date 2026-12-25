<template>
  <div class="space-y-8">
    <div>
      <form class="pl-filter" role="search" aria-label="Âmbito da análise" @submit.prevent>
        <label for="analytics-period" class="pl-filter-prompt">Período</label>
        <div class="w-48">
          <BaseSelect id="analytics-period" v-model="filters.dateRange" aria-label="Período analítico">
            <option value="7d">Últimos 7 dias</option>
            <option value="30d">Últimos 30 dias</option>
            <option value="90d">Últimos 90 dias</option>
            <option value="1y">Último ano</option>
            <option value="custom">Período personalizado</option>
          </BaseSelect>
        </div>
        <template v-if="filters.dateRange === 'custom'">
          <div class="w-40"><BaseInput v-model="filters.startDate" type="date" aria-label="Data inicial" /></div>
          <div class="w-40"><BaseInput v-model="filters.endDate" type="date" aria-label="Data final" /></div>
        </template>
        <div class="w-52">
          <BaseSelect v-model="filters.categoryId" aria-label="Categoria">
            <option value="">Todas as categorias</option>
            <option v-for="category in categories" :key="category.id" :value="category.id">{{ category.name }}</option>
          </BaseSelect>
        </div>
        <div class="w-52">
          <BaseSelect v-model="filters.warehouseId" aria-label="Armazém">
            <option value="">Todos os armazéns</option>
            <option v-for="warehouse in warehouses" :key="warehouse.id" :value="warehouse.id">{{ warehouse.name }}</option>
          </BaseSelect>
        </div>
        <span class="pl-k pl-faint ml-auto" role="status">{{ isLoading ? 'A actualizar…' : periodLabel }}</span>
        <button v-if="hasScopedFilters" type="button" class="ds-chip" @click="clearScopedFilters">
          Limpar âmbito
          <XMarkIcon class="h-3.5 w-3.5" aria-hidden="true" />
        </button>
      </form>

      <dl class="pl-panel pl-facts pl-facts-2" aria-label="Indicadores do período" :aria-busy="isLoading">
        <div v-for="card in metricCards" :key="card.label" class="pl-fact">
          <dt>{{ card.label }}</dt>
          <dd>
            <span class="pl-num font-medium" :class="{ 'text-[var(--pl-bad)]': card.bad }">{{ card.value }}</span>
            <span class="block text-xs text-[var(--pl-muted)]">{{ card.detail }}</span>
          </dd>
        </div>
      </dl>
      <p v-if="requestError" class="pl-banner pl-banner-bad mt-3 text-sm" role="alert">{{ requestError }}</p>
    </div>

    <slot name="areas" />

    <div class="grid gap-6 xl:grid-cols-2" :class="{ 'opacity-70': isLoading }">
      <section class="pl-panel min-w-0" aria-labelledby="analytics-trend">
        <div class="pl-panel-head">
          <h2 id="analytics-trend" class="pl-k">Tendência de consumo</h2>
          <span class="pl-k pl-faint">Registos por dia</span>
        </div>
        <div v-if="consumptionTrend.length" class="min-h-72 p-4">
          <PlanoChart kind="column" label="Registos de consumo por dia" :categories="consumptionTrend.map((item) => formatTrendDay(item.date))" :series="[{ name: 'Registos de consumo', data: consumptionTrend.map((item) => Number(item.records ?? 0)) }]" />
        </div>
        <div v-else class="ds-empty-state m-4 grid justify-items-start gap-2 p-6">
          <span class="pl-k">Sem consumo no período</span>
          <p class="text-sm text-[var(--pl-muted)]">Alargue o período ou retire o filtro de categoria ou armazém.</p>
        </div>
      </section>

      <section class="pl-panel min-w-0" aria-labelledby="analytics-distribution">
        <div class="pl-panel-head">
          <h2 id="analytics-distribution" class="pl-k">Posições com existências</h2>
          <span class="pl-k pl-faint">{{ stockDistribution.length }} categorias</span>
        </div>
        <div v-if="stockDistribution.length" class="min-h-72 p-4">
          <PlanoChart kind="bar" label="Posições com existências por categoria" :categories="stockDistribution.map((item) => item.category || 'Sem categoria')" :series="[{ name: 'Posições', data: stockDistribution.map((item) => Number(item.positions ?? 0)) }]" />
        </div>
        <div v-else class="ds-empty-state m-4 grid justify-items-start gap-2 p-6">
          <span class="pl-k">Sem existências distribuídas</span>
          <p class="text-sm text-[var(--pl-muted)]">Não há unidades disponíveis neste âmbito.</p>
        </div>
      </section>

      <section class="pl-panel min-w-0" aria-labelledby="analytics-monthly">
        <div class="pl-panel-head">
          <h2 id="analytics-monthly" class="pl-k">Comparação mensal</h2>
          <span class="pl-k pl-faint">Registos · ano actual e anterior</span>
        </div>
        <div v-if="monthlyComparison.length" class="min-h-72 p-4">
          <PlanoChart kind="column" label="Registos de consumo por mês, ano actual e anterior" :categories="monthlyComparison.map((month, index) => monthLabels[index] ?? month.month)" :series="[{ name: 'Ano actual', data: monthlyComparison.map((month) => Number(month.current_records ?? 0)) }, { name: 'Ano anterior', data: monthlyComparison.map((month) => Number(month.previous_records ?? 0)), tone: 'neutral' }]" />
        </div>
        <div v-else class="ds-empty-state m-4 grid justify-items-start gap-2 p-6">
          <span class="pl-k">Sem comparação mensal disponível</span>
        </div>
      </section>

      <section class="pl-panel min-w-0" aria-labelledby="analytics-top">
        <div class="pl-panel-head">
          <h2 id="analytics-top" class="pl-k">Itens mais usados</h2>
          <span class="pl-k pl-faint">Registos de consumo · 8 maiores</span>
        </div>
        <div v-if="topReagents.length" class="min-h-72 p-4">
          <PlanoChart kind="bar" label="Itens mais usados" :categories="topReagents.slice(0, 8).map((item) => item.name || 'Sem nome')" :series="[{ name: 'Registos de consumo', data: topReagents.slice(0, 8).map((item) => Number(item.records ?? 0)) }]" />
        </div>
        <div v-else class="ds-empty-state m-4 grid justify-items-start gap-2 p-6">
          <span class="pl-k">Sem consumo por reagente</span>
        </div>
      </section>
    </div>

    <div class="grid items-start gap-6 xl:grid-cols-[minmax(0,1.25fr)_minmax(22rem,0.75fr)]">
      <section class="pl-panel min-w-0" aria-labelledby="analytics-suppliers">
        <div class="pl-panel-head">
          <h2 id="analytics-suppliers" class="pl-k">Desempenho de fornecedores</h2>
          <span class="pl-k pl-faint">Meta: 90% no prazo</span>
        </div>
        <div v-if="supplierPerformance.length" class="min-h-80 p-4">
          <PlanoChart kind="bar" label="Entregas no prazo por fornecedor" :categories="supplierPerformance.map((supplier) => supplier.supplier || 'Sem fornecedor')" :series="[{ name: 'Entregas no prazo', data: supplierPerformance.map((supplier) => Number(supplier.on_time_rate || 0)) }]" :reference="{ value: 90, label: 'Meta 90%' }" format="percent" />
        </div>
        <div v-else class="ds-empty-state m-4 grid justify-items-start gap-2 p-6">
          <span class="pl-k">Sem entregas avaliáveis</span>
          <p class="text-sm text-[var(--pl-muted)]">O indicador aparece quando existirem ordens com datas de entrega.</p>
        </div>
      </section>

      <div class="grid content-start gap-6">
        <section v-for="alert in alertGroups" :key="alert.key" class="pl-panel" :aria-labelledby="`analytics-alert-${alert.key}`">
          <div class="pl-panel-head">
            <h2 :id="`analytics-alert-${alert.key}`" class="pl-k">{{ alert.label }}</h2>
            <span class="pl-k pl-num" :class="alert.count ? 'text-[var(--pl-bad)]' : 'pl-faint'">{{ alert.count }}</span>
          </div>
          <ul v-if="alert.items.length">
            <li v-for="item in alert.items" :key="item" class="pl-row"><span class="min-w-0">{{ item }}</span></li>
          </ul>
          <p v-else class="px-4 py-3 text-sm text-[var(--pl-muted)]">Sem ocorrências nesta categoria.</p>
          <div v-if="alert.key === 'critical' && metrics.minimumAlerts > 0 && hasPermission('add_iorders')" class="border-t border-[var(--pl-line)] px-4 py-3">
            <button type="button" class="ds-button ds-button-secondary" :disabled="isLoading || !!requestError" @click="restockDialogOpen = true">
              <ShoppingCartIcon class="h-4 w-4" aria-hidden="true" />
              Criar rascunho de reposição
            </button>
          </div>
        </section>
      </div>
    </div>

    <div class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_21rem]">
      <section class="pl-panel min-w-0" aria-labelledby="analytics-history">
        <div class="pl-panel-head">
          <h2 id="analytics-history" class="pl-k">Histórico de consumo</h2>
          <span class="pl-k pl-faint">{{ consumptionHistory.length }} eventos</span>
        </div>
        <div v-if="consumptionHistory.length" class="overflow-x-auto" role="group" aria-labelledby="analytics-history" tabindex="0">
          <DataTable>
            <thead>
              <tr>
                <th scope="col">Data</th>
                <th scope="col">Reagente</th>
                <th scope="col">Armazém</th>
                <th scope="col" class="text-right">Consumo</th>
                <th scope="col">Operador</th>
                <th scope="col">Existências</th>
                <th scope="col" class="text-right">Cobertura</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="event in consumptionHistory" :key="event.id">
                <td class="pl-num whitespace-nowrap">{{ formatDate(event.date) }}</td>
                <td>
                  <span class="font-medium">{{ event.reagent_name || 'Reagente não identificado' }}</span>
                  <span class="pl-num block text-xs text-[var(--pl-muted)]">{{ event.item?.code || 'Sem código' }}</span>
                  <Link v-if="event.batch" class="ds-link block text-xs" :href="route('vap-inventory.lots.show', event.batch.id)">Lote {{ event.batch.batch_number }}</Link>
                  <span v-if="event.remarks" class="block max-w-xs text-xs text-[var(--pl-muted)]">{{ event.remarks }}</span>
                </td>
                <td>{{ event.warehouse?.name || 'N/D' }}</td>
                <td class="pl-num text-right">{{ formatNumber(event.quantity_used) }} {{ event.item?.unit?.code }}</td>
                <td>{{ event.used_by || 'N/D' }}</td>
                <td class="min-w-44">
                  <div class="flex items-center justify-between gap-3">
                    <StatusChip :tone="stockTone(event)">{{ stockLabel(event) }}</StatusChip>
                    <span class="pl-num text-xs text-[var(--pl-muted)]">{{ formatNumber(event.current_stock) }} / {{ formatNumber(Number(event.min_level || 0) * 2) }}</span>
                  </div>
                  <div class="pl-bar mt-2"><i :class="{ 'pl-bar-late': stockTone(event) !== 'ok' }" :style="{ width: `${stockPercentage(event)}%` }"></i></div>
                </td>
                <td class="whitespace-nowrap text-right">
                  <span class="pl-num block" :class="coverageTone(event)">{{ coverageLabel(event) }}</span>
                  <span class="block text-xs text-[var(--pl-muted)]">{{ event.predicted_out_date ? `até ${formatDate(event.predicted_out_date)}` : 'sem previsão' }}</span>
                </td>
              </tr>
            </tbody>
          </DataTable>
        </div>
        <div v-else class="ds-empty-state m-4 grid justify-items-start gap-2 p-6">
          <span class="pl-k">Sem histórico de consumo</span>
          <p class="text-sm text-[var(--pl-muted)]">Ajuste o período ou confirme a existência de registos.</p>
        </div>
      </section>

      <aside class="grid content-start gap-6">
        <section class="pl-panel" aria-labelledby="analytics-depletion">
          <div class="pl-panel-head">
            <h2 id="analytics-depletion" class="pl-k">Cobertura mais curta</h2>
            <span class="pl-k pl-faint">Dias</span>
          </div>
          <ol v-if="depletionRisks.length">
            <li v-for="(risk, index) in depletionRisks" :key="`${risk.id}-${index}`" class="pl-row">
              <span class="min-w-0">
                <span class="block truncate font-medium">{{ risk.reagent_name || 'Reagente' }}</span>
                <span class="block text-xs text-[var(--pl-muted)]">{{ risk.warehouse?.name || 'Sem armazém' }}</span>
              </span>
              <span class="pl-num text-xs" :class="coverageTone(risk)">{{ coverageLabel(risk) }}</span>
            </li>
          </ol>
          <p v-else class="px-4 py-3 text-sm text-[var(--pl-muted)]">Sem risco calculável no período.</p>
        </section>

        <section class="pl-panel" aria-labelledby="analytics-concentration">
          <div class="pl-panel-head">
            <h2 id="analytics-concentration" class="pl-k">Consumo por item</h2>
            <span class="pl-k pl-faint">7 mais usados</span>
          </div>
          <ol v-if="topReagents.length">
            <li v-for="(reagent, index) in topReagents.slice(0, 7)" :key="reagent.id || index" class="pl-row">
              <span class="flex min-w-0 items-center gap-3">
                <span class="pl-num pl-faint w-5 shrink-0 text-xs">{{ String(index + 1).padStart(2, '0') }}</span>
                <span class="truncate font-medium">{{ reagent.name || 'Sem nome' }}</span>
              </span>
              <span class="pl-num text-xs">{{ formatNumber(reagent.consumption) }} {{ reagent.unit }}</span>
            </li>
          </ol>
          <p v-else class="px-4 py-3 text-sm text-[var(--pl-muted)]">Sem dados por item.</p>
        </section>
      </aside>
    </div>

    <TransitionRoot as="template" :show="restockDialogOpen">
      <Dialog as="div" class="relative z-50" @close="restockDialogOpen = false">
        <TransitionChild as="template" enter="ease-out duration-200" enter-from="opacity-0" enter-to="opacity-100" leave="ease-out duration-150" leave-from="opacity-100" leave-to="opacity-0">
          <div class="ds-modal-backdrop fixed inset-0 transition-opacity" />
        </TransitionChild>
        <div class="fixed inset-0 z-10 overflow-y-auto">
          <div class="flex min-h-full items-end justify-center p-4 text-center sm:items-center">
            <TransitionChild as="template" enter="ease-out duration-200" enter-from="opacity-0 translate-y-4 sm:scale-[0.97]" enter-to="opacity-100 translate-y-0 sm:scale-100" leave="ease-out duration-150" leave-from="opacity-100 translate-y-0 sm:scale-100" leave-to="opacity-0 translate-y-4 sm:scale-[0.97]">
              <DialogPanel class="ds-modal-panel w-full max-w-lg overflow-hidden text-left transition-all">
                <div class="grid gap-2 px-5 py-5 sm:px-6">
                  <DialogTitle class="pl-d3">Criar rascunho de reposição?</DialogTitle>
                  <p class="pl-banner text-sm">{{ metrics.minimumAlerts }} posições no mínimo ou abaixo dele · {{ warehouses.find(row => row.id === Number(filters.warehouseId))?.name || 'Todos os armazéns' }} · {{ categories.find(row => row.id === Number(filters.categoryId))?.name || 'Todas as categorias' }}</p>
                  <p class="text-sm leading-6 text-[var(--pl-muted)]">Será criado um pedido pendente por fornecedor, com os artigos que estão no nível mínimo ou abaixo dele. Os que já têm um pedido em aberto não se repetem. Cada pedido continua sujeito a revisão e aprovação.</p>
                </div>
                <div class="flex flex-col-reverse gap-3 border-t border-[var(--pl-line)] px-5 py-4 sm:flex-row sm:justify-end sm:px-6">
                  <button type="button" class="ds-button ds-button-quiet" :disabled="creatingDrafts" @click="restockDialogOpen = false">Cancelar</button>
                  <button type="button" class="ds-button ds-button-primary" :disabled="creatingDrafts" @click="createRestockDraft">
                    <ArrowPathIcon v-if="creatingDrafts" class="h-4 w-4 animate-spin" aria-hidden="true" />
                    <ShoppingCartIcon v-else class="h-4 w-4" aria-hidden="true" />
                    {{ creatingDrafts ? 'A criar…' : 'Criar rascunho' }}
                  </button>
                </div>
              </DialogPanel>
            </TransitionChild>
          </div>
        </div>
      </Dialog>
    </TransitionRoot>
  </div>
</template>

<script setup>
import PlanoChart from '@/Components/plano/PlanoChart.vue'
import { computed, onBeforeUnmount, reactive, ref, watch } from 'vue'
import { Link, router } from '@inertiajs/vue3'
import { Dialog, DialogPanel, DialogTitle, TransitionChild, TransitionRoot } from '@headlessui/vue'
import debounce from 'lodash-es/debounce.js'
import BaseInput from '@/Components/base/BaseInput.vue'
import BaseSelect from '@/Components/base/BaseSelect.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import { usePermission } from '@/Composables/usePermissions'
import { counted } from '@/Utils/presentation.mjs'
import {
  RefreshCw as ArrowPathIcon,
  ShoppingCart as ShoppingCartIcon,
  X as XMarkIcon,
} from '@lucide/vue'

const props = defineProps({
  initialData: { type: Object, default: () => ({}) },
  categories: { type: Array, default: () => [] },
  warehouses: { type: Array, default: () => [] },
})

const emit = defineEmits(['scope-change', 'scope-pending'])
const { hasPermission } = usePermission()
const analyticsData = ref(normalizeData(props.initialData))
const isLoading = ref(false)
const requestError = ref('')
const restockDialogOpen = ref(false)
const creatingDrafts = ref(false)
let requestController

const filters = reactive({
  dateRange: '30d',
  categoryId: props.initialData.scope?.categoryId ?? '',
  warehouseId: props.initialData.scope?.warehouseId ?? '',
  startDate: '',
  endDate: '',
})

const metrics = computed(() => analyticsData.value.metrics ?? {})
const consumptionTrend = computed(() => analyticsData.value.consumptionTrend)
const stockDistribution = computed(() => analyticsData.value.stockDistribution)
const monthlyComparison = computed(() => analyticsData.value.monthlyComparison)
const topReagents = computed(() => analyticsData.value.topReagents)
const consumptionHistory = computed(() => analyticsData.value.consumptionHistory)
const supplierPerformance = computed(() => Array.isArray(metrics.value.supplierPerformance)
  ? [...metrics.value.supplierPerformance].sort((a, b) => Number(b.on_time_rate || 0) - Number(a.on_time_rate || 0))
  : [])

const periodLabel = computed(() => {
  if (filters.dateRange === 'custom') {
    if (filters.startDate && filters.endDate) return `${formatDate(filters.startDate)} - ${formatDate(filters.endDate)}`
    return 'Defina as duas datas'
  }
  return ({ '7d': 'Últimos 7 dias', '30d': 'Últimos 30 dias', '90d': 'Últimos 90 dias', '1y': 'Último ano' })[filters.dateRange] || 'Últimos 30 dias'
})

const hasScopedFilters = computed(() => filters.dateRange !== '30d' || Boolean(filters.categoryId || filters.warehouseId))
const totalAlerts = computed(() => Number(metrics.value.reviewPositions || 0))
const usageChangeLabel = computed(() => {
  if (metrics.value.recordsChange == null) return 'Sem registos no período anterior'
  const change = Number(metrics.value.recordsChange)
  if (change === 0) return 'Sem variação vs. período anterior'
  return `${change > 0 ? '+' : ''}${formatNumber(change)}% vs. período anterior`
})

const metricCards = computed(() => [
  {
    label: 'Registos de consumo',
    value: formatNumber(metrics.value.usageRecords),
    detail: `${counted(metrics.value.monthlyRecords || 0, 'registo')} no mês actual`,
  },
  {
    label: 'Registos por dia',
    value: formatNumber(metrics.value.recordsPerDay),
    detail: usageChangeLabel.value,
  },
  {
    label: 'Posições a rever',
    value: formatNumber(totalAlerts.value),
    detail: counted(Number(metrics.value.criticalAlerts || 0), 'sem saldo disponível', 'sem saldo disponível'),
    bad: Number(metrics.value.criticalAlerts || 0) > 0,
  },
  {
    label: 'Valor em existências',
    value: formatCurrency(metrics.value.inventoryValue),
    detail: 'Âmbito seleccionado',
  },
])

const alertGroups = computed(() => [
  {
    key: 'critical',
    label: 'Sem saldo disponível',
    count: Number(metrics.value.criticalAlerts || 0),
    items: arrayValue(metrics.value.alertDetails?.critical),
  },
  {
    key: 'reorder',
    label: 'No ponto de reposição ou abaixo',
    count: Number(metrics.value.reorderAlerts || 0),
    items: arrayValue(metrics.value.alertDetails?.reorder),
  },
  {
    key: 'expiring',
    label: 'Validade até 30 dias',
    count: Number(metrics.value.expiringAlerts || 0),
    items: arrayValue(metrics.value.alertDetails?.expiring),
  },
])

// The history has one row per use: each reagent in a warehouse counts once here.
const depletionRisks = computed(() => [...new Map(consumptionHistory.value
  .filter((event) => event.days_remaining !== null && event.days_remaining !== undefined)
  .map((event) => [`${event.item?.id ?? event.reagent_name}-${event.warehouse?.id ?? event.warehouse?.name}`, event])).values()]
  .sort((a, b) => Number(a.days_remaining) - Number(b.days_remaining))
  .slice(0, 7))

// The server sends a timestamp per day and English month abbreviations (January first).
const monthLabels = ['jan', 'fev', 'mar', 'abr', 'mai', 'jun', 'jul', 'ago', 'set', 'out', 'nov', 'dez']
const formatTrendDay = (value) => {
  const date = new Date(value)

  return Number.isNaN(date.getTime())
    ? String(value ?? '')
    : date.toLocaleDateString('pt-PT', { day: '2-digit', month: 'short', timeZone: 'Africa/Luanda' })
}

function normalizeData(data = {}) {
  return {
    consumptionTrend: arrayValue(data.consumptionTrend),
    stockDistribution: arrayValue(data.stockDistribution),
    monthlyComparison: arrayValue(data.monthlyComparison),
    topReagents: arrayValue(data.topReagents),
    consumptionHistory: arrayValue(data.consumptionHistory),
    metrics: data.metrics ?? {},
  }
}

function arrayValue(value) {
  return Array.isArray(value) ? value : []
}

function formatNumber(value) {
  return new Intl.NumberFormat('pt-AO', { maximumFractionDigits: 4 }).format(Number(value || 0))
}

function formatCurrency(value) {
  return new Intl.NumberFormat('pt-AO', { style: 'currency', currency: 'AOA', maximumFractionDigits: 0 }).format(Number(value || 0))
}

function formatDate(value) {
  if (!value) return 'N/D'
  return new Intl.DateTimeFormat('pt-AO', { day: '2-digit', month: 'short', year: 'numeric', timeZone: 'UTC' }).format(new Date(value))
}

function clearScopedFilters() {
  Object.assign(filters, {
    dateRange: '30d',
    categoryId: '',
    warehouseId: '',
    startDate: '',
    endDate: '',
  })
}

function queryParameters() {
  const parameters = new URLSearchParams()
  Object.entries(filters).forEach(([key, value]) => {
    if (filters.dateRange !== 'custom' && ['startDate', 'endDate'].includes(key)) return
    if (value !== '' && value !== null && value !== undefined) parameters.set(key, value)
  })
  return parameters
}

async function loadAnalytics() {
  const controller = new AbortController()
  requestController = controller

  try {
    const response = await fetch(`${route('vap-inventory.analytics.data')}?${queryParameters().toString()}`, {
      headers: { Accept: 'application/json' },
      signal: controller.signal,
    })
    if (!response.ok) throw new Error('Não foi possível actualizar os indicadores de inventário.')
    const data = await response.json()
    if (controller.signal.aborted) return
    analyticsData.value = normalizeData(data)
    emit('scope-change', { ...filters, metrics: analyticsData.value.metrics })
  } catch (error) {
    if (controller.signal.aborted) return
    requestError.value = error instanceof Error ? error.message : 'Não foi possível actualizar os indicadores.'
  } finally {
    if (!controller.signal.aborted) {
      isLoading.value = false
      emit('scope-pending', Boolean(requestError.value))
    }
  }
}

function stockPercentage(event) {
  const benchmark = Math.max(Number(event.min_level || 0) * 2, 1)
  return Math.min(Math.max((Number(event.current_stock || 0) / benchmark) * 100, 0), 100)
}

function stockLabel(event) {
  if (Number(event.current_stock || 0) <= 0) return Number(event.physical_stock) > 0 ? 'Indisponível' : 'Sem existências'
  if (Number(event.current_stock || 0) <= Number(event.min_level || 0)) return 'Existências baixas'
  return 'Saudável'
}

function stockTone(event) {
  if (Number(event.current_stock || 0) <= 0) return 'bad'
  if (Number(event.current_stock || 0) <= Number(event.min_level || 0)) return 'wait'
  return 'ok'
}

function coverageLabel(event) {
  if (event.days_remaining === null || event.days_remaining === undefined) return 'Sem previsão'
  return `${formatNumber(event.days_remaining)} dias`
}

function coverageTone(event) {
  const days = Number(event.days_remaining)
  if (event.days_remaining === null || event.days_remaining === undefined) return 'text-[var(--pl-faint)]'
  if (days <= 7) return 'text-[var(--pl-bad)]'
  if (days <= 30) return 'text-[var(--pl-warn)]'
  return 'text-[var(--pl-ok)]'
}

function createRestockDraft() {
  if (isLoading.value || requestError.value || creatingDrafts.value) return
  creatingDrafts.value = true
  router.post(route('vap-inventory.analytics.restock'), {
    categoryId: filters.categoryId || null, warehouseId: filters.warehouseId || null,
  }, {
    preserveScroll: true,
    onSuccess: () => { restockDialogOpen.value = false },
    onFinish: () => { creatingDrafts.value = false },
  })
}

const scheduleRefresh = debounce(loadAnalytics, 350)
watch(filters, () => {
  requestController?.abort()
  scheduleRefresh.cancel()
  emit('scope-pending', true)
  requestError.value = ''
  if (filters.dateRange === 'custom' && (!filters.startDate || !filters.endDate || filters.startDate > filters.endDate)) {
    isLoading.value = false
    requestError.value = 'Indique um intervalo de datas válido para actualizar os indicadores.'
    return
  }
  isLoading.value = true
  scheduleRefresh()
}, { deep: true })

onBeforeUnmount(() => {
  scheduleRefresh.cancel()
  requestController?.abort()
})
</script>
