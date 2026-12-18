<script setup>
import { computed, nextTick, onScopeDispose, ref, shallowRef, watch } from 'vue'
import { Head, router, useForm, useHttp } from '@inertiajs/vue3'
import { Plus, Trash2 } from '@lucide/vue'
import BaseInput from '@/Components/base/BaseInput.vue'
import BaseSelect from '@/Components/base/BaseSelect.vue'
import CheckboxInput from '@/Components/base/CheckboxInput.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import Combobox from '@/Components/combobox.vue'
import DraftGuard from '@/Components/DraftGuard.vue'
import ConfirmDialog from '@/Components/confirm-dialog.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import { optionRows } from '@/Composables/useCommercialDocumentOptions'
import { usePermission } from '@/Composables/usePermissions'
import { useCustomerSiteOptions } from '@/Composables/useCustomerSiteOptions'
import { prepareQuoteLine, selectQuoteCatalog, quoteLinePreview, quoteTotals, invoicePayload, quotePayload, saveCommercialForm } from '@/Composables/useCommercialAuthoring'
import { loadSelectOptions, optionMappers } from '@/Utils/selectOptions'
import '@/Pages/CommercialDocumentSurface.css'

const props = defineProps({
  invoice: Boolean,
  categories: { type: Array, default: () => [] },
  copy: Object,
  record: Object,
})

const { hasPermission } = usePermission()
const saved = shallowRef(props.record)
const original = props.record || props.copy
const section = props.invoice ? 'invoices' : 'quotes'
const title = saved.value ? 'Editar proforma' : props.invoice ? 'Nova factura' : 'Nova proforma'
const action = saved.value ? 'Guardar alterações' : props.invoice ? 'Emitir factura' : 'Guardar proforma'
const currency = new Intl.NumberFormat('pt-AO', { style: 'currency', currency: 'AOA' })
const catalogues = {
  product: { title: 'Produto', route: 'products.getProduct', price: 'matrix_parameters_price' },
  parameter: { title: 'Parâmetro', route: 'parameters.getParameter', price: 'price' },
  matrix: { title: 'Matriz', route: 'matrixes.getMatrix', price: 'fixed_price' },
  paid_service: { title: 'Serviço', route: 'paidservices.getPaidService', price: 'fixed_price' },
}
const loadCustomers = (query, set) => loadSelectOptions(route('customers.getCustomer'), query, set, optionMappers.name)
const loadUnits = (query, set) => loadSelectOptions(route('units.getUnit'), query, set, optionMappers.code)
const loadCodes = (query, set) => loadSelectOptions(route('labcodes.getCode'), query, set, optionMappers.code, { warehouse_id: form.warehouse_id?.value })
const loadLineCodes = (query, set) => loadSelectOptions(route('labcodes.getCode'), query, set, code => ({
  value: code.collection_id, label: code.code, lab_code_id: code.id,
}), { warehouse_id: form.warehouse_id?.value })

function loadCatalogue(kind, query, set) {
  const config = catalogues[kind]
  return loadSelectOptions(route(config.route), query, set, row => ({
    value: row.id, label: row.name || row.description, catalog_type: kind, price: row[config.price],
    charge_tax: row.charge_tax, tax_percentage: row.tax_percentage,
  }))
}

let nextKey = 0
function newLine(item = {}) {
  const line = prepareQuoteLine({ item_id: null, unit_id: null, obs: '', ...item })
  if (!line.unit_id?.value) line.unit_id = null
  return { ...line, key: line.id ? 'saved-' + line.id : 'new-' + ++nextKey, kind: line.catalog_type || 'product' }
}

const form = useForm({
  use_matrix_price: original?.use_matrix_price ?? true,
  is_service: original?.is_service ?? false,
  type_id: null, due_date: saved.value?.due_date ?? null, labcode_id: null, assign_lab_code: false,
  customer_id: original?.customer_id ?? null,
  warehouse_id: original?.warehouse_id ?? null,
  internal_ref: saved.value?.internal_ref ?? '', obs: saved.value?.obs ?? '',
  items: original?.items?.length ? original.items.map(newLine) : [newLine()],
})

const { loadWarehouses, loadingWarehouses } = useCustomerSiteOptions(form)
const correction = useForm({})
const correctedLine = ref(null)
const importer = useHttp({})
const stale = computed(() => saved.value?.revision !== props.record?.revision)
const busy = computed(() => form.processing || importer.processing || correction.processing)
const sameSite = computed(() => saved.value?.warehouse_id?.value === form.warehouse_id?.value && saved.value?.customer_id?.value === form.customer_id?.value)
const canConvert = computed(() => saved.value && hasPermission('view_quotes') && hasPermission('add_invoices'))
const importedSite = ref(null)
const importMessage = ref('')
const confirm = ref(false)
const pendingRemoval = ref(null)
const lines = ref(null)
const errors = ref(null)
const previews = computed(() => form.items.map(quoteLinePreview))
const totals = computed(() => quoteTotals(previews.value))
const canImport = computed(() => !busy.value && !stale.value && !form.items.some(item => item.item_id || item.obs))
const missing = computed(() => {
  if (stale.value) return 'A proforma mudou desde que abriu o editor.'
  if (form.items.some(line => line.itemable_id && (line.id ? !sameSite.value : importedSite.value !== form.warehouse_id?.value))) {
    return 'Há artigos associados ao local anterior. Reveja os códigos ou volte a seleccionar esse local.'
  }
  if (!form.customer_id?.value || !form.warehouse_id?.value) return 'Escolha o cliente e o local.'
  if (props.invoice && !form.type_id) return 'Seleccione o tipo de factura.'
  if (props.invoice && form.assign_lab_code && !form.labcode_id) return 'Indique o código laboratorial.'
  if (!form.items.length || form.items.some(line => !line.catalog_type || !line.item_id?.value)) return 'Seleccione um artigo em cada linha.'
  if (!totals.value) return 'Verifique os preços, quantidades e descontos.'
  return ''
})

watch(() => form.warehouse_id?.value, () => {
  form.labcode_id = null
  form.assign_lab_code = false
})
watch(() => form.labcode_id, code => { if (!code) form.assign_lab_code = false })
watch(() => [form.warehouse_id?.value, form.labcode_id?.value, form.use_matrix_price], () => {
  importer.cancel()
  importMessage.value = ''
})
onScopeDispose(() => importer.cancel())

async function importLines(kind) {
  if (!canImport.value) return
  const mode = kind === 'warehouse' ? 'getWarehouseUninvoicedProducts' : kind === 'parameters' ? 'getCodeParameters' : 'getCodeProducts'
  const params = kind === 'warehouse' ? { warehouse_id: form.warehouse_id.value } : { code_id: form.labcode_id.value }
  importMessage.value = ''
  const response = await importer.get(route('labcodes.' + mode, { ...params, use_matrix_price: Number(form.use_matrix_price) }))
    .catch(error => {
      if (error?.name !== 'AbortError') importMessage.value = 'Não foi possível obter os artigos. Verifique o código e o local.'
    })
  if (!response || !canImport.value) return
  const rows = optionRows(response)
  if (!rows.length) importMessage.value = 'Sem artigos disponíveis para os dados seleccionados.'
  else if (rows.length > 100) importMessage.value = 'São permitidos até 100 artigos. Seleccione um código mais específico.'
  else {
    importedSite.value = form.warehouse_id?.value
    form.items = rows.map(newLine)
  }
}

async function addLine() {
  form.items.push(newLine({ catalog_type: form.items.at(-1)?.kind ?? 'product' }))
  await nextTick()
  lines.value?.lastElementChild?.querySelector('input')?.focus()
}

function selectItem(line, option) {
  line.item_id = option
  line.itemable_id = null
  line.itemable_type = null
  selectQuoteCatalog(line)
}

function removeLine() {
  form.items = form.items.filter(line => line.key !== pendingRemoval.value)
  if (!form.items.length) form.items.push(newLine())
  pendingRemoval.value = null
  form.clearErrors()
}

function correctLine(line) {
  if (!line.id || busy.value || stale.value || !sameSite.value) return
  correctedLine.value = line.id
  correction.clearErrors()
  const code = line.itemable_id
  const data = {
    revision: saved.value.revision,
    obs: line.obs,
    unit_id: line.unit_id?.value ?? null,
    ...(code?.lab_code_id ? { lab_code_id: code.lab_code_id } : code === null ? { lab_code_id: null } : {}),
  }
  saveCommercialForm(correction, route('quoteitems.update', { item: line.id }), 'put', page => {
    const record = page.props.record
    const current = record?.items?.find(item => item.id === line.id)
    if (!current) return
    saved.value = record
    const { obs, unit_id, itemable_id, itemable_type } = newLine(current)
    Object.assign(line, { obs, unit_id, itemable_id, itemable_type })
    form.defaults('items', record.items.map(newLine))
  }, () => data)
}

function submit() {
  confirm.value = false
  if (missing.value || busy.value) return
  form.is_service = form.items.every(line => line.catalog_type === 'paid_service')
  if (saved.value) {
    saveCommercialForm(form, route('quotes.update', { quote: saved.value.id }), 'put', page => {
      if (!page.props.record?.items) return
      saved.value = page.props.record
      form.items = saved.value.items.map(newLine)
      correction.clearErrors()
      form.defaults()
    }, data => ({ ...quotePayload(data), revision: saved.value.revision }))
    return
  }
  saveCommercialForm(form, route(section + '.store'), 'post', () => form.reset(), props.invoice ? invoicePayload : quotePayload)
}

watch(() => form.hasErrors, async invalid => {
  if (!invalid) return
  await nextTick()
  errors.value?.focus()
})
</script>

<template>
  <form class="pl-page commercial-document-page commercial-document-create space-y-5" @submit.prevent="!missing && !busy && (confirm = true)">
    <Head :title="title" />
    <PageHeader :trail="[{ title: invoice ? 'Facturas' : 'Proformas', url: route(section + '.index') }, { title }]" :title="title" />
    <div v-if="saved" class="flex flex-wrap items-center justify-between gap-3 text-sm">
      <strong class="min-w-0 font-semibold [overflow-wrap:anywhere]">{{ saved.quote_no }}</strong>
      <button v-if="canConvert" type="button" class="ds-button ds-button-secondary" :disabled="busy || form.isDirty || stale"
        @click="router.get(route('quotes.getConvertToInvoiceModal', { id: saved.id }))">Converter em factura</button>
    </div>
    <div v-if="stale" role="alert" class="space-y-2 border-l-4 border-[var(--pl-bad)] pl-3 text-sm">
      <p>Outra alteração foi guardada. Consulte a versão actual noutra janela antes de continuar.</p>
      <a :href="route('quotes.edit', { quote: saved.id })" target="_blank" rel="noopener" class="font-semibold underline">Abrir a versão actual</a>
    </div>
    <p v-if="copy" role="status" class="break-words text-sm text-[var(--pl-muted)]">
      Cópia de {{ copy.number }}. Confirme os preços e a validade. As ligações a amostras ficaram no documento de origem.
    </p>
    <div v-if="form.hasErrors" ref="errors" role="alert" tabindex="-1" class="border-l-4 border-[var(--pl-bad)] pl-3 text-sm text-[var(--pl-bad)]">
      <p v-for="(message, field) in form.errors" :key="field">{{ message }}</p>
    </div>

    <div class="grid items-start gap-5 xl:grid-cols-[minmax(0,1fr)_18rem]">
      <div class="grid min-w-0 gap-5" :inert="form.processing || correction.processing">
        <section aria-labelledby="customer-heading" class="ds-panel commercial-document-section grid gap-4 p-4 sm:p-5">
          <h2 id="customer-heading" class="text-base font-semibold">Dados de facturação</h2>
          <div class="grid min-w-0 gap-4 sm:grid-cols-2">
            <Combobox v-model="form.customer_id" title-label="Cliente" placeholder="Pesquisar cliente" :load-options="loadCustomers" :has-error="!!form.errors.customer_id" />
            <Combobox :key="form.customer_id?.value" v-model="form.warehouse_id" title-label="Local" :load-options="loadWarehouses"
              :disable-input="!form.customer_id" :loading="loadingWarehouses" :has-error="!!form.errors.warehouse_id"
              :placeholder="form.customer_id ? 'Pesquisar local' : 'Escolha primeiro o cliente'" />
            <BaseSelect v-if="invoice" v-model="form.type_id" label="Tipo de factura" required :error="form.errors.type_id">
              <option v-for="category in categories" :key="category.id" :value="category.id">{{ [category.code, category.description].filter(Boolean).join(' · ') }}</option>
            </BaseSelect>
            <BaseInput v-else v-model="form.due_date" type="date" label="Validade" :error="form.errors.due_date" />
            <BaseInput v-model="form.internal_ref" label="Referência interna" placeholder="Opcional" maxlength="255" />
          </div>
          <details class="min-w-0 border-t border-[var(--ds-border)]">
            <summary class="cursor-pointer pt-4 text-sm font-medium text-[var(--pl-accent)]">Importar artigos por código ou local</summary>
            <div class="mt-4 grid items-end gap-4 sm:grid-cols-2">
              <Combobox :key="form.warehouse_id?.value" v-model="form.labcode_id" title-label="Código laboratorial" placeholder="Pesquisar código" :load-options="loadCodes" />
              <BaseSelect v-model="form.use_matrix_price" label="Preço de referência">
                <option :value="true">Preço da matriz</option>
                <option :value="false">Preço fixo</option>
              </BaseSelect>
              <label v-if="invoice && form.labcode_id" class="ds-field-label flex items-center gap-2 sm:col-span-2">
                <CheckboxInput v-model="form.assign_lab_code" /> Associar a factura a este código
              </label>
            </div>
            <div class="mt-4 flex flex-wrap gap-2">
              <button type="button" class="ds-button ds-button-secondary" :disabled="!canImport || !form.labcode_id" @click="importLines('product')">Produto</button>
              <button type="button" class="ds-button ds-button-secondary" :disabled="!canImport || !form.labcode_id" @click="importLines('parameters')">Parâmetros</button>
              <button type="button" class="ds-button ds-button-secondary" :disabled="!canImport || !form.warehouse_id" @click="importLines('warehouse')">Por facturar neste local</button>
            </div>
            <p role="status" class="mt-2 text-sm text-[var(--pl-muted)]">{{ importer.processing ? 'A obter artigos…' : importMessage || (!canImport ? 'Remova os artigos existentes antes de importar.' : '') }}</p>
          </details>
        </section>

        <section aria-labelledby="lines-heading" class="ds-panel commercial-document-section min-w-0 p-4 sm:p-5">
          <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 id="lines-heading" class="text-base font-semibold">Artigos</h2>
            <button type="button" class="ds-button ds-button-secondary" :disabled="form.items.length >= 100 || form.processing" @click="addLine">
              <Plus class="size-4" aria-hidden="true" /> Adicionar artigo
            </button>
          </div>
          <p v-if="form.items.some(line => line.id && !line.catalog_type)" role="status" class="mt-3 text-sm text-[var(--pl-muted)]">
            Seleccione novamente os artigos sem catálogo para recalcular a proforma. Pode corrigir apenas a nota, a unidade e o código de cada linha.
          </p>
          <div ref="lines">
            <fieldset v-for="(line, index) in form.items" :key="line.key" class="mt-4 grid min-w-0 gap-3 border-t border-[var(--ds-border)] pt-4">
              <legend class="sr-only">Artigo {{ index + 1 }}</legend>
              <div class="grid min-w-0 items-end gap-3 md:grid-cols-[10rem_minmax(0,1fr)_auto]">
                <BaseSelect v-model="line.kind" label="Catálogo" @change="selectItem(line, null)">
                  <option v-for="(catalogue, kind) in catalogues" :key="kind" :value="kind">{{ catalogue.title }}</option>
                </BaseSelect>
                <Combobox :key="line.kind" :model-value="line.item_id" :title-label="'Artigo ' + (index + 1)" placeholder="Pesquisar artigo"
                  :load-options="(query, set) => loadCatalogue(line.kind, query, set)" :has-error="!!form.errors['items.' + index + '.item_id']" @update:model-value="selectItem(line, $event)" />
                <button type="button" class="ds-button ds-button-quiet" :aria-label="'Remover artigo ' + (index + 1)"
                  :disabled="form.items.length === 1 && !line.item_id && !line.obs" @click="pendingRemoval = line.key">
                  <Trash2 class="size-4" aria-hidden="true" /><span class="md:sr-only">Remover</span>
                </button>
              </div>
              <div class="grid min-w-0 grid-cols-2 gap-3 md:grid-cols-3">
                <BaseInput v-model="line.agreed_unit_price" label="Preço unitário (Kz)" type="number" min="0" step="0.01" max="99999999.99" required />
                <BaseInput v-model="line.qty" label="Quantidade" type="number" min="0.01" step="0.01" max="99999999.99" required />
                <Combobox v-model="line.unit_id" title-label="Unidade" placeholder="Opcional" :load-options="loadUnits" />
                <BaseInput v-model="line.discount_value" label="Desconto" type="number" min="0" :max="line.discount_mode === 'percentage' ? 100 : line.agreed_unit_price" step="0.01" required />
                <BaseSelect v-model="line.discount_mode" label="Tipo de desconto">
                  <option value="percentage">Percentagem</option>
                  <option value="fixed">Kz por unidade</option>
                </BaseSelect>
                <BaseInput v-model="line.obs" label="Nota" maxlength="5000" placeholder="Opcional" />
              </div>
              <div v-if="line.id" class="grid gap-3 sm:grid-cols-[minmax(0,1fr)_auto] sm:items-end">
                <Combobox v-if="line.catalog_type !== 'paid_service'" :key="form.warehouse_id?.value" v-model="line.itemable_id"
                  :title-label="'Código laboratorial · artigo ' + (index + 1)" :load-options="loadLineCodes" placeholder="Opcional"
                  @update:model-value="line.itemable_type = $event ? 'collectionproduct' : null" />
                <button type="button" class="ds-button ds-button-secondary sm:col-start-2"
                  :disabled="busy || stale || !sameSite" :aria-label="'Corrigir metadados do artigo ' + (index + 1)" @click="correctLine(line)">
                  {{ correction.processing && correctedLine === line.id ? 'A guardar…' : 'Corrigir metadados' }}
                </button>
                <p class="text-xs text-[var(--pl-muted)] sm:col-span-2">
                  {{ sameSite ? 'Esta correcção guarda apenas a nota, a unidade e o código da linha.' : 'Guarde a mudança de cliente ou local antes de corrigir a linha.' }}
                </p>
                <p v-if="correctedLine === line.id && correction.hasErrors" role="alert" class="text-sm text-[var(--pl-bad)] sm:col-span-2">
                  {{ Object.values(correction.errors).join(' ') }}
                </p>
              </div>
              <p v-if="line.item_id && !previews[index].valid" role="alert" class="text-sm text-[var(--pl-bad)]">Verifique o preço, a quantidade e o desconto deste artigo.</p>
              <p v-else-if="line.item_id" class="flex flex-wrap justify-between gap-2 text-sm tabular-nums">
                <span class="text-[var(--pl-muted)]">Imposto {{ currency.format(previews[index].tax_amount) }}</span>
                <strong>{{ currency.format(previews[index].total + previews[index].tax_amount) }}</strong>
              </p>
            </fieldset>
          </div>
        </section>
        <BaseTextarea v-model="form.obs" label="Observações" :rows="3" maxlength="5000" />
      </div>

      <aside class="ds-panel commercial-document-section grid min-w-0 gap-4 p-4 sm:p-5 xl:sticky xl:top-20" aria-labelledby="amount-heading">
        <h2 id="amount-heading" class="text-base font-semibold">Resumo</h2>
        <dl class="grid gap-3 text-sm tabular-nums">
          <div class="flex flex-wrap justify-between gap-2"><dt>Artigos</dt><dd>{{ form.items.filter(row => row.item_id).length }}</dd></div>
          <div v-if="totals?.discount" class="flex flex-wrap justify-between gap-2"><dt>Desconto aplicado</dt><dd>{{ currency.format(totals.discount) }}</dd></div>
          <div class="flex flex-wrap justify-between gap-2"><dt>Após descontos</dt><dd>{{ totals ? currency.format(totals.subtotal) : '—' }}</dd></div>
          <div class="flex flex-wrap justify-between gap-2"><dt>Impostos</dt><dd>{{ totals ? currency.format(totals.tax) : '—' }}</dd></div>
          <div class="grid gap-1 border-t border-[var(--ds-border)] pt-4"><dt>Total</dt><dd aria-live="polite" class="break-words text-xl font-semibold">{{ totals ? currency.format(totals.total) : '—' }}</dd></div>
        </dl>
        <div class="grid gap-3">
          <p v-if="missing" class="text-sm text-[var(--pl-muted)]">{{ missing }}</p>
          <p v-else-if="canConvert && form.isDirty" class="text-sm text-[var(--pl-muted)]">Guarde as alterações antes de converter em factura.</p>
          <button type="submit" class="ds-button ds-button-primary w-full" :disabled="!!missing || busy || (saved && !form.isDirty)">
            {{ form.processing ? 'A guardar…' : action }}
          </button>
        </div>
      </aside>
    </div>
    <DraftGuard :dirty="form.isDirty" />
    <ConfirmDialog v-if="confirm" :title="action" :variant="invoice ? 'warning' : 'question'" :confirm="action" :disabled="form.processing" @confirmed="submit" @canceled="confirm = false">
      <p class="text-sm">{{ form.customer_id?.label }} · {{ form.warehouse_id?.label }}</p>
      <p class="text-xl font-semibold tabular-nums">{{ currency.format(totals?.total) }}</p>
      <p v-if="invoice" class="text-sm">Depois da emissão, apenas as observações poderão ser corrigidas.</p>
    </ConfirmDialog>
    <ConfirmDialog v-if="pendingRemoval" title="Remover o artigo?" confirm="Remover" @confirmed="removeLine" @canceled="pendingRemoval = null" />
  </form>
</template>
