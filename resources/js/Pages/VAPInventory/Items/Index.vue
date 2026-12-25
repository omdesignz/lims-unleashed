<template>
  <div class="pl-page" data-template="queue">
    <PageHeader :crumbs="crumbs" :title="listTitle" :lede="lede">
      <template #actions>
        <button
          v-if="canExport && localFilters.archive_state !== 'archived'"
          type="button"
          class="ds-button ds-button-quiet"
          aria-label="Exportar XLSX"
          @click="exportItems"
        >
          <ArrowDownTrayIcon class="h-4 w-4" aria-hidden="true" />
          <span><span :class="{ 'max-sm:sr-only': equipmentList }">Exportar </span>XLSX</span>
        </button>
        <Link v-if="equipmentList" :href="route('vap-inventory.items.calibration.schedule')" class="ds-button ds-button-secondary">
          <CalendarDays class="h-4 w-4" aria-hidden="true" />
          Agenda de calibração
        </Link>
        <Link v-else-if="canAdjust" :href="route('vap-inventory.count.create')" class="ds-button ds-button-secondary">
          <ClipboardCheckIcon class="h-4 w-4" aria-hidden="true" />
          Contar
        </Link>
        <Link v-if="!equipmentList && hasPermission('view_inventory')" :href="route('vap-inventory.lots.index')" class="ds-button ds-button-secondary">
          Lotes e validade
        </Link>
        <Link v-if="canCreate" :href="createItemUrl" class="ds-button ds-button-primary">
          <PlusIcon class="h-4 w-4" aria-hidden="true" />
          {{ equipmentList ? 'Registar equipamento' : 'Adicionar item' }}
        </Link>
      </template>
    </PageHeader>

    <StateCells v-model="localFilters.attention" :items="attentionCells" label="Filtrar pelo que precisa de acção" />

    <section class="pl-panel mt-6" :aria-label="listTitle">
      <form class="pl-filter border-x-0 border-t-0" role="search" @submit.prevent="applyFilters.flush()">
        <label for="inventory-item-search" class="pl-filter-prompt"><Search aria-hidden="true" /><span class="sr-only">Pesquisar</span></label>
        <BaseInput
          id="inventory-item-search"
          v-model="localFilters.search"
          type="search"
          data-bare
          class="pl-filter-input"
          :class="{ 'max-sm:basis-0! max-sm:min-w-0!': equipmentList }"
          maxlength="100"
          :placeholder="equipmentList ? 'Nome, série ou local' : 'Nome, código, código de barras, série, lote ou marca'"
        />
        <button v-if="equipmentList" class="ds-chip min-h-10 sm:hidden!" type="button" aria-controls="inventory-filters inventory-classes" :aria-expanded="mobileFilters" @click="mobileFilters = !mobileFilters">
          <SlidersHorizontal class="size-4" aria-hidden="true" /> Filtros <span v-if="filterCount" class="pl-num">{{ filterCount }}</span>
        </button>
        <div id="inventory-classes" class="pl-segmented" :class="{ 'max-sm:hidden!': collapsed }" role="radiogroup" aria-label="Classe de item">
          <button v-for="option in classes" :key="option.value" type="button" role="radio" :aria-checked="localFilters.inventory_type === option.value" @click="selectClass(option.value)">{{ option.label }}</button>
        </div>
      </form>

      <div id="inventory-filters" class="pl-filter border-x-0 border-t-0" :class="{ 'max-sm:hidden!': collapsed }" role="group" aria-label="Filtrar catálogo">
        <BaseSelect v-if="equipmentList" v-model="localFilters.equipment_filter" class="w-52" aria-label="Controlo do equipamento">
          <option value="">Todos os equipamentos</option>
          <option value="mine">A meu cargo</option>
          <option value="unassigned">Sem responsável</option>
          <option value="critical">Críticos</option>
          <option value="impact">Impacto por avaliar</option>
        </BaseSelect>
        <BaseSelect v-model="localFilters.category_id" class="w-48" aria-label="Categoria">
          <option value="">Todas as categorias</option>
          <option v-for="category in visibleCategories" :key="category.id" :value="category.id">{{ category.name }}</option>
        </BaseSelect>
        <BaseSelect v-if="warehouses.length" v-model="localFilters.warehouse_id" class="w-48" aria-label="Armazém">
          <option value="">Todos os armazéns</option>
          <option v-for="warehouse in warehouses" :key="warehouse.id" :value="warehouse.id">{{ warehouse.name }}</option>
        </BaseSelect>
        <BaseSelect v-if="types.length" v-model="localFilters.type_id" class="w-40" aria-label="Tipo">
          <option value="">Todos os tipos</option>
          <option v-for="type in types" :key="type.id" :value="type.id">{{ type.name }}</option>
        </BaseSelect>
        <BaseSelect v-if="statuses.length" v-model="localFilters.status_id" class="w-44" aria-label="Estado">
          <option value="">Todos os estados</option>
          <option v-for="status in statuses" :key="status.id" :value="status.id">{{ itemStatus(status).label }}</option>
        </BaseSelect>
        <select v-model="localFilters.archive_state" class="ds-field w-44" aria-label="Arquivo" :disabled="archive.processing.value">
          <option value="active">Itens activos</option>
          <option value="archived">Itens arquivados</option>
        </select>
        <button v-if="hasActiveFilters" class="ds-chip" type="button" @click="clearFilters">
          Limpar filtros <XMarkIcon class="h-3.5 w-3.5" aria-hidden="true" />
        </button>
        <span class="pl-k pl-faint ml-auto">{{ counted(items.total || 0, 'item', 'itens') }}</span>
      </div>

      <DataTable v-if="itemRows.length">
        <thead>
          <tr>
            <th scope="col">{{ equipmentList ? 'Equipamento' : 'Item' }}</th>
            <th scope="col">{{ equipmentList ? 'Responsável' : 'Existências' }}</th>
            <th scope="col">Local</th>
            <th scope="col">Prazo</th>
            <th scope="col">Estado</th>
            <th scope="col"><span class="sr-only">Acções</span></th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="item in itemRows" :key="item.id" :data-archived="item.is_archived || undefined">
            <td class="whitespace-normal">
              <div class="flex items-start gap-3">
                <CheckboxInput v-if="!item.is_archived" type="checkbox" class="ds-checkbox mt-0.5" :model-value="isChosen(item)" :aria-label="`Escolher ${item.name}`" @update:model-value="toggleChoice(item)" />
                <div class="min-w-0">
                  <Link v-if="!item.is_archived" :href="route('vap-inventory.items.show', item.id)" class="font-medium hover:text-[var(--pl-accent-text)]">{{ item.name }}</Link>
                  <span v-else class="font-medium">{{ item.name }}</span>
                  <span class="block text-xs text-[var(--pl-muted)]">
                    <span class="pl-num [overflow-wrap:anywhere]">{{ item.equipment ? item.internal_code || item.code || 'Sem código' : item.code || item.internal_code || 'Sem código' }}</span><template v-if="item.category"> · {{ item.category.name }}</template>
                  </span>
                  <span v-if="item.equipment?.serial_number" class="pl-num block text-xs pl-muted wrap-anywhere">Série {{ item.equipment.serial_number }}</span>
                </div>
              </div>
            </td>
            <td>
              <div v-if="equipmentList && item.equipment" class="grid gap-1">
                <span>{{ item.equipment.owner || 'Por atribuir' }}</span>
                <span v-if="item.equipment.critical" class="text-xs pl-muted">Equipamento crítico</span>
              </div>
              <div v-else class="grid w-full max-w-56 gap-1.5">
                <span class="flex flex-wrap items-baseline justify-between gap-x-3">
                  <span class="pl-num font-medium" :class="{ 'text-[var(--pl-bad)]': tracksStock(item) && item.stock.status === 'out_of_stock' }">{{ withUnit(item.stock.available, item.unit) }}</span>
                  <span v-if="item.meter" class="pl-num text-xs text-[var(--pl-muted)]">repor a {{ formatQuantity(item.stock.reorder) }}</span>
                </span>
                <span v-if="item.meter" class="pl-level" :data-level="stockStatuses[item.stock.status].level" aria-hidden="true"><i :style="{ width: `${item.meter.fill}%` }" /><b :style="{ left: `${item.meter.mark}%` }" /></span>
                <span v-if="item.blocked > 0" class="text-xs text-[var(--pl-muted)]">{{ withUnit(item.blocked, item.unit) }} indisponíveis</span>
                <span v-if="tracksStock(item) && stockLasts(item.days_left) && item.stock.available > 0" class="text-xs" :class="item.days_left <= 14 ? 'text-[var(--pl-bad)]' : 'text-[var(--pl-muted)]'">{{ stockLasts(item.days_left) }}</span>
              </div>
            </td>
            <td>
              <span v-if="equipmentList && item.equipment?.location">{{ item.equipment.location }}</span>
              <template v-else-if="item.positions.length">{{ item.positions[0].warehouse.name }}<span v-if="item.positions.length > 1" class="block text-xs text-[var(--pl-muted)]">e mais {{ counted(item.positions.length - 1, 'armazém', 'armazéns') }}</span></template>
              <span v-else class="text-[var(--pl-faint)]">{{ equipmentList ? 'Sem localização' : 'Sem armazém' }}</span>
            </td>
            <td>
              <template v-if="item.deadline">
                <span class="pl-num whitespace-nowrap">{{ formatDate(item.deadline.date) }}</span>
                <span class="block text-xs" :class="deadlineInk[item.deadline.tone]">{{ item.deadline.kind }} {{ item.deadline.text }}</span>
              </template>
              <span v-else class="text-[var(--pl-faint)]">—</span>
            </td>
            <td>
              <div class="flex max-w-xs flex-wrap gap-2">
                <StatusChip v-for="chip in stateChips(item)" :key="chip.label" :tone="chip.tone">{{ chip.label }}</StatusChip>
              </div>
            </td>
            <td class="text-right">
              <div class="flex justify-end gap-1">
                <button v-if="canAdjust && !item.is_archived && item.positions.length && item.unit" type="button" class="ds-table-action" :aria-label="`Ajustar existências de ${item.name}`" @click="adjusting = item">Ajustar</button>
                <Link v-if="item.can_edit" :href="route('vap-inventory.items.edit', item.id)" class="ds-table-action" :aria-label="`Modificar ${item.name}`" title="Modificar">
                  <PencilSquareIcon class="h-4 w-4" aria-hidden="true" />
                </Link>
                <button
                  v-if="item.can_delete"
                  type="button"
                  class="ds-table-action ds-table-action-danger"
                  :disabled="archive.processing.value"
                  :aria-label="`Arquivar ${item.name}`"
                  title="Arquivar"
                  @click="confirmDelete(item)"
                >
                  <ArchiveIcon class="h-4 w-4" aria-hidden="true" />
                </button>
                <button v-if="item.can_restore" type="button" class="ds-table-action" :disabled="archive.processing.value" @click="requestArchive(item, 'restore')">
                  Restaurar
                </button>
              </div>
            </td>
          </tr>
        </tbody>
      </DataTable>

      <div v-else class="ds-empty-state m-4 grid justify-items-start gap-2 p-6">
        <span class="pl-k">{{ emptyState.title }}</span>
        <p class="text-sm text-[var(--pl-muted)]">{{ emptyState.text }}</p>
        <Link v-if="canCreate && localFilters.archive_state !== 'archived'" :href="createItemUrl" class="ds-button ds-button-primary mt-2">{{ equipmentList ? 'Registar equipamento' : 'Adicionar item' }}</Link>
      </div>

      <Pagination
        v-if="itemRows.length"
        :links="items.links"
        :from="items.from"
        :to="items.to"
        :total="items.total"
        :current_page="items.current_page"
        :last_page="items.last_page"
      />
    </section>

    <div v-if="chosen.length" class="pl-selection" role="status">
      <span>{{ counted(chosen.length, 'item', 'itens') }}</span>
      <Link :href="route('vap-inventory.needs.create', { items: chosen.map(item => item.id) })">Pedir reposição</Link>
      <Link v-if="hasPermission('add_iorders')" :href="route('vap-inventory.orders.create', { items: chosen.map(item => item.id) })">Encomendar</Link>
      <Link v-if="labelUrl" :href="labelUrl">Etiquetas</Link>
      <button type="button" @click="chosen = []">Limpar</button>
    </div>

    <AdjustStockModal :show="Boolean(adjusting)" :item="adjusting ?? {}" :inventory="adjusting?.positions ?? []" @close="adjusting = null" @success="adjusting = null" />

    <ConfirmationModal
      v-if="showDeleteModal"
      :title="pendingOperation === 'restore' ? 'Restaurar item' : 'Arquivar item'"
      :description="`${pendingOperation === 'restore' ? 'Restaurar' : 'Arquivar'} ${itemToDelete?.name}? Os registos, existências e documentos serão preservados.`"
      :confirm="pendingOperation === 'restore' ? 'Restaurar item' : 'Arquivar item'"
      :variant="pendingOperation === 'restore' ? 'info' : 'warning'"
      :disabled="archive.processing.value"
      keep-open-on-confirm
      @canceled="cancelArchive"
      @confirmed="deleteItem"
    >
      <ArchiveMutationFeedback :processing="archive.processing.value" :message="archive.message.value" :failed="archive.failed.value" @refresh="refreshArchive" />
    </ConfirmationModal>
    <ArchiveMutationFeedback v-else :processing="archive.processing.value" :message="archive.message.value" :failed="archive.failed.value" @refresh="refreshArchive" />
  </div>
</template>

<script setup>
import { computed, reactive, ref, watch } from 'vue'
import { Link, router } from '@inertiajs/vue3'
import debounce from 'lodash-es/debounce.js'
import {
  Archive as ArchiveIcon,
  CalendarDays,
  Download as ArrowDownTrayIcon,
  ClipboardCheck as ClipboardCheckIcon,
  SquarePen as PencilSquareIcon,
  Plus as PlusIcon,
  Search,
  SlidersHorizontal,
  X as XMarkIcon,
} from '@lucide/vue'
import BaseInput from '@/Components/base/BaseInput.vue'
import BaseSelect from '@/Components/base/BaseSelect.vue'
import Pagination from '@/Components/pagination.vue'
import ConfirmationModal from '@/Components/confirm-dialog.vue'
import ArchiveMutationFeedback from '@/Components/archive-mutation-feedback.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import StateCells from '@/Components/plano/StateCells.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import AdjustStockModal from '@/Components/vap-inventory/AdjustStockModal.vue'
import { usePermission } from '@/Composables/usePermissions'
import { useRecordArchive } from '@/Composables/useRecordArchive'
import { equipmentTone, nextEquipmentDeadline } from '@/Support/equipment.mjs'
import { deadline, itemStatus, itemStock, itemStockBadge, metrologyStatuses, stockLasts, stockMeter, stockStatuses, withUnit } from '@/Support/inventory.mjs'
import { counted, daysUntil, formatDate, formatQuantity } from '@/Utils/presentation.mjs'

/**
 * Inventory catalogue (Plano queue). The cells on top are the work to be done:
 * reorder, expiry and calibration. The navigation opens the catalogue per category
 * (1 = equipamentos, 2 = reagentes e consumíveis) or by explicit kind, so the title
 * and path follow the server-side filter. Items are archived, never destroyed.
 */
const { hasPermission } = usePermission()

const props = defineProps({
  today: { type: String, required: true },
  canCreate: { type: Boolean, default: false },
  canExport: { type: Boolean, default: false },
  canAdjust: { type: Boolean, default: false },
  items: {
    type: Object,
    required: true,
  },
  filters: {
    type: Object,
    default: () => ({}),
  },
  categories: {
    type: Array,
    default: () => [],
  },
  types: {
    type: Array,
    default: () => [],
  },
  statuses: {
    type: Array,
    default: () => [],
  },
  suppliers: {
    type: Array,
    default: () => [],
  },
  warehouses: {
    type: Array,
    default: () => [],
  },
  stats: {
    type: Object,
    required: true,
  },
})

const localFilters = reactive({
  archive_state: props.filters.archive_state || 'active',
  inventory_type: props.filters.inventory_type || '',
  attention: props.filters.attention || '',
  equipment_filter: props.filters.equipment_filter || '',
  supplier_id: props.filters.supplier_id || '',
  search: props.filters.search || '',
  category_id: props.filters.category_id || '',
  type_id: props.filters.type_id || '',
  status_id: props.filters.status_id || '',
  warehouse_id: props.filters.warehouse_id || '',
})

const createItemUrl = computed(() => route('vap-inventory.items.create',
  localFilters.inventory_type ? { inventory_type: localFilters.inventory_type } : {}))

const showDeleteModal = ref(false)
const itemToDelete = ref(null)
const pendingOperation = ref(null)
const archive = useRecordArchive({
  destroyUrl: ids => route('vap-inventory.items.destroy', ids[0]),
  restoreUrl: ids => route('vap-inventory.items.restore', ids[0]),
  onSuccess: () => {
    showDeleteModal.value = false
    itemToDelete.value = null
    pendingOperation.value = null
  },
})

const equipmentList = computed(() => props.filters.inventory_type === 'equipment')
const mobileFilters = ref(false)
const collapsed = computed(() => equipmentList.value && !mobileFilters.value)
const filterCount = computed(() => [localFilters.equipment_filter, localFilters.category_id, localFilters.type_id, localFilters.supplier_id,
  localFilters.warehouse_id, localFilters.status_id, localFilters.archive_state === 'archived'].filter(Boolean).length)
const visibleCategories = computed(() => props.categories.filter(category => !localFilters.inventory_type || category.inventory_type === localFilters.inventory_type))
const tracksStock = item => item.category?.inventory_type !== 'equipment'
const deadlineInk = { bad: 'text-[var(--pl-bad)]', wait: 'text-[var(--pl-warn)]', run: 'text-[var(--pl-muted)]', ok: 'text-[var(--pl-muted)]' }

/** The date that limits the item: the first expiry among its lots, or the next calibration. */
function itemDeadline(item) {
  if (item.equipment) {
    const next = nextEquipmentDeadline(item, props.filters.attention)
    return next && { ...next, ...deadline(daysUntil(next.date, props.today), { late: 'em atraso', notice: 30 }) }
  }
  const expiry = [item.reagent_expiry_date, ...item.positions.map(position => position.next_expiry)].filter(Boolean).sort()[0]
  if (expiry) return { kind: 'Validade', date: expiry, ...deadline(daysUntil(expiry, props.today), { late: 'passou', today: 'termina hoje' }) }
  if (item.next_calibration_date) return { kind: 'Calibração', date: item.next_calibration_date, ...deadline(daysUntil(item.next_calibration_date, props.today), { late: 'em atraso', notice: 30 }) }
  return null
}

const itemRows = computed(() => (props.items?.data ?? []).map((row) => {
  const item = { ...row, positions: row.positions ?? [] }
  item.stock = itemStock(item.positions)
  item.blocked = item.positions.reduce((sum, position) => sum + Number(position.blocked_quantity ?? 0), 0)
  item.meter = tracksStock(item) ? stockMeter(item.stock) : null
  item.deadline = itemDeadline(item)
  return item
}))

/** What stands in the way of using the item; a sound item says only that it is active. */
function stateChips(item) {
  const chips = []
  if (item.equipment) chips.push({ label: item.equipment.label, tone: equipmentTone(item.equipment) })
  if (item.equipment?.impact_required) chips.push({ label: 'Impacto por avaliar', tone: 'bad' })
  const status = itemStatus(item.status)
  if (tracksStock(item) && item.stock.status !== 'in_stock') chips.push(itemStockBadge(item.stock))
  if (item.deadline?.kind === 'Validade' && daysUntil(item.deadline.date, props.today) < 0) chips.push({ label: 'Fora de validade', tone: 'bad' })
  if (item.equipment?.calibration_disposition === 'pending') chips.push({ label: 'Calibração por decidir', tone: 'wait' })
  else if (!['retired', 'calibration'].includes(item.equipment?.key) && !['rejected', 'voided'].includes(item.equipment?.calibration_disposition) && ['hold', 'incomplete', 'review_due'].includes(item.metrology_status)) chips.push(metrologyStatuses[item.metrology_status])
  if (item.status && (status.tone !== 'ok' || !chips.length)) chips.push(status)
  return chips
}

// --- Several items at once ---------------------------------------------------
const chosen = ref([])
const adjusting = ref(null)
const isChosen = item => chosen.value.some(other => other.id === item.id)
const toggleChoice = (item) => {
  chosen.value = isChosen(item) ? chosen.value.filter(other => other.id !== item.id) : [...chosen.value, { id: item.id, equipment: !tracksStock(item) }]
}
// One label serves one class of record, so a mixed choice has no label to go to.
const labelUrl = computed(() => {
  const equipment = chosen.value.filter(item => item.equipment).length
  if (!chosen.value.length || (equipment && equipment !== chosen.value.length)) return null
  return route('vap_labels.labels.index', { records: equipment ? 'equipment' : 'reagent', pick: chosen.value.map(item => item.id).join(',') })
})

function selectClass(value) {
  mobileFilters.value = false
  localFilters.inventory_type = value
  localFilters.attention = ''
  localFilters.category_id = ''
  localFilters.equipment_filter = ''
}
const classes = [{ value: '', label: 'Tudo' }, { value: 'material', label: 'Materiais' }, { value: 'equipment', label: 'Equipamentos' }]
const attentionCells = computed(() => {
  const counts = props.stats?.attention ?? {}
  const inClass = { '': props.stats?.total_items, material: props.stats?.material_count, equipment: props.stats?.equipment_count }[localFilters.inventory_type]
  const cell = (key, label) => ({ key, label, value: counts[key] ?? 0, tone: counts[key] && ['out', 'expired'].includes(key) ? 'bad' : undefined })
  return [
    { key: '', label: 'Todos', value: inClass ?? 0 },
    ...(localFilters.inventory_type === 'equipment' ? [] : [cell('reorder', 'A repor'), cell('out', 'Sem existências'), cell('expiring', 'Vence em 60 dias'), cell('expired', 'Fora de validade')]),
    cell('calibration', equipmentList.value ? 'Calibração' : 'Calibração em 30 dias'),
    ...(equipmentList.value ? [cell('verification', 'A verificar'), cell('review', 'Por autorizar'), ...('maintenance' in counts ? [cell('maintenance', 'Intervenções')] : []), cell('service', 'Suspensos'), cell('retired', 'Retirados')] : []),
  ]
})

/** Earlier links used fixed identifiers. A matching catalogue entry always supplies its own name. */
const navigationCategoryTitles = { 1: 'Equipamentos', 2: 'Reagentes e consumíveis' }
const inventoryTypeTitles = { equipment: 'Equipamentos', material: 'Materiais e reagentes' }

const scopeTitle = computed(() => {
  const categoryId = Number(props.filters.category_id || 0)

  const category = props.categories.find(row => Number(row.id) === categoryId)

  return category?.name || inventoryTypeTitles[props.filters.inventory_type] || navigationCategoryTitles[categoryId] || ''
})

const listTitle = computed(() => scopeTitle.value || 'Itens de inventário')

const crumbs = computed(() => (scopeTitle.value
  ? [{ title: 'Inventário' }, { title: 'Itens', url: route('vap-inventory.items.index') }, { title: scopeTitle.value }]
  : [{ title: 'Inventário' }, { title: 'Itens' }]))

const lede = computed(() => {
  const stats = props.stats ?? {}
  if (equipmentList.value) return 'Consulte a aptidão para uso, as intervenções em curso e as calibrações e verificações dos próximos 30 dias.'
  return `${counted(stats.material_count ?? 0, 'material', 'materiais')} e ${counted(stats.equipment_count ?? 0, 'equipamento', 'equipamentos')} no catálogo. Escolha vários para pedir reposição ou imprimir etiquetas.`
})

const emptyState = computed(() => {
  if (localFilters.archive_state === 'archived') return { title: 'Nenhum item arquivado', text: 'Ajuste os filtros ou consulte os itens activos. Os registos arquivados permanecem preservados.' }
  if (hasNarrowingFilters.value) return { title: 'Sem correspondências', text: 'Experimente outra pesquisa ou limpe os filtros.' }
  const clear = {
    reorder: 'Todos os materiais estão acima do ponto de reposição.',
    out: 'Todos os materiais têm existências.',
    expiring: 'Nenhum reagente ou lote vence nos próximos 60 dias.',
    expired: 'Nenhum reagente ou lote fora de validade.',
    calibration: 'Nenhuma calibração em atraso ou nos próximos 30 dias.',
    verification: 'Sem verificações pendentes ou previstas nos próximos 30 dias.',
    review: 'Não há autorizações pendentes.',
    maintenance: 'Sem intervenções em atraso ou previstas nos próximos 30 dias.',
    service: 'Não há equipamentos suspensos ou em manutenção.',
    retired: 'Não há equipamentos retirados de serviço.',
  }[localFilters.attention]
  if (clear) return { title: 'Nada a tratar', text: clear }
  if (equipmentList.value) return { title: 'Ainda não há equipamentos', text: 'Registe o equipamento para definir o plano de controlo e verificar a aptidão para uso.' }
  return hasActiveFilters.value
    ? { title: 'Nenhum item neste filtro', text: 'Altere a pesquisa ou os filtros.' }
    : { title: 'Ainda não há itens', text: 'Adicione o primeiro item com existências, validade e rastreabilidade.' }
})

const hasNarrowingFilters = computed(() => Boolean(localFilters.search || filterCount.value))
const hasActiveFilters = computed(() => hasNarrowingFilters.value || !!localFilters.attention)

function requestArchive(item, operation) {
  if (archive.processing.value || showDeleteModal.value || !['delete', 'restore'].includes(operation)
      || !item?.[operation === 'delete' ? 'can_delete' : 'can_restore']) return
  itemToDelete.value = { id: item.id, name: item.name }
  pendingOperation.value = operation
  showDeleteModal.value = true
}

const confirmDelete = item => requestArchive(item, 'delete')

function deleteItem() {
  if (archive.processing.value || !itemToDelete.value) return
  const current = itemRows.value.find(item => item.id === itemToDelete.value.id)
  if (!current?.[pendingOperation.value === 'delete' ? 'can_delete' : 'can_restore']) {
    archive.failed.value = true
    archive.message.value = 'O registo ou a autorização já não está disponível. Actualize a lista.'
    return
  }
  archive.submit(pendingOperation.value, [itemToDelete.value.id])
}

function cancelArchive() {
  if (archive.processing.value) return
  showDeleteModal.value = false
  itemToDelete.value = null
  pendingOperation.value = null
}

function refreshArchive() {
  if (archive.processing.value) return
  cancelArchive()
  router.reload()
}

const clearFilters = () => {
  Object.assign(localFilters, { archive_state: 'active', attention: '', equipment_filter: '', supplier_id: '', search: '', category_id: '', type_id: '', status_id: '', warehouse_id: '' })
}

const applyFilters = debounce(() => {
  const query = Object.fromEntries(Object.entries(localFilters).filter(([key, value]) => value && (key !== 'archive_state' || value === 'archived')))
  router.get(route('vap-inventory.items.index'), query, {
    preserveState: true,
    preserveScroll: true,
    replace: true,
  })
}, 350)

watch(localFilters, applyFilters, { deep: true })

const exportItems = () => {
  const params = new URLSearchParams()

  Object.entries(localFilters).forEach(([key, value]) => {
    if (value) {
      params.set(key, value)
    }
  })

  const query = params.toString()
  const url = route('vap-inventory.items.export.inventory')
  window.location.assign(query ? `${url}?${query}` : url)
}
</script>
