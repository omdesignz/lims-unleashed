<script setup>
import { ref } from 'vue'
import { useForm } from '@inertiajs/vue3'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import SlideOver from '@/Components/slide-over.vue'
import ReferenceChain from './ReferenceChain.vue'
import { formatMeasure } from '@/Support/calibrationJobs.mjs'

const props = defineProps({
  standard: { type: Object, required: true },
  certificate: { type: Object, required: true },
  lab: { type: Number, required: true },
})
const emit = defineEmits(['close'])
const confirmed = ref(false)
const form = useForm({ context_lab_id: props.lab, revision: props.certificate.revision, decision: 'approved', review_note: '' })
function submit() {
  form.post(route('calibration.standards.certificates.review', [props.standard.id, props.certificate.id]), {
    preserveScroll: true, onSuccess: () => emit('close'),
  })
}
</script>

<template>
  <SlideOver title="Rever certificado" :description="standard.code + ' · ' + certificate.number" :disabled="form.processing" @closed="emit('close')">
    <template #content>
      <form id="review-reference" class="grid min-w-0 gap-5 p-5 sm:p-7" @submit.prevent="submit">
        <ReferenceChain :nodes="certificate.chain" :here="certificate.id" :blocked="certificate.blocked_nodes" />
        <div class="grid gap-1 border-y border-[var(--pl-line)] py-4 text-sm">
          <div class="flex flex-wrap justify-between gap-2"><strong>Pontos a conferir · {{ standard.unit }}</strong><span>Deriva {{ formatMeasure(certificate.drift) }}</span></div>
          <div class="mt-1 grid grid-cols-3 gap-3 text-xs pl-muted"><span>Nominal</span><span>Certificado</span><span>Incerteza U</span></div>
          <div v-for="(row, index) in certificate.values" :key="index" class="pl-num grid grid-cols-3 gap-3 wrap-anywhere">
            <span>{{ formatMeasure(row.nominal) }}{{ row.mark }}</span><span>{{ formatMeasure(row.value) }}</span><span>{{ formatMeasure(row.uncertainty) }}</span>
          </div>
          <p v-if="certificate.notes" class="mt-2 wrap-anywhere whitespace-pre-wrap">{{ certificate.notes }}</p>
        </div>
        <div class="grid gap-2 text-sm wrap-anywhere">
          <p v-if="certificate.evidence_reference">Cópia controlada · {{ certificate.evidence_reference }}</p>
          <a v-if="certificate.source_certificate_id && !certificate.blocked" class="ds-link" :href="route('calibration.certificates.pdf', certificate.source_certificate_id)" target="_blank" rel="noopener">Consultar certificado interno</a>
          <a v-for="file in certificate.events.at(-1)?.files" :key="file.id" :href="route('calibration.standards.certificates.evidence', [standard.id, certificate.id, file.id])" class="ds-link">{{ file.name }}</a>
        </div>
        <BaseSelect v-model="form.decision" label="Decisão técnica" required>
          <option value="approved">Aprovar o certificado</option><option value="returned">Devolver para correcção</option>
        </BaseSelect>
        <BaseTextarea v-model="form.review_note" :label="form.decision === 'approved' ? 'Fundamentação da aprovação' : 'O que precisa de correcção'" :rows="3" maxlength="3000" required :error="form.errors.review_note" />
        <label v-if="form.decision === 'approved'" class="flex items-start gap-3 text-sm">
          <CheckboxInput v-model="confirmed" class="ds-checkbox mt-1" required />
          <span>Conferi a identificação, a validade, os valores, a incerteza e a origem com a evidência apresentada.</span>
        </label>
        <p v-if="form.hasErrors" role="alert" class="ds-field-error">{{ Object.values(form.errors)[0] }}</p>
      </form>
    </template>
    <template #action_buttons>
      <div class="flex flex-wrap justify-end gap-2">
        <button type="button" class="ds-button ds-button-secondary" :disabled="form.processing" @click="emit('close')">Voltar</button>
        <button type="submit" form="review-reference" class="ds-button ds-button-primary" :disabled="form.processing || (form.decision === 'approved' && !confirmed)">{{ form.decision === 'approved' ? 'Aprovar certificado' : 'Devolver para correcção' }}</button>
      </div>
    </template>
  </SlideOver>
</template>
