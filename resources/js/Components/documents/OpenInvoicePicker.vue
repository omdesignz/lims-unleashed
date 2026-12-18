<script setup>
import { computed } from 'vue'
import Combobox from '@/Components/combobox.vue'
import ConfirmDialog from '@/Components/confirm-dialog.vue'
import { useConfirmation } from '@/Composables/useConfirmation'
import { useCustomerSiteOptions } from '@/Composables/useCustomerSiteOptions'
import { formatCurrency, formatDate } from '@/Utils/presentation.mjs'
import { loadSelectOptions, optionMappers } from '@/Utils/selectOptions'

const props = defineProps({ form: { type: Object, required: true }, multiple: Boolean, invoice: Object })
const emit = defineEmits(['select'])
const form = props.form
const { loadWarehouses, loadingWarehouses } = useCustomerSiteOptions(form)
const { decision, confirm } = useConfirmation()
const limit = computed(() => props.multiple && form.items.length >= 100)
const loadCustomers = (query, set) => loadSelectOptions(route('customers.getCustomer'), query, set, optionMappers.name)

function loadInvoices(query, set) {
  return loadSelectOptions(route(props.multiple ? 'receipts.create' : 'creditnotes.create'), query, set, invoice => ({
    ...invoice, value: invoice.id,
    label: `${invoice.inv_no} · ${formatCurrency(invoice.amount_due)} · ${formatDate(invoice.date)}`,
    disabled: props.multiple && form.items.some(item => item.invoice.id === invoice.id),
  }), { customer_id: form.customer_id.value, warehouse_id: form.warehouse_id.value })
}

async function change(field, option) {
  const pick = field === 'invoice'
  if (pick && props.multiple) {
    if (option && !option.disabled && !limit.value) emit('select', option)
    return
  }
  if (option?.value === (pick ? props.invoice : form[field])?.value) return
  const dirty = props.multiple ? form.items.length > 0 : props.invoice && (form.reason === 'A' || form.items.some(item => item.selected))
  if (dirty && !await confirm({
    title: pick ? 'Alterar a factura?' : 'Alterar os dados de facturação?',
    description: props.multiple
      ? 'As facturas seleccionadas e os respectivos pagamentos serão retirados deste rascunho.'
      : 'As correcções seleccionadas serão retiradas deste rascunho.',
    confirm: 'Alterar', cancel: 'Manter selecção',
  })) return
  form.items = []
  form.clearErrors()
  if (!pick) form[field] = option
  if (!props.multiple) emit('select', pick ? option : null)
}
</script>

<template>
  <section class="ds-panel commercial-document-section grid min-w-0 gap-4 p-4 sm:p-5" aria-labelledby="billing-party">
    <h2 id="billing-party" class="font-semibold">Dados de facturação</h2>
    <div class="grid min-w-0 gap-4 sm:grid-cols-2">
      <Combobox :model-value="form.customer_id" title-label="Cliente" :load-options="loadCustomers" :has-error="form.errors.customer_id"
        placeholder="Pesquisar cliente" @update:model-value="change('customer_id', $event)" />
      <Combobox :key="form.customer_id?.value" :model-value="form.warehouse_id" :load-options="loadWarehouses" title-label="Local"
        placeholder="Pesquisar local" :disable-input="!form.customer_id" :loading="loadingWarehouses" :has-error="form.errors.warehouse_id"
        @update:model-value="change('warehouse_id', $event)" />
    </div>
    <Combobox :key="`${form.warehouse_id?.value}/${multiple ? form.items.length : 'one'}`" :model-value="invoice || null"
      :title-label="multiple ? 'Adicionar factura' : 'Factura de origem'" :has-error="form.errors.invoice_id"
      :disable-input="!form.warehouse_id || limit" :load-options="loadInvoices" no-results-label="Sem facturas em dívida"
      :placeholder="form.warehouse_id ? 'Pesquisar por número de factura' : 'Seleccione o cliente e o local'"
      @update:model-value="change('invoice', $event)" />
    <p v-if="limit" role="status" class="text-sm">Atingiu o limite de 100 facturas por recibo.</p>
    <ConfirmDialog v-if="decision" v-bind="decision" />
  </section>
</template>
