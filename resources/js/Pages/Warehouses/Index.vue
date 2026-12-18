<script setup>
import ConfirmDialog from '@/Components/confirm-dialog.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import RecordsTable from '@/Components/records-table.vue'
import { usePermission } from '@/Composables/usePermissions'
import WarehouseComponent from '@/Pages/Warehouses/warehouse-component.vue'
import Layout from '@/Shared/Layouts/Layout.vue'
import {
  Eye as EyeIcon,
  MapPin as MapPinIcon,
  Users as UsersIcon,
} from '@lucide/vue'
import { Link, router, useForm } from '@inertiajs/vue3'
import { computed, ref } from 'vue'

defineOptions({ layout: Layout })

const { hasPermission } = usePermission()

const props = defineProps({
  openCreate: Boolean,
  initialRecord: Object,
  record: { type: Object, required: true },
  model: String,
  query: { type: Object, default: () => ({}) },
})

const actions = computed(() => [
  { id: null, label: 'gestlab.actions.bulk_actions_text' },
  { id: 'delete', label: 'gestlab.actions.delete' },
  { id: 'restore', label: 'gestlab.actions.restore' },
].filter(action => !action.id || hasPermission(action.id + '_warehouses')))

const registryFields = [
  { name: 'gestlab.general.labels.warehouses.customer_id', value: 'customer' },
  { name: 'gestlab.general.labels.warehouses.name', value: 'name' },
  { name: 'gestlab.general.labels.warehouses.primary_phone', value: 'primary_phone' },
  { name: 'gestlab.general.labels.warehouses.email', value: 'email' },
  { name: 'gestlab.general.labels.warehouses.focal_point', value: 'focal_point' },
]

const selectedSite = ref(props.openCreate ? {} : props.initialRecord?.data ?? props.initialRecord ?? null)
const action = useForm({ recordIds: [] })
const actionId = ref(null)

const pageSites = computed(() => props.record?.data ?? [])
const totalSites = computed(() => props.record?.meta?.total ?? pageSites.value.length)
const primarySites = computed(() => pageSites.value.filter((site) => site.is_primary && !site.deleted).length)
const portalReadySites = computed(() => pageSites.value.filter((site) => site.has_password && !site.deleted).length)
const activeSites = computed(() => pageSites.value.filter((site) => !site.deleted).length)
function closeSite() {
  selectedSite.value = null
  if (props.openCreate || props.initialRecord) {
    router.visit(route('warehouses.index', { search: props.query.search || null, filter: props.query.filter }), {
      replace: true,
      preserveScroll: true,
    })
  }
}

function prepareBulkAction(id) {
  if (action.processing) return
  action.resetAndClearErrors()
  actionId.value = id
  action.recordIds = pageSites.value.filter(site => site.selected && site.deleted === (id === 'restore')).map(site => site.id)
}

function executeBulkAction(id = actionId.value, ids = action.recordIds) {
  if (action.processing || !ids.length || !['delete', 'restore'].includes(id)) return
  action.recordIds = ids
  const restore = id === 'restore'
  action.submit(restore ? 'patch' : 'delete', route(restore ? 'warehouses.restore' : 'warehouses.destroy'), {
    preserveScroll: true,
    onSuccess: () => { actionId.value = null },
  })
}
</script>

<template>
  <div class="pl-page space-y-6">
    <PageHeader title="Locais operacionais" lede="Registo controlado dos endereços usados na recepção, recolha, facturação e acesso ao portal do cliente.">
      <template #actions>
        <Link :href="route('customers.index')" class="ds-button ds-button-secondary"><UsersIcon class="h-4 w-4" />Ver clientes</Link>
        <button v-if="hasPermission('add_warehouses')" type="button" class="ds-button ds-button-primary" @click="selectedSite = {}"><MapPinIcon class="h-4 w-4" />Novo local</button>
      </template>
    </PageHeader>

    <dl class="pl-cells">
      <div class="pl-cell">
        <dt class="pl-k pl-muted">Total registado</dt>
        <dd class="pl-cell-value">{{ totalSites }}</dd>
      </div>
      <div class="pl-cell">
        <dt class="pl-k pl-muted">Activos nesta página</dt>
        <dd class="pl-cell-value">{{ activeSites }}</dd>
      </div>
      <div class="pl-cell">
        <dt class="pl-k pl-muted">Locais principais</dt>
        <dd class="pl-cell-value">{{ primarySites }}</dd>
      </div>
      <div class="pl-cell">
        <dt class="pl-k pl-muted">Portal configurado</dt>
        <dd class="pl-cell-value">{{ portalReadySites }}</dd>
      </div>
    </dl>

    <p v-if="action.hasErrors && !actionId" role="alert" class="ds-field-error">{{ Object.values(action.errors).join(' ') }}</p>
    <RecordsTable
      :record="record"
      :model="model"
      :fields="registryFields"
      slide-over-edit
      :archive-handler="executeBulkAction"
      :action-processing="action.processing"
      :action-confirmation="{
        delete: { title: 'Arquivar local?', description: 'O local deixa de estar disponível. Se for principal, o cliente fica sem local principal.' },
        restore: { title: 'Restaurar local?', description: 'O local volta a estar disponível para utilização.' },
      }"
      :query="query"
      :actions="actions"
      @execute-action="prepareBulkAction"
      :create-action="false"
      @slideover-on="selectedSite = $event"
    >
      <template #actions="{ data }">
        <Link v-if="!data.deleted" :href="route('warehouses.show', { warehouse: data.id })" class="ds-icon-button" :aria-label="`Abrir dossier de ${data.name || data.customer || 'local'}`" title="Abrir dossier">
          <EyeIcon class="h-4 w-4" />
        </Link>
      </template>
    </RecordsTable>

    <WarehouseComponent v-if="selectedSite" :record="selectedSite" show-customer-selector
      @saved="closeSite" @close="closeSite" />

    <ConfirmDialog v-if="actionId"
      :title="actionId === 'restore' ? 'Restaurar locais seleccionados?' : 'Arquivar locais seleccionados?'"
      :description="actionId === 'restore'
        ? 'Os locais seleccionados voltam a estar disponíveis para utilização.'
        : 'Os locais seleccionados ficam indisponíveis. Se um deles for principal, o cliente fica sem local principal.'"
      :confirm="actionId === 'restore' ? 'Restaurar' : 'Arquivar'"
      :variant="actionId === 'restore' ? 'question' : 'danger'"
      :disabled="action.processing" keep-open-on-confirm
      @canceled="actionId = null; action.clearErrors()" @confirmed="executeBulkAction()">
      <p v-if="action.hasErrors" role="alert" class="ds-field-error">{{ Object.values(action.errors).join(' ') }}</p>
    </ConfirmDialog>
  </div>
</template>
