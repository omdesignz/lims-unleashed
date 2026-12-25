<script setup>
import { computed } from 'vue'
import { useForm } from '@inertiajs/vue3'
import SlideOver from '@/Components/slide-over.vue'
import BaseInput from '@/Components/base/BaseInput.vue'
import BaseSelect from '@/Components/base/BaseSelect.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import CheckboxInput from '@/Components/base/CheckboxInput.vue'
import DateTimePicker from '@/Components/base/DateTimePicker.vue'
import { withUnit } from '@/Support/inventory.mjs'

const props = defineProps({
  operation: { type: String, required: true },
  lot: { type: Object, required: true },
  revision: { type: String, required: true },
  today: { type: String, required: true },
  supplier: { type: Object, default: null },
  familyCount: { type: Number, required: true },
  hasTransit: Boolean,
})
const emit = defineEmits(['close'])
const title = { identify_material: 'Identificar como material de referência', open: 'Registar abertura', hold: 'Colocar em quarentena', release: 'Libertar lote', withdraw: 'Retirar saldo', report: 'Abrir não conformidade' }
const notes = {
  identify_material: 'Evidência da identificação',
  open: 'Fundamento da validade após abertura',
  hold: 'Motivo da quarentena',
  release: 'Evidência de aceitação',
  withdraw: 'Motivo e destino da retirada',
  report: 'Desvio observado e impacto',
}
const form = useForm({
  revision: props.revision, operation: props.operation, reason: '', evidence: '', expiry_date: '',
  opened_on: props.operation === 'open' ? props.today : '',
  title: ('Desvio no lote ' + props.lot.batch_number + ' · ' + props.lot.item.name).slice(0, 255),
  severity: 'medium', supplier_related: false,
})
const message = computed(() => ({
  identify_material: 'O lote será colocado em quarentena. Confirme que o número corresponde ao lote do produtor. Esta identificação fica associada a todo o saldo e exige verificação do certificado.',
  open: 'O prazo após abertura aplica-se a todas as parcelas do lote. Confirme a data antes de guardar e volte a imprimir as etiquetas.',
  release: 'Confirme a inspecção e documente a decisão antes de disponibilizar o lote.',
  withdraw: 'Serão abatidos ' + withUnit(props.lot.qty_remaining, props.lot.item.unit) + ' em ' + props.lot.warehouse.name + '. A retirada fica no livro de movimentos.',
  report: 'Será aberta uma investigação e o saldo ficará em quarentena até à sua conclusão e à libertação do lote.',
  hold: 'O saldo mantém-se na contagem física. Os consumos e as transferências ficam bloqueados.',
}[props.operation]))
function submit() {
  if (form.processing || form.errors.revision) return
  form.post(route('vap-inventory.lots.control', props.lot.id), { preserveScroll: props.operation !== 'report', onSuccess: () => emit('close') })
}
</script>

<template>
  <SlideOver size="narrow" :title="title[operation]" :description="lot.batch_number + ' · ' + lot.item.name" :disabled="form.processing" @closed="emit('close')">
    <template #content>
      <form id="lot-action" class="grid gap-5 p-6" @submit.prevent="submit">
        <p class="pl-banner text-sm" :class="{ 'pl-banner-warn': operation !== 'release' }">{{ message }}</p>
        <p v-if="operation !== 'withdraw' && (familyCount > 1 || hasTransit)" class="text-sm">
          A decisão abrange todas as parcelas do lote, incluindo as que estão em trânsito.
        </p>
        <p v-if="form.errors.revision || form.errors.operation || form.errors.quantity" role="alert" class="pl-banner pl-banner-bad text-sm">{{ form.errors.revision || form.errors.operation || form.errors.quantity }}</p>
        <template v-if="operation === 'report'">
          <BaseInput v-model="form.title" label="Título" required maxlength="255" :error="form.errors.title" />
          <BaseSelect v-model="form.severity" label="Gravidade" :error="form.errors.severity" required>
            <option value="low">Baixa</option>
            <option value="medium">Média</option>
            <option value="high">Alta</option>
            <option value="critical">Crítica</option>
          </BaseSelect>
          <div v-if="supplier" class="space-y-2">
            <label class="flex items-start gap-3 text-sm">
              <CheckboxInput v-model="form.supplier_related" class="ds-checkbox mt-1" type="checkbox" />
              Associar ao fornecedor {{ supplier.name }}
            </label>
            <p class="text-xs text-[var(--pl-muted)]">Assinale apenas se o desvio estiver relacionado com o fornecimento. A ocorrência contará na avaliação.</p>
            <p v-if="form.errors.supplier_related" role="alert" class="ds-field-error">{{ form.errors.supplier_related }}</p>
          </div>
        </template>
        <template v-if="operation === 'open'">
          <DateTimePicker v-model="form.opened_on" label="Data de abertura" :min="[lot.material_released_on, lot.received_date].filter(Boolean).sort().at(-1)" :max="today" required :error="form.errors.opened_on" />
          <DateTimePicker v-model="form.expiry_date" label="Validade após abertura" :min="form.opened_on || lot.received_date"
            :max="lot.effective_expiry" required :error="form.errors.expiry_date" hint="O novo prazo só pode manter ou antecipar a validade actual." />
          <button type="button" class="ds-link justify-self-start text-sm" @click="form.expiry_date = lot.effective_expiry">Manter a validade actual</button>
        </template>
        <BaseInput v-if="operation === 'release' && lot.prepared" v-model="form.evidence" required minlength="3" maxlength="255"
          label="Referência da verificação" :error="form.errors.evidence" hint="Identifique o registo que sustenta a libertação." />
        <DateTimePicker v-if="operation === 'release' && !lot.expiry_date" v-model="form.expiry_date" label="Validade confirmada"
          :min="today" :required="lot.item.reagent && !lot.effective_expiry" type="date" :error="form.errors.expiry_date" />
        <p v-else-if="operation !== 'open' && form.errors.expiry_date" class="ds-field-error" role="alert">{{ form.errors.expiry_date }}</p>
        <BaseTextarea v-model="form.reason" :label="notes[operation]" required minlength="5" maxlength="1500" :rows="5" :error="form.errors.reason" />
      </form>
    </template>
    <template #action_buttons>
      <div class="flex flex-wrap justify-end gap-2">
        <button type="button" class="ds-button ds-button-quiet" :disabled="form.processing" @click="emit('close')">Cancelar</button>
        <button type="submit" form="lot-action" class="ds-button" :class="operation === 'withdraw' ? 'ds-button-danger' : 'ds-button-primary'"
          :disabled="form.processing || !!form.errors.revision">{{ form.processing ? 'A guardar…' : title[operation] }}</button>
      </div>
    </template>
  </SlideOver>
</template>
