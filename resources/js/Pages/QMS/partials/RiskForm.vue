<script setup>
import { computed, watch } from 'vue'
import { useForm } from '@inertiajs/vue3'
import FormPanel from '@/Components/plano/FormPanel.vue'
import RecordSelect from '@/Components/plano/RecordSelect.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import ScalePicker from './ScalePicker.vue'

const props = defineProps({
  risk: { type: Object, default: () => ({}) },
  labId: { type: Number, required: true },
  areas: { type: Object, required: true },
  kinds: { type: Object, required: true },
  treatments: { type: Object, required: true },
  people: { type: Array, default: () => [] },
})
const emit = defineEmits(['closed'])
const given = props.risk
const form = useForm({
  kind: given.kind ?? 'risk', area: given.area ?? '', title: given.title ?? '', cause: given.cause ?? '', effect: given.effect ?? '', controls: given.controls ?? '', audit_check_id: given.audit_check_id ?? null,
  likelihood: given.likelihood ?? null, impact: given.impact ?? null, target_likelihood: given.target_likelihood ?? null, target_impact: given.target_impact ?? null,
  treatment: given.treatment ?? null, plan: given.plan ?? '', owner_id: given.owner_id ?? null, due_at: given.due_at ?? '', review_interval_months: given.review_interval_months ?? 6, next_review_at: given.next_review_at ?? '',
})
const risk = computed(() => form.kind === 'risk')
const intervals = [[null, 'Sem data'], [3, '3 meses'], [6, '6 meses'], [12, '12 meses']]
// The ways of treating a risk are not the ways of taking an opportunity.
watch(() => form.kind, () => { form.treatment = null })
function submit() {
  form.transform(({ likelihood, impact, audit_check_id, next_review_at, ...data }) => ({
    ...data, context_lab_id: props.labId, ...(given.id ? { revision: given.revision, next_review_at: next_review_at || null } : { likelihood, impact, audit_check_id }),
  }))
  const options = { preserveScroll: true, onSuccess: () => emit('closed') }
  if (given.id) form.put(route('risks.update', given.id), options)
  else form.post(route('risks.store'), options)
}
</script>

<template>
  <FormPanel :form="form" :title="given.id ? `Editar ${given.reference}` : 'Novo registo'" size="wide" :general="['revision', 'context_lab_id', 'history', 'audit_check_id']" @submit="submit" @closed="emit('closed')">
    <section class="pl-form-section"><header><h3>O que pode acontecer</h3></header><div class="pl-form-grid">
      <div class="pl-segmented pl-span-2" role="group" aria-label="Tipo"><button v-for="(label, key) in kinds" :key="key" type="button" :aria-pressed="form.kind === key" @click="form.kind = key">{{ label }}</button></div>
      <BaseInput v-model="form.title" class="pl-span-2" label="Título" :placeholder="risk ? 'Ex.: ICP-MS parado sem alternativa' : 'Ex.: Registar leituras no tablet'" maxlength="200" required :error="form.errors.title" />
      <BaseSelect v-model="form.area" label="Área" required :error="form.errors.area"><option value="" disabled>Escolher</option><option v-for="(label, key) in areas" :key="key" :value="key">{{ label }}</option></BaseSelect>
      <RecordSelect v-model="form.owner_id" :records="people" label="Responsável" :error="form.errors.owner_id" />
      <BaseTextarea v-model="form.cause" label="Causa" :rows="3" maxlength="5000" :error="form.errors.cause" />
      <BaseTextarea v-model="form.effect" :label="risk ? 'Consequência' : 'Benefício'" :rows="3" maxlength="5000" :error="form.errors.effect" />
      <BaseTextarea v-model="form.controls" class="pl-span-2" label="O que já se faz" :rows="2" maxlength="5000" :error="form.errors.controls" />
    </div></section>
    <section v-if="!given.id" class="pl-form-section"><header><h3>Avaliação actual</h3></header><ScalePicker v-model:likelihood="form.likelihood" v-model:impact="form.impact" :kind="form.kind" :errors="{ likelihood: form.errors.likelihood, impact: form.errors.impact }" /></section>
    <section class="pl-form-section"><header><h3>{{ risk ? 'Tratamento' : 'Aproveitamento' }}</h3></header><div class="pl-form-grid">
      <div class="pl-segmented pl-span-2" role="group" aria-label="Decisão"><button v-for="(label, key) in treatments[form.kind]" :key="key" type="button" :aria-pressed="form.treatment === key" @click="form.treatment = form.treatment === key ? null : key">{{ label }}</button></div>
      <p v-if="form.errors.treatment" class="pl-span-2 ds-field-error" role="alert">{{ form.errors.treatment }}</p>
      <BaseTextarea v-model="form.plan" class="pl-span-2" label="O que se vai fazer" :rows="3" maxlength="5000" :error="form.errors.plan" />
      <BaseInput v-model="form.due_at" label="Feito até" type="date" :error="form.errors.due_at" />
      <BaseInput v-if="given.id" v-model="form.next_review_at" label="Avaliar de novo a" type="date" :error="form.errors.next_review_at" />
      <div class="pl-span-2"><p class="ds-field-label mb-2">Avaliar de novo a cada</p><div class="pl-segmented" role="group" aria-label="Intervalo de avaliação"><button v-for="[months, label] in intervals" :key="label" type="button" :aria-pressed="form.review_interval_months === months" @click="form.review_interval_months = months">{{ label }}</button></div></div>
    </div></section>
    <section class="pl-form-section"><header><h3>Onde se quer chegar</h3></header><ScalePicker v-model:likelihood="form.target_likelihood" v-model:impact="form.target_impact" :kind="form.kind" optional :errors="{ likelihood: form.errors.target_likelihood, impact: form.errors.target_impact }" /></section>
  </FormPanel>
</template>
