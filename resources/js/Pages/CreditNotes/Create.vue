<script setup>
import { computed, nextTick, onScopeDispose, ref, watch } from 'vue'
import { Head, useForm, useHttp } from '@inertiajs/vue3'
import DraftGuard from '@/Components/DraftGuard.vue'
import ConfirmDialog from '@/Components/confirm-dialog.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import OpenInvoicePicker from '@/Components/documents/OpenInvoicePicker.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import Layout from '@/Shared/Layouts/Layout.vue'
import { creditPayload, creditPreview, saveCommercialForm } from '@/Composables/useCommercialAuthoring'
import { formatCurrency, formatDate, formatQuantity } from '@/Utils/presentation.mjs'
import '@/Pages/CommercialDocumentSurface.css'

defineOptions({ layout: Layout })
const props = defineProps({ reasons: Array, contextLabId: Number })
const form = useForm({
  customer_id: null, warehouse_id: null, context_lab_id: props.contextLabId,
  invoice_id: null, revision: '', reason: 'R', internal_ref: '', obs: '', items: [],
})
const picker = ref(null)
const invoice = ref(null)
const confirmation = ref(false)
const errors = ref(null)
const details = useHttp({})
const loadError = ref('')
const cancel = computed(() => form.reason === 'A')
const preview = computed(() => creditPreview(invoice.value, form))
const missing = computed(() => {
  if (!form.customer_id) return 'Seleccione um cliente.'
  if (!form.warehouse_id) return 'Seleccione o local de facturação.'
  if (details.processing) return 'A verificar o saldo…'
  return loadError.value || form.errors.invoice_id || preview.value.problem
})
const modes = [{ value: 'quantity', label: 'Quantidade' }, { value: 'amount', label: 'Valor sem IVA' }]
let selection = 0

async function selectInvoice(option) {
  const request = ++selection
  details.cancel()
  picker.value = option
  confirmation.value = false
  loadError.value = ''
  invoice.value = null
  form.clearErrors()
  form.reset('items', 'invoice_id', 'revision', 'reason')
  if (!option) return
  const result = await details.get(route('creditnotes.create', { invoice_id: option.value })).catch(() => null)
  if (request !== selection) return
  if (!result || result.id !== option.value || result.warehouse_id.value !== form.warehouse_id?.value || result.customer_id.value !== form.customer_id?.value) {
    loadError.value = 'Não foi possível obter a factura. Verifique o local e a ligação.'
    return
  }
  invoice.value = result
  picker.value = { ...option, label: `${result.inv_no} · ${formatCurrency(result.amount_due)} · ${formatDate(result.date)}` }
  form.invoice_id = result.id
  form.revision = result.revision
  form.items = result.items.map(item => ({
    invoice_item_id: item.id, selected: false, mode: item.remaining_qty == null ? 'amount' : 'quantity', value: '', obs: '',
  }))
}

function reset() {
  form.reset()
  selectInvoice(null)
}

function submit() {
  confirmation.value = false
  if (!missing.value) saveCommercialForm(form, route('creditnotes.store'), 'post', reset, creditPayload)
}

watch(() => props.contextLabId, id => {
  form.defaults({ context_lab_id: id })
  reset()
})
watch(() => form.hasErrors, value => {
  if (value) nextTick(() => errors.value?.focus())
})
onScopeDispose(() => details.cancel())
</script>

<template>
  <form class="pl-page commercial-document-page commercial-document-create space-y-5" @submit.prevent="!missing && !form.processing && (confirmation = true)">
    <Head title="Nova nota de crédito" />
    <PageHeader :trail="[{ title: 'Notas de crédito', url: route('creditnotes.index') }, { title: 'Novo documento' }]" title="Nova nota de crédito"
      lede="Rectifique artigos ou anule uma factura sem pagamentos. Confirme o saldo antes da emissão." />
    <div v-if="form.hasErrors" role="alert" ref="errors" tabindex="-1" class="border-l-4 border-[var(--pl-bad)] pl-3 text-sm text-[var(--pl-bad)]">
      <p v-for="(problem, key) in form.errors" :key="key">{{ problem }}</p>
    </div>
    <div class="grid items-start gap-5 xl:grid-cols-[minmax(0,1fr)_18rem]">
      <div class="grid min-w-0 gap-5" :inert="form.processing">
        <OpenInvoicePicker :key="contextLabId" :form="form" :invoice="picker" @select="selectInvoice" />
        <p v-if="details.processing" role="status" class="text-sm">A obter artigos e saldo da factura…</p>
        <div v-else-if="loadError || form.errors.invoice_id || invoice?.problem" class="space-y-3" role="status">
          <p v-if="loadError || invoice?.problem" class="text-sm text-[var(--pl-bad)]">{{ loadError || invoice.problem }}</p>
          <button type="button" class="ds-button ds-button-secondary" @click="selectInvoice(picker)">Recarregar factura</button>
        </div>
        <section v-else-if="invoice" class="ds-panel commercial-document-section min-w-0 divide-y divide-[var(--pl-line)]" aria-labelledby="credit-form">
          <div class="grid gap-3 p-4 sm:p-5">
            <h2 id="credit-form" class="break-words font-semibold">{{ invoice.inv_no }} · {{ formatDate(invoice.date) }}</h2>
            <fieldset class="flex flex-wrap gap-x-6 gap-y-2">
              <legend class="sr-only">Tipo de nota de crédito</legend>
              <label v-for="reason in reasons" :key="reason.value" class="flex min-h-11 items-center gap-2 text-sm font-medium">
                <RadioInput name="reason" v-model="form.reason" :value="reason.value" :disabled="reason.value === 'A' && !invoice.can_cancel"
                  class="shrink-0" />
                {{ reason.label }}
              </label>
            </fieldset>
            <p v-if="cancel" class="text-sm text-[var(--pl-bad)]">A anulação inclui todos os artigos e deixa a factura sem efeito.</p>
            <p v-else class="text-sm text-[var(--pl-muted)]">
              Seleccione os artigos e indique uma quantidade ou um valor sem IVA.
              <span v-if="!invoice.can_cancel">Não é possível anular uma factura com pagamentos ou créditos anteriores.</span>
            </p>
          </div>
          <div v-for="(item, index) in invoice.items" :key="item.id" class="grid min-w-0 gap-3 p-4 sm:p-5">
            <div class="flex flex-wrap items-start justify-between gap-2">
              <label class="flex min-h-11 min-w-0 flex-1 items-start gap-3 py-2 text-sm font-medium">
                <CheckboxInput v-if="!cancel" v-model="form.items[index].selected" :disabled="Number(item.remaining_total) === 0"
                  class="mt-1 shrink-0" />
                <span class="min-w-0 wrap-anywhere">{{ item.item_description || 'Artigo ' + (index + 1) }}</span>
              </label>
              <span v-if="preview.lines[index]?.total != null" class="py-2 font-semibold tabular-nums">{{ formatCurrency(preview.lines[index].total) }}</span>
            </div>
            <p class="text-sm text-[var(--pl-muted)]">
              <template v-if="item.remaining_qty != null">{{ formatQuantity(item.remaining_qty) }} {{ item.unit || 'un.' }} · </template>
              {{ formatCurrency(item.remaining_total) }} sem IVA
              <span v-if="Number(item.credited_total) > 0"> · Já creditado {{ formatCurrency(item.credited_total) }} sem IVA</span>
            </p>
            <div v-if="!cancel && form.items[index].selected" class="grid items-start gap-4 sm:grid-cols-2">
              <BaseSelect v-if="item.remaining_qty != null" v-model="form.items[index].mode" label="Corrigir por" :options="modes"
                @update:model-value="form.items[index].value = ''" />
              <p v-else class="text-sm">Após uma rectificação por valor, indique o montante sem IVA.</p>
              <BaseInput v-model="form.items[index].value" class="ds-field tabular-nums" inputmode="decimal" required
                :label="form.items[index].mode === 'amount' ? 'Valor sem IVA (Kz)' : 'Quantidade a creditar'"
                :error="preview.lines[index]?.problem || form.errors[`items.${preview.lines[index]?.position}.value`]" />
              <BaseInput v-model="form.items[index].obs" label="Observação do artigo" placeholder="Opcional" maxlength="5000" />
              <p v-if="preview.lines[index]?.tax != null" class="self-center text-sm tabular-nums">IVA incluído no crédito · {{ formatCurrency(preview.lines[index].tax) }}</p>
            </div>
          </div>
        </section>
        <BaseInput v-model="form.internal_ref" class="ds-field" label="Referência interna" placeholder="Opcional" maxlength="255" :error="form.errors.internal_ref" />
        <BaseTextarea v-model="form.obs" label="Observações da nota" placeholder="Descreva o motivo da correcção" maxlength="5000" :rows="3" :error="form.errors.obs" />
      </div>
      <aside class="ds-panel commercial-document-section grid min-w-0 gap-4 p-4 sm:p-5 xl:sticky xl:top-20" aria-labelledby="credit-summary">
        <h2 id="credit-summary" class="font-semibold">Resumo do crédito</h2>
        <dl class="grid gap-3 text-sm tabular-nums">
          <div class="flex flex-wrap justify-between gap-2"><dt>Em dívida</dt><dd>{{ formatCurrency(invoice?.amount_due) }}</dd></div>
          <div class="flex flex-wrap justify-between gap-2"><dt>Sem IVA</dt><dd>{{ formatCurrency(preview.subtotal) }}</dd></div>
          <div class="flex flex-wrap justify-between gap-2"><dt>IVA</dt><dd>{{ formatCurrency(preview.tax) }}</dd></div>
          <div class="border-t border-[var(--pl-line)] pt-3">
            <dt>Total a creditar</dt>
            <dd class="mt-1 text-xl font-semibold" aria-live="polite">{{ formatCurrency(preview.total) }}</dd>
          </div>
          <div class="flex flex-wrap justify-between gap-2"><dt>Saldo restante</dt><dd>{{ formatCurrency(preview.remaining) }}</dd></div>
        </dl>
        <p v-if="missing" class="text-sm text-[var(--pl-muted)]">{{ missing }}</p>
        <button type="submit" class="ds-button ds-button-primary" :disabled="!!missing || form.processing">
          {{ form.processing ? 'A emitir…' : 'Emitir nota de crédito' }}
        </button>
      </aside>
    </div>
    <DraftGuard :dirty="form.isDirty" />
    <ConfirmDialog v-if="confirmation" :title="cancel ? 'Anular a factura?' : 'Emitir nota de crédito?'" :variant="cancel ? 'danger' : 'warning'"
      :confirm="cancel ? 'Anular factura' : 'Emitir nota'" :disabled="form.processing" @confirmed="submit" @canceled="confirmation = false">
      <p class="wrap-anywhere text-sm">{{ form.customer_id.label }} · {{ form.warehouse_id.label }} · {{ invoice.inv_no }}</p>
      <strong class="block text-xl tabular-nums">{{ formatCurrency(preview.total) }}</strong>
      <p class="text-sm">{{ cancel ? 'A factura será anulada na íntegra.' : 'Saldo após a emissão · ' + formatCurrency(preview.remaining) }} Só poderá corrigir as observações.</p>
    </ConfirmDialog>
  </form>
</template>
