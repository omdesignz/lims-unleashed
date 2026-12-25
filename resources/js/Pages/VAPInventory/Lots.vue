<script setup>
import { computed, ref, watch } from 'vue'
import { Head, Link, router } from '@inertiajs/vue3'
import { ArrowUpRight, Boxes, ChevronRight, QrCode, ScanLine } from '@lucide/vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import StateCells from '@/Components/plano/StateCells.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import BaseInput from '@/Components/base/BaseInput.vue'
import BaseSelect from '@/Components/base/BaseSelect.vue'
import Pagination from '@/Components/pagination.vue'
import { lotStatus } from '@/Support/inventoryLots.mjs'
import { withUnit } from '@/Support/inventory.mjs'
import { formatDate, counted } from '@/Utils/presentation.mjs'

const props = defineProps({
  lots: { type: Object, required: true },
  summary: { type: Object, required: true },
  filters: { type: Object, required: true },
  warehouses: { type: Array, required: true },
  today: { type: String, required: true },
  canCount: Boolean,
  canPrepare: Boolean,
  canReadReagents: Boolean,
  workspace: Boolean,
})
const heading = computed(() => props.workspace ? 'Gestão de reagentes' : 'Lotes e validade')
const origin = ref(props.filters.origin ?? '')
const search = ref(props.filters.search ?? '')
const warehouse = ref(props.filters.warehouse ?? '')
const chosen = ref([])
const waiting = ref(false)
const cells = computed(() => [
  { key: 'active', label: 'Com saldo', value: props.summary.active },
  { key: 'held', label: 'Em quarentena', value: props.summary.held },
  { key: 'expired', label: 'Vencidos', value: props.summary.expired, tone: 'bad' },
  { key: 'soon', label: 'Até 30 dias', value: props.summary.soon },
  { key: 'undated', label: 'Sem validade', value: props.summary.undated },
])
const rows = computed(() => props.lots.data.map(lot => ({
  ...lot, status: lotStatus(lot, props.today),
  percent: Number(lot.qty_received) > 0 ? Math.min(100, Number(lot.qty_remaining) / Number(lot.qty_received) * 100) : 0,
})))
const catalogue = route('vap-inventory.items.index')
const show = id => route('vap-inventory.lots.show', id)
const labels = computed(() => route('printBatchLabels', { ids: chosen.value.join(','), format: props.workspace ? 'reagent' : undefined }))
const hasFilter = computed(() => props.filters.item || props.filters.category || props.filters.origin || (!props.workspace && props.filters.reagents) || props.filters.warehouse || props.filters.search || props.filters.state !== 'active')
watch(() => props.lots, () => { chosen.value = [] })

function visit(state, clear = false, scan = false) {
  const code = search.value.trim()
  const scoped = /^BATCH:\d+$/i.test(code) ? {} : { item: props.filters.item, category: props.filters.category, reagents: props.workspace ? undefined : props.filters.reagents, origin: origin.value || undefined }
  const criteria = clear ? {} : { state, warehouse: warehouse.value || null, ...scoped, search: code || null }
  waiting.value = true
  router.get(route(props.workspace ? 'vap-inventory.reagents.index' : 'vap-inventory.lots.index'), criteria, {
    preserveState: true, preserveScroll: true, replace: true,
    onSuccess: page => {
      const match = page.props.lots.data[0]
      if (scan && props.workspace && match && code.toUpperCase() === 'BATCH:' + match.id) {
        router.visit(show(match.id), { replace: true })
        return
      }
      origin.value = props.filters.origin ?? ''
      search.value = props.filters.search ?? ''
      warehouse.value = props.filters.warehouse ?? ''
    },
    onFinish: () => { waiting.value = false },
  })
}
function find() {
  const code = search.value.trim()
  if (/^BATCH:\d+$/i.test(code)) {
    warehouse.value = ''
    return visit('all', false, true)
  }
  visit(code ? 'all' : 'active')
}
function selectPage(event) {
  chosen.value = event.target.checked ? rows.value.map(lot => lot.id) : []
}
</script>

<template>
  <div class="pl-page" data-template="queue">
    <Head :title="heading" />
    <PageHeader :crumbs="[{ title: 'Inventário', url: catalogue }, { title: heading }]" :title="heading"
      :lede="workspace ? 'Acompanhe os lotes recebidos e preparados, as aberturas e os prazos de utilização.' : 'Localize cada entrega, reveja os bloqueios e acompanhe a validade por armazém.'">
      <template #actions>
        <template v-if="workspace">
          <Link :href="route('vap-inventory.items.reagents.expiry')" class="ds-button ds-button-quiet">Relatório de validade</Link>
          <Link :href="route('vap-inventory.reagents.consumption.index')" class="ds-button ds-button-secondary">Consumos</Link>
          <Link v-if="canPrepare" :href="route('vap-inventory.reagents.create')" class="ds-button ds-button-primary">Registar preparação</Link>
        </template>
        <Link v-else :href="catalogue" class="ds-button ds-button-quiet"><Boxes class="size-4" aria-hidden="true" /> Itens</Link>
        <Link v-if="canReadReagents" :href="route('vap-inventory.reference-materials.index')" class="ds-button ds-button-secondary">Materiais de referência</Link>
        <Link v-if="!workspace && canReadReagents" :href="route('vap-inventory.reagents.index')" class="ds-button ds-button-secondary">Gestão de reagentes</Link>
        <Link v-if="canCount && !workspace" :href="route('vap-inventory.count.create', { warehouse: warehouse || undefined })" class="ds-button ds-button-secondary">Contar existências</Link>
        <a v-if="chosen.length" class="ds-button ds-button-secondary" :href="labels" target="_blank" rel="noopener">
          <QrCode class="size-4" aria-hidden="true" /> Imprimir {{ counted(chosen.length, 'etiqueta', 'etiquetas') }}
        </a>
      </template>
    </PageHeader>

    <StateCells :model-value="filters.state" :items="cells" label="Filtrar lotes com saldo" @update:model-value="visit($event)" />

    <section class="pl-panel mt-6 min-w-0" aria-label="Lotes" :aria-busy="waiting">
      <form class="pl-filter border-x-0 border-t-0" role="search" @submit.prevent="find">
        <label for="lot-search" class="pl-filter-prompt"><ScanLine aria-hidden="true" /><span class="sr-only">Pesquisar lote</span></label>
        <BaseInput id="lot-search" v-model="search" class="pl-filter-input min-w-0! basis-0!" data-bare type="search" maxlength="255"
          placeholder="QR, lote ou item" autocomplete="off" />
        <button type="submit" class="ds-button ds-button-secondary" :disabled="waiting">Procurar</button>
      </form>
      <div class="pl-filter border-x-0 border-t-0">
        <BaseSelect v-if="workspace" v-model="origin" class="min-w-0 w-56 max-sm:w-full" aria-label="Tipo de lote" @change="visit('active')">
          <option value="">Todos os reagentes</option>
          <option value="prepared">Preparados no laboratório</option>
          <option value="awaiting">Preparações em quarentena</option>
          <option value="opened">Lotes abertos</option>
        </BaseSelect>
        <BaseSelect v-model="warehouse" class="min-w-0 w-56 max-sm:w-full" aria-label="Armazém" @change="visit(filters.state)">
          <option value="">Todos os armazéns</option>
          <option v-for="place in warehouses" :key="place.id" :value="place.id">{{ place.name }}</option>
        </BaseSelect>
        <div class="pl-segmented" role="group" aria-label="Saldos">
          <button type="button" :aria-pressed="filters.state === 'all'" @click="visit('all')">Todos</button>
          <button type="button" :aria-pressed="filters.state === 'empty'" @click="visit('empty')">Sem saldo</button>
        </div>
        <span v-if="filters.reagents && !workspace" class="pl-k">Só reagentes</span>
        <span v-if="filters.category" class="pl-k">Categoria seleccionada</span>
        <button v-if="hasFilter" type="button" class="ds-chip" @click="visit('active', true)">Limpar filtros</button>
        <span class="pl-k ml-auto text-[var(--pl-muted)]" role="status">{{ counted(lots.total, 'lote', 'lotes') }}</span>
      </div>
      <div v-if="rows.length" class="divide-y divide-[var(--pl-line)]">
        <div class="flex flex-wrap items-center gap-x-4 gap-y-2 bg-[var(--pl-layer)] px-4 py-3 text-xs text-[var(--pl-muted)]">
          <label class="flex items-center gap-2">
            <CheckboxInput class="ds-checkbox" :checked="chosen.length === rows.length" :indeterminate="chosen.length > 0 && chosen.length < rows.length" @change="selectPage" />
            {{ chosen.length ? counted(chosen.length, 'lote seleccionado', 'lotes seleccionados') : 'Seleccionar para imprimir etiquetas QR' }}
          </label>
          <span class="ml-auto max-sm:hidden">Quarentena primeiro · validade mais próxima</span>
        </div>
        <article v-for="lot in rows" :key="lot.id" class="flex min-w-0 items-center gap-3 px-4 py-3 hover:bg-[var(--pl-layer)]">
          <CheckboxInput v-model="chosen" :value="lot.id" class="ds-checkbox" :aria-label="'Seleccionar ' + lot.batch_number + ' #' + lot.id" />
          <Link :href="show(lot.id)" class="grid min-w-0 flex-1 grid-cols-2 items-center gap-x-5 gap-y-3 text-sm lg:grid-cols-[minmax(0,1.4fr)_minmax(0,1fr)_minmax(7rem,0.8fr)_minmax(7rem,0.8fr)_minmax(7rem,0.8fr)_auto]">
            <div class="col-span-2 min-w-0 lg:col-span-1">
              <p class="break-words font-medium">{{ lot.item.name }}</p>
              <p class="pl-num mt-1 break-all text-xs text-[var(--pl-accent-text)]">{{ lot.batch_number }} · #{{ lot.id }}</p>
            </div>
            <div class="min-w-0 break-words">
              <p>{{ lot.warehouse.name }}</p>
              <p v-if="lot.material" class="mt-1 text-xs pl-muted">Material de referência</p>
              <p v-if="lot.prepared" class="mt-1 text-xs text-[var(--pl-muted)]">Preparação interna · {{ formatDate(lot.prepared_on) }}</p>
              <p v-if="!lot.prepared || lot.root !== lot.id" class="mt-1 text-xs text-[var(--pl-muted)]">Entrada · {{ formatDate(lot.received_date) }}</p>
            </div>
            <div class="min-w-0">
              <p class="pl-num break-words font-medium">{{ withUnit(lot.qty_remaining, lot.item.unit) }}</p>
              <div class="mt-1.5 h-1 max-w-24 overflow-hidden bg-[var(--pl-line)]" aria-hidden="true">
                <div class="h-full" :class="lot.issue_block ? 'bg-[var(--pl-muted)]' : 'bg-[var(--pl-accent-text)]'" :style="{ width: lot.percent + '%' }" />
              </div>
              <span class="sr-only">de {{ withUnit(lot.qty_received, lot.item.unit) }}</span>
            </div>
            <div>
              <p class="text-xs text-[var(--pl-muted)]">{{ lot.opened_on ? 'Após abertura' : 'Validade' }}</p>
              <p class="pl-num mt-0.5">{{ lot.effective_expiry ? formatDate(lot.effective_expiry) : 'Sem data' }}</p>
              <p v-if="lot.opened_on" class="mt-1 text-xs text-[var(--pl-muted)]">Aberto em {{ formatDate(lot.opened_on) }}</p>
            </div>
            <div class="flex flex-wrap items-center gap-1">
              <StatusChip :tone="lot.status.tone">{{ lot.status.label }}</StatusChip>
              <span v-if="lot.release_state === 'held' && lot.status.tone === 'bad'" class="text-xs text-[var(--pl-muted)]">Quarentena</span>
            </div>
            <ChevronRight class="hidden size-4 text-[var(--pl-muted)] lg:block" aria-hidden="true" />
          </Link>
        </article>
      </div>
      <div v-else class="grid justify-items-start gap-2 p-6">
        <h2 class="pl-d3">{{ hasFilter ? 'Nenhum lote encontrado' : 'Sem lotes com saldo' }}</h2>
        <p class="text-sm text-[var(--pl-muted)]">{{ hasFilter ? 'Reveja os filtros ou procure pelo número da etiqueta.' : workspace ? 'Os lotes aparecem após uma recepção, uma preparação ou a identificação das existências de um reagente.' : 'Cada recepção gera um lote. Também pode identificar existências antigas na ficha de um item.' }}</p>
        <button v-if="hasFilter" type="button" class="ds-link" @click="visit('active', true)">Ver lotes com saldo</button>
        <Link v-else :href="catalogue" class="ds-link inline-flex items-center gap-1">Ver itens <ArrowUpRight class="size-4" aria-hidden="true" /></Link>
      </div>
      <Pagination v-if="lots.last_page > 1" :links="lots.links" :from="lots.from" :to="lots.to" :total="lots.total" :current_page="lots.current_page" :last_page="lots.last_page" />
    </section>
  </div>
</template>
