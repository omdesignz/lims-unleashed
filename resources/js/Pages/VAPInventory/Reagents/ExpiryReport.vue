<script setup>
import { counted, daysUntil, formatDate, laboratoryDate } from '@/Utils/presentation.mjs'
import { lotStatus } from '@/Support/inventoryLots.mjs'
import { withUnit } from '@/Support/inventory.mjs'
import { Search } from '@lucide/vue'
import { computed, onBeforeUnmount, reactive, ref, watch } from 'vue'
import { Link, router } from '@inertiajs/vue3'
import debounce from 'lodash-es/debounce.js'
import BaseInput from '@/Components/base/BaseInput.vue'
import BaseSelect from '@/Components/base/BaseSelect.vue'
import Pagination from '@/Components/pagination.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import StateCells from '@/Components/plano/StateCells.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import { usePermission } from '@/Composables/usePermissions'
import { Eye as EyeIcon, SquarePen as PencilSquareIcon, X as XMarkIcon } from '@lucide/vue'

/**
 * Search, category and warehouse scope both registers. Status and sorting apply to item cards.
 */
const props = defineProps({
  lotPreview: { type: Array, default: () => [] },
  today: { type: String, required: true },
  lotSummary: { type: Object, default: null },
  reagents: { type: Object, default: () => ({ data: [] }) },
  filters: { type: Object, default: () => ({}) },
  categories: { type: Array, default: () => [] },
  warehouses: { type: Array, default: () => [] },
  stats: { type: Object, default: () => ({}) },
})

const { hasPermission } = usePermission()
const loading = ref(false)
const exporting = ref(false)
const exportError = ref('')
const filters = reactive({
  status: props.filters?.status ?? '',
  category_id: props.filters?.category_id ?? '',
  warehouse_id: props.filters?.warehouse_id ?? '',
  search: props.filters?.search ?? '',
  sort_by: ['expiry_date', 'name', 'current_stock'].includes(props.filters?.sort_by) ? props.filters.sort_by : 'expiry_date',
  sort_direction: props.filters?.sort_direction === 'desc' ? 'desc' : 'asc',
})

const lotCells = computed(() => [
  { state: 'expired', title: 'Vencidos', count: props.lotSummary?.expired },
  { state: 'soon', title: 'Até 30 dias', count: props.lotSummary?.soon },
  { state: 'held', title: 'Em quarentena', count: props.lotSummary?.held },
  { state: 'undated', title: 'Sem prazo', count: props.lotSummary?.undated },
])
const reagentRows = computed(() => props.reagents?.data || [])
const goodCount = computed(() => Math.max(Number(props.stats?.total_reagents || 0) - Number(props.stats?.expired || 0) - Number(props.stats?.expiring_soon || 0), 0))

const cells = computed(() => [
  { key: '', label: 'Todos', value: props.stats?.total_reagents || 0 },
  { key: 'expired', label: 'Expirados', value: props.stats?.expired || 0, tone: props.stats?.expired ? 'bad' : undefined },
  { key: 'expiring_soon', label: 'Até 60 dias', value: props.stats?.expiring_soon || 0 },
  { key: 'good', label: 'Mais de 60 dias', value: goodCount.value },
])

const preview = computed(() => props.lotPreview.map(lot => ({ ...lot, status: lotStatus(lot, props.today) })))
const lotUrl = (state = 'active') => route(hasPermission('view_iitems') ? 'vap-inventory.reagents.index' : 'vap-inventory.lots.index', {
  state, reagents: 1, search: props.filters.search || undefined,
  category: props.filters.category_id || undefined, warehouse: props.filters.warehouse_id || undefined,
})
const lede = computed(() => {
  const count = props.lotSummary?.active || 0
  if (!count) return 'Consulte a validade nas fichas dos itens e nas recepções de cada armazém.'
  const expired = Number(props.lotSummary.expired || 0)
  const soon = Number(props.lotSummary.soon || 0)
  const overdue = expired ? counted(expired, 'lote vencido', 'lotes vencidos') : 'Sem lotes vencidos'
  const approaching = soon ? counted(soon, 'lote vence nos próximos 30 dias', 'lotes vencem nos próximos 30 dias') : 'Nenhum lote vence nos próximos 30 dias'
  return overdue + '. ' + approaching + '.'
})

const hasActiveFilters = computed(() => Boolean(filters.status || filters.category_id || filters.warehouse_id || filters.search))

function daysToExpiry(reagent) {
  const days = reagent.days_to_expiry
  return days != null && days !== '' && Number.isFinite(Number(days)) ? Number(days) : daysUntil(reagent.reagent_expiry_date)
}

function isExpired(reagent) {
  return reagent.is_expired === true || Number(daysToExpiry(reagent)) < 0
}

function statusLabel(reagent) {
  const days = daysToExpiry(reagent)
  if (days === null) return 'Sem data'
  if (days < 0) return 'Expirado'
  if (days <= 30) return 'Prioridade FEFO'
  if (days <= 60) return 'Revisão próxima'
  return 'Conforme'
}

function statusTone(reagent) {
  const days = daysToExpiry(reagent)
  if (days === null || days < 0) return 'bad'
  if (days <= 60) return 'wait'
  return 'ok'
}

function statusInstruction(reagent) {
  const days = daysToExpiry(reagent)
  if (days === null) return 'Completar dados de validade.'
  if (days < 0) return 'Segregar e iniciar revisão de disposição.'
  if (days <= 30) return 'Consumir primeiro ou planear substituição.'
  if (days <= 60) return 'Confirmar plano de utilização do lote.'
  return 'Manter monitorização FEFO.'
}

function daysLabel(reagent) {
  const days = daysToExpiry(reagent)
  if (days === null) return 'Sem data'
  if (days === -1) return 'Venceu ontem'
  if (days < 0) return `${formatNumber(Math.abs(days))} dias vencido`
  if (days === 0) return 'Expira hoje'
  return days === 1 ? 'Amanhã' : `${formatNumber(days)} dias`
}

function shelfLifePercentage(reagent) {
  if (!reagent.reagent_open_date || !reagent.reagent_expiry_date) return 0
  const opened = new Date(reagent.reagent_open_date).getTime()
  const expiry = new Date(reagent.reagent_expiry_date).getTime()
  const total = expiry - opened
  if (total <= 0) return 100
  return Math.min(Math.max(((Date.now() - opened) / total) * 100, 0), 100)
}

function warehouseNames(reagent) {
  const names = (reagent.inventory || []).map((position) => position.warehouse?.name).filter(Boolean)
  return names.length ? [...new Set(names)].join(', ') : 'Sem posição de existências'
}

function formatNumber(value) {
  return new Intl.NumberFormat('pt-AO', { maximumFractionDigits: 1 }).format(Number(value || 0))
}

function clearFilters() {
  Object.assign(filters, {
    status: '',
    category_id: '',
    warehouse_id: '',
    search: '',
    sort_by: 'expiry_date',
    sort_direction: 'asc',
  })
}

function csrfToken() {
  return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || ''
}

async function exportReport() {
  exporting.value = true
  exportError.value = ''

  try {
    const response = await fetch(route('vap-inventory.analytics.report'), {
      method: 'POST',
      headers: {
        Accept: 'application/pdf',
        'Content-Type': 'application/json',
        'X-CSRF-TOKEN': csrfToken(),
      },
      body: JSON.stringify({
        reportType: 'expiry', format: 'pdf', categoryId: props.filters.category_id || null,
        warehouseId: props.filters.warehouse_id || null, search: props.filters.search || null,
      }),
    })
    if (!response.ok || !response.headers.get('content-type')?.includes('application/pdf')) throw new Error('Não foi possível gerar o relatório de validade.')
    const blob = await response.blob()
    const objectUrl = URL.createObjectURL(blob)
    const anchor = document.createElement('a')
    anchor.href = objectUrl
    anchor.download = `expiry_report_${laboratoryDate(new Date())}.pdf`
    document.body.appendChild(anchor)
    anchor.click()
    anchor.remove()
    URL.revokeObjectURL(objectUrl)
  } catch (error) {
    exportError.value = error instanceof Error ? error.message : 'Não foi possível gerar o relatório.'
  } finally {
    exporting.value = false
  }
}

const refreshReport = debounce(() => {
  router.get(route('vap-inventory.items.reagents.expiry'), { ...filters }, {
    preserveState: true,
    preserveScroll: true,
    replace: true,
    onFinish: () => { loading.value = false },
  })
}, 350)
watch(filters, () => {
  loading.value = true
  refreshReport()
}, { deep: true })
onBeforeUnmount(() => refreshReport.cancel())
</script>

<template>
  <div class="pl-page" data-template="page">
    <PageHeader
      :crumbs="[{ title: 'Inventário', url: route('vap-inventory.items.index') }, { title: 'Validade de reagentes' }]"
      title="Validade de reagentes"
      :lede="lede"
    >
      <template #actions>
        <Link v-if="hasPermission('view_iitems') && hasPermission('view_inventory')" :href="lotUrl()" class="ds-button ds-button-quiet">Gestão de reagentes</Link>
        <Link :href="route('vap-inventory.needs.create')" class="ds-button ds-button-quiet">Registar necessidade</Link>
        <Link v-if="hasPermission('add_iorders')" :href="route('vap-inventory.orders.create')" class="ds-button ds-button-quiet">Preparar ordem</Link>
        <button v-if="hasPermission('view_inventory')" type="button" class="ds-button ds-button-secondary" :disabled="exporting || loading" title="Lotes e fichas da pesquisa, categoria e armazém seleccionados, em todos os estados" @click="exportReport">
          {{ exporting ? 'A preparar…' : 'Exportar PDF' }}
        </button>
      </template>
    </PageHeader>

    <p v-if="exportError" class="pl-banner pl-banner-bad mb-6 text-sm" role="alert">{{ exportError }}</p>

    <form class="pl-filter" role="search" @submit.prevent>
      <label for="expiry-search" class="pl-filter-prompt"><Search aria-hidden="true" /><span class="sr-only">Pesquisar</span></label>
      <BaseInput id="expiry-search" v-model="filters.search" type="search" maxlength="100" data-bare class="pl-filter-input" placeholder="QR, nome, código ou lote" />
      <div class="w-52">
        <BaseSelect v-model="filters.category_id" aria-label="Categoria">
          <option value="">Todas as categorias</option>
          <option v-for="category in categories" :key="category.id" :value="category.id">{{ category.name }}</option>
        </BaseSelect>
      </div>
      <div class="w-44">
        <BaseSelect v-model="filters.warehouse_id" aria-label="Armazém">
          <option value="">Todos os armazéns</option>
          <option v-for="warehouse in warehouses" :key="warehouse.id" :value="warehouse.id">{{ warehouse.name }}</option>
        </BaseSelect>
      </div>
      <button v-if="hasActiveFilters" type="button" class="ds-chip" @click="clearFilters">Limpar filtros <XMarkIcon class="h-3.5 w-3.5" aria-hidden="true" /></button>
    </form>

    <section v-if="lotSummary" class="pl-panel mb-8" :aria-busy="loading" aria-label="Lotes de reagentes com saldo">
      <div class="pl-panel-head flex-wrap">
        <h2 class="pl-k">Lotes com saldo · {{ lotSummary.active }}</h2>
        <Link :href="lotUrl()" class="ds-link text-sm">Ver todos os lotes</Link>
      </div>
      <div class="grid grid-cols-2 sm:grid-cols-4">
        <Link v-for="cell in lotCells" :key="cell.state" class="flex flex-wrap items-center justify-between gap-2 border-b border-[var(--pl-line)] px-4 py-3 hover:bg-[var(--pl-layer)]"
          :href="lotUrl(cell.state)">
          <span class="ds-link text-sm">{{ cell.title }}</span>
          <span class="pl-num font-medium" :class="{ 'text-[var(--pl-bad)]': cell.count && cell.state === 'expired' }">{{ cell.count }}</span>
        </Link>
      </div>
      <div v-if="preview.length" class="divide-y divide-[var(--pl-line)]">
        <Link v-for="lot in preview" :key="lot.id" :href="route('vap-inventory.lots.show', lot.id)"
          class="grid grid-cols-2 items-center gap-x-4 gap-y-2 px-4 py-3 text-sm hover:bg-[var(--pl-layer)] lg:grid-cols-[minmax(0,1.35fr)_minmax(0,1fr)_1fr_1fr_1fr]">
          <div class="min-w-0 break-words">
            <span class="ds-link font-medium">{{ lot.batch_number }} · #{{ lot.id }}</span>
            <span class="block text-xs text-[var(--pl-muted)]">{{ lot.item.name }}</span>
          </div>
          <span class="text-right lg:order-last"><StatusChip :tone="lot.status.tone">{{ lot.status.label }}</StatusChip></span>
          <span class="break-words">
            {{ lot.warehouse.name }}
            <span v-if="lot.prepared" class="block text-xs text-[var(--pl-muted)]">Preparação interna · {{ formatDate(lot.prepared_on) }}</span>
          </span>
          <span class="pl-num text-right">{{ withUnit(lot.qty_remaining, lot.item.unit) }}</span>
          <span class="pl-num col-span-2 lg:col-span-1 lg:text-right">
            {{ lot.effective_expiry ? formatDate(lot.effective_expiry) : 'Sem prazo' }}
            <span v-if="lot.opened_on" class="block text-xs text-[var(--pl-muted)]">Aberto em {{ formatDate(lot.opened_on) }}</span>
          </span>
        </Link>
      </div>
      <p class="border-t border-[var(--pl-line)] px-4 py-3 text-xs text-[var(--pl-muted)]">
        {{ preview.length ? 'Primeiro os vencidos e em quarentena. Aplica-se o prazo mais curto entre a ficha do item e o lote, incluindo a validade após abertura.' : 'Sem lotes com saldo nesta selecção.' }}
      </p>
    </section>

    <div class="mb-3 flex flex-wrap items-center justify-between gap-3">
      <div>
        <h2 class="pl-k">Prazos nas fichas dos itens · {{ reagents.total }} na selecção</h2>
        <p v-if="stats.total_reagents" class="mt-1 text-xs text-[var(--pl-muted)]">Os totais por prazo abrangem todas as fichas do laboratório.</p>
      </div>
      <div v-if="stats.total_reagents" class="flex flex-wrap gap-2">
        <div class="w-40">
          <BaseSelect v-model="filters.sort_by" aria-label="Ordenar por">
            <option value="expiry_date">Validade</option>
            <option value="name">Nome</option>
            <option value="current_stock">Existências</option>
          </BaseSelect>
        </div>
        <div class="w-36">
          <BaseSelect v-model="filters.sort_direction" aria-label="Direcção">
            <option value="asc">Ascendente</option>
            <option value="desc">Descendente</option>
          </BaseSelect>
        </div>
      </div>
    </div>
    <StateCells v-model="filters.status" v-if="stats.total_reagents || filters.status" class="mb-5" :items="cells" label="Filtrar reagentes por validade" />

    <section class="pl-panel" aria-label="Reagentes por prioridade FEFO" :aria-busy="loading">
      <DataTable v-if="reagentRows.length">
        <thead>
          <tr>
            <th scope="col">Reagente</th>
            <th scope="col">Validade</th>
            <th scope="col">Lote e fornecedor</th>
            <th scope="col" class="text-right">Existências</th>
            <th scope="col">Estado</th>
            <th scope="col"><span class="sr-only">Acções</span></th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="reagent in reagentRows" :key="reagent.id">
            <td>
              <Link :href="route('vap-inventory.items.show', reagent.id)" class="font-medium hover:text-[var(--pl-accent-text)]">{{ reagent.name }}</Link>
              <span class="block pl-num text-xs text-[var(--pl-muted)]">{{ reagent.internal_code || reagent.code || 'Sem código' }}</span>
              <span class="block text-xs text-[var(--pl-muted)]">{{ reagent.category?.name || 'Sem categoria' }}</span>
            </td>
            <td>
              <span class="pl-num">{{ formatDate(reagent.reagent_expiry_date) }}</span>
              <span class="block text-xs" :class="isExpired(reagent) ? 'text-[var(--pl-bad)]' : 'text-[var(--pl-muted)]'">{{ daysLabel(reagent) }}</span>
              <div v-if="reagent.reagent_open_date" class="mt-2 grid min-w-36 gap-1">
                <span class="flex justify-between gap-3 text-xs text-[var(--pl-muted)]"><span>Aberto {{ formatDate(reagent.reagent_open_date) }}</span><span class="pl-num">{{ formatNumber(shelfLifePercentage(reagent)) }}%</span></span>
                <span class="pl-bar block" role="img" :aria-label="`Vida útil decorrida: ${formatNumber(shelfLifePercentage(reagent))}%`"><i :class="{ 'pl-bar-late': isExpired(reagent) }" :style="{ width: `${shelfLifePercentage(reagent)}%` }" /></span>
              </div>
            </td>
            <td>
              <span class="pl-num">{{ reagent.lot || 'Sem lote' }}</span>
              <span class="block text-xs text-[var(--pl-muted)]">{{ reagent.supplier?.name || 'Sem fornecedor' }}</span>
              <span v-if="reagent.refrigerated" class="block text-xs text-[var(--pl-accent-text)]">Cadeia de frio</span>
            </td>
            <td class="text-right">
              <span class="pl-num">{{ withUnit(reagent.total_stock, reagent.unit) }}</span>
              <span class="block text-xs text-[var(--pl-muted)]">{{ counted(reagent.warehouse_count || 0, 'posição', 'posições') }}</span>
              <span class="ml-auto block max-w-52 text-xs text-[var(--pl-faint)]">{{ warehouseNames(reagent) }}</span>
            </td>
            <td>
              <StatusChip :tone="statusTone(reagent)">{{ statusLabel(reagent) }}</StatusChip>
              <span class="block max-w-44 pt-1 text-xs text-[var(--pl-muted)]">{{ statusInstruction(reagent) }}</span>
            </td>
            <td class="text-right">
              <div class="flex justify-end gap-1">
                <Link :href="route('vap-inventory.items.show', reagent.id)" class="ds-table-action" :aria-label="`Abrir ficha de ${reagent.name}`">
                  <EyeIcon class="h-4 w-4" aria-hidden="true" />
                </Link>
                <Link :href="route('vap-inventory.items.edit', reagent.id)" class="ds-table-action" :aria-label="`Rever validade de ${reagent.name}`">
                  <PencilSquareIcon class="h-4 w-4" aria-hidden="true" />
                </Link>
              </div>
            </td>
          </tr>
        </tbody>
      </DataTable>
      <div v-else class="ds-empty-state m-4 grid justify-items-start gap-2 p-6">
        <span class="pl-k">{{ hasActiveFilters ? 'Sem fichas de item com prazo nesta selecção' : 'Sem prazo adicional nas fichas dos itens' }}</span>
        <p class="text-sm text-[var(--pl-muted)]">{{ preview.length ? 'Consulte os prazos dos lotes acima.' : 'Aqui aparecem apenas os itens com validade definida na ficha.' }}</p>
      </div>
      <Pagination
        v-if="reagentRows.length"
        :links="reagents.links"
        :total="reagents.total"
        :from="reagents.from"
        :to="reagents.to"
        :last_page="reagents.last_page"
        :current_page="reagents.current_page"
      />
    </section>
  </div>
</template>
