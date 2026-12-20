<script setup>
import { computed, nextTick, onScopeDispose, ref, watch } from 'vue'
import { router, useForm, useHttp } from '@inertiajs/vue3'
import { trans } from 'laravel-vue-i18n'
import { DialogTitle } from '@headlessui/vue'
import { ChevronDown, Copy, Eye, FileDown, Plus, Trash2, X } from '@lucide/vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import NextStepBar from '@/Components/plano/NextStepBar.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import Combobox from '@/Components/combobox.vue'
import DraftGuard from '@/Components/DraftGuard.vue'
import ConfirmDialog from '@/Components/confirm-dialog.vue'
import DocumentPreview from '@/Components/documents/DocumentPreview.vue'
import Modal from '@/Components/modal.vue'
import { prepareProposalLine, proposalPreview, proposalPayload } from '@/Composables/useCommercialAuthoring'
import { useCustomerSiteOptions } from '@/Composables/useCustomerSiteOptions'
import { loadSelectOptions } from '@/Utils/selectOptions'
import { lineSummary } from '@/Support/proposals.mjs'
import { formatCurrency, formatDate, laboratoryDate } from '@/Utils/presentation.mjs'

const props = defineProps({
  proposal: Object,
  /** An earlier proposal this new one starts from. */
  source: Object,
  selectedTemplateId: Number,
  revision: String,
  proposalDate: { type: String, required: true },
  customers: { type: Array, default: () => [] },
  departments: { type: Array, default: () => [] },
  templates: { type: Array, required: true },
  units: { type: Array, required: true },
  standards: { type: Array, required: true },
})

const text = key => trans(`gestlab.general.labels.vap_proposals.editor.${key}`)
const record = props.proposal
const start = record ?? props.source
const back = record ? route('vap-proposals.show', record.id) : route('vap-proposals.index')
const title = computed(() => record ? `${text('edit')} ${record.proposal_number}` : text('new'))
const fields = computed(() => [
  { key: 'customer_id', label: text('customer'), value: record?.customer?.name, options: props.customers.map(row => ({ value: row.id, label: [row.code, row.name].filter(Boolean).join(' · ') })) },
  { key: 'warehouse_id', label: text('warehouse'), value: record?.warehouse?.address || record?.warehouse?.name },
  { key: 'department_id', label: text('department'), value: record?.department?.name, options: props.departments },
  { key: 'template_id', label: text('template'), value: selectedTemplate.value?.name, options: props.templates },
])
const unitCode = id => props.units.find(row => row.id === id)?.code
const unitOptions = props.units.map(row => ({ value: row.id, label: [row.code, row.description].filter(Boolean).join(' · ') }))
const standardOptions = [{ value: null, label: text('optional') }, ...props.standards.map(row => ({ value: row.id, label: [row.code, row.description].filter(Boolean).join(' · ') }))]
let nextKey = 0
const newLine = row => ({ ...prepareProposalLine(row), key: nextKey++ })
// A customer or department that was archived since has to be chosen again.
const known = (options, row) => Boolean(row) && options.some(({ id }) => id === row.id)
const sourceCustomer = known(props.customers, props.source?.customer) ? props.source.customer : null
const sourceSite = sourceCustomer && props.source.warehouse
const form = useForm({
  customer_id: sourceCustomer && { value: sourceCustomer.id, label: [sourceCustomer.code, sourceCustomer.name].filter(Boolean).join(' · ') },
  warehouse_id: sourceSite ? { value: sourceSite.id, label: sourceSite.address || sourceSite.name } : null,
  department_id: known(props.departments, props.source?.department) ? props.source.department.id : null,
  template_id: record?.template_id ?? props.selectedTemplateId ?? null,
  service_location: start?.service_location ?? '', tolerance_days: start?.tolerance_days ?? 7,
  obs: start?.obs ?? '', withhold_tax: start?.withhold_tax ?? false, use_matrix_price: start?.use_matrix_price ?? true,
  items: start?.items?.length ? start.items.map(newLine) : [newLine()],
  revision: props.revision, revision_reason: '',
})
form.transform(proposalPayload)
const selectedTemplate = computed(() => props.templates.find(row => row.id === form.template_id))
const preview = ref(false)
const confirmation = ref(null)
const errorSummary = ref(null)
const { loadingWarehouses, loadWarehouses } = useCustomerSiteOptions(form, 'customer_id', 'warehouse_id', 'vap-proposals.options.warehouses')
const code = ref(null)
const importer = useHttp({})
const importIssue = ref('')
const busy = computed(() => form.processing || importer.processing)
const summary = computed(() => proposalPreview(form.items))

// --- Lines: one sentence each, opened to edit. A line nobody has described yet opens by itself.
const openLines = ref(new Set(form.items.filter(line => !line.item_description || form.items.length === 1).map(({ key }) => key)))
function toggleLine(key, open = !openLines.value.has(key)) {
  if (open) openLines.value.add(key)
  else openLines.value.delete(key)
}
function openLinesWithProblems(keys) {
  for (const key of keys) {
    const line = form.items[key.match(/^items\.(\d+)\./)?.[1]]
    if (line) toggleLine(line.key, true)
  }
}
// Validity counts from the day the proposal was created, so a late revision has to reach at least today.
const elapsed = record ? Math.max(0, Math.round((new Date(laboratoryDate(new Date())) - new Date(props.proposalDate)) / 864e5)) : 0
const renewing = Boolean(record?.is_expired)
const usualValidities = [7, 15, 30, 60].map(days => ({ days, value: renewing ? elapsed + days : days }))
const expiry = computed(() => {
  const days = Number(form.tolerance_days)
  if (!Number.isInteger(days) || days < 1 || days > 365) return null
  const date = new Date(props.proposalDate)
  date.setUTCDate(date.getUTCDate() + days)
  return formatDate(date)
})
const validation = computed(() => {
  const problems = []
  if (!record) {
    for (const field of fields.value) {
      if (!form[field.key]) problems.push({ ...field, id: field.key })
    }
  }
  if (!form.service_location.trim()) problems.push({ key: 'service_location', id: 'service_location', label: text('site') })
  if (!expiry.value) problems.push({ key: 'tolerance_days', id: 'tolerance_days', label: text('validity') })
  else if (Number(form.tolerance_days) < elapsed) {
    problems.push({ key: 'tolerance_days', id: 'tolerance_days', label: text('validity'), message: `Já teria terminado a ${expiry.value}. Indique pelo menos ${elapsed} dias.` })
  }
  if (record && form.revision_reason.trim().length < 10) {
    problems.push({ key: 'revision_reason', id: 'revision_reason', label: text('revision'), message: text('reason_hint') })
  }
  for (const [index, line] of form.items.entries()) {
    const label = `${text('item')} ${index + 1}`
    if (!line.item_description.trim()) {
      problems.push({ key: `items.${index}.item_description`, id: `description-${line.key}`, label })
    }
    if (!line.unit_id) problems.push({ key: `items.${index}.unit_id`, id: `unit-${line.key}`, label })
    if (!summary.value.rows[index]) {
      const qty = !line.qty || Number(line.qty) < 0.01
      problems.push({ key: `items.${index}.${qty ? 'qty' : 'unit_price'}`, id: `${qty ? 'qty' : 'price'}-${line.key}`, label, message: text('missing_line') })
    }
  }
  if (!problems.length && !summary.value.totals) {
    problems.push({ key: 'items', id: 'proposal-lines', label: text('total'), message: text('excess') })
  }
  return problems
})

const attempted = ref(false)
const errors = computed(() => attempted.value
  ? { ...Object.fromEntries(validation.value.map(({ key, message }) => [key, message ?? text('required')])), ...form.errors }
  : form.errors)

async function goToMissingField() {
  const problem = validation.value[0]
  if (!problem) return
  openLinesWithProblems([problem.key])
  await nextTick()
  const field = document.getElementById(problem.id)
  field?.scrollIntoView({ block: 'center' })
  field?.focus({ preventScroll: true })
}

const amounts = computed(() => [
  ['discount', summary.value.totals?.discount], ['subtotal', summary.value.totals?.subtotal], ['tax', summary.value.totals?.tax],
])

const loadCodes = (query, set) => loadSelectOptions(route('vap-proposals.options.lab-codes'), query, set, row => ({
  ...row, label: `${row.label} · #${row.value}`,
}))
function loadServices(query, set) {
  const source = form.use_matrix_price ? 'vap-proposals.options.matrixes' : 'vap-proposals.options.parameters'
  return loadSelectOptions(route(source), query, set, row => ({
    ...row, label: [row.code, row.label].filter(Boolean).join(' · '),
  }))
}

function chooseService(line, selection) {
  const defaults = prepareProposalLine(selection ?? {})
  Object.assign(line, defaults, { key: line.key, qty: line.qty, obs: line.obs, unit_id: line.unit_id, standard_id: line.standard_id })
}

watch(() => [code.value?.value, form.use_matrix_price], () => {
  importer.cancel()
  importIssue.value = ''
}, { flush: 'sync' })
onScopeDispose(() => importer.cancel())

async function loadCode() {
  if (!code.value || busy.value) return
  importIssue.value = ''
  const selected = code.value.value
  const matrix = form.use_matrix_price
  const rows = await importer.get(route('vap-proposals.options.lab-code-parameters', { code_id: selected, use_matrix_price: Number(matrix) }))
    .catch(error => {
      if (error?.name !== 'AbortError') importIssue.value = trans('gestlab.general.labels.vap_proposals.form.load_parameters_error')
    })
  if (selected !== code.value?.value || matrix !== form.use_matrix_price || !rows) return
  if (!Array.isArray(rows) || !rows.length) {
    importIssue.value = text('no_items')
    return
  }
  const apply = () => {
    form.items = rows.map(newLine)
    form.clearErrors()
    nextTick(() => document.getElementById('proposal-lines')?.focus())
  }
  const blank = prepareProposalLine()
  if (record || form.items.length > 1 || Object.keys(blank).some(key => form.items[0][key] !== blank[key])) {
    confirmation.value = { title: text('replace'), description: text('replace_body'), confirm: text('replace_apply'), apply }
  } else apply()
}

function insertLine(index) {
  const position = index == null ? form.items.length : index + 1
  const line = index == null ? newLine() : { ...form.items[index], key: nextKey++ }
  form.items.splice(position, 0, line)
  toggleLine(line.key, true)
  form.clearErrors()
  nextTick(() => document.getElementById(`service-${line.key}`)?.focus())
}

function removeLine(line) {
  confirmation.value = {
    title: text('remove_title'), description: line.item_description, confirm: text('remove'),
    apply() {
      const index = form.items.indexOf(line)
      form.items.splice(index, 1)
      form.clearErrors()
      nextTick(() => document.getElementById(`line-${form.items[Math.min(index, form.items.length - 1)].key}`)?.focus())
    },
  }
}

function reset() {
  confirmation.value = {
    title: text('reset_title'), description: text('reset_body'), confirm: text('reset'),
    apply() {
      attempted.value = false
      code.value = null
      form.resetAndClearErrors()
      openLines.value = new Set(form.items.filter(line => !line.item_description).map(({ key }) => key))
      document.getElementById('proposal-details')?.focus()
    },
  }
}

function submit() {
  if (busy.value) return
  form.clearErrors()
  attempted.value = validation.value.length > 0
  if (attempted.value) {
    openLinesWithProblems(validation.value.map(({ key }) => key))
    nextTick(goToMissingField)
    return
  }
  const options = {
    preserveScroll: 'errors',
    onError: problems => {
      openLinesWithProblems(Object.keys(problems))
      nextTick(() => errorSummary.value?.focus())
    },
    onNetworkError: () => form.setError('request', text('lost')),
    onHttpException: () => form.setError('request', record
      ? trans('gestlab.general.labels.vap_proposals.form.update_error')
      : trans('gestlab.general.labels.vap_proposals.form.save_error')),
  }
  if (record) form.put(route('vap-proposals.update', record.id), options)
  else form.post(route('vap-proposals.store'), options)
}
</script>

<template>
  <div class="pl-page min-w-0 space-y-6" data-template="form">
    <PageHeader :title="title" :lede="source ? `Cliente e serviços copiados de ${source.proposal_number}. Confirme os preços antes de criar.` : ''" :crumbs="[{ title: text('heading') }, { title: record ? text('edit') : text('new') }]">
      <template #badges>
        <span v-if="record?.status_badge?.text" class="pl-k">{{ record.status_badge.text }}</span>
      </template>
      <template #actions>
        <button type="button" class="ds-button ds-button-secondary" :disabled="busy" @click="router.visit(back)">{{ text('back') }}</button>
      </template>
    </PageHeader>

    <div v-if="form.hasErrors" ref="errorSummary" tabindex="-1" role="alert" class="ds-panel space-y-2 p-4">
      <p v-for="message in new Set(Object.values(errors))" :key="message" class="ds-field-error">{{ message }}</p>
    </div>
    <form id="proposal-editor" novalidate class="grid min-w-0 items-start gap-6 xl:grid-cols-[minmax(0,1fr)_18rem]"
      :aria-busy="busy" @submit.prevent="submit">
      <div class="min-w-0 space-y-6">
        <section class="ds-panel overflow-hidden" aria-labelledby="parties-heading">
          <fieldset id="proposal-details" tabindex="-1" :disabled="busy" class="grid min-w-0 gap-4 p-4 sm:p-5">
            <h2 id="parties-heading" class="text-xl font-semibold">{{ text('parties') }}</h2>
            <dl v-if="record" class="grid min-w-0 gap-4 sm:grid-cols-2">
              <div v-for="field in fields" :key="field.key" class="min-w-0">
                <dt class="ds-field-label">{{ field.label }}</dt>
                <dd class="mt-1 break-words text-sm">{{ field.value || '—' }}</dd>
              </div>
            </dl>
            <div v-else class="grid min-w-0 gap-4 sm:grid-cols-2">
              <div v-for="field in fields" :key="field.key" class="min-w-0">
                <template v-if="field.key === 'customer_id' || field.key === 'warehouse_id'">
                  <Combobox :id="field.key" :key="field.key === 'warehouse_id' ? form.customer_id?.value : field.key"
                    v-model="form[field.key]" :title-label="field.label" :options="field.options"
                    :load-options="field.key === 'warehouse_id' ? loadWarehouses : undefined"
                    :loading="field.key === 'warehouse_id' && loadingWarehouses"
                    :disable-input="busy || (field.key === 'warehouse_id' && !form.customer_id)" :required="true"
                    :aria-describedby="errors[field.key] ? field.key + '-error' : undefined" :has-error="errors[field.key]" />
                  <p v-if="errors[field.key]" :id="field.key + '-error'" class="ds-field-error">{{ errors[field.key] }}</p>
                </template>
                <BaseSelect v-else :id="field.key" v-model="form[field.key]" :label="field.label" required
                  :error="errors[field.key]" :options="field.options.map(row => ({ value: row.id, label: row.name }))" />
              </div>
            </div>
            <div v-if="selectedTemplate" class="flex min-w-0 flex-wrap items-center justify-between gap-3 bg-[var(--ds-panel-subtle)] p-3">
              <span class="min-w-0 break-words text-sm">Modelo preparado por {{ selectedTemplate.user?.name || '—' }}</span>
              <button type="button" class="ds-button ds-button-secondary" @click="preview = true">
                <Eye class="size-4" aria-hidden="true" /> {{ text('preview') }}
              </button>
            </div>
            <div class="grid min-w-0 items-start gap-4 sm:grid-cols-[minmax(0,1fr)_12rem]">
              <BaseInput class="ds-field" id="service_location" v-model="form.service_location" :label="text('site')" maxlength="255"
                required :error="errors.service_location" />
              <div>
                <BaseInput id="tolerance_days" v-model="form.tolerance_days" type="number" min="1" max="365" step="1"
                  :label="text('validity')" :hint="text('valid_from') + ' ' + formatDate(proposalDate)" required :error="errors.tolerance_days" />
                <p v-if="renewing" class="ds-field-hint mt-2">Renovar a contar de hoje</p>
                <div class="mt-2 flex gap-1" role="group" :aria-label="renewing ? 'Renovar a contar de hoje' : 'Validades habituais'">
                  <button v-for="{ days, value } in usualValidities" :key="days" type="button" class="ds-chip" :disabled="value > 365" :aria-pressed="Number(form.tolerance_days) === value"
                    :aria-label="`${days} dias`" @click="form.tolerance_days = value">{{ days }}</button>
                </div>
              </div>
            </div>
            <label class="ds-field-label flex min-h-11 cursor-pointer items-center gap-2">
              <CheckboxInput id="withhold_tax" v-model="form.withhold_tax" class="ds-checkbox min-h-6 min-w-6" /> {{ text('withhold') }}
            </label>
            <details :open="!!start?.obs || !!errors.obs">
              <summary class="cursor-pointer py-2 text-sm font-medium text-[var(--pl-accent-text)]">{{ text('notes') }}</summary>
              <BaseTextarea id="proposal-notes" v-model="form.obs" :aria-label="text('notes')" :placeholder="text('optional')"
                :rows="2" :error="errors.obs" />
            </details>
            <BaseTextarea v-if="record" id="revision_reason" v-model="form.revision_reason" :label="text('revision')"
              :hint="text('reason_hint')" required minlength="10" :rows="2" :error="errors.revision_reason" />
          </fieldset>
        </section>

        <section id="proposal-lines" tabindex="-1" class="ds-panel min-w-0" aria-labelledby="services-heading">
          <fieldset :disabled="busy" class="grid min-w-0 gap-4 p-4 sm:p-5">
            <h2 id="services-heading" class="text-xl font-semibold">{{ text('services') }}</h2>
            <div class="grid min-w-0 items-end gap-3 sm:grid-cols-[minmax(0,2fr)_minmax(0,3fr)_auto]">
              <BaseSelect v-model="form.use_matrix_price" :label="text('pricing')" :error="errors.use_matrix_price">
                <option :value="true">{{ text('matrix') }}</option>
                <option :value="false">{{ text('parameter') }}</option>
              </BaseSelect>
              <Combobox id="proposal-code" v-model="code" :load-options="loadCodes" :title-label="text('code')" :disable-input="busy" />
              <button type="button" class="ds-button ds-button-secondary" :disabled="!code || busy" @click="loadCode">
                <FileDown class="size-4" aria-hidden="true" /> {{ importer.processing ? text('loading') : text('load') }}
              </button>
            </div>
            <p v-if="importIssue" class="ds-field-error" role="alert">{{ importIssue }}</p>
          </fieldset>
          <fieldset v-for="(line, index) in form.items" :key="line.key" :disabled="busy"
            :aria-labelledby="'item-' + line.key" class="grid min-w-0 gap-4 border-t border-[var(--ds-border)] px-4 py-2 sm:px-5">
            <div class="flex items-center gap-2">
              <h3 :id="'item-' + line.key" class="mr-auto min-w-0 flex-1">
                <button :id="`line-${line.key}`" type="button" class="flex min-h-11 w-full flex-wrap items-center gap-x-4 gap-y-1 text-left"
                  :aria-expanded="openLines.has(line.key)" :aria-controls="`line-fields-${line.key}`" @click="toggleLine(line.key)">
                  <ChevronDown class="size-4 shrink-0 transition-transform" :class="{ '-rotate-90': !openLines.has(line.key) }" aria-hidden="true" />
                  <span class="min-w-0 flex-1 break-words font-semibold">{{ line.item_description.trim() || `${text('item')} ${index + 1}` }}</span>
                  <span v-if="!openLines.has(line.key)" class="pl-num text-sm font-normal text-[var(--pl-muted)]">{{ lineSummary(line, unitCode(line.unit_id)) }}</span>
                  <span class="pl-num text-sm font-semibold">{{ formatCurrency(summary.rows[index]?.gross) }}</span>
                </button>
              </h3>
              <button type="button" class="ds-table-action" :title="text('duplicate')" :aria-label="text('duplicate') + ' ' + (index + 1)"
                @click="insertLine(index)"><Copy class="size-4" aria-hidden="true" /></button>
              <button type="button" class="ds-table-action" :title="text('remove')" :aria-label="text('remove') + ' ' + (index + 1)"
                :disabled="form.items.length === 1" @click="removeLine(line)"><Trash2 class="size-4" aria-hidden="true" /></button>
            </div>
            <div v-if="openLines.has(line.key)" :id="`line-fields-${line.key}`" class="grid min-w-0 gap-4">
              <div class="grid min-w-0 gap-4 sm:grid-cols-2">
                <Combobox :id="`service-${line.key}`" :key="String(form.use_matrix_price)" :model-value="line.service"
                  :load-options="loadServices" :disable-input="busy" :title-label="text(form.use_matrix_price ? 'matrix' : 'parameter')"
                  :placeholder="text('search')" :has-error="errors[`items.${index}.itemable_id`]"
                  @update:model-value="chooseService(line, $event)" />
                <BaseInput :id="`description-${line.key}`" v-model="line.item_description" :label="text('description')" maxlength="255"
                  required :error="errors[`items.${index}.item_description`]" />
                <BaseSelect :id="`unit-${line.key}`" v-model="line.unit_id" :label="text('unit')" required
                  :options="unitOptions" :error="errors[`items.${index}.unit_id`]" />
                <BaseSelect v-model="line.standard_id" :label="text('standard')" :options="standardOptions"
                  :error="errors[`items.${index}.standard_id`]" />
              </div>
              <div class="grid min-w-0 grid-cols-2 gap-4 lg:grid-cols-4">
                <BaseInput :id="`qty-${line.key}`" v-model="line.qty" type="number" min="0.01" step="0.01" required
                  :label="text('quantity')" :error="errors[`items.${index}.qty`]" />
                <BaseInput :id="`price-${line.key}`" v-model="line.unit_price" type="number" min="0" step="0.01" required
                  :label="text('price') + ' (AOA)'" :error="errors[`items.${index}.unit_price`]" />
                <BaseSelect v-model="line.discount_mode" :label="text('discount_type')" @change="line.discount_id = null">
                  <option value="percentage">{{ text('rate') }}</option>
                  <option value="fixed">{{ text('fixed') }}</option>
                </BaseSelect>
                <BaseInput :id="`discount-${line.key}`" v-model="line.discount_value" type="number" min="0" step="0.01"
                  :max="line.discount_mode === 'fixed' ? undefined : 100"
                  :label="text('discount') + (line.discount_mode === 'fixed' ? ' (AOA)' : ' (%)')"
                  :error="errors[`items.${index}.discount_${line.discount_mode === 'fixed' ? 'amount' : 'percentage'}`]" />
              </div>
              <div class="grid min-w-0 grid-cols-2 items-end gap-4 sm:grid-cols-[auto_9rem]">
                <label class="ds-field-label flex min-h-10 items-center gap-2">
                  <CheckboxInput v-model="line.charge_tax" class="ds-checkbox" /> {{ text('charge') }}
                </label>
                <BaseInput :id="`tax-${line.key}`" v-model="line.tax_percentage" type="number" min="0" max="100" step="0.01"
                  :disabled="!line.charge_tax || busy" :label="text('tax') + ' (%)'" :error="errors[`items.${index}.tax_percentage`]" />
              </div>
              <BaseInput v-model="line.obs" :label="text('notes')" :placeholder="text('optional')" :error="errors[`items.${index}.obs`]" />
            </div>
          </fieldset>
          <div class="border-t border-[var(--ds-border)] p-4 sm:p-5">
            <button type="button" class="ds-button ds-button-secondary" :disabled="busy" @click="insertLine()">
              <Plus class="size-4" aria-hidden="true" /> {{ text('add') }}
            </button>
          </div>
        </section>
      </div>

      <aside class="ds-panel min-w-0 space-y-4 p-4 sm:p-5 xl:sticky xl:top-20" aria-labelledby="summary-heading">
        <h2 id="summary-heading" class="text-xl font-semibold">{{ text('summary') }}</h2>
        <dl class="space-y-3 text-sm tabular-nums">
          <div class="flex flex-wrap justify-between gap-2">
            <dt>{{ text('complete') }}</dt>
            <dd class="font-medium">{{ summary.complete }} / {{ form.items.length }}</dd>
          </div>
          <div class="flex flex-wrap justify-between gap-2">
            <dt>{{ text('expires') }}</dt>
            <dd class="font-medium">{{ expiry || '—' }}</dd>
          </div>
          <div v-for="[key, amount] in amounts" :key="key" class="flex flex-wrap justify-between gap-2">
            <dt>{{ text(key) }}</dt>
            <dd class="font-medium">{{ formatCurrency(amount) }}</dd>
          </div>
          <div class="space-y-1 border-t border-[var(--ds-border)] pt-4">
            <dt>{{ text('total') }}</dt>
            <dd class="break-words text-xl font-semibold" aria-live="polite">{{ formatCurrency(summary.totals?.total) }}</dd>
          </div>
        </dl>
        <p class="text-sm text-[var(--pl-muted)]">{{ text('notice') }}</p>
      </aside>
    </form>

    <NextStepBar>
      <button v-if="validation.length" type="button" class="min-h-8 text-left font-medium text-[var(--pl-accent-text)] hover:underline"
        @click="goToMissingField">{{ text('pending') }} · {{ validation[0].label }}</button>
      <span v-else>{{ text('ready') }} · {{ formatCurrency(summary.totals.total) }}</span>
      <template #actions>
        <button type="button" class="ds-button ds-button-secondary" :disabled="!form.isDirty || busy" @click="reset">{{ text('reset') }}</button>
        <button type="submit" form="proposal-editor" class="ds-button ds-button-primary" :disabled="busy">
          {{ form.processing ? text('saving') : text(record ? 'submit_edit' : 'submit_new') }}
        </button>
      </template>
    </NextStepBar>
    <DraftGuard :dirty="form.isDirty" :title="text('leave_title')" :description="text('reset_body')" :confirm="text('leave')" :cancel="text('keep')" />
    <ConfirmDialog v-if="confirmation" :title="confirmation.title" :description="confirmation.description"
      :confirm="confirmation.confirm" :cancel="text('keep')" variant="warning"
      @canceled="confirmation = null" @confirmed="confirmation.apply(); confirmation = null" />
    <Modal :show="preview" max-width="4xl" @close="preview = false">
      <div class="p-4">
        <div class="flex items-center justify-between gap-3">
          <DialogTitle class="font-semibold">{{ selectedTemplate?.name }}</DialogTitle>
          <button type="button" class="ds-table-action" :aria-label="text('close')" @click="preview = false">
            <X class="size-4" aria-hidden="true" />
          </button>
        </div>
        <DocumentPreview :content="selectedTemplate?.content" :title="text('preview')" />
      </div>
    </Modal>
  </div>
</template>
