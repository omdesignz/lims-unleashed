<script setup>
import { computed, ref } from 'vue'
import { Head, Link, useForm } from '@inertiajs/vue3'
import { Plus, ScanLine, Trash2 } from '@lucide/vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import NextStepBar from '@/Components/plano/NextStepBar.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import BaseInput from '@/Components/base/BaseInput.vue'
import BaseSelect from '@/Components/base/BaseSelect.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import DateTimePicker from '@/Components/base/DateTimePicker.vue'
import Combobox from '@/Components/combobox.vue'
import ConfirmDialog from '@/Components/confirm-dialog.vue'
import UsageEquipment from '@/Components/vap-inventory/UsageEquipment.vue'
import ReagentLotPicker from '@/Components/vap-inventory/ReagentLotPicker.vue'
import CalibrationReferencePicker from '@/Components/CalibrationReferencePicker.vue'
import { usePermission } from '@/Composables/usePermissions'
import { balanceAfter, lotProblem, preparationNumber } from '@/Support/reagentPreparation.mjs'
import { counted, formatDate } from '@/Utils/presentation.mjs'

const props = defineProps({
  items: { type: Array, required: true },
  warehouses: { type: Array, required: true },
  initialItem: { type: Number, default: null },
  initialLot: { type: Object, default: null },
  previousPreparation: { type: Object, default: null },
  equipment: { type: Array, default: () => [] },
  canReference: Boolean,
  today: { type: String, required: true },
  lab: { type: Number, required: true },
  operator: { type: String, required: true },
  requestId: { type: String, required: true },
})

const { hasPermission } = usePermission()
const register = route('vap-inventory.reagents.index')
const catalogue = route('vap-inventory.items.index', { inventory_type: 'material' })
const choices = computed(() => props.items.map(item => ({
  value: item.id, label: item.name, disabled: Boolean(item.expiry && item.expiry < props.today), item,
  optionDetail: [item.internal_code || item.code, item.unit, item.expiry && 'Validade limite ' + formatDate(item.expiry)].filter(Boolean).join(' · '),
})))
let sequence = 0
const line = (lot = null) => ({ key: ++sequence, lot, quantity: '' })
const form = useForm({
  context_lab_id: props.lab, request_id: props.requestId,
  item_id: props.initialItem, warehouse_id: props.previousPreparation?.warehouse ?? (props.warehouses.length === 1 ? props.warehouses[0].id : ''),
  batch_number: '', quantity: '', prepared_on: props.today, expiry_date: '',
  reference: props.previousPreparation?.reference ?? '', storage: props.previousPreparation?.storage ?? '', notes: '', equipment_id: '', reference_ids: [],
  sources: [line(props.initialLot)],
})
const product = computed({
  get: () => choices.value.find(row => row.value === form.item_id) ?? null,
  set: row => {
    if (props.previousPreparation && row?.value !== props.initialItem && form.item_id === props.initialItem) {
      if (form.reference === props.previousPreparation.reference) form.reference = ''
      if (form.storage === props.previousPreparation.storage) form.storage = ''
    }
    form.item_id = row?.value ?? null
    form.clearErrors('item_id', 'expiry_date')
  },
})
const place = computed(() => props.warehouses.find(row => row.id === Number(form.warehouse_id))?.name)
const output = computed(() => balanceAfter(form.quantity))
const number = computed(() => preparationNumber(form.batch_number, form.prepared_on, props.requestId))
const otherIds = index => form.sources.filter((_, n) => n !== index).map(row => row.lot?.id).filter(Boolean)
const debits = computed(() => form.sources.map(({ lot, quantity }, index) => ({
  problem: lotProblem(lot, form.prepared_on, otherIds(index)),
  ...balanceAfter(quantity, lot?.quantity),
})))
const expiryError = computed(() => {
  if (!form.expiry_date) return ''
  if (form.expiry_date < props.today) return 'A validade deve incluir a data de hoje.'
  if (product.value?.item.expiry && form.expiry_date > product.value.item.expiry) return 'A validade ultrapassa o limite da ficha do item.'
  return ''
})
const reminder = computed(() => {
  if (!product.value || product.value.disabled) return 'Seleccione o reagente a registar.'
  if (!place.value || output.value.error) return 'Indique o armazém e a quantidade preparada.'
  if (!form.prepared_on || form.prepared_on > props.today || !form.expiry_date || expiryError.value) return 'Confira a data de preparação e a validade.'
  const index = debits.value.findIndex(row => row.problem || row.error)
  if (index >= 0) return 'Origem ' + (index + 1) + ' · ' + (debits.value[index].problem || debits.value[index].error)
  if (form.reference.trim().length < 3) return 'Identifique o registo ou procedimento utilizado.'
  return ''
})
const confirming = ref(false)
const sourceError = (i, key) => form.errors['sources.' + i + '.' + key]
function clearSources() {
  form.clearErrors('sources', ...Object.keys(form.errors).filter(key => key.startsWith('sources.')))
}
function remove(index) {
  form.sources.splice(index, 1)
  clearSources()
}
function submit() {
  if (!form.processing && !reminder.value && !form.errors.request_id && !form.errors.context_lab_id) confirming.value = true
}
function save() {
  if (form.processing || reminder.value) return
  form.transform(data => ({
    ...data, sources: data.sources.map(source => ({ batch_id: source.lot.id, quantity: source.quantity, material_certificate_id: source.lot.certificate?.id })),
  })).post(route('vap-inventory.reagents.store'), {
    onFinish: () => { confirming.value = false },
  })
}
</script>

<template>
  <form class="pl-page" data-template="form" @submit.prevent="submit">
    <Head title="Registar preparação" />
    <PageHeader :crumbs="[{ title: 'Inventário', url: catalogue }, { title: 'Reagentes', url: register }, { title: 'Nova preparação' }]"
      title="Registar preparação" lede="Identifique o novo lote e confirme as saídas de stock. O lote fica em quarentena até à verificação." />

    <div v-if="!items.length || !warehouses.length" class="pl-banner pl-banner-warn text-sm">
      <p v-if="!items.length">Defina a utilização de um material como reagente e indique a unidade na ficha do item.</p>
      <p v-if="!warehouses.length">Registe um armazém neste laboratório para receber o novo lote.</p>
      <Link v-if="!items.length && hasPermission('add_iitems')" class="ds-link" :href="route('vap-inventory.items.create', { inventory_type: 'material' })">Registar material</Link>
      <Link v-else class="ds-link" :href="catalogue">Consultar materiais</Link>
    </div>

    <div v-else class="pl-dossier-grid">
      <div class="grid min-w-0 gap-6">
        <p v-if="previousPreparation && form.item_id === initialItem" class="pl-banner text-sm">
          Dados de <Link class="ds-link" :href="route('vap-inventory.lots.show', previousPreparation.id)">{{ previousPreparation.number }}</Link>.
          Confirme o armazém, o procedimento e a conservação. Registe os lotes, as quantidades e as referências desta preparação.
        </p>
        <p v-if="form.hasErrors" role="alert" class="pl-banner pl-banner-bad text-sm">{{ Object.values(form.errors)[0] }}</p>
        <section class="pl-panel min-w-0" aria-labelledby="preparation-product">
          <div class="pl-panel-head"><h2 id="preparation-product" class="pl-k">01 · Lote preparado</h2></div>
          <div class="pl-form-grid p-5">
            <div class="min-w-0">
              <Combobox v-model="product" title-label="Reagente preparado" placeholder="Nome ou código" :options="choices" :required="true" :has-error="Boolean(form.errors.item_id)" />
              <p v-if="form.errors.item_id" role="alert" class="ds-field-error mt-2">{{ form.errors.item_id }}</p>
            </div>
            <BaseSelect v-model="form.warehouse_id" label="Armazém de destino" required :error="form.errors.warehouse_id">
              <option value="" disabled>Seleccionar armazém</option>
              <option v-for="warehouse in warehouses" :key="warehouse.id" :value="warehouse.id">{{ warehouse.name }}</option>
            </BaseSelect>
            <BaseInput v-model="form.batch_number" label="Número de lote" maxlength="64" :error="form.errors.batch_number"
              :placeholder="number || 'Gerado automaticamente'" hint="Em branco, o sistema atribui o número indicado." />
            <BaseInput v-model="form.quantity" :label="'Quantidade preparada' + (product ? ' · ' + product.item.unit : '')" required
              inputmode="decimal" maxlength="19" placeholder="0,0000" :error="form.errors.quantity || (form.quantity && output.error)" />
            <DateTimePicker v-model="form.prepared_on" label="Data de preparação" :max="today" required :error="form.errors.prepared_on" />
            <DateTimePicker v-model="form.expiry_date" label="Validade" :min="today" :max="product?.item.expiry || undefined" required
              :hint="product?.item.expiry ? 'Limite do item · ' + formatDate(product.item.expiry) : ''" :error="form.errors.expiry_date || expiryError" />
          </div>
        </section>

        <section class="pl-panel min-w-0" aria-labelledby="preparation-lots">
          <div class="pl-panel-head">
            <h2 id="preparation-lots" class="pl-k">02 · Lotes de origem</h2>
            <ScanLine class="size-4 text-[var(--pl-muted)]" aria-hidden="true" />
          </div>
          <p class="px-5 pt-4 text-sm text-[var(--pl-muted)]">Leia a etiqueta ou procure por nome ou lote. A lista dá prioridade às validades mais próximas.</p>
          <p v-if="form.errors.sources" class="ds-field-error p-5" role="alert">{{ form.errors.sources }}</p>
          <div class="divide-y divide-[var(--pl-line)]">
            <div v-for="(row, index) in form.sources" :key="row.key" class="grid min-w-0 gap-4 p-5 sm:grid-cols-[minmax(0,1.5fr)_minmax(0,1fr)_auto]">
              <ReagentLotPicker v-model="row.lot" :lab="lab" :date="form.prepared_on" :label="'Lote de origem ' + (index + 1)"
                :other-ids="otherIds(index)" :error="sourceError(index, 'batch_id')" @update:model-value="clearSources" />
              <BaseInput v-model="row.quantity" :label="'Quantidade usada' + (row.lot ? ' · ' + row.lot.unit : '')"
                required inputmode="decimal" maxlength="19" placeholder="0,0000" @update:model-value="form.clearErrors('sources.' + index + '.quantity')"
                :error="sourceError(index, 'quantity') || (row.quantity && debits[index].error)"
                :hint="debits[index].remaining && row.lot ? 'Restam ' + debits[index].remaining + ' ' + row.lot.unit : ''" />
              <button v-if="form.sources.length > 1" type="button" class="ds-icon-button self-start sm:mt-7" :aria-label="'Remover origem ' + (index + 1)" @click="remove(index)">
                <Trash2 class="size-4" aria-hidden="true" />
              </button>
            </div>
          </div>
          <div v-if="form.sources.length < 20" class="border-t border-[var(--pl-line)] px-4 py-2">
            <button type="button" class="ds-button ds-button-quiet" @click="form.sources.push(line())"><Plus class="size-4" aria-hidden="true" /> Adicionar lote de origem</button>
          </div>
        </section>

        <section class="pl-panel min-w-0" aria-labelledby="preparation-proof">
          <div class="pl-panel-head"><h2 id="preparation-proof" class="pl-k">03 · Rastreabilidade</h2></div>
          <div class="pl-form-grid p-5">
            <BaseInput v-model="form.reference" label="Procedimento ou registo" required minlength="3" maxlength="180" :error="form.errors.reference" placeholder="Referência e versão" />
            <BaseInput v-model="form.storage" label="Conservação" maxlength="120" :error="form.errors.storage" hint="A indicação aparece na etiqueta." />
            <UsageEquipment v-model="form.equipment_id" :options="equipment" :error="form.errors.equipment_id" />
            <CalibrationReferencePicker v-if="canReference" v-model="form.reference_ids" :date="form.prepared_on" :error="form.errors.reference_ids" />
            <div class="pl-span-2"><BaseTextarea v-model="form.notes" label="Observações" maxlength="1000" :rows="3" :error="form.errors.notes" /></div>
          </div>
        </section>
      </div>

      <aside class="min-w-0 lg:sticky lg:top-6">
        <section class="pl-panel min-w-0" aria-label="Resumo da preparação">
          <div class="pl-panel-head"><h2 class="pl-k">Novo lote</h2><StatusChip tone="wait">Quarentena</StatusChip></div>
          <div class="grid gap-1 p-5 wrap-anywhere">
            <p class="pl-d3">{{ product?.label || 'Seleccione um reagente' }}</p>
            <p class="pl-num text-sm text-[var(--pl-accent-text)]">{{ number }}</p>
          </div>
          <dl class="pl-facts">
            <div class="pl-fact"><dt>Entrada</dt><dd class="pl-num">{{ output.quantity && product ? output.quantity + ' ' + product.item.unit : '—' }}</dd></div>
            <div class="pl-fact"><dt>Destino</dt><dd>{{ place || '—' }}</dd></div>
            <div class="pl-fact"><dt>Validade</dt><dd>{{ form.expiry_date ? formatDate(form.expiry_date) : 'Por indicar' }}</dd></div>
            <div class="pl-fact"><dt>Responsável</dt><dd>{{ operator }}</dd></div>
            <div v-for="(row, i) in form.sources" :key="row.key" class="pl-fact">
              <dt>{{ row.lot?.number || 'Origem ' + (i + 1) }}</dt>
              <dd class="pl-num">{{ debits[i].quantity && row.lot ? '−' + debits[i].quantity + ' ' + row.lot.unit : '—' }}</dd>
            </div>
          </dl>
          <p class="p-5 text-sm text-[var(--pl-muted)]">Após o registo pode imprimir etiquetas QR e consultar os movimentos na ficha do lote.</p>
        </section>
      </aside>
    </div>

    <NextStepBar>
      {{ reminder || 'Confira os dados antes de actualizar as existências.' }}
      <template #actions>
        <Link :href="register" class="ds-button ds-button-quiet">Cancelar</Link>
        <button type="submit" class="ds-button ds-button-primary" :disabled="form.processing || !!reminder || !!form.errors.request_id || !!form.errors.context_lab_id">Rever preparação</button>
      </template>
    </NextStepBar>
    <ConfirmDialog v-if="confirming" title="Registar preparação" variant="warning" cancel="Rever dados"
      :description="'O novo lote fica em quarentena. As quantidades abaixo serão descontadas de ' + counted(form.sources.length, 'lote de origem', 'lotes de origem') + '.'"
      :confirm="form.processing ? 'A registar…' : 'Registar preparação'" :disabled="form.processing" @confirmed="save" @canceled="confirming = false">
      <dl class="pl-panel pl-facts mt-4 text-left">
        <div class="pl-fact"><dt>{{ product?.label }}</dt><dd>{{ number }}</dd></div>
        <div class="pl-fact"><dt>Entrada · {{ place }}</dt><dd>{{ output.quantity }} {{ product?.item.unit }}</dd></div>
        <div class="pl-fact"><dt>Validade</dt><dd>{{ formatDate(form.expiry_date) }}</dd></div>
        <div v-for="(row, i) in form.sources" :key="row.key" class="pl-fact">
          <dt>{{ row.lot.item }} · {{ row.lot.number }}</dt><dd>−{{ debits[i].quantity }} {{ row.lot.unit }}</dd>
        </div>
      </dl>
    </ConfirmDialog>
  </form>
</template>
