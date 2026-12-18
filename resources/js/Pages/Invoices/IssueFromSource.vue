<script setup>
import { computed, nextTick, ref } from 'vue'
import { useForm } from '@inertiajs/vue3'
import { DialogTitle } from '@headlessui/vue'
import { Plus, Trash2 } from '@lucide/vue'
import Modal from '@/Components/modal.vue'
import BaseInput from '@/Components/base/BaseInput.vue'
import BaseSelect from '@/Components/base/BaseSelect.vue'
import Combobox from '@/Components/combobox.vue'
import { prepareQuoteLine, selectQuoteCatalog, quoteLinePreview, quoteTotals, quotePayload } from '@/Composables/useCommercialAuthoring'

const props = defineProps({
  show: { type: Boolean, default: true },
  source: { type: Object, required: true },
  categories: { type: Array, required: true },
  services: { type: Array, required: true },
  units: { type: Array, required: true },
  url: { type: String, required: true },
})
defineEmits(['close', 'after-leave'])

const { source } = props
const money = new Intl.NumberFormat('pt-AO', { style: 'currency', currency: 'AOA' })
let sequence = 0
const newLine = () => prepareQuoteLine({ key: ++sequence, item_id: null, unit_id: null, obs: '' })
const lines = ref(null)
const alert = ref(null)
const form = useForm({
  type_id: null,
  customer_id: source.customer_id,
  warehouse_id: source.warehouse_id,
  is_service: true,
  use_matrix_price: false,
  internal_ref: '',
  obs: '',
  items: source.quote ? [] : [newLine()],
})

const blocked = computed(() => {
  if (source.issued) return 'Este documento já foi facturado. Consulte a factura no documento de origem.'
  if (!source.customer_id || !source.warehouse_id || !source.customer) return 'Confirme o cliente e o local no documento de origem antes de facturar.'
  if (!props.categories.length) return 'Ainda não existem tipos de factura disponíveis.'
  if (!source.quote && !props.services.length) return 'Registe um serviço pago antes de facturar este certificado.'
  return ''
})
const previews = computed(() => form.items.map(quoteLinePreview))
const total = computed(() => source.quote ? source.total : quoteTotals(previews.value)?.total ?? null)
const canIssue = computed(() => !blocked.value && !!form.type_id && total.value != null && !form.processing)

async function addService() {
  form.items.push(newLine())
  await nextTick()
  lines.value?.lastElementChild?.querySelector('input')?.focus()
}

function submit() {
  if (!canIssue.value) return
  form.transform(data => source.quote
    ? { quote_id: source.id, type_id: data.type_id }
    : { ...quotePayload(data), certificate_id: source.id, type_id: data.type_id }
  ).post(props.url, {
    preserveScroll: true,
    onError: () => nextTick(() => alert.value?.focus()),
    onNetworkError: () => {
      form.setError('request', 'Ligação interrompida. Verifique se a factura foi emitida antes de tentar novamente.')
      return false
    },
    onHttpException: () => {
      form.setError('request', 'Não foi possível confirmar a emissão. Consulte o documento de origem antes de tentar novamente.')
      return false
    },
  })
}
</script>

<template>
  <Modal :show="show" :max-width="source.quote ? 'lg' : '3xl'" :closeable="!form.processing" @close="$emit('close')" @after-leave="$emit('after-leave')">
    <form class="grid min-w-0 gap-5 p-4 sm:p-6" :aria-busy="form.processing" @submit.prevent="submit">
      <header class="grid gap-1">
        <p class="text-sm text-[var(--pl-muted)]">{{ source.quote ? 'Proforma' : 'Certificado' }} {{ source.number || '#' + source.id }}</p>
        <DialogTitle class="text-xl font-semibold">Emitir factura</DialogTitle>
        <p v-if="source.customer" class="break-words text-sm">{{ [source.customer, source.site].filter(Boolean).join(' · ') }}</p>
      </header>
      <p v-if="blocked" role="status" class="text-sm">{{ blocked }}</p>
      <template v-else>
        <p v-if="form.hasErrors" ref="alert" role="alert" tabindex="-1" class="text-sm text-[var(--pl-bad)]">{{ Object.values(form.errors).flat().join(' ') }}</p>
        <div class="grid gap-4" :class="{ 'sm:grid-cols-2': !source.quote }">
          <BaseSelect v-model="form.type_id" label="Tipo de factura" required :error="form.errors.type_id">
            <option v-for="category in categories" :key="category.id" :value="category.id">{{ [category.code, category.description].filter(Boolean).join(' · ') }}</option>
          </BaseSelect>
          <BaseInput v-if="!source.quote" v-model="form.internal_ref" label="Referência interna" maxlength="255" />
        </div>
        <template v-if="!source.quote">
          <div ref="lines" class="grid gap-4">
            <fieldset v-for="(line, index) in form.items" :key="line.key" class="min-w-0 border-t border-[var(--ds-border)] pt-4">
              <legend class="sr-only">Serviço {{ index + 1 }}</legend>
              <div class="flex items-end gap-2">
                <Combobox class="min-w-0 flex-1" :title-label="'Serviço ' + (index + 1)" placeholder="Pesquisar serviço"
                  :options="services" :model-value="line.item_id" :has-error="!!form.errors['items.' + index + '.item_id']"
                  @update:model-value="line.item_id = $event; selectQuoteCatalog(line)" />
                <button v-if="form.items.length > 1" type="button" class="ds-button ds-button-quiet" :aria-label="'Remover serviço ' + (index + 1)"
                  @click="form.items.splice(index, 1); form.clearErrors()"><Trash2 class="size-4" aria-hidden="true" /></button>
              </div>
              <div class="mt-3 grid grid-cols-2 gap-3 sm:grid-cols-4">
                <BaseInput v-model="line.qty" label="Quantidade" type="number" min="0.01" max="99999999.99" step="0.01" required />
                <BaseSelect v-model="line.unit_id" label="Unidade" placeholder="Opcional">
                  <option value="">Sem unidade</option>
                  <option v-for="unit in units" :key="unit.id" :value="unit.id">{{ unit.code }}</option>
                </BaseSelect>
                <BaseInput v-model="line.discount_value" label="Desconto" type="number" min="0" :max="line.discount_mode === 'percentage' ? 100 : line.agreed_unit_price" step="0.01" required />
                <BaseSelect v-model="line.discount_mode" label="Tipo de desconto">
                  <option value="percentage">Percentagem</option>
                  <option value="fixed">Kz por unidade</option>
                </BaseSelect>
              </div>
              <p v-if="line.item_id && !previews[index].valid" role="alert" class="mt-3 text-sm text-[var(--pl-bad)]">Verifique a quantidade e o desconto deste serviço.</p>
              <p v-else-if="line.item_id" class="mt-3 flex flex-wrap gap-x-4 text-sm tabular-nums text-[var(--pl-muted)]">
                <span>Preço unitário {{ money.format(line.agreed_unit_price) }}</span>
                <span>Imposto {{ money.format(previews[index].tax_amount) }}</span>
                <strong>{{ money.format(previews[index].total + previews[index].tax_amount) }}</strong>
              </p>
            </fieldset>
          </div>
          <button v-if="form.items.length < 100" type="button" class="ds-button ds-button-secondary justify-self-start" @click="addService">
            <Plus class="size-4" aria-hidden="true" /> Adicionar serviço
          </button>
          <BaseInput v-model="form.obs" label="Observações" maxlength="5000" />
        </template>
        <p class="flex flex-wrap items-baseline justify-between gap-2 border-t border-[var(--ds-border)] pt-4 text-sm" aria-live="polite">
          Total com impostos <strong class="text-xl tabular-nums">{{ total == null ? '—' : money.format(total) }}</strong>
        </p>
      </template>
      <footer class="flex flex-wrap justify-end gap-2">
        <button type="button" class="ds-button ds-button-secondary" :disabled="form.processing" @click="$emit('close')">{{ blocked ? 'Fechar' : 'Cancelar' }}</button>
        <button v-if="!blocked" type="submit" class="ds-button ds-button-primary" :disabled="!canIssue">{{ form.processing ? 'A emitir…' : 'Emitir factura' }}</button>
      </footer>
    </form>
  </Modal>
</template>
