<script setup>
import { computed } from 'vue'
import { useForm } from '@inertiajs/vue3'
import FormPanel from '@/Components/plano/FormPanel.vue'
import RecordSelect from '@/Components/plano/RecordSelect.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import { frequencies } from '@/Support/objectives.mjs'
import { laboratoryDate } from '@/Utils/presentation.mjs'

const props = defineProps({ objective: { type: Object, default: () => ({}) }, labId: { type: Number, required: true }, indicators: { type: Array, required: true }, people: { type: Array, default: () => [] } })
const emit = defineEmits(['closed'])
const given = props.objective
const plain = value => (value === null || value === undefined ? '' : String(value).replace('.', ','))
const form = useForm({
  title: given.title ?? '', source: given.source ?? 'manual', unit: given.unit ?? '', direction: given.direction ?? 'at_least', target: plain(given.target), frequency: given.frequency ?? 'monthly',
  owner_id: given.owner_id ?? null, starts_on: given.starts_on ?? `${laboratoryDate().slice(0, 4)}-01-01`, ends_on: given.ends_on ?? '', plan: given.plan ?? '',
})
const indicator = computed(() => props.indicators.find(item => item.key === form.source))
function follow(key) {
  const next = props.indicators.find(item => item.key === key)
  if (next && (!form.title || form.title === indicator.value?.label)) form.title = next.label
  form.source = key
  if (next) { form.direction = next.direction; form.unit = next.unit }
}
function submit() {
  form.transform(data => ({ ...data, context_lab_id: props.labId, ...(given.id && { revision: given.revision }) }))
  const options = { preserveScroll: true, onSuccess: () => emit('closed') }
  if (given.id) form.put(route('quality-objectives.update', given.id), options)
  else form.post(route('quality-objectives.store'), options)
}
</script>

<template>
  <FormPanel :form="form" :title="given.id ? 'Editar objectivo' : 'Novo objectivo'" size="wide" @submit="submit" @closed="emit('closed')">
    <section class="pl-form-section"><header><h3>Como se mede</h3></header>
      <div class="pl-choices"><label class="pl-choice"><RadioInput :model-value="form.source" name="objective-source" value="manual" @update:model-value="follow('manual')" /><span><strong>Registo à mão</strong><small>Alguém escreve o valor de cada período.</small></span></label><label v-for="item in indicators" :key="item.key" class="pl-choice"><RadioInput :model-value="form.source" name="objective-source" :value="item.key" @update:model-value="follow(item.key)" /><span><strong>{{ item.label }}</strong><small>{{ item.detail }}</small></span></label></div>
      <p v-if="form.errors.source" class="ds-field-error" role="alert">{{ form.errors.source }}</p>
    </section>
    <section class="pl-form-section"><header><h3>O que se quer</h3></header><div class="pl-form-grid">
      <BaseInput v-model="form.title" class="pl-span-2" label="Objectivo" placeholder="Ex.: Satisfação dos clientes" maxlength="200" required :error="form.errors.title" />
      <div><p class="ds-field-label mb-2">Sentido</p><div class="pl-segmented" role="group" aria-label="Sentido"><button type="button" :aria-pressed="form.direction === 'at_least'" @click="form.direction = 'at_least'">Pelo menos</button><button type="button" :aria-pressed="form.direction === 'at_most'" @click="form.direction = 'at_most'">No máximo</button></div></div>
      <div class="grid grid-cols-[1fr_110px] gap-3"><BaseInput v-model="form.target" label="Valor" inputmode="decimal" required :error="form.errors.target" /><BaseInput v-model="form.unit" label="Unidade" :disabled="Boolean(indicator)" maxlength="30" :error="form.errors.unit" /></div>
      <div class="pl-span-2"><p class="ds-field-label mb-2">Medir a cada</p><div class="pl-segmented" role="group" aria-label="Frequência"><button v-for="(item, key) in frequencies" :key="key" type="button" :aria-pressed="form.frequency === key" @click="form.frequency = key">{{ item.period }}</button></div><p v-if="form.errors.frequency" class="ds-field-error" role="alert">{{ form.errors.frequency }}</p></div>
      <BaseInput v-model="form.starts_on" label="Desde" type="date" required :error="form.errors.starts_on" />
      <BaseInput v-model="form.ends_on" label="Até" type="date" :error="form.errors.ends_on" />
      <RecordSelect v-model="form.owner_id" :records="people" label="Responsável" :error="form.errors.owner_id" />
      <BaseTextarea v-model="form.plan" class="pl-span-2" label="Como se vai lá chegar" :rows="3" maxlength="5000" :error="form.errors.plan" />
    </div></section>
  </FormPanel>
</template>
