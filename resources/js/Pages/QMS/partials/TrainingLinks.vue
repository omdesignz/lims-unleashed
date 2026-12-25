<script setup>
import { onUnmounted } from 'vue'
import { useHttp } from '@inertiajs/vue3'
import Combobox from '@/Components/combobox.vue'
import { documentChoice, linkChoice } from '@/Support/competence.mjs'

const props = defineProps({
  labId: { type: Number, required: true }, type: { type: String, required: true }, label: { type: String, required: true },
  error: { type: String, default: '' },
})
const selected = defineModel({ type: [Object, Array, null], default: null })
const lookup = useHttp({})
async function options(term) {
  const values = { context_lab_id: props.labId, type: props.type, term }
  const rows = await lookup.get(route('competence-plans.choices', values))
  return rows.map(record => props.type === 'document' ? documentChoice(record) : linkChoice(record))
}
onUnmounted(() => lookup.cancel())
</script>

<template>
  <Combobox v-model="selected" :title-label="label" :load-options="options" :multiple="type === 'document'" :has-error="error || false"
    :placeholder="type === 'plan' ? 'Pessoa, actividade, área ou referência' : 'Número ou título'" />
</template>
