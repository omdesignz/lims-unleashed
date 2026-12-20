<script setup>
import { ref, watch } from 'vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import Combobox from '@/Components/combobox.vue'

const props = defineProps({ form: { type: Object, required: true }, disciplines: { type: Object, required: true }, itemName: { type: String, default: '' } })
const item = ref(props.form.inventory_item_id ? { value: props.form.inventory_item_id, label: props.itemName } : null)
watch(item, option => { props.form.inventory_item_id = option?.value ?? null })
async function loadItems(query) {
  const response = await fetch(`${route('calibration.instruments.equipment')}?q=${encodeURIComponent(query ?? '')}`, { headers: { Accept: 'application/json' } })
  if (!response.ok) throw new Error('lookup failed')
  return (await response.json()).map(({ id, name, code }) => ({ value: id, label: code ? `${code} · ${name}` : name }))
}
</script>

<template>
  <div class="pl-form-grid">
    <fieldset class="pl-span-2 min-w-0">
      <legend class="ds-field-label">Como dá o valor</legend>
      <div class="pl-choices mt-2">
        <label class="pl-choice"><RadioInput v-model="form.kind" name="kind" value="set" /><span><strong>Peças</strong><small>Cada peça tem o seu valor e podem somar-se. Pesos, blocos-padrão, soluções-tampão.</small></span></label>
        <label class="pl-choice"><RadioInput v-model="form.kind" name="kind" value="scale" /><span><strong>Escala</strong><small>Lê-se em qualquer ponto e corrige-se entre os pontos certificados. Termómetros, manómetros, balanças.</small></span></label>
      </div>
      <p v-if="form.errors.kind" class="ds-field-error" role="alert">{{ form.errors.kind }}</p>
    </fieldset>
    <BaseInput v-model="form.code" label="Código" placeholder="PD-M-01" :error="form.errors.code" maxlength="60" required />
    <BaseInput v-model="form.name" label="Padrão" placeholder="Conjunto de pesos E2, 1 mg a 200 g" :error="form.errors.name" maxlength="200" required />
    <BaseSelect v-model="form.discipline" label="Grandeza" :error="form.errors.discipline" required><option v-for="(label, key) in disciplines" :key="key" :value="key">{{ label }}</option></BaseSelect>
    <BaseInput v-model="form.unit" label="Unidade dos valores" placeholder="g, °C, bar, mm" :error="form.errors.unit" maxlength="20" required />
    <BaseInput v-model="form.manufacturer" label="Marca" :error="form.errors.manufacturer" maxlength="120" />
    <BaseInput v-model="form.model" label="Modelo" :error="form.errors.model" maxlength="120" />
    <BaseInput v-model="form.serial_number" label="N.º de série" :error="form.errors.serial_number" maxlength="120" />
    <Combobox v-model="item" title-label="No inventário" :load-options="loadItems" :has-error="Boolean(form.errors.inventory_item_id)" placeholder="Código ou nome" />
    <BaseSelect v-model="form.status" label="Estado" :error="form.errors.status" required>
      <option value="active">Em uso</option><option value="suspended">Suspenso</option><option value="retired">Retirado</option>
    </BaseSelect>
    <BaseInput v-if="form.status !== 'active'" v-model="form.status_reason" label="Motivo" :error="form.errors.status_reason" maxlength="255" required />
    <div class="pl-span-2"><BaseTextarea v-model="form.notes" label="Notas" :rows="3" :error="form.errors.notes" maxlength="4000" /></div>
  </div>
</template>
