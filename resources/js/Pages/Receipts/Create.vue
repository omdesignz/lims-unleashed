<script setup>
import { computed, nextTick, ref, watch } from 'vue'
import { Head, useForm } from '@inertiajs/vue3'
import { Trash2 } from '@lucide/vue'
import OpenInvoicePicker from '@/Components/documents/OpenInvoicePicker.vue'
import DraftGuard from '@/Components/DraftGuard.vue'
import ConfirmDialog from '@/Components/confirm-dialog.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import Layout from '@/Shared/Layouts/Layout.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import { receiptPayload, receiptPreview, saveCommercialForm } from '@/Composables/useCommercialAuthoring'
import { useConfirmation } from '@/Composables/useConfirmation'
import { formatCurrency, formatDate } from '@/Utils/presentation.mjs'
import '@/Pages/CommercialDocumentSurface.css'

defineOptions({ layout: Layout })
const props = defineProps({ payment_categories: Array, contextLabId: Number })
const form = useForm({ customer_id: null, warehouse_id: null, context_lab_id: props.contextLabId, items: [], obs: '' })
const { decision, confirm: ask } = useConfirmation()
const confirmation = ref(false)
const errors = ref(null)
const preview = computed(() => receiptPreview(form.items))
const missing = computed(() => {
  if (!props.payment_categories.length) return 'Não há formas de pagamento activas. Contacte a administração.'
  if (!form.customer_id) return 'Seleccione um cliente.'
  if (!form.warehouse_id) return 'Seleccione o local de facturação.'
  if (!form.items.length) return 'Adicione uma factura em dívida.'
  if (!preview.value.valid) return 'Reveja os montantes das facturas seleccionadas.'
  if (form.items.some(item => !item.payment_id)) return 'Indique a forma de pagamento de cada factura.'
  return ''
})

async function addInvoice(invoice) {
  form.items.push({
    invoice, payment_id: props.payment_categories.length === 1 ? props.payment_categories[0].value : null,
    paid_amount: String(invoice.amount_due).replace('.', ','), obs: '',
  })
  await nextTick()
  document.getElementById('payment-' + invoice.id)?.focus()
}

async function remove(item) {
  if (await ask({ title: 'Retirar a factura do recibo?', description: item.invoice.inv_no, confirm: 'Retirar' })) {
    form.items.splice(form.items.indexOf(item), 1)
    form.clearErrors()
  }
}

function submit() {
  confirmation.value = false
  if (missing.value) return
  saveCommercialForm(form, route('receipts.store'), 'post', () => form.reset(), receiptPayload)
}
watch(() => props.contextLabId, id => {
  confirmation.value = false
  form.defaults({ context_lab_id: id })
  form.reset()
  form.clearErrors()
})
watch(() => form.hasErrors, value => {
  if (value) nextTick(() => errors.value?.focus())
})
</script>

<template>
  <form class="pl-page commercial-document-page commercial-document-create space-y-5" @submit.prevent="!missing && !form.processing && (confirmation = true)">
    <Head title="Novo recibo" />
    <PageHeader :trail="[{ title: 'Recibos', url: route('receipts.index') }, { title: 'Novo documento' }]" title="Novo recibo"
      lede="Registe pagamentos totais ou parciais para um único cliente e local." />
    <div v-if="form.hasErrors" role="alert" ref="errors" tabindex="-1" class="border-l-4 border-[var(--pl-bad)] pl-3 text-sm text-[var(--pl-bad)]">
      <p v-for="(problem, key) in form.errors" :key="key">{{ problem }}</p>
    </div>
    <div class="grid items-start gap-5 xl:grid-cols-[minmax(0,1fr)_18rem]">
      <div class="grid min-w-0 gap-5" :inert="form.processing">
        <OpenInvoicePicker :key="contextLabId" :form="form" multiple @select="addInvoice" />
        <section v-if="form.items.length" class="ds-panel commercial-document-section divide-y divide-[var(--pl-line)]" aria-label="Pagamentos">
          <fieldset v-for="(item, index) in form.items" :key="item.invoice.id" class="min-w-0 space-y-4 p-4 sm:p-5">
            <legend class="sr-only">Pagamento de {{ item.invoice.inv_no }}</legend>
            <div class="flex items-start justify-between gap-2">
              <div class="min-w-0">
                <h2 class="break-words font-semibold">{{ item.invoice.inv_no }}</h2>
                <p class="text-sm text-[var(--pl-muted)]">Emitida em {{ formatDate(item.invoice.date) }}</p>
              </div>
              <button type="button" class="ds-icon-button" :aria-label="'Retirar ' + item.invoice.inv_no" @click="remove(item)">
                <Trash2 class="size-4" aria-hidden="true" />
              </button>
            </div>
            <div class="grid items-start gap-4 sm:grid-cols-2">
              <BaseInput :id="'payment-' + item.invoice.id" v-model="item.paid_amount" class="ds-field tabular-nums"
                label="Valor recebido (Kz)" required inputmode="decimal" :error="preview.lines[index].problem || form.errors[`items.${index}.paid_amount`]" />
              <BaseSelect v-model="item.payment_id" label="Forma de pagamento" placeholder="Seleccionar forma" required
                :options="payment_categories" :error="form.errors[`items.${index}.payment_id`]" />
              <BaseInput v-model="item.obs" class="ds-field" label="Observação do pagamento" maxlength="5000" placeholder="Opcional" />
              <dl class="grid gap-2 self-end bg-[var(--pl-layer)] p-3 text-sm tabular-nums">
                <div class="flex flex-wrap justify-between gap-1"><dt>Em dívida</dt><dd>{{ formatCurrency(item.invoice.amount_due) }}</dd></div>
                <div class="flex flex-wrap justify-between gap-1"><dt>Restante</dt><dd class="font-semibold">{{ formatCurrency(preview.lines[index].remaining) }}</dd></div>
              </dl>
            </div>
          </fieldset>
        </section>
        <BaseTextarea v-model="form.obs" label="Observações do recibo" placeholder="Opcional" maxlength="5000" :rows="3" :error="form.errors.obs" />
      </div>
      <aside class="ds-panel commercial-document-section grid min-w-0 gap-4 p-4 sm:p-5 xl:sticky xl:top-20" aria-labelledby="receipt-summary">
        <h2 id="receipt-summary" class="font-semibold">Resumo do recibo</h2>
        <dl class="grid gap-3 text-sm tabular-nums">
          <div class="flex flex-wrap justify-between gap-2"><dt>Facturas</dt><dd>{{ form.items.length }}</dd></div>
          <div class="flex flex-wrap justify-between gap-2"><dt>Saldo restante</dt><dd>{{ formatCurrency(preview.remaining) }}</dd></div>
          <div class="border-t border-[var(--pl-line)] pt-3">
            <dt>Total recebido</dt>
            <dd class="mt-1 text-xl font-semibold" aria-live="polite">{{ formatCurrency(preview.total) }}</dd>
          </div>
        </dl>
        <p v-if="missing" class="text-sm text-[var(--pl-muted)]">{{ missing }}</p>
        <button type="submit" class="ds-button ds-button-primary" :disabled="!!missing || form.processing">
          {{ form.processing ? 'A emitir…' : 'Emitir recibo' }}
        </button>
      </aside>
    </div>
    <DraftGuard :dirty="form.isDirty" />
    <ConfirmDialog v-if="confirmation" title="Emitir recibo?" confirm="Emitir recibo" variant="warning" :disabled="form.processing"
      @confirmed="submit" @canceled="confirmation = false">
      <p class="break-words text-sm">{{ form.customer_id.label }} · {{ form.warehouse_id.label }}</p>
      <strong class="block text-xl tabular-nums">{{ formatCurrency(preview.total) }}</strong>
      <p class="text-sm">O pagamento será aplicado às facturas seleccionadas. Após a emissão, só poderá corrigir as observações.</p>
    </ConfirmDialog>
    <ConfirmDialog v-if="decision" v-bind="decision" />
  </form>
</template>
