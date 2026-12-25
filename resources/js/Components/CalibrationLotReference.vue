<script setup>
import { ref } from 'vue'
import { useForm } from '@inertiajs/vue3'
import { Plus } from '@lucide/vue'
import SlideOver from '@/Components/slide-over.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import CalibrationTraceLinks from '@/Components/CalibrationTraceLinks.vue'
import CalibrationReferencePicker from '@/Components/CalibrationReferencePicker.vue'
import { laboratoryDate } from '@/Utils/presentation.mjs'

const props = defineProps({ gate: { type: Object, required: true }, sample: { type: Object, required: true } })
const emit = defineEmits(['recorded'])
const today = laboratoryDate(new Date())
const opened = ref(false)
const form = useForm({ context_lab_id: props.gate.reference_lab, revision: props.gate.revision, used_on: today, reference_ids: [], purpose: '' })
function open() {
  form.reset()
  form.clearErrors()
  form.revision = props.gate.revision
  opened.value = true
}
function submit() {
  form.post(route('calibration.trace.lot', props.sample.id), {
    preserveScroll: true, onSuccess: () => { opened.value = false; emit('recorded') },
  })
}
</script>

<template>
  <div v-if="gate.can_reference || gate.pending_traceability || gate.traceability?.length" class="min-w-0">
    <CalibrationTraceLinks :items="gate.traceability" :blocked="Boolean(gate.pending_traceability)">
      <button v-if="gate.can_reference" type="button" class="ds-button ds-button-ghost" @click="open"><Plus aria-hidden="true" /> Associar padrão</button>
    </CalibrationTraceLinks>
    <SlideOver v-if="opened" title="Associar padrão ao lote" :description="sample.code || sample.name" size="narrow" :disabled="form.processing" @closed="opened = false">
      <template #content>
        <form id="lot-reference" class="grid gap-5 p-5 sm:p-7" @submit.prevent="submit">
          <p v-if="gate.current_decision" class="pl-banner pl-banner-warn text-sm">A nova evidência exige a revisão da decisão anterior.</p>
          <BaseInput v-model="form.used_on" type="date" label="Data de utilização" :max="today" required :error="form.errors.used_on" />
          <CalibrationReferencePicker v-model="form.reference_ids" :date="form.used_on" required :error="form.errors.reference_ids" />
          <BaseTextarea v-model="form.purpose" label="Onde e para que foi utilizado" :rows="4" required maxlength="1000" :error="form.errors.purpose" />
          <p v-if="form.hasErrors" class="ds-field-error" role="alert">{{ Object.values(form.errors)[0] }}</p>
        </form>
      </template>
      <template #action_buttons>
        <div class="flex flex-wrap justify-end gap-2">
          <button type="button" class="ds-button ds-button-secondary" :disabled="form.processing" @click="opened = false">Voltar</button>
          <button type="submit" class="ds-button ds-button-primary" form="lot-reference" :disabled="form.processing || !form.reference_ids.length">Registar utilização</button>
        </div>
      </template>
    </SlideOver>
  </div>
</template>
