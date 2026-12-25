<script setup>
import { ref, watch } from 'vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import Combobox from '@/Components/combobox.vue'
import { equipmentIdentity } from '@/Support/calibrationTrace.mjs'

const props = defineProps({ form: { type: Object, required: true }, disciplines: { type: Object, required: true }, canEquipment: Boolean, locked: Boolean, initialItem: { type: Object, default: null }, itemName: { type: String, default: '' } })
const item = ref(props.form.inventory_item_id ? { value: props.form.inventory_item_id, label: props.itemName, item: props.initialItem } : null)
watch(item, (option, previous) => {
  props.form.inventory_item_id = option?.value ?? null
  if (option?.item && !props.locked) Object.assign(props.form, equipmentIdentity(props.form, option.item, previous?.item))
})
async function loadItems(query) {
  const response = await fetch(`${route('calibration.instruments.equipment')}?q=${encodeURIComponent(query ?? '')}`, { headers: { Accept: 'application/json' } })
  if (!response.ok) throw new Error('lookup failed')
  return (await response.json()).map(item => ({ value: item.id, label: [item.code, item.name, item.serial_number].filter(Boolean).join(' · '), item }))
}
</script>

<template>
  <div class="pl-form-grid">
    <p v-if="form.errors.revision || form.errors.context_lab_id" role="alert" class="ds-field-error pl-span-2">{{ form.errors.revision || form.errors.context_lab_id }}</p>
    <p v-if="locked" class="pl-span-2 text-sm pl-muted">O primeiro certificado fixa o código, a grandeza, a unidade e a identificação física do padrão.</p>
    <div v-if="canEquipment" class="pl-span-2 min-w-0">
      <Combobox v-model="item" :disable-input="locked && Boolean(itemName)" title-label="No inventário" :load-options="loadItems" :has-error="Boolean(form.errors.inventory_item_id)" placeholder="Procurar por código, nome ou série" />
      <p v-if="form.errors.inventory_item_id" class="ds-field-error" role="alert">{{ form.errors.inventory_item_id }}</p>
      <p v-else-if="!locked && !item" class="mt-1 text-xs pl-muted">Se o padrão já consta do inventário, seleccione-o para preencher a identificação.</p>
    </div>
    <fieldset class="pl-span-2 min-w-0" :disabled="locked">
      <legend class="ds-field-label">Como dá o valor</legend>
      <div class="pl-choices mt-2">
        <label class="pl-choice"><RadioInput v-model="form.kind" name="kind" value="set" /><span><strong>Peças</strong><small>Cada peça tem o seu valor e podem somar-se. Pesos, blocos-padrão, soluções-tampão.</small></span></label>
        <label class="pl-choice"><RadioInput v-model="form.kind" name="kind" value="scale" /><span><strong>Escala</strong><small>Lê-se em qualquer ponto e corrige-se entre os pontos certificados. Termómetros, manómetros, balanças.</small></span></label>
      </div>
      <p v-if="form.errors.kind" class="ds-field-error" role="alert">{{ form.errors.kind }}</p>
    </fieldset>
    <BaseInput v-model="form.code" :disabled="locked" label="Código" placeholder="PD-M-01" :error="form.errors.code" maxlength="60" required />
    <BaseInput v-model="form.name" label="Padrão" placeholder="Conjunto de pesos E2, 1 mg a 200 g" :error="form.errors.name" maxlength="200" required />
    <BaseSelect v-model="form.discipline" :disabled="locked" label="Grandeza" :error="form.errors.discipline" required><option v-for="(label, key) in disciplines" :key="key" :value="key">{{ label }}</option></BaseSelect>
    <BaseInput v-model="form.unit" :disabled="locked" label="Unidade dos valores" placeholder="g, °C, bar, mm" :error="form.errors.unit" maxlength="20" required />
    <BaseInput v-model="form.manufacturer" label="Marca" :error="form.errors.manufacturer" maxlength="120" />
    <BaseInput v-model="form.model" label="Modelo" :error="form.errors.model" maxlength="120" />
    <BaseInput v-model="form.serial_number" :disabled="locked" label="N.º de série" :error="form.errors.serial_number" maxlength="120" />

    <BaseSelect v-model="form.status" label="Estado" :error="form.errors.status" required>
      <option value="active">Em uso</option><option value="suspended">Suspenso</option><option value="retired">Retirado</option>
    </BaseSelect>
    <BaseInput v-if="form.status !== 'active'" v-model="form.status_reason" label="Motivo" :error="form.errors.status_reason" maxlength="255" required />
    <p v-if="locked && form.status !== 'active'" class="pl-span-2 text-sm pl-muted">Esta alteração impede novas utilizações do padrão. Se houver dúvidas sobre trabalhos anteriores, use «Sinalizar problema» no certificado em causa para investigar o impacto.</p>
    <div class="pl-span-2"><BaseTextarea v-model="form.notes" label="Notas" :rows="3" :error="form.errors.notes" maxlength="4000" /></div>
  </div>
</template>
