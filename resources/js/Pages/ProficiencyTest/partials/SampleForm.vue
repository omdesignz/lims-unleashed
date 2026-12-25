<script setup>
import { onUnmounted } from 'vue'
import { useForm, useHttp } from '@inertiajs/vue3'
import Combobox from '@/Components/combobox.vue'
import FormPanel from '@/Components/plano/FormPanel.vue'

/** Which of the samples received by the laboratory is the one of this round. */
const props = defineProps({ round: { type: Object, required: true } })
const emit = defineEmits(['closed'])
const form = useForm({ revision: props.round.revision, sample: null })
const lookup = useHttp({})
const choices = async q => (await lookup.get(route('proficiency_tests.choices', { kind: 'sample', q }))).map(row => ({ value: row.id, label: row.label, optionDetail: row.detail || '' }))
onUnmounted(() => lookup.cancel())
function submit() {
  form.clearErrors()
  if (!form.sample) return form.setError('sample_entry_id', 'Escolha a amostra.')
  form.transform(({ sample, revision }) => ({ revision, sample_entry_id: sample.value }))
    .put(route('proficiency_tests.sample', props.round.id), { preserveScroll: true, onSuccess: () => emit('closed') })
}
</script>

<template>
  <FormPanel :form="form" title="Amostra da ronda" save="Associar amostra" description="Aparecem as amostras recebidas neste laboratório como interlaboratoriais." :general="['revision', 'sample_entry_id']" @submit="submit" @closed="emit('closed')">
    <Combobox v-model="form.sample" :load-options="choices" title-label="Amostra" placeholder="Código ou nome da amostra" no-results-label="Nenhuma amostra interlaboratorial com este texto."
      :has-error="form.errors.sample_entry_id || false" :disable-input="form.processing" />
  </FormPanel>
</template>
