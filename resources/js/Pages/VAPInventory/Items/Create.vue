<template>
  <InventoryItemFormSurface
    mode="create"
    :crumbs="[{ title: 'Inventário' }, { title: isEquipment ? 'Equipamentos' : 'Itens', url: catalogue }, { title: isEquipment ? 'Registar equipamento' : 'Novo item' }]"
    :title="equipmentRegistration ? 'Registar equipamento' : referenceRegistration ? 'Novo material de referência' : 'Novo item de inventário'"
    :description="referenceRegistration ? 'Escolha a categoria e a unidade do material. Se já existe saldo, poderá identificar cada lote e verificar o documento do produtor na ficha do item.' : equipmentRegistration ? 'Identifique o instrumento e registe os dados técnicos disponíveis. Defina o plano e verifique a aptidão na ficha do equipamento.' : 'Registe o reagente, equipamento ou consumível com o saldo inicial por armazém, a rastreabilidade e os documentos técnicos.'"
    :back-href="referenceRegistration ? route('vap-inventory.reference-materials.index') : catalogue"
    back-label="Cancelar"
    :submit-label="isEquipment ? 'Registar equipamento' : 'Criar item'"
    :form="form"
    :errors="errors"
    :categories="categories"
    :types="types"
    :status-options="statusOptions"
    :suppliers="suppliers"
    :units="units"
    :departments="departments"
    :equipment-categories="equipmentCategories"
    :packaging-categories="packagingCategories"
    :warehouses="warehouses"
    :warehouse-info="warehouseInfo"
    :warehouse-errors="warehouseErrors"
    :is-reagent="isReagent"
    :is-equipment="isEquipment"
    :total-stock="totalInitialStock"
    v-model:selected-category="selectedCategory"
    v-model:selected-type="selectedType"
    v-model:selected-status="selectedStatus"
    v-model:selected-supplier="selectedSupplier"
    v-model:selected-unit="selectedUnit"
    v-model:selected-department="selectedDepartment"
    v-model:selected-equipment-category="selectedEquipmentCategory"
    v-model:selected-packaging-category="selectedPackagingCategory"
    @submit="submit"
    @add-warehouse="addWarehouse"
    @remove-warehouse="removeWarehouse"
    @update-warehouse-info="updateWarehouseInfo"
  />
</template>
<script setup>
import { ref, computed, watch, onMounted } from 'vue'
import { useForm } from '@inertiajs/vue3'
import { openingStock, warehouseFieldErrors } from '@/Support/inventory.mjs'
import { suggestedMaterialUse } from '@/Support/inventoryLots.mjs'
import InventoryItemFormSurface from '@/Components/vap-inventory/InventoryItemFormSurface.vue'

const props = defineProps({
  categories: Array,
  referenceRegistration: Boolean,
  equipmentRegistration: Boolean,
  types: Array,
//   statuses: Array,
  allStatuses: Array,
  suppliers: Array,
  units: Array,
  departments: Array,
  equipmentCategories: Array,
  packagingCategories: Array,
  warehouses: Array,
  errors: Object,
})

let nextWarehouseKey = 0
const filteredStatuses = ref([])

const form = useForm({
  name: '',
  location: '',
  department_id: null,
  eq_cat_id: null,
  packaging_type_id: null,
  code: '',
  category_id: '',
  type_id: '',
  consumption_mode: null,
  unit_id: '',
  status_id: '',
  supplier_id: '',
  barcode: '',
  serial_number: '',
  internal_code: '',
  model: '',
  brand: '',
  lot: '',
  resolution: '',
  precision: '',
  range: '',
  metrological_uncertainty_value: '',
  metrological_uncertainty_unit: '',
  metrological_traceability_reference: '',
  firmware: '',
  software: '',
  description: '',
  acceptance_criteria: '',
  obs: '',
  reorder_qty: 0,
  packed_depth: 0,
  packed_width: 0,
  packed_height: 0,
  packed_weight: 0,
  standard_cost: 0,
  last_purchase_price: 0,
  packed_depth_unit: 'cm',
  packed_width_unit: 'cm',
  packed_height_unit: 'cm',
  packed_weight_unit: 'kg',
  has_safety_documentation: false,
  refrigerated: false,
  reagent_expiry_date: '',
  reagent_open_date: '',
  next_calibration_date: '',
  last_calibration_date: '',
  metrology_review_due_at: '',
  metrology_notes: '',
  warehouses: [],
  documents: [],
})

const warehouseErrors = ref({})
const warehouseInfo = computed(() => form.warehouses.map(row => props.warehouses.find(option => option.id === row.id)))
const selectedCategory = ref((props.equipmentRegistration || props.referenceRegistration) && props.categories.length === 1
  ? { value: props.categories[0].id, label: props.categories[0].name } : null)
const selectedType = ref(null)
const selectedStatus = ref(null)
const selectedSupplier = ref(null)
const selectedUnit = ref((props.equipmentRegistration || props.referenceRegistration) && props.units.length === 1
  ? { value: props.units[0].id, label: [props.units[0].code, props.units[0].description || props.units[0].name].filter(Boolean).join(' - ') } : null)
const selectedDepartment = ref(null)
const selectedEquipmentCategory = ref(null)
const selectedPackagingCategory = ref(null)

// Function to update filtered statuses
const updateFilteredStatuses = (categoryId = null) => {
  
  if (!props.allStatuses || props.allStatuses.length === 0) {
    filteredStatuses.value = []
    return
  }
  
  // Make sure we're working with a clean array
  const allStatuses = [...props.allStatuses]
  
  if (categoryId) {
    const catId = Number(categoryId)
    
    // Show global statuses (null) AND statuses for the selected category
    const result = allStatuses.filter(status => {
      const statusCatId = status.category_id !== null && status.category_id !== undefined 
        ? Number(status.category_id) 
        : null
      
      const matches = statusCatId === null || statusCatId === catId
      return matches
    })
    
    filteredStatuses.value = result
  } else {
    
    // Only show statuses where category_id is null
    const result = allStatuses.filter(status => {
      const isGlobal = status.category_id === null
      return isGlobal
    })
    
    filteredStatuses.value = result
  }
}

// watch(selectedCategory, (newVal) => form.category_id = newVal?.value || '')
// Watch for category changes
watch(selectedCategory, (newVal) => {
  const categoryId = newVal?.value || null
  form.category_id = categoryId
  form.consumption_mode = props.referenceRegistration && categoryId ? 'reference' : suggestedMaterialUse(props.categories.find(row => row.id === categoryId))
  
  // Update filtered statuses
  updateFilteredStatuses(categoryId)
}, { immediate: true }) // Add immediate: true to run on initial setup

const statusOptions = computed(() => {
  
  if (!filteredStatuses.value || filteredStatuses.value.length === 0) {
    return []
  }
  
  const options = filteredStatuses.value.map(status => ({
    value: status.id,
    label: status.name,
    category_id: status.category_id
  }))
  
  return options
})

watch(selectedType, (newVal) => form.type_id = newVal?.value || '')
watch(selectedStatus, (newVal) => form.status_id = newVal?.value || '')
watch(selectedSupplier, (newVal) => form.supplier_id = newVal?.value || '')
watch(selectedUnit, (newVal) => form.unit_id = newVal?.value || '', { immediate: true })
watch(selectedDepartment, (selection) => form.department_id = selection?.value ?? null)
watch(selectedEquipmentCategory, (selection) => form.eq_cat_id = selection?.value ?? null)
watch(selectedPackagingCategory, (selection) => form.packaging_type_id = selection?.value ?? null)

const isReagent = computed(() => form.consumption_mode === 'reagent')

const isEquipment = computed(() => {
  if (props.equipmentRegistration) return true
  if (!selectedCategory.value) return false
  const category = props.categories.find(c => c.id === selectedCategory.value.value)
  return category?.inventory_type === 'equipment'
})

const totalInitialStock = computed(() => {
  return form.warehouses.reduce((sum, wh) => sum + (Number(wh.qty_available) || 0), 0)
})

const addWarehouse = () => {
  form.warehouses.push({
    row_key: ++nextWarehouseKey,
    id_obj: null,
    id: '',
    qty_available: 0,
    min_stock_level: 0,
    reorder_point: 0,
  })
}

const removeWarehouse = (index) => {
  form.warehouses.splice(index, 1)
  warehouseErrors.value = {}
}

const updateWarehouseInfo = (index) => {
  const row = form.warehouses[index]
  row.id = row.id_obj?.value ?? ''
  if (warehouseErrors.value[index]) delete warehouseErrors.value[index].id
}

const submit = () => {
  if (form.processing) return
  const initial = openingStock(form.warehouses)
  warehouseErrors.value = initial.errors
  if (Object.keys(initial.errors).length) return

  form.transform(({ consumption_mode, ...data }) => ({
    ...data, warehouses: initial.warehouses, open_equipment: isEquipment.value,
    ...(!isEquipment.value && consumption_mode ? { consumption_mode } : {}),
  }))
  form.post(route('vap-inventory.items.store'), {
    preserveScroll: form.consumption_mode === 'reference' ? 'errors' : true,
    onError: (errors) => { warehouseErrors.value = warehouseFieldErrors(errors) },
  })
}

const catalogue = computed(() => route('vap-inventory.items.index', isEquipment.value ? { inventory_type: 'equipment' } : {}))

if (!props.equipmentRegistration) addWarehouse()
watch(isEquipment, equipment => {
  const [row] = form.warehouses
  if (equipment && form.warehouses.length === 1 && !row.id && !row.id_obj
    && !Number(row.qty_available) && !Number(row.min_stock_level) && !Number(row.reorder_point)) {
    removeWarehouse(0)
  } else if (!equipment && !form.warehouses.length) {
    addWarehouse()
  }
})

onMounted(() => {
  // Initial filter for global statuses
  updateFilteredStatuses(form.category_id)
})
</script>
