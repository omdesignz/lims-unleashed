<script setup>
import { computed } from 'vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import Combobox from '@/Components/combobox.vue'

/** Conditions shared by the instruments in a delivery. */
const props = defineProps({
  today: { type: String, required: true },
  form: { type: Object, required: true },
  technicians: { type: Array, default: () => [] },
  condition: Boolean,
  internal: Boolean,
})
const technician = computed({
  get: () => props.technicians.find(option => option.value === props.form.technician_id) ?? null,
  set: option => { props.form.technician_id = option?.value ?? null },
})
</script>

<template>
  <div class="pl-form-grid">
    <BaseInput v-model="form.received_at" type="date" label="Recebido em" :max="today" :error="form.errors.received_at" required />
    <BaseInput v-model="form.due_at" type="date" :label="internal ? 'Concluir até' : 'Entregar até'" :min="form.received_at" :error="form.errors.due_at" />
    <BaseInput v-model="form.customer_reference" :label="internal ? 'Referência interna' : 'Referência do cliente'" :placeholder="internal ? 'Plano ou ordem de trabalho' : 'Nota de encomenda, pedido'" :error="form.errors.customer_reference" maxlength="120" />
    <Combobox v-model="technician" title-label="Técnico" :options="technicians" :has-error="Boolean(form.errors.technician_id)" placeholder="Quem vai medir" />
    <BaseSelect v-model="form.site" label="Onde se calibra" :error="form.errors.site" required>
      <option value="laboratory">No laboratório</option>
      <option value="customer">{{ internal ? 'No local de utilização' : 'Nas instalações do cliente' }}</option>
    </BaseSelect>
    <BaseInput v-if="form.site === 'customer'" v-model="form.site_address" label="Local" :error="form.errors.site_address" maxlength="255" required />
    <div v-if="condition" class="pl-span-2"><BaseTextarea v-model="form.condition_notes" label="Estado em que chegou" :rows="3" :error="form.errors.condition_notes" maxlength="2000" /></div>
    <label class="pl-span-2 flex items-start gap-3 text-sm">
      <CheckboxInput v-model="form.conformity_requested" class="mt-1" />
      <span><strong class="block font-semibold">{{ internal ? 'Avaliar a conformidade' : 'O cliente quer saber se está conforme' }}</strong><span class="text-[var(--pl-muted)]">O certificado aplica a regra de decisão do procedimento à tolerância do instrumento.</span></span>
    </label>
    <label class="pl-span-2 flex items-start gap-3 text-sm">
      <CheckboxInput v-model="form.interval_agreed" class="mt-1" />
      <span><strong class="block font-semibold">{{ internal ? 'Indicar a próxima calibração no certificado' : 'O cliente pediu a data da próxima calibração' }}</strong>
        <span class="text-[var(--pl-muted)]">{{ internal ? 'A data depende do intervalo definido no instrumento. Sem intervalo, decida a validade na ficha do equipamento.' : 'Confirme o intervalo acordado para incluir a data no certificado e na etiqueta.' }}</span></span>
    </label>
  </div>
</template>
