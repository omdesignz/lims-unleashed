<script setup>
import { ref } from 'vue'
import { useForm } from '@inertiajs/vue3'
import PaymentDialog from '@/Components/dialog-modal.vue'
import Combobox from '@/Components/combobox.vue'
import { loadSelectOptions, optionMappers } from '@/Utils/selectOptions'

const props = defineProps({ invoice: { type: Object, required: true } })
const showPaymentConfirmation = defineModel('open', { type: Boolean, required: true })
const form = useForm({ id: props.invoice.id, payment_method: null })
const paymentBusy = ref(false)
const money = new Intl.NumberFormat('pt-AO', { style: 'currency', currency: 'AOA' })
const loadPaymentCategories = (query, set) => loadSelectOptions(route('paymentcategories.getPaymentCategory'), query, set, optionMappers.name)

let submit = () => {
  if (paymentBusy.value || form.processing) return;
  paymentBusy.value = true;

  try {
  form.post(route('invoices.changeStatusToPaid'), {
      preserveScroll: true,
      preserveState: true,
      onSuccess: () => {
        showPaymentConfirmation.value = false;
        form.reset()
      },
      onFinish: () => { paymentBusy.value = false; },
      onNetworkError: () => form.setError('payment_method', 'Ligação interrompida. Actualize a lista antes de tentar novamente.'),
      onHttpException: () => form.setError('payment_method', 'Não foi possível concluir o pagamento. Actualize a lista antes de tentar novamente.'),
      onCancel: () => form.setError('payment_method', 'Pedido cancelado. Actualize a lista antes de tentar novamente.'),
  });
  } catch {
    paymentBusy.value = false;
    form.setError('payment_method', 'Não foi possível enviar o pedido. Tente novamente.');
  }
}
</script>

<template>
  <PaymentDialog :show="showPaymentConfirmation" :closeable="!paymentBusy" @close="showPaymentConfirmation = false">
    <template #title>Registar pagamento</template>
    <template #content>
      <p class="break-words">{{ invoice.inv_no }} · {{ invoice.customer }}</p>
      <p class="mb-4 mt-1 text-xl font-semibold tabular-nums">{{ money.format(invoice.amount_due) }}</p>
      <Combobox v-model="form.payment_method" title-label="Forma de pagamento" placeholder="Seleccione uma opção"
        :has-error="form.hasErrors" :disable-input="paymentBusy" :load-options="loadPaymentCategories" />
      <p class="mt-3">Ao confirmar, vai liquidar o saldo total e emitir um recibo.</p>
      <p v-if="form.hasErrors" role="alert">{{ Object.values(form.errors).join(' ') }}</p>
    </template>
    <template #footer>
      <button type="button" class="ds-button ds-button-secondary" :disabled="paymentBusy" @click="showPaymentConfirmation = false">Cancelar</button>
      <button type="button" class="ds-button ds-button-primary" :disabled="paymentBusy || !form.payment_method?.value" @click="submit">
        {{ paymentBusy ? 'A registar…' : 'Confirmar pagamento' }}
      </button>
    </template>
  </PaymentDialog>
</template>
