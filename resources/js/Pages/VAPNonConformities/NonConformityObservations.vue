<script setup>
import { useForm } from '@inertiajs/vue3'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'

const props = defineProps({ record: { type: Object, required: true } })
const form = useForm({ comments: props.record.comments ?? '', workflow_revision: props.record.workflow_revision })
function submit() {
  if (form.processing) return
  form.put(route('vap_non_conformities.update', props.record.id), {
    preserveScroll: true,
    onHttpException: () => { form.setError('request', 'Não foi possível guardar. Observações preservadas.'); return false },
    onNetworkError: () => { form.setError('request', 'Ligação interrompida. Tente novamente.'); return false },
    onCancel: () => form.setError('request', 'Pedido cancelado. Observações preservadas.'),
  })
}
</script>

<template>
  <form class="pl-form-section" @submit.prevent="submit">
    <header>
      <h2 class="pl-d3">Dossier encerrado</h2>
      <p>Dados, acções e anexos estão bloqueados. Apenas as observações podem ser alteradas. Para corrigir o dossier, use a reabertura auditada.</p>
    </header>
    <div class="space-y-4">
      <BaseTextarea id="closed-comments" v-model="form.comments" label="Observações" :rows="5" maxlength="20000" :disabled="form.processing" :aria-invalid="!!form.errors.comments" aria-describedby="comments-errors" />
      <div id="comments-errors" role="alert" class="ds-field-error"><p v-for="(error, key) in form.errors" :key="key">{{ error }}</p></div>
      <button class="ds-button ds-button-primary" :disabled="form.processing">{{ form.processing ? 'A guardar…' : 'Guardar observações' }}</button>
    </div>
  </form>
</template>
