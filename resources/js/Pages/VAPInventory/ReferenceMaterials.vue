<script setup>
import { computed, ref, watch } from 'vue'
import { Head, Link, router } from '@inertiajs/vue3'
import { ArrowUpRight, ChevronRight, FileCheck2, PackageOpen, QrCode, ScanLine } from '@lucide/vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import StateCells from '@/Components/plano/StateCells.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import BaseInput from '@/Components/base/BaseInput.vue'
import BaseSelect from '@/Components/base/BaseSelect.vue'
import MaterialIntake from '@/Components/vap-inventory/MaterialIntake.vue'
import IdentifyLot from '@/Components/vap-inventory/IdentifyLot.vue'
import Pagination from '@/Components/pagination.vue'
import { materialStage } from '@/Support/referenceMaterials.mjs'
import { withUnit } from '@/Support/inventory.mjs'
import { formatDate, counted } from '@/Utils/presentation.mjs'

const props = defineProps({
  lots: { type: Object, required: true },
  summary: { type: Object, required: true },
  filters: { type: Object, required: true },
  warehouses: { type: Array, required: true }, selectedItem: { type: Object, default: null },
  today: { type: String, required: true },
  contextLabId: { type: Number, required: true }, canCreate: Boolean,
  canManage: Boolean, canTrace: Boolean, canReceive: Boolean,
})
const intake = ref(false)
const loose = ref(null)
const search = ref(props.filters.search ?? '')
const warehouse = ref(props.filters.warehouse ?? '')
const checked = ref([])
const waiting = ref(false)
const filtered = computed(() => props.selectedItem || props.filters.search || props.filters.warehouse || props.filters.state !== 'active')
const cells = computed(() => [
  { key: 'active', label: 'Com saldo', value: props.summary.active },
  { key: 'missing', label: 'Por documentar', value: props.summary.missing },
  { key: 'pending', label: 'Por verificar', value: props.summary.pending },
  { key: 'held', label: 'Por libertar', value: props.summary.held },
  { key: 'soon', label: 'Até 30 dias', value: props.summary.soon },
  { key: 'expired', label: 'Vencidos', value: props.summary.expired, tone: 'bad' },
])
const rows = computed(() => props.lots.data.map(row => ({ ...row, stage: materialStage(row, props.today) })))
const printable = computed(() => rows.value.filter(row => !row.archived))
const show = id => route('vap-inventory.lots.show', id)
const labels = computed(() => route('printBatchLabels', { ids: checked.value.join(','), format: 'material' }))
watch(() => props.lots, () => { checked.value = [] })
function visit(state, clear = false, lookup = false) {
  const term = search.value.trim()
  const scan = lookup && /^BATCH:\d+$/i.test(term)
  const criteria = clear ? {} : { state, item: scan ? null : props.selectedItem?.id, search: term || null, warehouse: scan ? null : warehouse.value || null }
  waiting.value = true
  router.get(route('vap-inventory.reference-materials.index'), criteria, {
    preserveState: true, preserveScroll: true, replace: true,
    onSuccess: page => {
      const row = page.props.lots.data[0]
      if (scan && row && term.toUpperCase() === 'BATCH:' + row.id) router.visit(show(row.id), { replace: true })
      search.value = page.props.filters.search ?? ''
      warehouse.value = page.props.filters.warehouse ?? ''
    },
    onFinish: () => { waiting.value = false },
  })
}
</script>

<template>
  <div class="pl-page" data-template="queue">
    <Head title="Materiais de referência" />
    <PageHeader :crumbs="[{ title: 'Inventário', url: route('vap-inventory.items.index') }, { title: 'Materiais de referência' }]"
      title="Materiais de referência" lede="Confira cada documento, acompanhe a validade e consulte os controlos em que o lote foi utilizado.">
      <template #actions>
        <Link v-if="canTrace" :href="route('calibration.standards.index')" class="ds-button ds-button-quiet">Padrões de calibração</Link>
        <button v-if="canManage || canReceive" type="button" class="ds-button ds-button-primary" @click="intake = true"><PackageOpen aria-hidden="true" /> Registar entrada</button>
      </template>
    </PageHeader>

    <StateCells :model-value="filters.state" :items="cells" label="Filtrar materiais com saldo" @update:model-value="visit($event)" />
    <section class="pl-panel mt-6 min-w-0" aria-label="Materiais por lote" :aria-busy="waiting">
      <form class="pl-filter border-x-0 border-t-0" role="search" @submit.prevent="visit(search.trim() ? 'all' : 'active', false, true)">
        <label for="material-search" class="pl-filter-prompt"><ScanLine aria-hidden="true" /><span class="sr-only">Pesquisar materiais</span></label>
        <BaseInput id="material-search" v-model="search" type="search" maxlength="255" class="pl-filter-input min-w-0! basis-0!" data-bare
          autocomplete="off" placeholder="QR, lote ou certificado" />
        <button type="submit" class="ds-button ds-button-secondary" :disabled="waiting">Procurar</button>
      </form>
      <div class="pl-filter border-x-0 border-t-0">
        <span v-if="selectedItem" class="ds-chip max-w-full wrap-anywhere">{{ selectedItem.name }}</span>
        <BaseSelect v-model="warehouse" class="min-w-0 w-56 max-sm:w-full" aria-label="Armazém" @change="visit(filters.state)">
          <option value="">Todos os armazéns</option>
          <option v-for="place in warehouses" :key="place.id" :value="place.id">{{ place.name }}</option>
        </BaseSelect>
        <div class="pl-segmented flex-wrap" role="group" aria-label="Estado do saldo">
          <button type="button" :aria-pressed="filters.state === 'all'" @click="visit('all')">Todos</button>
          <button type="button" :aria-pressed="filters.state === 'released'" @click="visit('released')">Libertados</button>
          <button type="button" :aria-pressed="filters.state === 'empty'" @click="visit('empty')">Sem saldo</button>
        </div>
        <button v-if="filtered" type="button" class="ds-chip" @click="visit('active', true)">Limpar filtros</button>
        <a v-if="checked.length" class="ds-button ds-button-secondary ml-auto" :href="labels" target="_blank" rel="noopener">
          <QrCode aria-hidden="true" /> Imprimir {{ counted(checked.length, 'etiqueta', 'etiquetas') }}
        </a>
        <span v-else class="pl-k ml-auto pl-muted max-sm:sr-only" role="status">{{ counted(lots.total, 'lote', 'lotes') }}</span>
      </div>
      <div v-if="rows.length" class="divide-y divide-[var(--pl-line)]">
        <div class="flex flex-wrap items-center gap-2 bg-[var(--pl-layer)] px-4 py-3 text-xs pl-muted">
          <label v-if="printable.length" class="flex items-center gap-2">
            <CheckboxInput class="ds-checkbox" :checked="checked.length === printable.length"
              :indeterminate="checked.length > 0 && checked.length < printable.length" @change="checked = $event.target.checked ? printable.map(row => row.id) : []" />
            Seleccionar para etiquetas QR
          </label>
          <span class="ml-auto max-sm:hidden">Vencidos e verificações pendentes primeiro</span>
        </div>
        <div v-for="row in rows" :key="row.id" class="flex min-w-0 items-center gap-3 px-4 py-4 text-sm">
          <CheckboxInput v-model="checked" :disabled="row.archived" class="ds-checkbox" :value="row.id" :aria-label="'Seleccionar lote ' + row.batch_number + ' #' + row.id" />
          <Link :href="row.previous?.url ?? show(row.id)" class="group grid min-w-0 flex-1 items-center gap-x-4 gap-y-3 wrap-anywhere grid-cols-2 lg:grid-cols-[1.4fr_1.2fr_1fr_0.85fr_1fr_auto]">
            <div class="min-w-0">
              <p class="font-medium group-hover:underline">{{ row.item.name }}</p>
              <p class="mt-1 text-xs pl-muted">{{ row.batch_number }} · #{{ row.id }}</p>
            </div>
            <div v-if="row.certificate" class="min-w-0">
              <p class="flex flex-wrap items-center gap-1.5"><span>{{ row.certificate.number }}</span><span class="pl-num pl-muted text-xs">v{{ row.certificate.version }}</span></p>
              <p class="mt-1 pl-muted text-xs">{{ row.certificate.producer }}</p>
              <p v-if="row.previous" class="ds-link mt-1 text-xs">Encontrado na versão {{ row.previous.version }}</p>
            </div>
            <p v-else class="text-sm pl-muted">Aguarda documento</p>
            <div>
              <p class="pl-num">{{ withUnit(row.qty_remaining, row.item.unit) }}</p>
              <p class="mt-1 pl-muted text-xs">{{ row.warehouse.name }}</p>
            </div>
            <div>
              <p class="pl-num">{{ row.monitor_expiry ? formatDate(row.monitor_expiry) : 'Sem data' }}</p>
              <p class="mt-1 pl-muted text-xs">{{ row.certificate?.decision === 'pending' && row.monitor_expiry === row.certificate.expiry ? 'Documento' : row.opened_on ? 'Após abertura' : 'Validade' }}</p>
            </div>
            <div class="max-lg:col-span-2 max-lg:flex max-lg:flex-wrap max-lg:items-center max-lg:gap-x-3">
              <StatusChip :tone="row.stage.tone">{{ row.stage.label }}</StatusChip>
              <p v-if="row.uses" class="mt-1 pl-muted text-xs">{{ counted(row.uses, 'utilização', 'utilizações') }}</p>
              <p v-else-if="row.certificate?.decision === 'approved' && row.release_state === 'held'" class="mt-1 pl-muted text-xs">Documento verificado</p>
            </div>
            <ChevronRight class="size-4 pl-muted max-lg:hidden" aria-hidden="true" />
          </Link>
        </div>
      </div>
      <div v-else class="grid justify-items-center gap-3 px-5 py-12 text-center">
        <FileCheck2 class="size-6 pl-muted" aria-hidden="true" />
        <h2 class="pl-d3">{{ filtered ? 'Nenhum lote encontrado' : 'Sem materiais de referência com saldo' }}</h2>
        <p class="max-w-xl text-sm pl-muted">{{ filtered ? 'Altere os filtros ou confirme o número do lote.' : 'Na recepção do pedido, assinale “Material de referência” e indique o lote do produtor. O saldo fica em quarentena até à verificação do documento e à libertação.' }}</p>
        <button v-if="filtered" type="button" class="ds-link" @click="visit('active', true)">Ver lotes com saldo</button>
        <Link v-else :href="route('vap-inventory.items.index')" class="ds-link inline-flex items-center gap-1">Ver catálogo de itens <ArrowUpRight class="size-4" aria-hidden="true" /></Link>
      </div>
      <Pagination v-if="lots.last_page > 1" :links="lots.links" :from="lots.from" :to="lots.to" :total="lots.total" :current_page="lots.current_page" :last_page="lots.last_page" />
    </section>
    <MaterialIntake v-if="intake" :lab="contextLabId" :can-create="canCreate" :can-manage="canManage" :can-receive="canReceive"
      @close="intake = false" @identify="loose = $event; intake = false" />
    <IdentifyLot v-if="loose" :position="{ id: loose.id, warehouse: { name: loose.warehouse }, loose_quantity: loose.quantity }"
      :item="{ name: loose.name, consumption_mode: 'reference', unit: { code: loose.unit } }" can-identify-material @close="loose = null" />
  </div>
</template>
